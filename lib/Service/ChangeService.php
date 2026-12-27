<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * Änderungen am freigegebenen Plan gesammelt mitteilen – erst auf Knopfdruck der Verantwortlichen.
 *
 * Gemerkt wird, was jede Person zuletzt erfahren hat (dp_told). Offen ist der Unterschied zum heutigen Stand:
 * Wer dreimal umbesetzt und am Ende wieder wie vorher eingeteilt ist, bekommt also gar nichts, und eine
 * verschobene Reihe ergibt eine einzige Nachricht. Teile, die gerade (wieder) Entwurf sind, zählen erst nach dem Freigeben.
 */
class ChangeService {
    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private NotifyService $notify,
    ) {
    }

    private static function key(array $r): string {
        return $r['uid'] . '|' . $r['event'] . '|' . $r['sid'];
    }

    /** Heutiger Stand: künftige, freigegebene, nicht abgesagte Einteilungen */
    private function current(int $now): array {
        $events = array_filter($this->store->events($now - 8 * 86400, $now + 3 * 366 * 86400), fn ($e) => $e['end'] > $now && !$e['cancelled']);
        $assign = $this->store->assignments(array_column($events, 'id'));
        $out = [];
        foreach ($events as $e) {
            foreach ($e['svc'] as $sid => $pub) {
                foreach ($pub ? ($assign[$e['id']][$sid] ?? []) : [] as $pos => $uid) {
                    $r = ['uid' => (string)$uid, 'event' => $e['id'], 'sid' => $sid, 'pos' => $pos, 'start' => $e['start'], 'end' => $e['end'],
                        'allweek' => $e['allweek'], 'title' => mb_substr((string)$e['title'], 0, 200), 'label' => mb_substr($this->teams->slotLabel($sid, $pos), 0, 200)];
                    $out[self::key($r)][$pos] = $r;
                }
            }
        }
        return $out;
    }

    private function when(array $r): string {
        return $r['allweek'] ? $this->notify->week($r['start']) : $this->notify->when($r['start']);
    }

    private function text(array $r): string {
        return '„' . $r['label'] . '“ – ' . $r['title'] . ', ' . $this->when($r);
    }

    /**
     * Offene Änderungen. @param int[]|null $sids nur diese Dienste (null = alle, auch gelöschte), $eventIds nur diese Termine
     * @return array<string,array{lines:array,keys:array}> uid => …
     */
    private function diff(?array $sids, ?array $eventIds = null): array {
        $now = time();
        $cur = $this->current($now);
        $told = [];
        $gone = [];
        foreach ($this->store->told($now) as $r) {
            if ($r['gone']) {
                $gone[self::key($r)] = $r;
            } else {
                $told[self::key($r)][$r['pos']] = $r;
            }
        }
        $out = [];
        $evs = [];
        foreach (array_unique(array_merge(array_keys($cur), array_keys($told))) as $k) {
            $c = $cur[$k] ?? [];
            $t = $told[$k] ?? [];
            $any = reset($c) ?: reset($t);
            $eid = $any['event'];
            $sid = $any['sid'];
            if (($sids !== null && !in_array($sid, $sids, true)) || ($eventIds !== null && !in_array($eid, $eventIds, true))) {
                continue;
            }
            $lines = [];
            $add = array_values(array_diff_key($c, $t));
            $del = array_values(array_diff_key($t, $c));
            if ($del) {
                $ev = $evs[$eid] ??= $this->store->event($eid) ?? false;
                if ($ev && !$ev['cancelled'] && ($ev['svc'][$sid] ?? true) === false) {
                    continue; // gerade wieder Entwurf: erst nach dem Freigeben
                }
            }
            foreach (array_intersect_key($c, $t) as $pos => $r) {
                if ($r['start'] !== $t[$pos]['start']) {
                    $lines[] = ['moved', 'Verschoben: ' . $this->text($r) . ' (vorher ' . $this->when($t[$pos]) . ')', $r['start']];
                }
            }
            while ($add && $del) {
                $r = array_shift($add);
                $o = array_shift($del);
                if ($o['label'] === $r['label']) {
                    if ($o['start'] !== $r['start']) {
                        $lines[] = ['moved', 'Verschoben: ' . $this->text($r) . ' (vorher ' . $this->when($o) . ')', $r['start']];
                    }
                    continue; // anderer von mehreren gleichen Plätzen: für die Person ändert sich nichts
                }
                $lines[] = ['place', 'Anderer Platz: ' . $this->text($r) . ' (vorher „' . $o['label'] . '“' . ($o['start'] !== $r['start'] ? ', ' . $this->when($o) : '') . ')', $r['start']];
            }
            foreach ($add as $r) {
                $lines[] = isset($gone[$k]) ? ['back', 'Findet doch statt: ' . $this->text($r), $r['start']] : ['new', 'Neuer Dienst: ' . $this->text($r), $r['start']];
            }
            foreach ($del as $r) {
                $ev = $evs[$eid];
                $lines[] = !$ev || $ev['cancelled'] ? ['cancelled', 'Abgesagt: ' . $this->text($r), $r['start']]
                    : (!array_key_exists($sid, $ev['svc']) ? ['gone', 'Dienst entfällt: ' . $this->text($r), $r['start']]
                    : ['gone', 'Nicht mehr eingeteilt: ' . $this->text($r), $r['start']]);
            }
            if ($lines) {
                $uid = $any['uid'];
                $out[$uid]['lines'] = array_merge($out[$uid]['lines'] ?? [], $lines);
                $out[$uid]['keys'][$k] = ['uid' => $uid, 'event' => $eid, 'sid' => $sid, 'rows' => array_values($c),
                    'gone' => !$c && in_array('cancelled', array_column($lines, 0), true) ? reset($t) : null,
                    'before' => array_values($t), 'beforeGone' => $t ? null : ($gone[$k] ?? null)];
            }
        }
        foreach ($out as &$o) {
            usort($o['lines'], fn ($a, $b) => $a[2] <=> $b[2]);
        }
        return $out;
    }

    /** Dienste, deren Änderungen die Person mitteilen darf (null = alle). */
    private function scope(string $actor): ?array {
        return $this->settings->isLead($actor) ? null : $this->teams->managedServices($actor);
    }

    /** Übersicht für Verantwortliche. */
    public function pending(string $actor): array {
        $out = [];
        $soon = time() + 86400;
        foreach ($this->diff($this->scope($actor)) as $uid => $d) {
            $out[] = ['uid' => (string)$uid, 'name' => $this->settings->displayName((string)$uid),
                'lines' => array_map(fn ($l) => ['kind' => $l[0], 'text' => $l[1]], $d['lines']),
                'urgent' => min(array_column($d['lines'], 2)) < $soon,
                'reachable' => $this->notify->reachable((string)$uid)];
        }
        usort($out, fn ($a, $b) => $b['urgent'] <=> $a['urgent'] ?: strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    private function markKeys(array $keys): void {
        foreach ($keys as $k) {
            $this->store->setTold($k['uid'], $k['event'], $k['sid'], $k['rows'], $k['gone']);
        }
    }

    /**
     * Offene Änderungen verschicken – eine Nachricht je Person – oder ohne Nachricht als erledigt merken.
     * @param string[]|null $uids nur diese Personen
     * Schlägt die E-Mail fehl, steht die Person in „failed“. Hat sie kein Konto und kein Push (hat also gar nichts erfahren),
     * bleibt ihre Änderung offen.
     * @return array{people:int,failed:string[]}
     */
    public function flush(string $actor, bool $send, ?array $uids = null, ?array $eventIds = null, string $message = ''): array {
        $n = 0;
        $failed = [];
        foreach ($this->diff($this->scope($actor), $eventIds) as $uid => $d) {
            $uid = (string)$uid;
            if ($uids !== null && !in_array($uid, $uids, true)) {
                continue;
            }
            $this->markKeys($d['keys']); // zuerst merken: bei einem Abbruch lieber keine doppelte Nachricht
            $n++;
            if (!$send) {
                continue;
            }
            $texts = array_column($d['lines'], 1);
            $c = count($texts);
            if ($c === 1) {
                $head = $texts[0];
                $texts = [];
            } elseif (array_unique(array_column($d['lines'], 0)) === ['new']) {
                $head = 'Neuer Dienstplan: Du hast ' . $c . ' neue Dienste.';
                $texts = array_map(fn ($t) => preg_replace('/^Neuer Dienst: /u', '', $t), $texts);
            } else {
                $head = 'Dein Dienstplan wurde geändert (' . $c . ' Änderungen).';
            }
            if ($message !== '') {
                array_unshift($texts, $this->settings->displayName($actor) . ': ' . $message);
            }
            if ($this->notify->send($uid, 'changed', $head, implode("\n", $texts), 'plan', (string)time()) === false) {
                $failed[] = $this->settings->displayName($uid);
                if (Settings::isExternal($uid) && !$this->store->pushSubs($uid)) {
                    $n--;
                    foreach ($d['keys'] as $k) {
                        $this->store->setTold($k['uid'], $k['event'], $k['sid'], $k['before'], $k['beforeGone']);
                    }
                }
            }
        }
        return ['people' => $n, 'failed' => $failed];
    }

    /** Diese Person weiß schon Bescheid (selbst geändert, getauscht, übernommen). */
    public function settle(string $uid, array $eventIds): void {
        $d = $this->diff(null, array_map('intval', $eventIds))[$uid] ?? null;
        if ($d) {
            $this->markKeys($d['keys']);
        }
    }

    public function count(array $eventIds): int {
        return count($this->diff(null, $eventIds));
    }
}
