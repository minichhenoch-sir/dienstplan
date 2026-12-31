<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/**
 * Faire Einteilung für EINEN Dienst: Termine der Reihe nach, für jeden Termin
 * wird die beste zulässige Besetzung aller Plätze des Dienstes gewählt.
 *
 * Feste Regeln: verfügbar, nicht zur selben Zeit in einem anderen Dienst,
 * „Neuling nie allein“ (je Dienst schaltbar), feste Paare (A nur zusammen mit B).
 * Bewertung: wenige Dienste bisher (je Dienst), Mindestabstand (über alle Dienste),
 * großer Abstand zum letzten Dienst, ausgeglichene Platzverteilung, wechselnde Partner.
 * Rhythmus (je Dienst wählbar): „alle N Wochen“ als Ziel (Bewertung) oder fest (Regel), oder feste Reihenfolge
 * („turnus“: Anna, Ben, Clara, wieder Anna …). Wer dran ist, ergibt sich nur aus der Reihenfolge und wird gemerkt; kann die
 * Person nicht, springt jemand ein, ohne dass sich etwas verschiebt. Vorrang der Plätze: wichtigere Plätze
 * bekommen bei gleicher Gesamtbewertung die besser passende Person.
 * Feste Gruppen: werden nur zusammen eingeteilt. Fehlt jemand (höchstens die Hälfte), wird nur für ihn Ersatz gesucht.
 */
class Planner {
    /** @var array<string,int> */
    private array $count = [];
    /** @var array<string,array<int,int>> */
    private array $posCount = [];
    /** @var array<string,int[]> Dienstbeginne in diesem Dienst */
    private array $starts = [];
    /** @var array<string,int> */
    private array $pairCount = [];
    /** @var array<string,array<string,int>> dasselbe je Person nachschlagbar */
    private array $pairs = [];
    /** @var array<string,string[]> A => erlaubte Partner */
    private array $required = [];
    private int $n;
    /** @var array<string,array{start:int,slots:array<int,string>}> bisherige Besetzungen (Termin bzw. Woche) – für Aufrück-Regeln */
    private array $occ = [];
    /** @var array<string,bool> Wochendienst: „uid|Woche“ schon gezählt (eine Woche zählt nur einmal) */
    private array $seenWeek = [];

    /**
     * @param array $service Dienst (positions, newbieRule, minGapDays)
     * @param array<string,array{experienced:bool}> $people aktive Mitglieder
     */
    public function __construct(
        private array $service,
        private array $people,
        array $pairs,
        private Availability $availability,
        private PlanContext $ctx,
        private ?\DateTimeZone $tz = null,
        array $teams = [],
    ) {
        $this->n = max(1, count($service['positions']));
        foreach (range(1, $this->n) as $p) {
            $this->kind[$p] = $service['kind'][$p - 1] ?? $p;
        }
        $this->kinds = array_values(array_unique($this->kind));
        $this->service['rules'] = isset($service['kind']) ? TeamService::slotRules($service) : ($service['rules'] ?? []);
        foreach ($teams as $t) {
            $uids = array_values(array_filter($t['uids'], fn ($u) => isset($people[$u]) && !isset($this->teamOf[$u])));
            if (count($uids) < 2) {
                continue; // zu wenige aktive Mitglieder: die übrige Person wird normal eingeteilt
            }
            $at = isset($this->kind[$t['position']]) ? $this->kind[$t['position']] : 0;
            if (!$this->teamFits($uids, $at)) {
                continue; // passt nie zusammen hinein (z. B. Platz inzwischen nur für eine Person): einzeln einteilen, sonst bliebe der Platz immer leer
            }
            $this->teams[$t['id']] = ['uids' => $uids, 'position' => $at, 'name' => $t['name'] ?? ''];
            foreach ($uids as $u) {
                $this->teamOf[$u] = $t['id'];
            }
        }
        // „Neuling nie allein“ ist unerfüllbar, wenn es (noch) gar keine erfahrene Person gibt → dann nicht anwenden
        if (!array_filter($people, fn ($p) => $p['experienced'] ?? false)) {
            $this->service['newbieRule'] = false;
        }
        foreach ($pairs as $p) {
            $this->required[$p['a']][] = $p['b'];
        }
        foreach (array_keys($people) as $uid) {
            $this->count[$uid] = 0;
            $this->posCount[$uid] = [];
        }
        // Vorrang je Platz → Gewicht der Bewertung (Umordnungs-Ungleichung: bestes Ergebnis auf das größte Gewicht)
        for ($p = 1; $p <= $this->n; $p++) {
            $this->posWeight[$p] = [1 => 1.5, 2 => 1.0, 3 => 0.7][$service['posPrio'][$p - 1] ?? 2] ?? 1.0;
        }
        $this->hasPrio = count(array_unique($this->posWeight)) > 1;
        $this->rhythm = in_array($service['rhythm'] ?? '', ['target', 'strict', 'turnus'], true) ? $service['rhythm'] : '';
        if ($this->rhythm === 'turnus') {
            // Reihenfolge: festgelegte Stellen, danach die übrigen (Reihenfolge der Mitgliederliste)
            $list = array_map('strval', array_keys($people));
            $k = 0;
            $keyed = array_map(function ($u) use ($people, &$k) { return [$people[$u]['turnus'] ?? PHP_INT_MAX, $k++, $u]; }, $list);
            sort($keyed);
            $this->turnOrder = array_flip(array_column($keyed, 2));
        }
    }

    /** Haben alle Personen einer festen Gruppe gleichzeitig Platz (Anzahl und erlaubte Plätze)? */
    private function teamFits(array $uids, int $kind): bool {
        $slots = array_keys($kind ? array_filter($this->kind, fn ($k) => $k === $kind) : $this->kind);
        $at = [];
        $try = function (string $u, array &$seen) use (&$try, &$at, $slots): bool {
            foreach ($slots as $p) {
                if (isset($seen[$p]) || !$this->allowedAt($u, $p)) {
                    continue;
                }
                $seen[$p] = true;
                if (!isset($at[$p]) || $try($at[$p], $seen)) {
                    $at[$p] = $u;
                    return true;
                }
            }
            return false;
        };
        foreach ($uids as $u) {
            $seen = [];
            if (!$try((string)$u, $seen)) {
                return false;
            }
        }
        return true;
    }

    /** @var array<int,int> Platz => erster Platz mit derselben Aufgabe (mehrere Personen auf einem Platz) */
    private array $kind = [];
    /** @var int[] */
    private array $kinds = [];
    /** @var array<int,array{uids:string[],position:int,name:string}> feste Gruppen */
    private array $teams = [];
    /** @var array<string,int> uid => feste Gruppe */
    private array $teamOf = [];
    /** @var array<int,float> Platz => Gewicht aus dem Vorrang */
    private array $posWeight = [];
    private bool $hasPrio = false;
    /** '' | target | strict | turnus */
    private string $rhythm = '';
    /** @var array<string,int> uid => Stelle im Turnus */
    private array $turnOrder = [];

    /** Wochennummer (fortlaufend, Montag als Wochenbeginn) in der Zeitzone der App */
    private function weekNo(int $ts): int {
        $tz = $this->tz ?? new \DateTimeZone('Europe/Berlin');
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->modify('monday this week')->setTime(12, 0);
        return intdiv((int)(new \DateTimeImmutable('2000-01-03 12:00', $tz))->diff($d)->format('%r%a'), 7);
    }

    private function weekNoOf(string $iso): int {
        return $this->weekNo((new \DateTimeImmutable($iso . ' 12:00', $this->tz ?? new \DateTimeZone('Europe/Berlin')))->getTimestamp());
    }

    /** „alle N Wochen“ für die Person (eigene Angabe, sonst Vorgabe des Dienstes; 0 = kein Rhythmus) */
    private function rhythmWeeks(string $uid): int {
        if ($this->rhythm !== 'target' && $this->rhythm !== 'strict') {
            return 0;
        }
        return (int)($this->people[$uid]['rhythmWeeks'] ?? 0) ?: (int)($this->service['rhythmWeeks'] ?? 0);
    }

    /**
     * Abweichung vom Rhythmus in Wochen: 0 = passt genau, < 0 = zu früh (mit Startdatum: neben der festen Woche),
     * > 0 = überfällig. Mit Startdatum: feste Wochen (Start, Start + N, …); sonst N Wochen nach dem letzten Dienst.
     * null = kein Rhythmus.
     */
    private function rhythmOffset(string $uid, int $start): ?int {
        $n = $this->rhythmWeeks($uid);
        if ($n <= 0) {
            return null;
        }
        $w = $this->weekNo($start);
        $from = $this->people[$uid]['rhythmStart'] ?? null;
        if ($from) {
            $w0 = $this->weekNoOf($from);
            if ($w < $w0) {
                return $w - $w0;
            }
            $off = ($w - $w0) % $n;
            return -min($off, $n - $off); // Abstand zur nächstgelegenen festen Woche (0 = genau dran)
        }
        $before = array_filter($this->starts[$uid] ?? [], fn ($t) => $t < $start);
        if (!$before) {
            return 0;
        }
        return $w - ($this->weekNo(max($before)) + $n);
    }

    /** Fester Rhythmus: darf die Person an diesem Termin? (Ziel-Rhythmus: immer) */
    public function rhythmAllows(string $uid, int $start): bool {
        if ($this->rhythm !== 'strict') {
            return true;
        }
        $o = $this->rhythmOffset($uid, $start);
        if ($o === null) {
            return true;
        }
        return ($this->people[$uid]['rhythmStart'] ?? null) ? $o === 0 : $o >= 0;
    }

    /** Woche mit einer Besetzung für alle Termine (Wochendienst oder „ganze Woche“ beim Termin)? */
    private function isWeek(int $ts): bool {
        return ($this->service['period'] ?? 'event') === 'week' || (!empty($this->service['weeks']) && isset($this->service['weeks'][$this->weekOf($ts)]));
    }

    // ---- Feste Reihenfolge ----
    /** @var array<string,array{start:int,due:string[],known:bool,set:string[]}> je Termin (bzw. Woche): wer dran war (known) und wer eingeteilt war */
    private array $units = [];
    /** @var array<string,int> wie oft eingesprungen */
    private array $subs = [];
    /** @var array<string,true> wer am gerade geplanten Termin dran ist */
    private array $due = [];
    /** @var array<string,int> uid => in wie vielen Terminen wieder dran */
    private array $nextIn = [];
    /** @var int[] Beginne der früheren Termine, jüngste zuerst */
    private array $recent = [];

    /** Gemerkte Reihenfolge früherer Termine (Zeilen mit uid, event_id, start_ts); nach addHistory() aufrufen. */
    public function addTurns(array $rows): void {
        if ($this->rhythm !== 'turnus') {
            return;
        }
        $due = [];
        foreach ($rows as $r) {
            $k = $this->occKey((int)$r['event_id'], (int)$r['start_ts']);
            $due[$k]['start'] = min($due[$k]['start'] ?? PHP_INT_MAX, (int)$r['start_ts']);
            $due[$k]['uids'][(string)$r['uid']] = true;
        }
        foreach ($due as $k => $d) {
            $this->units[$k] ??= ['start' => $d['start'], 'due' => [], 'known' => false, 'set' => []];
            $this->units[$k]['due'] = array_map('strval', array_keys($d['uids']));
            $this->units[$k]['known'] = true;
        }
        foreach ($this->units as $u) {
            $this->countSubs($u);
        }
    }

    private function countSubs(array $unit): void {
        foreach ($unit['known'] ? array_diff($unit['set'], $unit['due']) : [] as $u) {
            $this->subs[$u] = ($this->subs[$u] ?? 0) + 1;
        }
    }

    /** Darf die Person grundsätzlich auf diesen Platz (ohne den einzelnen Termin zu betrachten)? */
    private function mayAt(string $uid, int $pos): bool {
        $list = array_filter($this->people[$uid]['allowed'] ?? ($this->people[$uid]['positions'] ?? []), fn ($p) => $p >= 1 && $p <= $this->n);
        $team = $this->teams[$this->teamOf[$uid] ?? 0]['position'] ?? 0;
        return (!$list || in_array($pos, $list, true)) && (!$team || $this->kind[$pos] === $team);
    }

    /** @var ?array<int,array{can:array<string,int[]>,slots:int[],order:string[],simple:bool}> */
    private ?array $rings = null;

    /**
     * Unabhängige Reihenfolgen: Plätze, die sich Personen teilen, haben eine gemeinsame; haben zwei Plätze ganz
     * verschiedene Personen, läuft jeder für sich. „simple“ = alle dürfen alles, dann genügt die Stelle nach der letzten Person.
     */
    private function rings(): array {
        if ($this->rings !== null) {
            return $this->rings;
        }
        $of = array_combine($this->kinds, $this->kinds);
        $can = [];
        foreach (array_map('strval', array_keys($this->turnOrder)) as $u) {
            if ($this->n === 1 && $this->service['newbieRule'] && empty($this->people[$u]['experienced'])) {
                continue; // darf nie allein – käme also nie wirklich dran
            }
            $can[$u] = array_values(array_unique(array_map(fn ($p) => $this->kind[$p], array_filter(range(1, $this->n), fn ($p) => $this->mayAt($u, $p)))));
            foreach ($can[$u] as $k) {
                [$from, $to] = [$of[$k], $of[$can[$u][0]]];
                $of = array_map(fn ($x) => $x === $from ? $to : $x, $of);
            }
        }
        $this->rings = [];
        foreach (array_unique($of) as $ring) {
            $kinds = array_keys($of, $ring, true);
            $order = array_values(array_filter(array_map('strval', array_keys($can)), fn ($u) => $can[$u] && $of[$can[$u][0]] === $ring));
            $this->rings[] = ['can' => $can, 'slots' => array_values(array_filter(range(1, $this->n), fn ($p) => in_array($this->kind[$p], $kinds, true))), 'order' => $order,
                'simple' => !array_filter($order, fn ($u) => count($can[$u]) < count($kinds) || isset($this->teamOf[$u]) || !empty($this->required[$u]))];
        }
        // zuletzt, wo jemand auf einen Partner aus einer anderen Reihenfolge wartet
        $waits = fn (array $r): int => (int)(bool)array_filter($r['order'], fn ($u) => !empty($this->required[$u]) && !array_intersect($this->required[$u], $r['order']));
        usort($this->rings, fn ($a, $b) => $waits($a) <=> $waits($b));
        return $this->rings;
    }

    /** Passen die Personen zusammen auf die Plätze? */
    private function seats(array $uids, array $slots): bool {
        $at = [];
        $try = function (string $u, array &$seen) use (&$try, &$at, $slots): bool {
            foreach ($slots as $p) {
                if (isset($seen[$p]) || !$this->mayAt($u, $p)) {
                    continue;
                }
                $seen[$p] = true;
                if (!isset($at[$p]) || $try($at[$p], $seen)) {
                    $at[$p] = $u;
                    return true;
                }
            }
            return false;
        };
        foreach ($uids as $u) {
            $seen = [];
            if (!$try((string)$u, $seen)) {
                return false;
            }
        }
        return true;
    }

    /** Stelle nach der letzten Person einer Gruppe, die zusammen dran war. @param array<int,mixed> $at Stellen */
    private static function after(array $at, int $m): int {
        foreach (array_keys($at) as $i) {
            if (!isset($at[($i + 1) % $m])) {
                return ($i + 1) % $m;
            }
        }
        return 0;
    }

    /**
     * Wer ist laut fester Reihenfolge dran? Hängt nur von der Reihenfolge und den früheren Terminen ab –
     * nicht davon, wer kann oder eingesprungen ist.
     * @return string[]
     */
    private function dueFor(array $ev, string $key): array {
        $before = array_filter($this->units, fn ($u, $k) => $k !== $key && $u['start'] < $ev['start'], ARRAY_FILTER_USE_BOTH);
        uasort($before, fn ($a, $b) => $a['start'] <=> $b['start']);
        $this->recent = array_reverse(array_column($before, 'start'));
        $out = [];
        $this->nextIn = [];
        foreach ($this->rings() as ['slots' => $slots, 'order' => $order, 'simple' => $simple, 'can' => $can]) {
            $m = count($order);
            if (!$m) {
                continue;
            }
            $idx = array_flip($order);
            $ptr = 0;
            $last = []; // uid => wievielter Termin, an dem die Person zuletzt dran war
            $times = array_fill_keys($order, 0); // uid => wie oft dran
            $n = 0;
            foreach ($before as $u) {
                $n++;
                // vor 1.12.0 und nach „gleichmäßig verteilen“ ist nur bekannt, wer eingeteilt war
                $at = array_intersect_key($idx, array_flip($u['known'] ? $u['due'] : $u['set']));
                if (!$at) {
                    continue;
                }
                $ptr = self::after(array_flip($at), $m);
                foreach ($at as $p => $i) {
                    $last[$p] = $n;
                    $times[$p]++;
                }
            }
            $queue = [];
            for ($d = 0; $d < $m; $d++) {
                $queue[] = $order[($simple ? $ptr + $d : $d) % $m];
            }
            if (!$simple) {
                // Nicht alle können dasselbe: Dran ist, wer am seltensten dran war, dann wer am längsten nicht dran war (sonst Reihenfolge
                // der Liste). So kommt auf jedem Platz jeder gleich oft dran, auch wenn manche nur einen Platz übernehmen.
                // Wer neu dazukommt, holt nichts nach: höchstens ein Mal weniger als die anderen, die dasselbe können.
                $same = [];
                foreach ($times as $u => $c) {
                    if ($c > 0) {
                        $k = implode(',', $can[(string)$u]);
                        $same[$k] = min($same[$k] ?? PHP_INT_MAX, $c);
                    }
                }
                $c = fn (string $u): int => max($times[$u], ($same[implode(',', $can[$u])] ?? 1) - 1);
                $at = array_flip($queue);
                usort($queue, fn ($x, $y) => [$c($x), $last[$x] ?? 0, $at[$x]] <=> [$c($y), $last[$y] ?? 0, $at[$y]]);
            }
            $queue = array_values(array_filter($queue, fn ($u) => $this->inWindow($u, $ev)));
            $pick = [];
            foreach ($queue as $u) {
                if (count($pick) >= count($slots)) {
                    break;
                }
                if (in_array($u, $pick, true)) {
                    continue;
                }
                $crew = fn (string $x): array => isset($this->teamOf[$x]) ? array_values(array_intersect($this->teams[$this->teamOf[$x]]['uids'], $queue)) : [$x];
                $with = $crew($u);
                if (!empty($this->required[$u]) && !array_intersect($this->required[$u], array_merge($out, $pick, $with))) {
                    // „nur zusammen mit …“: der Partner (mit seiner festen Gruppe) kommt mit dran, sonst müsste jedes Mal jemand einspringen
                    $mate = array_values(array_intersect($queue, $this->required[$u]))[0] ?? null;
                    if ($mate === null) {
                        continue; // der Partner hat eine eigene Reihenfolge und ist heute nicht dran
                    }
                    $with = array_merge($with, $crew($mate));
                }
                $all = array_values(array_unique(array_merge($pick, $with)));
                if ($this->seats($all, $slots)) {
                    $pick = $all;
                }
            }
            foreach (array_values(array_diff($queue, $pick)) as $i => $u) {
                $this->nextIn[$u] = intdiv($i, count($slots)) + 1;
            }
            $out = array_merge($out, $pick);
        }
        return $out;
    }

    /** Reihenfolge für diesen Termin bestimmen; $known = schon gemerkt (bei vorhandenen Einteilungen) */
    private function setDue(array $ev, string $key, ?array $known = null): void {
        $this->due = $this->rhythm === 'turnus' ? array_fill_keys($this->dueFor($ev, $key), true) : [];
        if (!empty($this->units[$key]['known'])) {
            $known ??= $this->units[$key]['due']; // Rest einer Woche, die schon eingeteilt ist
        }
        if ($known !== null && $this->due) {
            $this->due = array_fill_keys($known, true);
        }
    }

    /** Darf die Person auf diesen Platz? (keine Angabe = alle Plätze) */
    public function allowedAt(string $uid, int $pos): bool {
        $list = array_values(array_filter($this->people[$uid]['allowed'] ?? ($this->people[$uid]['positions'] ?? []), fn ($p) => $p >= 1 && $p <= $this->n));
        return (!$list || in_array($pos, $list, true)) && !isset($this->blocked[$uid][$this->kind[$pos] ?? $pos]);
    }

    /** Kalenderwoche (ISO) in der Zeitzone der App – ein Wochen-Eintrag beginnt Montag 0 Uhr Ortszeit */
    private function weekOf(int $ts): string {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->tz ?? new \DateTimeZone('Europe/Berlin'))->format('o-W');
    }

    private function occKey(int $eventId, int $start): string {
        return $this->isWeek($start) ? 'w' . $this->weekOf($start) : 'e' . $eventId;
    }

    private function remember(string $key, int $start, int $pos, string $uid): void {
        $this->occ[$key] ??= ['start' => $start, 'slots' => []];
        $this->occ[$key]['start'] = min($this->occ[$key]['start'], $start);
        $this->occ[$key]['slots'][$pos] = $uid;
    }

    /** Besetzung des letzten Termins (bzw. der letzten Woche) dieses Dienstes vor $start */
    private function previous(int $start, string $ownKey): ?array {
        $best = null;
        foreach ($this->occ as $k => $o) {
            if ($k !== $ownKey && $o['start'] < $start && (!$best || $o['start'] > $best['start'])) {
                $best = $o;
            }
        }
        return $best;
    }

    /** Frühere Dienste dieses Dienstes einrechnen (Zeilen mit uid, position, start_ts, event_id). */
    public function addHistory(array $rows): void {
        $byEvent = [];
        foreach ($rows as $r) {
            if ($this->isWeek((int)$r['start_ts'])) {
                // Wochendienst: zählt einmal je Woche, nicht je Termin
                $k = $r['uid'] . '|' . $this->weekOf((int)$r['start_ts']);
                if (isset($this->seenWeek[$k])) {
                    continue;
                }
                $this->seenWeek[$k] = true;
            }
            $this->record((string)$r['uid'], (int)$r['position'], (int)$r['start_ts']);
            $byEvent[(int)$r['event_id']][] = (string)$r['uid'];
        }
        // für Aufrück-Regeln: auch Wochendienst-Zeilen jedes Termins merken
        foreach ($rows as $r) {
            $this->remember($this->occKey((int)$r['event_id'], (int)$r['start_ts']), (int)$r['start_ts'], (int)$r['position'], (string)$r['uid']);
            if ($this->rhythm === 'turnus') {
                $k = $this->occKey((int)$r['event_id'], (int)$r['start_ts']);
                $this->units[$k] ??= ['start' => (int)$r['start_ts'], 'due' => [], 'known' => false, 'set' => []];
                $this->units[$k]['start'] = min($this->units[$k]['start'], (int)$r['start_ts']);
                $this->units[$k]['set'][] = (string)$r['uid'];
            }
        }
        foreach ($this->units as &$unit) {
            $unit['set'] = array_values(array_unique($unit['set']));
        }
        unset($unit);
        foreach ($byEvent as $uids) {
            $this->countPairs(array_unique($uids));
        }
    }

    private function countPairs(array $uids): void {
        $uids = array_values($uids);
        for ($i = 0; $i < count($uids); $i++) {
            for ($j = $i + 1; $j < count($uids); $j++) {
                $k = $this->pairKey($uids[$i], $uids[$j]);
                $this->pairCount[$k] = ($this->pairCount[$k] ?? 0) + 1;
                $this->pairs[$uids[$i]][$uids[$j]] = $this->pairs[$uids[$j]][$uids[$i]] = $this->pairCount[$k];
            }
        }
    }

    private function record(string $uid, int $pos, int $start): void {
        if (!isset($this->count[$uid])) {
            return;
        }
        $this->count[$uid]++;
        $pos = $this->kind[$pos] ?? $pos;
        $this->posCount[$uid][$pos] = ($this->posCount[$uid][$pos] ?? 0) + 1;
        $this->starts[$uid][] = $start;
    }

    private function pairKey(string $a, string $b): string {
        return $a < $b ? "$a|$b" : "$b|$a";
    }

    /**
     * Einen Termin einteilen und das Ergebnis vormerken (auch im gemeinsamen Stand).
     * @return array{assign: array<int,string>, warnings: string[], due: string[]} due: wer laut fester Reihenfolge dran ist
     */
    /** Beginne aller Termine der gerade geplanten Woche (Wochendienst) */
    private array $groupStarts = [];
    /** Wochen-Eintrag (Mo–So): kein Mindestabstand zu Terminen */
    private bool $weekEntry = false;

    /** @param array<int,string> $fixed Platz => uid, fest vorgegeben (von Hand gesetzt) */
    public function planEvent(array $ev, array $group = [], array $fixed = []): array {
        // Wochendienst: dieselbe Besetzung für alle Termine der Woche – wer eingeteilt wird, muss bei allen können
        $group = $group ?: [$ev];
        $this->groupStarts = array_column($group, 'start');
        $this->weekEntry = !empty($ev['allweek']);
        // Aufrück-Regeln: wer beim letzten Mal auf Platz „von“ war, kommt jetzt auf Platz „nach“
        $warnings = [];
        $forced = [];
        $gStart = min($this->groupStarts);
        $key = $this->occKey((int)$ev['id'], $gStart);
        $prev = ($this->service['rules'] ?? []) ? $this->previous($gStart, $key) : null;
        foreach ($prev ? $this->service['rules'] : [] as $rule) {
            $u = $prev['slots'][$rule['from']] ?? null;
            if ($u === null || isset($this->teamOf[$u]) || isset($fixed[$rule['to']]) || in_array($u, $fixed, true) || in_array($u, $forced, true)) {
                continue;
            }
            $why = null;
            if (!isset($this->people[$u])) {
                $why = 'nicht (mehr) aktiv im Dienst';
            } elseif (!$this->allowedAt($u, $rule['to'])) {
                $why = 'darf diesen Platz nicht übernehmen';
            } else {
                foreach ($group as $g) {
                    if (!$this->canWork($u, $g, $rule['to'])) {
                        $why = $this->availability->blockingFor($u, $g) ? 'kann an diesem Termin nicht' : 'hat zur selben Zeit einen anderen Dienst';
                        break;
                    }
                }
            }
            if ($why) {
                $warnings[] = 'Aufrücken nicht möglich: ' . $u . ' ' . $why . '.';
                continue;
            }
            $forced[$rule['to']] = $u;
        }
        $fixed = $fixed + $forced;
        $mkAvail = function () use ($group, &$fixed): array {
            return array_values(array_filter(array_map('strval', array_keys($this->people)), function ($u) use ($group, &$fixed) {
            if (in_array($u, $fixed, true)) {
                return false;
            }
            if (!$this->dueNow($u, min(array_column($group, 'start')))) {
                return false; // fester Rhythmus: lieber offen lassen
            }
            foreach ($group as $g) {
                if (!$this->canWork($u, $g)) {
                    return false;
                }
            }
            return true;
            }));
        };
        $avail = $mkAvail();
        $this->markDoubles($avail, $group);
        $this->setDue(['start' => $gStart] + $ev, $key);
        // viele Plätze oder feste Gruppen: Suche mit begrenzter Breite statt alle Möglichkeiten durchzuprobieren
        $wide = $this->n > 2 || $this->teams;
        $best = [];
        $bestKey = [0, 0.0];
        $cur = [];
        $free = [];
        $set = [];
        $search = function (int $pos, float $score) use (&$search, &$best, &$bestKey, &$cur, &$free, $ev, &$set): void {
            if ($pos > $this->n) {
                $filled = count($cur);
                if ($filled === 0 || $this->ruleViolations($cur)) {
                    return;
                }
                $s = $score;
                $u = array_values($cur);
                for ($i = 0; $i < count($u); $i++) {
                    for ($j = $i + 1; $j < count($u); $j++) {
                        $s += 3 * ($this->pairCount[$this->pairKey($u[$i], $u[$j])] ?? 0);
                    }
                }
                if ($filled > $bestKey[0] || ($filled === $bestKey[0] && $s < $bestKey[1])) {
                    $bestKey = [$filled, $s];
                    $best = $cur;
                }
                return;
            }
            if (isset($set[$pos])) {
                $cur[$pos] = $set[$pos];
                $search($pos + 1, $score);
                unset($cur[$pos]);
                return;
            }
            foreach (isset($this->skip[$pos]) ? [] : $free as $u) {
                if (in_array($u, $cur, true) || !$this->allowedAt($u, $pos)) {
                    continue;
                }
                $cur[$pos] = $u;
                // Vorrang: Bewertung um eine große Konstante verschoben und gewichtet → bei voller Besetzung bekommt
                // der wichtigere Platz die besser passende Person, fehlen Leute, wird er zuerst besetzt
                $w = $this->posWeight[$pos] ?? 1.0;
                // (die Reihenfolge wird nicht gewichtet – sonst bekäme die erste Person immer denselben Platz)
                $b = $this->baseScore($u, $pos, $ev['start']);
                $search($pos + 1, $score + $this->turnTerm($u, $ev['start']) + ($w === 1.0 && !$this->hasPrio ? $b : $w * ($b - 1e6) + 1e6));
                unset($cur[$pos]);
            }
            // Platz leer lassen (nur als Notlösung – volle Besetzungen gewinnen immer)
            $search($pos + 1, $score);
        };
        $fill = function (array $with) use (&$search, &$best, &$bestKey, &$free, &$set, &$avail, $wide, $ev): array {
            $set = $with;
            $free = array_values(array_filter($avail, fn ($u) => !in_array($u, $with, true)));
            if ($wide) {
                return $this->solve($free, $set, $ev['start']);
            }
            $best = [];
            $bestKey = [0, 0.0];
            $search(1, 0.0);
            return $best;
        };
        // $follow: Plätze, die zuerst offen bleiben und dann an schon Eingeteilte mitgegeben werden
        $attempt = function (array $follow) use ($fill, &$fixed, $group, $ev): array {
            $this->skip = $follow;
            $got = [];
            if ($follow) {
                $got = $fill($fixed);
                $this->skip = [];
                $got = $this->addDoubles($got, array_keys($follow), $group, $ev['start'], true);
            }
            if (count($got) < $this->n) {
                $all = $fill($got ?: $fixed);
                $got = count($all) > count($got) ? $all : $got;
            }
            // was offen bleibt: darf es jemand mit übernehmen, der schon da ist?
            return count($got) < $this->n ? $this->addDoubles($got, range(1, $this->n), $group, $ev['start'], false) : $got;
        };
        $run = function () use ($attempt, $fill, &$fixed, $group, $ev): array {
            $follow = $this->followers($fixed, false);
            $got = $attempt($follow);
            if (count($got) < $this->n && !$this->ctx->combine->isEmpty()) {
                // noch etwas offen: andere Reihenfolgen versuchen, die beste Besetzung zählt
                if ($follow) {
                    $alt = $attempt([]);
                    $got = count($alt) > count($got) ? $alt : $got;
                }
                if (count($got) < $this->n && ($this->skip = $this->followers($fixed, true))) {
                    $alt = $fill($fixed);
                    $this->skip = [];
                    $alt = $this->addDoubles($alt, range(1, $this->n), $group, $ev['start'], false);
                    $got = count($alt) > count($got) ? $alt : $got;
                }
            }
            return $got;
        };
        $given = $fixed;
        $best = $run();
        if ($forced && !$best) {
            // Aufrücken passt nicht zu den festen Regeln (z. B. Paar, Neuling) → ohne Aufrücken planen
            foreach (array_keys($forced) as $p) {
                unset($fixed[$p]);
            }
            $warnings[] = 'Aufrücken nicht möglich: verletzt eine feste Regel.';
            $forced = [];
            $this->blocked = [];
            $avail = $mkAvail();
            $this->markDoubles($avail, $group);
            $best = $run();
        }
        if (count($best) < $this->n) {
            $warnings[] = 'Keine vollständige Besetzung möglich, die alle Regeln erfüllt.';
        }
        ksort($best);
        $why = $this->explain($best, $given, $forced, $group, $ev['start']);
        foreach ($best as $pos => $uid) {
            $wk = $uid . '|' . $this->weekOf($gStart);
            if (!$this->isWeek($gStart) || !isset($this->seenWeek[$wk])) {
                $this->record($uid, $pos, $ev['start']); // Wochendienst: schon gezählte Woche nicht doppelt zählen
            }
            $this->seenWeek[$wk] = true;
            $this->remember($key, $gStart, $pos, $uid);
            foreach ($group as $g) {
                $this->ctx->record($uid, $g['start'], !empty($g['allweek']), (int)($this->service['id'] ?? 0));
            }
        }
        $due = array_map('strval', array_keys($this->due));
        if ($this->rhythm === 'turnus') {
            $this->units[$key] = ['start' => $gStart, 'due' => $due, 'known' => true, 'set' => array_values(array_unique($best))];
            $this->countSubs($this->units[$key]);
        }
        $this->groupStarts = [];
        $this->weekEntry = false;
        $this->blocked = [];
        $this->doubled = [];
        $this->countPairs(array_values(array_unique($best)));
        foreach ($group as $g) {
            $this->ctx->addBusy($g['start'], $g['end'], $best, !empty($g['allweek']), (int)$g['id'], (int)($this->service['id'] ?? 0));
        }
        return ['assign' => $best, 'warnings' => $warnings, 'due' => $due, 'why' => $why];
    }

    /**
     * Herkunft je neu besetztem Platz. for/because: für wen eingesprungen wurde und warum die Person nicht kann;
     * count: Einsätze bisher, last: letzter Einsatz davor, with: weiterer Platz derselben Person
     * @return array<int,array{origin:string,for?:string,because?:string,count?:int,last?:?int,with?:int}>
     */
    private function explain(array $best, array $given, array $forced, array $group, int $start): array {
        $out = [];
        $missing = array_values(array_diff(array_map('strval', array_keys($this->due)), $best));
        foreach ($best as $pos => $u) {
            if (isset($forced[$pos])) {
                $out[$pos] = ['origin' => 'rise'];
                continue;
            }
            if (isset($given[$pos])) {
                continue; // von Hand gesetzt oder von der Woche übernommen
            }
            $first = array_search($u, $best, true);
            $before = array_filter($this->starts[$u] ?? [], fn ($t) => $t < $start);
            $w = ['origin' => $this->rhythm === 'turnus' ? 'turn' : ($this->rhythmWeeks($u) ? 'rhythm' : 'fair'), 'count' => $this->count[$u] ?? 0, 'last' => $before ? max($before) : null];
            if ($first !== $pos) {
                $w['with'] = (int)$first;
            } elseif ($this->rhythm === 'turnus' && !isset($this->due[$u])) {
                $w['origin'] = 'sub';
                foreach ($missing as $i => $m) {
                    if ($this->mayAt($m, $pos)) {
                        $w['for'] = $m;
                        $w['because'] = $this->hinder($m, $group);
                        unset($missing[$i]);
                        break;
                    }
                }
            }
            $out[$pos] = $w;
        }
        return $out;
    }

    /** Warum kann die Person nicht? 'absent' | 'cast' | 'calendar' | 'busy' (anderer Dienst zur selben Zeit) | 'rule' */
    public function hinder(string $uid, array $group): string {
        foreach ($group as $g) {
            if ($b = $this->availability->blockingFor($uid, $g)) {
                return isset($b['cast']) ? 'cast' : (!empty($b['calendar']) ? 'calendar' : 'absent');
            }
        }
        foreach ($group as $g) {
            if (!$this->canWork($uid, $g)) {
                return 'busy';
            }
        }
        return 'rule';
    }

    /** @var array<int,bool> Plätze, die bei der Suche vorerst offen bleiben */
    private array $skip = [];
    /** @var array<string,array<int,bool>> uid => Aufgaben, die nicht zu einem anderen Dienst der Person am selben Termin passen */
    private array $blocked = [];

    /** Wer am Termin schon einen anderen Dienst hat: Welche Plätze gehen trotzdem, welche sind sogar erwünscht? */
    private function markDoubles(array $uids, array $group): void {
        $this->doubled = [];
        $this->blocked = [];
        if ($this->ctx->combine->isEmpty()) {
            return;
        }
        $sid = (int)($this->service['id'] ?? 0);
        foreach ($uids as $u) {
            foreach ($group as $g) {
                $week = !empty($g['allweek']);
                $busy = $this->ctx->overlaps($u, $g['start'], $g['end'], $week, (int)$g['id'], $sid);
                foreach ($this->kinds as $k) {
                    if ($busy && $this->ctx->overlaps($u, $g['start'], $g['end'], $week, (int)$g['id'], $sid, $k)) {
                        $this->blocked[$u][$k] = true;
                    }
                    if ($m = $this->ctx->servesAt($u, (int)$g['id'], $sid, $k)) {
                        $this->doubled[$u][$k] = ($this->doubled[$u][$k] ?? '') === 'together' ? 'together' : $m;
                    }
                }
            }
        }
    }

    /** Plätze, die nach Möglichkeit jemand vom Partner-Platz mit übernimmt („möglichst zusammen“ oder ($all) auch nur erlaubt). @return array<int,bool> */
    private function followers(array $fixed, bool $all): array {
        $out = [];
        $lead = [];
        foreach ($this->ctx->combine->within((int)($this->service['id'] ?? 0), $all) as [$a, $b]) {
            if (isset($out[$b]) || isset($lead[$b])) {
                [$a, $b] = [$b, $a];
            }
            if (isset($out[$a]) || isset($out[$b]) || isset($lead[$b])) {
                continue;
            }
            $lead[$a] = true;
            $out[$b] = true;
        }
        $slots = [];
        foreach ($this->kind as $p => $k) {
            if (isset($out[$k]) && !isset($fixed[$p])) {
                $slots[$p] = true;
            }
        }
        return $slots;
    }

    /** Offene Plätze an Personen geben, die an diesem Termin im selben Dienst schon eingeteilt sind – soweit erlaubt. */
    private function addDoubles(array $set, array $slots, array $group, int $start, bool $together): array {
        $sid = (int)($this->service['id'] ?? 0);
        usort($slots, fn ($a, $b) => [-$this->posWeight[$a], $a] <=> [-$this->posWeight[$b], $b]);
        foreach ($this->ctx->combine->isEmpty() ? [] : $slots as $p) {
            if (isset($set[$p])) {
                continue;
            }
            $best = null;
            foreach (array_unique($set) as $u) {
                if (!isset($this->people[$u]) || !$this->allowedAt($u, $p)) {
                    continue;
                }
                $modes = array_map(fn ($q) => $this->ctx->combine->mode($sid, $q, $sid, $p), array_keys($set, $u, true));
                if (in_array('', $modes, true) || ($together && !in_array('together', $modes, true))
                    || array_filter($group, fn ($g) => !$this->canWork($u, $g, $p))) {
                    continue;
                }
                $key = [in_array('together', $modes, true) ? 0 : 1, $this->score($u, $this->kind[$p], $start), $u];
                if (!$best || $key < $best) {
                    $best = $key;
                }
            }
            if ($best) {
                $set[$p] = $best[2];
            }
        }
        return $set;
    }

    /** Fester Rhythmus: Ist die Person dran? Bei festen Gruppen entscheidet die Mehrheit – sonst fiele nach jedem Ersatz jemand heraus. */
    private function dueNow(string $uid, int $start): bool {
        if ($this->rhythmAllows($uid, $start)) {
            return true;
        }
        $t = $this->teams[$this->teamOf[$uid] ?? 0] ?? null;
        return $t && 2 * count(array_filter($t['uids'], fn ($u) => $this->rhythmAllows($u, $start))) >= count($t['uids']);
    }

    /**
     * Besetzung suchen, wenn es viele Plätze oder feste Gruppen gibt: Platz für Platz, behalten werden jeweils nur die
     * aussichtsreichsten Teil-Besetzungen.
     * @param string[] $avail wer kann (ohne die fest gesetzten) @param array<int,string> $fixed
     * @return array<int,string> Platz => uid
     */
    private function solve(array $avail, array $fixed, int $start): array {
        $best = $this->beam($avail, $fixed, $start);
        $want = $this->n - count(array_diff_key($this->skip, $fixed));
        if ($this->required && (!$best || count($best) < $want)) {
            // Personen mit fester Paar-Regel können gute Teil-Besetzungen blockieren → auch ohne sie versuchen
            $alt = $this->beam(array_values(array_filter($avail, fn ($u) => empty($this->required[$u]))), $fixed, $start);
            if (count($alt) > count($best)) {
                $best = $alt;
            }
        }
        return count($best) < $want ? $this->fillOpen($best ?: $fixed, $avail, $fixed, $start) : $best;
    }

    /**
     * Offen gebliebene Plätze doch noch besetzen: Die Suche mit begrenzter Breite übersieht bei vielen Plätzen manchmal
     * eine volle Besetzung. Dafür dürfen einzeln Eingeteilte den Platz wechseln. Zur Not kommt auch jemand aus einer
     * festen Gruppe allein dran – besser als ein leerer Platz.
     * @param array<int,string> $set @param string[] $avail @param array<int,string> $fixed @return array<int,string>
     */
    private function fillOpen(array $set, array $avail, array $fixed, int $start): array {
        $try = function (array $cur, int $p, array &$seen) use (&$try, $avail, $fixed, $start): ?array {
            $used = array_flip($cur);
            $list = [];
            foreach ($avail as $u) {
                if (isset($seen[$u]) || !$this->allowedAt($u, $p)) {
                    continue;
                }
                $team = isset($this->teamOf[$u]);
                if (isset($used[$u]) && ($team || isset($fixed[$used[$u]]))) {
                    continue; // eingeteilte Gruppen und fest gesetzte Personen bleiben, wo sie sind
                }
                // zuerst freie Einzelne, dann Einzelne, die den Platz wechseln, zuletzt Personen aus festen Gruppen
                $list[] = [isset($used[$u]) ? 1 : ($team ? 2 : 0), $this->score($u, $this->kind[$p], $start), $u];
            }
            usort($list, fn ($a, $b) => $a <=> $b);
            foreach ($list as [, , $u]) {
                if (isset($seen[$u])) {
                    continue;
                }
                $seen[$u] = true;
                $next = $cur;
                if (isset($used[$u])) {
                    unset($next[$used[$u]]);
                }
                $next[$p] = $u;
                if (isset($used[$u])) {
                    $next = $try($next, $used[$u], $seen);
                    if ($next !== null) {
                        return $next;
                    }
                } elseif (!$this->ruleViolations($next)) {
                    return $next;
                }
            }
            return null;
        };
        do {
            $before = count($set);
            $open = array_values(array_filter(range(1, $this->n), fn ($p) => !isset($set[$p]) && !isset($this->skip[$p])));
            usort($open, fn ($a, $b) => [-$this->posWeight[$a], $a] <=> [-$this->posWeight[$b], $b]);
            foreach ($open as $p) {
                $seen = [];
                $set = $try($set, $p, $seen) ?? $set;
            }
        } while (count($set) > $before && count($set) < $this->n); // wer nur zusammen mit jemandem darf, passt vielleicht jetzt
        return $this->ruleViolations($set) ? [] : $set;
    }

    private function beam(array $avail, array $fixed, int $start): array {
        $free = array_values(array_filter(range(1, $this->n), fn ($p) => !isset($fixed[$p]) && !isset($this->skip[$p])));
        $isAvail = array_flip($avail);
        // Bewertung je Person und Aufgabe; Durchschnitt, um verschieden weit besetzte Zwischenstände zu vergleichen
        $sc = [];
        foreach ($avail as $u) {
            foreach ($this->kinds as $k) {
                $sc[$u][$k] = $this->allowedAt($u, $k) || $this->allowedKind($u, $k) ? $this->turnTerm($u, $start) + ($this->posWeight[$k] ?? 1.0) * $this->baseScore($u, $k, $start) : null;
            }
        }
        $all = array_filter(array_merge(...array_map('array_values', array_values($sc)) ?: [[]]), fn ($x) => $x !== null);
        $avg = $all ? array_sum($all) / count($all) : 0.0;
        $single = array_values(array_filter($avail, fn ($u) => !isset($this->teamOf[$u])));
        // am besten Passende nach vorn: Bei gleichen Plätzen zählt nur eine Reihenfolge – stünden sie hinten, bliebe für die übrigen Plätze niemand mehr
        $mean = [];
        foreach ($single as $u) {
            $v = array_filter($sc[$u], fn ($x) => $x !== null);
            $mean[$u] = $v ? array_sum($v) / count($v) : INF;
        }
        usort($single, fn ($a, $b) => $mean[$a] <=> $mean[$b]);
        // schwierige Plätze zuerst: hoher Vorrang, dann wenige passende Personen; gleiche Aufgaben bleiben beisammen
        $few = [];
        foreach ($this->kinds as $k) {
            $few[$k] = count(array_filter($avail, fn ($u) => $sc[$u][$k] !== null));
        }
        usort($free, fn ($a, $b) => [-$this->posWeight[$a], $few[$this->kind[$a]], $a] <=> [-$this->posWeight[$b], $few[$this->kind[$b]], $b]);
        // e: offene Plätze, w: deren Gewicht, s: Bewertung, x: noch zu ersetzende Personen fester Gruppen, t: benutzte Gruppen, l: Reihenfolge je Aufgabe
        $states = [['set' => $fixed, 'e' => 0, 'w' => 0.0, 's' => 0.0, 'k' => 0.0, 'x' => 0, 't' => [], 'l' => []]];
        $place = function (array $st, array $slots) use ($sc, $avg): array {
            foreach ($slots as $p => $u) {
                foreach ($st['set'] as $o) {
                    if (!isset($this->teamOf[$u]) || ($this->teamOf[$o] ?? 0) !== $this->teamOf[$u]) {
                        $c = 3 * ($this->pairCount[$this->pairKey($u, $o)] ?? 0);
                        $st['s'] += $c;
                        $st['k'] += $c;
                    }
                }
                $st['set'][$p] = $u;
                $st['s'] += $sc[$u][$this->kind[$p]];
                $st['k'] += $sc[$u][$this->kind[$p]] - $avg;
            }
            return $st;
        };
        $pairs = array_map(fn ($u) => $this->pairs[$u] ?? null, $single);
        $index = array_flip($single);
        foreach ($free as $i => $p) {
            $k = $this->kind[$p];
            $rest = array_slice($free, $i + 1);
            // Paar-Regel („A nur zusammen mit B“) nicht mehr zu erfüllen? Solche Teil-Besetzungen gleich verwerfen – sonst verdrängen
            // sie die gültigen, und die Partner werden viel öfter eingeteilt als die Personen mit der Regel
            $dead = function (array $set, array $last) use ($rest, $isAvail, $index): bool {
                $in = array_flip($set);
                foreach ($set as $u) {
                    if (empty($this->required[$u]) || array_filter($this->required[$u], fn ($b) => isset($in[$b]))) {
                        continue;
                    }
                    foreach ($this->required[$u] as $b) {
                        foreach (isset($isAvail[$b]) ? $rest : [] as $q) {
                            if (!isset($set[$q]) && $this->allowedAt($b, $q) && (isset($this->teamOf[$b]) || $index[$b] > ($last[$this->kind[$q]] ?? -1))) {
                                continue 3;
                            }
                        }
                    }
                    return true;
                }
                return false;
            };
            $gain = array_map(fn ($u) => ($sc[$u][$k] ?? 0.0) - $avg, $single);
            $may = array_map(fn ($u) => $sc[$u][$k] !== null && $this->allowedAt($u, $p), $single);
            $next = [];
            // einzelne Personen zuerst nur bewerten: [Stand, Person] – ausgebaut werden nur die besten (sonst bei vielen Personen sehr langsam)
            $rank = ['e' => [], 'w' => [], 'k' => []];
            $add = function (array $o) use (&$next, &$rank): void {
                $next[] = $o;
                $rank['e'][] = $o['e'];
                $rank['w'][] = $o['w'];
                $rank['k'][] = $o['k'];
            };
            foreach ($states as $si => $st) {
                if (isset($st['set'][$p])) {
                    $add($st);
                    continue;
                }
                $used = array_flip($st['set']);
                // Platz offen lassen
                $o = $st;
                $o['e']++;
                $o['w'] += $this->posWeight[$p];
                if (!$this->required || !$dead($o['set'], $o['l'])) {
                    $add($o);
                }
                // einzelne Person (bei gleichen Plätzen nur in einer Reihenfolge – sonst käme jede Besetzung mehrfach vor)
                foreach ($single as $j => $u) {
                    if ($j <= ($st['l'][$k] ?? -1) || isset($used[$u]) || !$may[$j]) {
                        continue;
                    }
                    if ($this->required && $dead($st['set'] + [$p => $u], [$k => $j] + $st['l'])) {
                        continue;
                    }
                    $v = $st['k'];
                    if ($pu = $pairs[$j]) {
                        foreach ($used as $o => $q) {
                            if (isset($pu[$o])) {
                                $v += 3 * $pu[$o];
                            }
                        }
                    }
                    $next[] = [$si, $j];
                    $rank['e'][] = $st['e'];
                    $rank['w'][] = $st['w'];
                    $rank['k'][] = $v + $gain[$j];
                }
                // Ersatz für eine fehlende Person einer festen Gruppe: zur Not jemand aus einer anderen Gruppe
                if ($st['x'] > 0) {
                    foreach ($avail as $u) {
                        $t = $this->teamOf[$u] ?? 0;
                        if (!$t || isset($st['t'][$t]) || isset($used[$u]) || $sc[$u][$k] === null || !$this->allowedAt($u, $p)) {
                            continue;
                        }
                        $o = $place($st, [$p => $u]);
                        $o['s'] += 400;
                        $o['k'] += 400;
                        $o['x']--;
                        $o['t'][$t] = true;
                        $add($o);
                    }
                }
                // feste Gruppe
                $open = array_values(array_filter(array_slice($free, $i), fn ($q) => !isset($st['set'][$q])));
                foreach ($this->teams as $tid => $t) {
                    if (isset($st['t'][$tid]) || ($t['position'] && $t['position'] !== $k)) {
                        continue;
                    }
                    $here = array_filter($t['uids'], fn ($u) => isset($used[$u])); // schon von Hand gesetzt
                    $go = array_values(array_filter($t['uids'], fn ($u) => !isset($used[$u]) && isset($isAvail[$u])));
                    if (!$go || 2 * (count($go) + count($here)) < count($t['uids'])) {
                        continue;
                    }
                    $slots = $t['position'] ? array_values(array_filter($open, fn ($q) => $this->kind[$q] === $k)) : $open;
                    if (count($slots) < count($go) || count($slots) + count($here) < min(count($t['uids']), $t['position'] ? count(array_keys($this->kind, $k, true)) : $this->n)) {
                        continue; // passt nicht (mehr) ganz hinein
                    }
                    foreach ($this->placements($go, $slots, $p, $sc) as $pl) {
                        $o = $place($st, $pl);
                        $o['t'][$tid] = true;
                        $o['x'] += count($t['uids']) - count($go) - count($here);
                        if ($here) {
                            $o['s'] -= 300; // der Rest der Gruppe gehört dazu
                            $o['k'] -= 300;
                        }
                        $add($o);
                    }
                }
            }
            $build = function (array $c) use ($states, $single, $place, $p, $k): array {
                if (isset($c['set'])) {
                    return $c;
                }
                $o = $place($states[$c[0]], [$p => $single[$c[1]]]);
                $o['l'][$k] = $c[1];
                $o['x'] = max(0, $o['x'] - 1);
                return $o;
            };
            $skilled = fn (array $set): bool => (bool)array_filter($set, fn ($u) => $this->people[$u]['experienced'] ?? false);
            $old = $this->service['newbieRule'] ? array_map(fn ($st) => $skilled($st['set']), $states) : [];
            $states = $this->prune($next, $rank, $build, fn (array $c): bool => isset($c['set']) ? $skilled($c['set']) : $old[$c[0]] || $skilled([$single[$c[1]]]));
        }
        $best = null;
        foreach ($states as $st) {
            if (!$st['set'] || ($best && [$best['e'], $best['w'], $best['s']] <= [$st['e'], $st['w'], $st['s']]) || $this->ruleViolations($st['set'])) {
                continue;
            }
            $best = $st;
        }
        return $best['set'] ?? [];
    }

    private function allowedKind(string $uid, int $kind): bool {
        foreach ($this->kind as $p => $k) {
            if ($k === $kind && $this->allowedAt($uid, $p)) {
                return true;
            }
        }
        return false;
    }

    /** Mögliche Verteilungen der Personen auf freie Plätze; Platz $first ist immer dabei. @return array<int,array<int,string>> */
    private function placements(array $uids, array $slots, int $first, array $sc): array {
        $out = [];
        $seen = [];
        $walk = function (int $i, array $cur) use (&$walk, &$out, &$seen, $uids, $slots, $first, $sc): void {
            if (count($out) >= 40) {
                return;
            }
            if ($i === count($uids)) {
                if (isset($cur[$first])) {
                    $sig = [];
                    foreach ($cur as $p => $u) {
                        $sig[] = $u . '|' . $this->kind[$p];
                    }
                    sort($sig);
                    $sig = implode(',', $sig);
                    if (!isset($seen[$sig])) {
                        $seen[$sig] = true;
                        $out[] = $cur;
                    }
                }
                return;
            }
            $kinds = [];
            foreach ($slots as $p) {
                $k = $this->kind[$p];
                // gleiche Plätze der Reihe nach füllen
                if (isset($cur[$p]) || isset($kinds[$k]) || $sc[$uids[$i]][$k] === null || !$this->allowedAt($uids[$i], $p)) {
                    continue;
                }
                $kinds[$k] = true;
                $walk($i + 1, $cur + [$p => $uids[$i]]);
            }
        };
        $walk(0, []);
        return $out;
    }

    /**
     * Aussichtsreichste Zwischenstände behalten – dazu welche mit erfahrener Person (sonst scheitern am Ende alle an „Neuling nie allein“)
     * @param array{e:int[],w:float[],k:float[]} $rank Bewertung je Eintrag (offene Plätze, deren Gewicht, Abweichung vom Durchschnitt)
     */
    private function prune(array $next, array $rank, callable $build, callable $skilled, int $keep = 160): array {
        if (count($next) <= $keep) {
            return array_map($build, $next);
        }
        $order = array_keys($next);
        array_multisort($rank['e'], SORT_NUMERIC, $rank['w'], SORT_NUMERIC, $rank['k'], SORT_NUMERIC, $order, SORT_NUMERIC);
        $out = array_slice($order, 0, $keep);
        if ($this->service['newbieRule']) {
            $more = 0;
            for ($i = $keep; $i < count($order) && $more < 40; $i++) {
                if ($skilled($next[$order[$i]])) {
                    $out[] = $order[$i];
                    $more++;
                }
            }
        }
        return array_map(fn ($i) => $build($next[$i]), $out);
    }

    /** Hinweise, wenn eine feste Gruppe getrennt eingeteilt ist, obwohl die fehlende Person könnte. @return string[] */
    public function splitTeams(array $assign, array $ev, callable $name, array $elsewhere = []): array {
        $w = [];
        foreach ($this->teams as $t) {
            $in = array_intersect($t['uids'], $assign);
            $out = array_filter(array_diff($t['uids'], $assign, $elsewhere), fn ($u) => $this->canWork($u, $ev));
            if ($out && 2 * count($in) >= count($t['uids'])) {
                $w[] = 'Feste Gruppe getrennt: ' . implode(', ', array_map($name, $out)) . ' gehört zu ' . implode(', ', array_map($name, $in)) . '.';
            }
        }
        return $w;
    }

    /** Gehört die Person zu diesem Zeitpunkt zum Dienst („dabei ab … bis …“)? */
    public function inWindow(string $uid, array $ev): bool {
        $p = $this->people[$uid] ?? [];
        if (empty($p['from']) && empty($p['until'])) {
            return true;
        }
        $day = fn (int $ts) => (new \DateTimeImmutable('@' . $ts))->setTimezone($this->tz ?? new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        $first = $day(empty($ev['allweek']) ? $ev['start'] : $ev['end'] - 1);
        return (empty($p['from']) || $first >= $p['from']) && (empty($p['until']) || $day($ev['start']) <= $p['until']);
    }

    /** Ist die Person in einer festen Gruppe, die zusammen eingeteilt wird? */
    public function inTeam(string $uid): bool {
        return isset($this->teamOf[$uid]);
    }

    /** @var array<string,float> */
    private array $credit = [];
    /** @var array<string,array<int,string>> uid => Aufgabe => 'need'/'together': hat am geplanten Termin schon einen anderen Dienst, der dazu passt */
    private array $doubled = [];

    /**
     * Wer erst ab einem Datum dabei ist, startet mit dem Durchschnitt der anderen bis dahin – sonst würde die Person so lange
     * ständig eingeteilt, bis sie alle früheren Dienste der anderen aufgeholt hat.
     */
    private function creditOf(string $uid, int $start): float {
        $from = $this->people[$uid]['from'] ?? null;
        if (!$from) {
            return 0.0;
        }
        if (isset($this->credit[$uid])) {
            return $this->credit[$uid];
        }
        $ts = (new \DateTimeImmutable($from, $this->tz ?? new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        if ($start < $ts) {
            return 0.0;
        }
        $n = fn ($u) => count(array_filter($this->starts[$u] ?? [], fn ($t) => $t < $ts));
        $others = array_filter(array_map('strval', array_keys($this->people)), fn ($u) => $u !== $uid && (empty($this->people[$u]['from']) || $this->people[$u]['from'] < $from));
        $mean = $others ? array_sum(array_map($n, $others)) / count($others) : 0.0;
        return $this->credit[$uid] = max(0.0, $mean - $n($uid));
    }

    /** @param ?int $pos für diesen Platz; ohne Angabe: für irgendeinen Platz des Dienstes */
    public function canWork(string $uid, array $ev, ?int $pos = null): bool {
        if (!isset($this->people[$uid])) {
            return false;
        }
        if (!$this->inWindow($uid, $ev) || $this->availability->blockingFor($uid, $ev)) {
            return false;
        }
        $hit = fn (?int $p): bool => $this->ctx->overlaps($uid, $ev['start'], $ev['end'], !empty($ev['allweek']), (int)($ev['id'] ?? 0), (int)($this->service['id'] ?? 0), $p);
        if (!$hit(null)) {
            return true;
        }
        // hat zur selben Zeit schon einen Dienst: geht nur, wenn sich beides verträgt
        foreach ($this->ctx->combine->isEmpty() ? [] : ($pos === null ? $this->kinds : [$pos]) as $p) {
            if (!$hit($p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verstöße gegen die festen Regeln für eine (Teil-)Besetzung.
     * @param array<int,?string> $set Platz => uid
     * @return string[]
     */
    public function ruleViolations(array $set, ?callable $name = null): array {
        $name ??= fn ($u) => $u;
        $set = array_filter($set, fn ($u) => $u !== null && $u !== '');
        if (!$set) {
            return [];
        }
        if (count($set) !== count(array_unique($set))) {
            $sid = (int)($this->service['id'] ?? 0);
            foreach ($set as $p => $u) {
                foreach ($set as $q => $o) {
                    if ($p < $q && $u === $o && $this->ctx->combine->mode($sid, $p, $sid, $q) === '') {
                        return ['Dieselbe Person ist auf mehreren Plätzen.'];
                    }
                }
            }
        }
        $set = array_values(array_unique($set));
        $v = [];
        if ($this->service['newbieRule'] && !array_filter($set, fn ($u) => $this->people[$u]['experienced'] ?? false)) {
            $v[] = count($set) === 1 ? 'Neuling allein eingeteilt (Neuling nie allein).' : 'Keine erfahrene Person dabei (Neuling nie allein).';
        }
        foreach ($set as $u) {
            if (!empty($this->required[$u]) && !array_intersect($this->required[$u], $set)) {
                $v[] = $name($u) . ' darf nur zusammen mit ' . implode(' oder ', array_map($name, $this->required[$u])) . ' eingeteilt werden.';
            }
        }
        return $v;
    }

    private function score(string $uid, int $pos, int $start): float {
        return $this->turnTerm($uid, $start) + $this->baseScore($uid, $pos, $start);
    }

    /**
     * Feste Reihenfolge: Wer dran ist, hat keinen Zuschlag. Alle anderen sind nur Ersatz – am liebsten jemand, der selten
     * einspringt und weder gerade dran war noch gleich wieder dran ist.
     */
    private function turnTerm(string $uid, int $start): float {
        if ($this->rhythm !== 'turnus' || isset($this->due[$uid])) {
            return 0.0;
        }
        $before = array_filter($this->starts[$uid] ?? [], fn ($t) => $t < $start);
        $gap = $this->nextIn[$uid] ?? 1;
        if ($before) {
            $last = max($before);
            $ago = 1;
            foreach ($this->recent as $t) {
                if ($t <= $last || $ago >= $gap) {
                    break;
                }
                $ago++;
            }
            $gap = min($gap, $ago);
        }
        return 5000.0 + 600.0 * ($this->subs[$uid] ?? 0) + 20.0 * min($this->ctx->load($uid, (int)($this->service['id'] ?? 0)), 30) + ($gap <= 1 ? 3000.0 : ($gap === 2 ? 800.0 : 0.0)) - 50.0 * min($gap, 10);
    }

    private function baseScore(string $uid, int $pos, int $start): float {
        $c = ($this->count[$uid] ?? 0) + $this->creditOf($uid, $start)
            + 0.5 * $this->ctx->load($uid, (int)($this->service['id'] ?? 0)); // wer schon in anderen Diensten dient, kommt hier seltener dran
        $s = $this->rhythm === 'turnus' ? 0.0 : 10.0 * $c * $c; // gleichmäßige Anzahl (quadratisch: stark ausgleichend)
        $o = $this->rhythmOffset($uid, $start);
        if ($o !== null) {
            // „alle N Wochen“: zu früh deutlich schlechter, genau passend bzw. überfällig bevorzugt
            $s += $o < 0 ? 60.0 * -$o : -30.0 - 5.0 * min($o, 10);
        }
        if ($m = $this->doubled[$uid][$this->kind[$pos] ?? $pos] ?? '') {
            // hat an diesem Termin schon einen anderen Dienst: erst die anderen fragen – oder gerade diese Person nehmen
            $s += $m === 'together' ? -50000 : 150;
        }
        $close = false;
        foreach ($this->weekEntry ? [] : ($this->groupStarts ?: [$start]) as $gs) {
            $close = $close || $this->ctx->tooClose($uid, $gs, $this->service['minGapDays']);
        }
        if ($close) {
            $s += 200;                          // zu kurz hintereinander (auch dienstübergreifend)
        }
        $before = array_filter($this->starts[$uid] ?? [], fn ($t) => $t < $start);
        if ($this->rhythm === 'turnus') {
            // Reihenfolge entscheidet
        } elseif ($before) {
            $s -= 0.5 * min(($start - max($before)) / 86400, 60); // lieber wer länger nicht dran war
        } else {
            $s -= 40;                           // in diesem Dienst noch nie dran
        }
        $pos = $this->kind[$pos] ?? $pos;
        if (count($this->kinds) > 1) {
            $others = 0;
            foreach ($this->kinds as $p) {
                if ($p !== $pos) {
                    $others += $this->posCount[$uid][$p] ?? 0;
                }
            }
            $s += 4 * (($this->posCount[$uid][$pos] ?? 0) - $others / (count($this->kinds) - 1));
        }
        $s += (crc32($uid . $start . $pos) % 100) / 1000; // stabile Zufallsentscheidung bei Gleichstand
        return $s;
    }

    /**
     * Kandidaten für einen Platz, sortiert nach Eignung.
     * @param array<int,string> $current aktuelle Besetzung des Termins (Platz => uid)
     * @param ?string[] $due wer laut fester Reihenfolge an diesem Termin dran ist, falls schon gemerkt
     */
    public function candidates(array $ev, int $pos, array $current, callable $name, array $group = [], ?array $due = null): array {
        $out = [];
        $group = $group ?: [$ev];
        $gStart = min(array_column($group, 'start'));
        $this->setDue(['start' => $gStart] + $ev, $this->occKey((int)$ev['id'], $gStart), $due);
        $this->markDoubles(array_map('strval', array_keys($this->people)), $group);
        $this->blocked = []; // wird unten je Person geprüft und begründet
        foreach (array_map('strval', array_keys($this->people)) as $u) {
            $also = array_keys(array_diff_key($current, [$pos => 1]), $u, true);
            $sid = (int)($this->service['id'] ?? 0);
            foreach ($also as $q) {
                if ($this->ctx->combine->mode($sid, $q, $sid, $pos) === '') {
                    continue 2; // hat schon einen Platz, der sich mit diesem nicht verträgt
                }
            }
            $ok = true;
            $why = null;
            foreach ($group as $g) {
                if (!$this->canWork($u, $g, $pos)) {
                    $ok = false;
                    $b = $this->availability->blockingFor($u, $g);
                    $why = !$this->inWindow($u, $g) ? 'an diesem Tag nicht (mehr) dabei' : ($b ? ($b['cast'] ?? (!empty($b['calendar']) ? 'Kalender belegt' : 'abgemeldet')) : 'anderer Dienst zur selben Zeit');
                    if (count($group) > 1) {
                        $why .= ' (' . date('d.m.', $g['start']) . ')';
                    }
                    break;
                }
            }
            $set = $current;
            $set[$pos] = $u;
            $viol = $this->ruleViolations($set, $name);
            if (!$this->allowedAt($u, $pos)) {
                $viol[] = $name($u) . ' ist für diesen Platz nicht vorgesehen.';
            }
            if (!$this->rhythmAllows($u, $gStart)) {
                $viol[] = $name($u) . ' ist laut festem Rhythmus (alle ' . $this->rhythmWeeks($u) . ' Wochen) jetzt nicht dran.';
            }
            $out[] = ['uid' => $u, 'available' => $ok, 'reason' => $why, 'violations' => $viol, 'count' => $this->count[$u], 'also' => $also, 'due' => isset($this->due[$u]),
                // Rest einer festen Gruppe zuerst anbieten
                'score' => (isset($this->teamOf[$u]) && array_intersect($this->teams[$this->teamOf[$u]]['uids'], array_diff($current, [$u])) ? -2000 : 0) + ($ok ? 0 : 10000) + ($viol ? 5000 : 0) + $this->score($u, $pos, $ev['start'])];
        }
        usort($out, fn ($a, $b) => $a['score'] <=> $b['score']);
        return $out;
    }
}
