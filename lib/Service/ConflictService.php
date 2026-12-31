<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * Nach dem Vorschlag: Wer wäre dran, steht aber zur selben Zeit in einem anderen Dienst? Diese Person tauscht mit dem Nächsten
 * desselben Dienstes, der kann. Geändert werden nur Entwürfe, nichts von Hand Gesetztes, keine festen Gruppen.
 * Zurück kommt die Liste aller Fälle; jeder Tausch lässt sich zurücknehmen.
 */
class ConflictService {
    /** So viele spätere Termine (bzw. Wochen) kommen für einen Tausch in Frage */
    private const AHEAD = 16;

    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private PlanService $plan,
    ) {
    }

    /** @param int[] $sids @return array[] Fälle, nach Datum */
    public function resolve(string $fromDate, string $toDate, array $sids, string $by): array {
        $tz = $this->settings->timezone();
        $from = (new \DateTimeImmutable($fromDate, $tz))->getTimestamp();
        $to = (new \DateTimeImmutable($toDate, $tz))->modify('+1 day')->getTimestamp();
        $now = time();
        // auch die Tage davor und danach: belegte Zeiten und Abstände
        $events = array_values(array_filter($this->store->events($from - 8 * 86400, $to + 8 * 86400), fn ($e) => !$e['cancelled'] && !$e['allweek']));
        $ids = array_column($events, 'id');
        $assign = $this->store->assignments($ids);
        $manual = $this->store->manualSlots($ids);
        $due = [];
        foreach ($this->store->turns($to, $from) as $r) {
            if ((string)$r['uid'] !== '') {
                $due[(int)$r['event_id']][(int)$r['service_id']][] = (string)$r['uid'];
            }
        }
        $avail = $this->plan->availability(TeamService::uids($this->teams->everyone()), $from, $to);
        $busy = [];
        foreach ($events as $e) {
            foreach ($assign[$e['id']] ?? [] as $s => $a) {
                foreach (array_key_exists($s, $e['svc']) ? $a : [] as $p => $u) {
                    $busy[$u][] = ['id' => $e['id'], 'sid' => $s, 'pos' => $p, 'start' => $e['start'], 'end' => $e['end']];
                }
            }
        }
        $name = fn (string $u): string => $this->settings->displayName($u);
        $day = fn (int $ts): string => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('d.m.Y');
        $cases = [];
        $writes = [];
        foreach ($sids as $sid) {
            $svc = $this->teams->service($sid);
            $people = $this->teams->activeMembers($sid);
            if (!$svc || !$people) {
                continue;
            }
            $rules = new Planner($svc, $people, $this->store->pairs($sid), $avail, new PlanContext($this->teams->combine()), $tz, $this->store->teams($sid));
            $units = [];
            $mixed = []; // Wochen, in denen ein Teil schon freigegeben ist: Besetzung nicht mehr auseinanderreißen
            foreach ($events as $e) {
                if (!empty($e['svc'][$sid]) && $this->plan->isWeek($e['start'], $sid)) {
                    $mixed['w' . $this->plan->weekKey($e['start'])] = true;
                }
            }
            foreach ($events as $e) {
                if (($e['svc'][$sid] ?? true) || $e['start'] < max($from, $now) || $e['start'] >= $to) {
                    continue; // nur künftige Entwürfe im Zeitraum
                }
                $k = $this->plan->isWeek($e['start'], $sid) ? 'w' . $this->plan->weekKey($e['start']) : 'e' . $e['id'];
                $units[$k] ??= ['events' => [], 'set' => $assign[$e['id']][$sid] ?? [], 'manual' => [], 'due' => $due[$e['id']][$sid] ?? [], 'same' => !isset($mixed[$k])];
                $units[$k]['events'][] = $e;
                $units[$k]['manual'] += $manual[$e['id']][$sid] ?? [];
                $units[$k]['same'] = $units[$k]['same'] && $units[$k]['set'] == ($assign[$e['id']][$sid] ?? []);
            }
            $units = array_values($units);
            /** andere Plätze der Person zur Zeit dieses Termins, die sich nicht mit Platz $pos vertragen */
            $clash = function (string $u, array $unit, int $pos, array $skip) use (&$busy, $sid): array {
                $out = [];
                foreach ($unit['events'] as $e) {
                    foreach ($busy[$u] ?? [] as $b) {
                        if ($b['start'] < $e['end'] && $b['end'] > $e['start'] && !in_array($b['sid'] . ':' . $b['id'] . ':' . $b['pos'], $skip, true)
                            && !($b['id'] === $e['id'] && ($b['sid'] === $sid && $b['pos'] === $pos || $this->teams->combine()->mode($b['sid'], $b['pos'], $sid, $pos) !== ''))) {
                            $out[] = $b;
                        }
                    }
                }
                return $out;
            };
            $fits = function (string $u, array $unit, int $pos, array $set) use ($rules, $people, $avail, $clash, $sid): bool {
                if (!isset($people[$u]) || !$rules->allowedAt($u, $pos) || in_array($u, $set, true)) {
                    return false;
                }
                foreach ($unit['events'] as $e) {
                    if (!$rules->inWindow($u, $e) || $avail->blockingFor($u, $e) || !$rules->rhythmAllows($u, $e['start'])) {
                        return false;
                    }
                }
                return !$clash($u, $unit, $pos, []) && !$rules->ruleViolations([$pos => $u] + $set);
            };
            /** Tage bis zum nächsten anderen Einsatz (alle Dienste) außerhalb der beiden getauschten Termine */
            $gap = function (string $u, array $unit, array $not) use (&$busy): float {
                $min = 9999.0;
                foreach ($busy[$u] ?? [] as $b) {
                    if (!in_array($b['id'], $not, true)) {
                        $min = min($min, abs($b['start'] - $unit['events'][0]['start']) / 86400);
                    }
                }
                return $min;
            };
            $put = function (int $i, int $pos, ?string $u, string $reason) use (&$units, &$busy, &$writes, $sid, $by): array {
                $old = $units[$i]['set'][$pos] ?? null;
                $evs = array_column($units[$i]['events'], 'id');
                if ($old !== null) {
                    $busy[$old] = array_values(array_filter($busy[$old] ?? [], fn ($b) => $b['sid'] !== $sid || $b['pos'] !== $pos || !in_array($b['id'], $evs, true)));
                }
                $units[$i]['set'][$pos] = $u;
                foreach ($units[$i]['events'] as $e) {
                    $busy[$u][] = ['id' => $e['id'], 'sid' => $sid, 'pos' => $pos, 'start' => $e['start'], 'end' => $e['end']];
                    $writes[] = fn () => $this->store->setAssignment($e['id'], $sid, $pos, $u, false, 'swap', $reason, $by);
                }
                return ['events' => $evs, 'position' => $pos, 'old' => $old, 'new' => $u];
            };
            foreach (array_keys($units) as $i) {
                $unit = $units[$i];
                foreach ($unit['due'] as $d) {
                    if (in_array($d, $units[$i]['set'], true) || !isset($people[$d])) {
                        continue;
                    }
                    if (array_filter($unit['events'], fn ($e) => !$rules->inWindow($d, $e) || $avail->blockingFor($d, $e))) {
                        continue; // abgemeldet o. Ä.: Dafür ist Ersatz da, kein Tausch
                    }
                    // welchen Platz hätte die Person gehabt? Der, auf dem jetzt Ersatz steht (oder der offen ist)
                    $pos = null;
                    foreach (range(1, count($svc['positions'])) as $p) {
                        $x = $units[$i]['set'][$p] ?? null;
                        if ($rules->allowedAt($d, $p) && !isset($unit['manual'][$p]) && ($x === null || !in_array($x, $unit['due'], true)) && $clash($d, $unit, $p, [])) {
                            $pos = $p;
                            break;
                        }
                    }
                    if ($pos === null) {
                        continue;
                    }
                    $x = $units[$i]['set'][$pos] ?? null;
                    $b = $clash($d, $unit, $pos, [])[0];
                    $case = ['type' => 'sub', 'service' => $sid, 'position' => $pos, 'label' => $this->teams->slotLabel($sid, $pos), 'event' => $unit['events'][0]['id'], 'start' => $unit['events'][0]['start'],
                        'week' => count($unit['events']) > 1, 'title' => $unit['events'][0]['title'], 'name' => $name($d), 'other' => $this->teams->slotLabel($b['sid'], $b['pos']), 'sub' => $x === null ? null : $name($x), 'changes' => []];
                    if ($rules->inTeam($d) || ($x !== null && $rules->inTeam($x)) || !$unit['same']) {
                        $cases[] = $case; // feste Gruppen bleiben zusammen
                        continue;
                    }
                    $hit = null;
                    foreach ([true, false] as $strict) {
                        for ($j = $i + 1; $j <= min($i + self::AHEAD, count($units) - 1) && !$hit; $j++) {
                            foreach ($units[$j]['set'] as $q => $y) {
                                if ($y === null || $svc['kind'][$q - 1] !== $svc['kind'][$pos - 1] || isset($units[$j]['manual'][$q]) || !$units[$j]['same'] || $rules->inTeam($y) || $y === $x) {
                                    continue;
                                }
                                $setI = array_filter(array_diff_key($units[$i]['set'], [$pos => 1]));
                                $setJ = array_filter(array_diff_key($units[$j]['set'], [$q => 1]));
                                if (!$fits($y, $units[$i], $pos, $setI) || !$fits($d, $units[$j], $q, $setJ)) {
                                    continue;
                                }
                                $not = array_merge(array_column($units[$i]['events'], 'id'), array_column($units[$j]['events'], 'id'));
                                if ($strict && min($gap($y, $units[$i], $not), $gap($d, $units[$j], $not)) < $svc['minGapDays']) {
                                    continue;
                                }
                                $hit = [$j, $q, $y];
                                break;
                            }
                        }
                    }
                    if ($hit) {
                        [$j, $q, $y] = $hit;
                        $v = $units[$j]['events'][0];
                        $why = $name($d) . ' war am ' . $day($unit['events'][0]['start']) . ' zur selben Zeit für „' . $case['other'] . '“ eingeteilt.';
                        $case['changes'][] = $put($i, $pos, $y, 'Getauscht mit ' . $name($d) . ' (' . $day($v['start']) . '): ' . $why);
                        $case['changes'][] = $put($j, $q, $d, 'Getauscht mit ' . $name($y) . ' (' . $day($unit['events'][0]['start']) . '): ' . $why);
                        $case = ['type' => 'swap', 'with' => $name($y), 'toStart' => $v['start'], 'toTitle' => $v['title'], 'toWeek' => count($units[$j]['events']) > 1] + $case;
                    }
                    $cases[] = $case;
                }
            }
        }
        if ($writes) {
            $this->store->atomic(function () use ($writes): void {
                foreach ($writes as $w) {
                    $w();
                }
            });
        }
        // Was jetzt noch doppelt ist (von Hand gesetzt oder schon freigegeben), entscheidet ein Mensch
        $range = array_values(array_filter($events, fn ($e) => $e['start'] >= max($from, $now) && $e['start'] < $to));
        $seen = [];
        $assign = $this->store->assignments($ids);
        foreach ($this->plan->doubles($range, $assign) as $eid => $bySvc) {
            $ev = $range[array_search($eid, array_column($range, 'id'), true)];
            foreach ($bySvc as $sid => $byPos) {
                foreach (in_array($sid, $sids, true) ? $byPos : [] as $pos => $others) {
                    foreach ($others as $o) {
                        $k = [$eid . ':' . $sid . ':' . $pos, implode(':', $o)];
                        sort($k);
                        if (isset($seen[implode('|', $k)])) {
                            continue;
                        }
                        $seen[implode('|', $k)] = true;
                        $cases[] = ['type' => 'open', 'service' => $sid, 'position' => $pos, 'label' => $this->teams->slotLabel($sid, $pos), 'event' => $eid, 'start' => $ev['start'], 'week' => false, 'title' => $ev['title'],
                            'name' => $name($assign[$eid][$sid][$pos]), 'other' => $this->teams->slotLabel($o[1], $o[2]), 'sub' => null, 'changes' => []];
                    }
                }
            }
        }
        usort($cases, fn ($a, $b) => [$a['start'], $a['label']] <=> [$b['start'], $b['label']]);
        return $cases;
    }
}
