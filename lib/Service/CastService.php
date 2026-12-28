<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * „Wer dient?“: Gruppen (Chor, Kinderchor, Posaunen, Kinderstunde …) mit Dirigenten bzw. Leitern und Mitgliedern.
 * Dient eine Gruppe an einem Termin, sind ihre Dirigenten – je Gruppe einstellbar auch die Mitglieder – von
 * anderen Diensten zu dieser Zeit befreit.
 */
class CastService {
    private ?array $groups = null;

    public function __construct(private Store $store, private Settings $settings, private TeamService $teams) {
    }

    /** @return array<int,array> id => Gruppe */
    public function groups(): array {
        return $this->groups ??= $this->store->castGroups();
    }

    public function reset(): void {
        $this->groups = null;
    }

    /** Welche Gruppen darf die Person bei Terminen eintragen? null = alle, sonst die eigenen (leer = keine). @return int[]|null */
    public function editable(string $uid): ?array {
        if ($uid === '') {
            return [];
        }
        $e = $this->settings->castEditors();
        if ($this->settings->isLead($uid) || in_array($uid, $e['people'], true) || ($e['managers'] && $this->teams->managedServices($uid))) {
            return null;
        }
        return $e['leaders'] ? array_values(array_keys(array_filter($this->groups(), fn ($g) => in_array($uid, $g['leaders'], true)))) : [];
    }

    /** Alle Mitglieder einer Gruppe (einzeln eingetragen und aus der Nextcloud-Gruppe). @return string[] */
    private function members(array $g): array {
        $m = $g['members'];
        if ($g['gid']) {
            $m = array_merge($m, array_map('strval', array_keys($this->settings->groupUsers($g['gid']))));
        }
        return array_values(array_unique($m));
    }

    /**
     * Wer dient an den Terminen? event_id => [['group' => id (0 = einzelne Personen), 'name', 'color', 'uids' => sichtbare Personen, 'fixed' => ausdrücklich gewählt]]
     */
    public function forEvents(array $eventIds): array {
        $groups = $this->groups();
        $out = [];
        foreach ($this->store->casts($eventIds) as $eid => $rows) {
            foreach ($rows as $r) {
                if ($r['group'] === 0) {
                    if ($r['uids']) {
                        $out[$eid][] = ['group' => 0, 'name' => '', 'color' => null, 'uids' => $r['uids'], 'fixed' => true, 'program' => false];
                    }
                    continue;
                }
                if (!($g = $groups[$r['group']] ?? null)) {
                    continue;
                }
                $out[$eid][] = ['group' => $g['id'], 'name' => $g['name'], 'color' => $g['color'], 'uids' => $r['uids'] ?: $g['leaders'], 'fixed' => (bool)$r['uids'], 'program' => $r['program']];
            }
            if (isset($out[$eid])) {
                // Gruppen in ihrer Reihenfolge, einzelne Personen zuletzt
                $order = array_flip(array_keys($groups));
                usort($out[$eid], fn ($a, $b) => ($order[$a['group']] ?? 999) <=> ($order[$b['group']] ?? 999));
            }
        }
        return $out;
    }

    /** Befreite Personen je Termin: event_id => uid => Grund. */
    public function freed(array $eventIds): array {
        $groups = $this->groups();
        $out = [];
        foreach ($this->forEvents($eventIds) as $eid => $cast) {
            foreach ($cast as $c) {
                foreach ($c['uids'] as $u) {
                    $out[$eid][$u] ??= $c['group'] ? 'dirigiert bzw. leitet: ' . $c['name'] : 'dient an diesem Termin';
                }
                $g = $groups[$c['group']] ?? null;
                if ($g && $g['freeMembers']) {
                    foreach ($this->members($g) as $u) {
                        $out[$eid][$u] ??= 'dient mit: ' . $g['name'];
                    }
                }
            }
        }
        return $out;
    }

    /** Befreite Zeiten je Person im Zeitraum: uid => [[Beginn, Ende, Grund]] (für die Verfügbarkeit). */
    public function busy(int $from, int $to): array {
        $events = array_filter($this->store->events($from - 86400, $to), fn ($e) => !$e['cancelled'] && !$e['allweek'] && $e['end'] > $from);
        $freed = $this->freed(array_column($events, 'id'));
        $out = [];
        foreach ($events as $e) {
            foreach ($freed[$e['id']] ?? [] as $u => $why) {
                $out[$u][] = [$e['start'], $e['end'], $why];
            }
        }
        return $out;
    }

    /** „Es dienen: Kinderchor (Anna Berger), Ben Krüger“ */
    public function line(array $cast): string {
        $p = [];
        foreach ($cast as $c) {
            $n = implode(', ', array_map(fn ($u) => $this->settings->displayName($u), $c['uids']));
            $p[] = $c['group'] ? $c['name'] . ($n !== '' ? ' (' . $n . ')' : '') . (!empty($c['program']) ? ' mit Programm' : '') : $n;
        }
        return $p ? 'Es dienen: ' . implode(', ', $p) : '';
    }
}
