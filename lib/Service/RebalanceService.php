<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * Jemand kommt dazu oder hört auf: den schon verteilten Plan sparsam anpassen. Die Termine bleiben, nur Personen wechseln –
 * und nur so viele, bis es wieder fair ist. Liefert einen Vorschlag; gespeichert wird erst beim Übernehmen.
 */
class RebalanceService {
    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private PlanService $plan,
    ) {
    }

    /** @return array{changes:array,count:int,from:?string} */
    public function preview(int $sid, string $uid): array {
        $svc = $this->teams->service($sid);
        $now = time();
        $tz = $this->settings->timezone();
        $events = array_values(array_filter($this->store->events($now - 8 * 86400, $now + 3 * 366 * 86400), fn ($e) => !$e['cancelled'] && $e['end'] > $now));
        $assign = $this->store->assignments(array_column($events, 'id'));
        $manual = $this->store->manualSlots(array_column($events, 'id'));
        // Einheiten: ein Termin – bei Wochendiensten alle Termine der Woche. Nur, was schon eingeteilt ist.
        $units = [];
        foreach ($events as $e) {
            if (!array_key_exists($sid, $e['svc']) || $e['start'] <= $now || empty($assign[$e['id']][$sid])) {
                continue;
            }
            $k = !$e['allweek'] && $this->plan->isWeek($e['start'], $sid) ? 'w' . $this->plan->weekKey($e['start']) : 'e' . $e['id'];
            $units[$k] ??= ['events' => [], 'set' => $assign[$e['id']][$sid], 'manual' => [], 'start' => $e['start']];
            $units[$k]['events'][] = $e;
            $units[$k]['manual'] += $manual[$e['id']][$sid] ?? [];
        }
        if (!$units) {
            return ['changes' => [], 'count' => 0, 'from' => null];
        }
        $starts = array_column($units, 'start');
        $people = $this->teams->activeMembers($sid);
        $avail = $this->plan->availability(array_map('strval', array_keys($people)), min($starts), max(array_map(fn ($u) => max(array_column($u['events'], 'end')), $units)));
        $rules = new Planner($svc, $people, $this->store->pairs($sid), $avail, new PlanContext($this->teams->combine()), $tz, $this->store->teams($sid));
        // belegte Zeiten aller Personen, über alle Dienste
        $busy = [];
        foreach ($events as $e) {
            foreach ($assign[$e['id']] ?? [] as $s => $a) {
                foreach ($a as $p => $u) {
                    $busy[$u][] = ['id' => $e['id'], 'sid' => $s, 'pos' => $p, 'start' => $e['start'], 'end' => $e['end'], 'week' => $e['allweek']];
                }
            }
        }
        $drop = function (string $u, array $unit, int $pos) use (&$busy, $sid): void {
            $ids = array_column($unit['events'], 'id');
            $busy[$u] = array_values(array_filter($busy[$u] ?? [], fn ($b) => $b['sid'] !== $sid || $b['pos'] !== $pos || !in_array($b['id'], $ids, true)));
        };
        $take = function (string $u, array $unit, int $pos) use (&$busy, $sid): void {
            foreach ($unit['events'] as $e) {
                $busy[$u][] = ['id' => $e['id'], 'sid' => $sid, 'pos' => $pos, 'start' => $e['start'], 'end' => $e['end'], 'week' => $e['allweek']];
            }
        };
        /** Tage bis zum nächsten anderen Dienst der Person (null = geht nicht) */
        $gap = function (string $u, array $unit, int $pos) use (&$busy, $people, $avail, $rules, $svc, $sid): ?float {
            if (!isset($people[$u]) || !$rules->allowedAt($u, $pos)) {
                return null;
            }
            $set = $unit['set'];
            $set[$pos] = $u; // zweimal dieselbe Person nur, wenn erlaubt (prüft ruleViolations)
            if ($rules->ruleViolations($set)) {
                return null;
            }
            $min = 9999.0;
            $mine = 9999.0;
            $same = array_column($unit['events'], 'id');
            foreach ($unit['events'] as $e) {
                if (!$rules->inWindow($u, $e) || $avail->blockingFor($u, $e)) {
                    return null;
                }
                foreach ($busy[$u] ?? [] as $b) {
                    if ($b['week'] === $e['allweek'] && $b['start'] < $e['end'] && $b['end'] > $e['start']
                        && !($b['id'] === $e['id'] && $this->teams->combine()->mode($b['sid'], $b['pos'], $sid, $pos) !== '')) {
                        return null;
                    }
                    if (in_array($b['id'], $same, true)) {
                        continue;
                    }
                    $d = abs($b['start'] - $e['start']) / 86400;
                    if (!$b['week'] && !$e['allweek']) {
                        $min = min($min, $d);
                    }
                    if ($b['sid'] === $sid) {
                        $mine = min($mine, $d);
                    }
                }
            }
            if ($svc['rhythm'] === 'strict') {
                $w = ($people[$u]['rhythmWeeks'] ?? 0) ?: $svc['rhythmWeeks'];
                if (($people[$u]['rhythmStart'] ?? null) ? !$rules->rhythmAllows($u, $unit['start']) : $mine < $w * 7 - 6) {
                    return null;
                }
            }
            return $min >= $svc['minGapDays'] ? min($min, $mine) : -1.0 + $min / 1000; // zu dicht: nur zur Not
        };
        $count = [];
        foreach ($people as $u => $m) {
            $count[$u] = 0;
        }
        $orig = array_map(fn ($u) => $u['set'], $units);

        // 1) Wer nicht mehr (oder noch nicht) dabei ist: Ersatz für jeden dieser Plätze
        $from = $people[$uid]['from'] ?? null;
        $begin = $from ? max($now, (new \DateTimeImmutable($from, $tz))->getTimestamp()) : $now;
        foreach ($units as $unit) {
            foreach ($unit['set'] as $u) {
                if (isset($count[$u])) {
                    $count[$u]++;
                }
            }
        }
        // wer nur einen Teil der Zeit dabei ist, bekommt auch nur anteilig viel
        $share = [];
        foreach (array_map('strval', array_keys($people)) as $u) {
            $share[$u] = max(1, count(array_filter($units, fn ($x) => $rules->inWindow($u, $x['events'][0])))) / count($units);
        }
        foreach ($units as $k => $unit) {
            if (isset($people[$uid]) && !array_filter($unit['events'], fn ($e) => !$rules->inWindow($uid, $e))) {
                continue;
            }
            // erst alle Plätze der Person frei machen (sie kann mehrere haben), dann neu besetzen
            $gone = array_keys($unit['set'], $uid, true);
            foreach ($gone as $pos) {
                unset($units[$k]['set'][$pos]);
                $drop($uid, $units[$k], $pos);
                if (isset($count[$uid])) {
                    $count[$uid]--;
                }
            }
            foreach ($gone as $pos) {
                $best = null;
                foreach (array_map('strval', array_keys($people)) as $u) {
                    if ($u === $uid || ($g = $gap($u, $units[$k], $pos)) === null) {
                        continue;
                    }
                    $twice = 0;
                    foreach (array_keys($units[$k]['set'], $u, true) as $q) {
                        $twice = $this->teams->combine()->mode($sid, $q, $sid, $pos) === 'together' ? -1 : 1;
                    }
                    // zuerst wer an dem Termin noch frei ist und mit genug Abstand, dann wer am seltensten dran ist, feste Gruppen zuletzt
                    $key = [$twice, $g < 0 ? 1 : 0, $rules->inTeam($u) ? 1 : 0, $count[$u] / $share[$u], -$g, $u];
                    if (!$best || $key < $best) {
                        $best = $key;
                    }
                }
                if ($best) {
                    $new = end($best);
                    $units[$k]['set'][$pos] = $new;
                    $take($new, $units[$k], $pos);
                    $count[$new]++;
                }
            }
        }

        // 2) Wer neu dabei ist, übernimmt ab dann Dienste von denen, die am häufigsten dran sind – bis es ausgeglichen ist
        if ($from && isset($people[$uid]) && !$rules->inTeam($uid)) {
            $later = array_filter($units, fn ($u) => $u['start'] >= $begin);
            $n = array_fill_keys(array_map('strval', array_keys($people)), 0);
            foreach ($later as $k => $unit) {
                foreach ($unit['set'] as $u) {
                    if (isset($n[$u])) {
                        $n[$u]++;
                    }
                }
            }
            for ($i = 0; $i < 500; $i++) {
                $best = null;
                foreach (array_keys($later) as $k) {
                    foreach (range(1, count($svc['positions'])) as $pos) {
                        $h = $units[$k]['set'][$pos] ?? null;
                        if ($h === null) {
                            // offener Platz: füllen, solange die Person nicht öfter dran ist als die anderen
                            if ($n[$uid] >= max(array_diff_key($n, [$uid => 0]) ?: [PHP_INT_MAX])) {
                                continue;
                            }
                        } elseif ($h === $uid || !isset($n[$h]) || $n[$h] - $n[$uid] < 2 || $rules->inTeam($h) || isset($units[$k]['manual'][$pos])) {
                            continue;
                        }
                        if (in_array($uid, $units[$k]['set'], true)) {
                            continue; // hat an diesem Termin schon einen Platz
                        }
                        $g = $gap($uid, $units[$k], $pos);
                        if ($g === null || $g < 0) {
                            continue;
                        }
                        $key = [$h === null ? 0 : 1, $h === null ? 0 : -$n[$h], -$g, $units[$k]['start'], $pos, $k];
                        if (!$best || $key < $best) {
                            $best = $key;
                        }
                    }
                }
                if (!$best) {
                    break;
                }
                [, , , , $pos, $k] = $best;
                $h = $units[$k]['set'][$pos] ?? null;
                if ($h !== null) {
                    $drop($h, $units[$k], $pos);
                    $n[$h]--;
                }
                $units[$k]['set'][$pos] = $uid;
                $take($uid, $units[$k], $pos);
                $n[$uid]++;
            }
        }

        $name = fn (?string $u) => $u === null ? null : $this->settings->displayName($u);
        $changes = [];
        foreach ($units as $k => $unit) {
            for ($pos = 1; $pos <= count($svc['positions']); $pos++) {
                $old = $orig[$k][$pos] ?? null;
                $new = $unit['set'][$pos] ?? null;
                if ($old !== $new) {
                    $changes[] = ['events' => array_column($unit['events'], 'id'), 'position' => $pos, 'start' => $unit['start'], 'title' => $unit['events'][0]['title'], 'week' => count($unit['events']) > 1,
                        'label' => $svc['positions'][$pos - 1], 'old' => $old, 'oldName' => $name($old), 'new' => $new, 'newName' => $name($new), 'published' => !empty($unit['events'][0]['svc'][$sid])];
                }
            }
        }
        usort($changes, fn ($a, $b) => [$a['start'], $a['position']] <=> [$b['start'], $b['position']]);
        return ['changes' => $changes, 'count' => count(array_filter($units, fn ($u) => in_array($uid, $u['set'], true))), 'from' => $from];
    }

    /**
     * Vorschlag übernehmen. Hat sich der Plan seitdem geändert, wird nichts gespeichert.
     * @param array $changes wie aus preview(): events, position, old, new @param string $origin Herkunft, siehe OriginService
     * @return array<int,array{0:int,1:int}>|null geänderte Plätze [[Termin, Platz], …]; null = Plan hat sich geändert
     */
    public function apply(int $sid, array $changes, string $by = '', string $origin = 'spread', string $reason = 'Plan angepasst, weil jemand dazugekommen ist oder aufgehört hat.'): ?array {
        $svc = $this->teams->service($sid);
        $slots = [];
        foreach ($changes as $c) {
            $pos = (int)($c['position'] ?? 0);
            $old = isset($c['old']) && $c['old'] !== '' ? (string)$c['old'] : null;
            $new = isset($c['new']) && $c['new'] !== '' ? (string)$c['new'] : null;
            if ($pos < 1 || $pos > count($svc['positions']) || ($new !== null && !$this->teams->isMember($new, $sid))) {
                return null;
            }
            foreach (array_map('intval', (array)($c['events'] ?? [])) as $id) {
                $slots[] = [$id, $pos, $old, $new];
            }
        }
        $ids = array_column($slots, 0);
        $now = $this->store->assignments($ids);
        $need = $this->store->eventServices($ids);
        foreach ($slots as [$id, $pos, $old]) {
            if (!array_key_exists($sid, $need[$id] ?? []) || ($now[$id][$sid][$pos] ?? null) !== $old) {
                return null;
            }
        }
        $this->store->atomic(function () use ($slots, $sid, $by, $origin, $reason): void {
            foreach ($slots as [$id, $pos, , $new]) {
                $this->store->setAssignment($id, $sid, $pos, $new, false, $origin, $reason, $by);
            }
        });
        return array_map(fn ($s) => [$s[0], $s[1]], $slots);
    }
}
