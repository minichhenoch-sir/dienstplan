<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

class PlanService {
    /** Fairness-Rückblick: so weit zurück zählen Dienste mit. */
    private const HISTORY_DAYS = 365;

    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private CalendarService $calendar,
        private CastService $cast,
    ) {
    }

    /** Abwesenheiten + Kalender-Belegung für einen Zeitraum. */
    public function availability(array $uids, int $from, int $to): Availability {
        $busy = $this->calendar->busy($uids, $from - 86400, $to + 86400);
        return new Availability($this->store->absences(), $this->settings->timezone(), $busy, $this->cast->busy($from - 86400, $to + 86400));
    }

    /** Kalender aller Personen und die Teamkalender abgleichen. */
    public function syncCalendars(): void {
        $from = time() - 60 * 86400;
        $events = $this->store->events($from, time() + 2 * 365 * 86400);
        $this->calendar->syncAll($events, $this->store->assignments(array_column($events, 'id')));
    }

    /** Fällt an diesem Tag ein Termin der Reihe an? (Wochentag, Rhythmus – ohne Gültigkeitszeitraum) */
    private function seriesHits(array $s, \DateTimeImmutable $day): bool {
        $week = $s['kind'] === 'week';
        // Wochen-Eintrag: beginnt immer montags, läuft bis Sonntag
        if ((int)$day->format('N') !== ($week ? 1 : $s['weekday'])) {
            return false;
        }
        if ($s['nth'] !== 0 && !$week) {
            $n = intdiv((int)$day->format('j') - 1, 7) + 1;
            $isLast = (int)$day->modify('+7 days')->format('n') !== (int)$day->format('n');
            return $s['nth'] > 0 ? $n === $s['nth'] : $isLast;
        }
        if ($s['interval'] > 1) {
            $anchor = (new \DateTimeImmutable($s['from'], $this->settings->timezone()))->modify('monday this week');
            $weeks = intdiv((int)round(($day->modify('monday this week')->getTimestamp() - $anchor->getTimestamp()) / 86400), 7);
            return $weeks % $s['interval'] === 0;
        }
        return true;
    }

    /** Termine der regelmäßigen Termine im Zeitraum anlegen (fehlende ergänzen). */
    public function generateSeries(string $fromDate, string $toDate): int {
        if (array_filter($this->store->series(), fn ($s) => $s['kind'] === 'week')) {
            // Reihen „jede Woche“ verteilen sich auf die Termine der Woche – dafür müssen alle Termine der Woche schon da sein
            $day = fn (string $d) => new \DateTimeImmutable($d, $this->settings->timezone());
            $fromDate = min($fromDate, max($day('today')->format('Y-m-d'), $day($fromDate)->modify('monday this week')->format('Y-m-d')));
            $toDate = $day($toDate)->modify('sunday this week')->format('Y-m-d');
        }
        $n = $this->addMissing($fromDate, $toDate);
        $this->spreadWeeks();
        return $n;
    }

    private function addMissing(string $fromDate, string $toDate): int {
        if (!$this->missingSeriesEvents($fromDate, $toDate)) {
            return 0;
        }
        return $this->store->atomic(function () use ($fromDate, $toDate): int {
            // Öffnen zwei Verantwortliche den Plan gleichzeitig, wartet der zweite hier und findet die Termine dann vor
            $this->store->lockSeries();
            $missing = $this->missingSeriesEvents($fromDate, $toDate);
            foreach ($missing as [$event, $services]) {
                $week = $event['week'];
                unset($event['week']);
                $id = $this->store->saveEvent(null, $event);
                $this->store->setEventServices($id, $services);
                foreach (array_intersect($week, $services) as $sid) {
                    $this->store->setWeek([$id], $sid, true);
                }
            }
            return count($missing);
        });
    }

    /** Termine der Reihen, die es im Zeitraum noch nicht gibt. @return array<int,array{0:array,1:int[]}> [Termin, Dienste] */
    private function missingSeriesEvents(string $fromDate, string $toDate): array {
        $tz = $this->settings->timezone();
        $missing = [];
        $valid = array_keys($this->teams->services());
        foreach ($this->store->series() as $s) {
            $start = max($fromDate, $s['from']);
            if ($s['kind'] === 'week') {
                // die laufende Woche gehört dazu (Wochen-Eintrag beginnt am Montag davor)
                $start = max((new \DateTimeImmutable($fromDate, $tz))->modify('monday this week')->format('Y-m-d'), $s['from']);
            }
            $end = $s['until'] ? min($toDate, $s['until']) : $toDate;
            if ($start > $end) {
                continue;
            }
            $day = new \DateTimeImmutable($start, $tz);
            $last = new \DateTimeImmutable($end, $tz);
            $week = $s['kind'] === 'week';
            for (; $day <= $last; $day = $day->modify('+1 day')) {
                if (!$this->seriesHits($s, $day)) {
                    continue;
                }
                if ($week) {
                    $st = $day->setTime(0, 0);
                    $en = $st->modify('+7 days');
                } else {
                    [$sh, $sm] = array_map('intval', explode(':', $s['start']));
                    [$eh, $em] = array_map('intval', explode(':', $s['end']));
                    $st = $day->setTime($sh, $sm);
                    $en = $day->setTime($eh, $em);
                    if ($en <= $st) {
                        $en = $en->modify('+1 day');
                    }
                }
                if (!$this->store->eventExists($s['id'], $day->setTime(0, 0)->getTimestamp(), $day->setTime(0, 0)->modify('+1 day')->getTimestamp())) {
                    $missing[] = [[
                        'series_id' => $s['id'], 'title' => $s['title'],
                        'start_ts' => $st->getTimestamp(), 'end_ts' => $en->getTimestamp(),
                        'allweek' => $week ? 1 : 0,
                        'series_ts' => $st->getTimestamp(),
                        'week' => $s['weekServices'],
                    ], array_values(array_intersect($s['services'], $valid))];
                }
            }
        }
        return $missing;
    }

    /**
     * Frühere Wochen-Einträge (Mo–So als eigener Termin) auf die einzelnen Termine der Woche verteilen: Person, Freigabe,
     * Hinweis, Reihenfolge und offene Tauschanfragen ziehen mit. Ziel sind die Termine, die den Dienst brauchen – gibt es
     * keinen, alle Termine der Woche. Schon Eingeteilte werden nie ersetzt; findet jemand keinen Platz oder hat die Woche
     * keine Termine, bleibt der Eintrag stehen. Leere Hüllen einer Wochen-Reihe (der Dienst wurde gelöscht, kein Hinweis) fallen weg –
     * sonst sähe ein früherer Dienst wie ein Termin aus.
     * @return array<int,int[]> aufgelöster Eintrag => Termine, auf die er verteilt wurde
     */
    public function spreadWeeks(): array {
        $weekSeries = array_filter($this->store->series(), fn ($s) => $s['kind'] === 'week');
        $dead = array_column(array_filter($weekSeries, fn ($s) => !$s['services']), 'id');
        $empty = fn (array $e): bool => !$e['svc'] && $e['series'] !== null && (string)$e['note'] === '';
        if (!$dead && !array_filter($this->store->weekEntries(), fn ($e) => $e['svc'] || $empty($e))) {
            return [];
        }
        return $this->store->atomic(function () use ($dead, $empty): array {
            $this->store->lockSeries();
            $entries = [];
            foreach ($this->store->weekEntries() as $e) {
                if ($e['svc']) {
                    $entries[] = $e;
                } elseif ($empty($e)) {
                    $this->store->deleteEvent($e['id'], !in_array($e['series'], $dead, true) && $this->store->oneSeries($e['series']) !== null);
                }
            }
            foreach ($dead as $id) {
                $this->store->deleteSeries($id); // ohne Dienst entstünden die leeren Einträge immer wieder neu
            }
            if (!$entries) {
                return [];
            }
            $byWeek = [];
            foreach ($this->store->events(min(array_column($entries, 'start')), max(array_column($entries, 'end'))) as $e) {
                if (!$e['allweek'] && !$e['cancelled'] && !$e['line']) {
                    $byWeek[$this->weekKey($e['start'])][$e['id']] = $e;
                }
            }
            $done = [];
            foreach ($entries as $w) {
                $key = $this->weekKey($w['start']);
                $moved = [];
                foreach ($w['svc'] as $sid => $published) {
                    // Stand nach den vorherigen Einträgen derselben Woche
                    $week = $byWeek[$key] ?? [];
                    $to = array_filter($week, fn ($e) => array_key_exists($sid, $e['svc'])) ?: $week;
                    if ($to && $this->spreadOne($w, $sid, $published, $to)) {
                        foreach ($to as $id => $e) {
                            $byWeek[$key][$id]['svc'] = $this->store->eventServices([$id])[$id];
                            $byWeek[$key][$id]['note'] = $this->store->event($id)['note'];
                            $moved[$id] = true;
                        }
                        unset($w['svc'][$sid]);
                    }
                }
                if (!$moved) {
                    continue;
                }
                if ($w['svc']) {
                    $this->store->setEventServices($w['id'], array_keys($w['svc']));
                } else {
                    $this->store->deleteEvent($w['id'], $w['series'] !== null && $this->store->oneSeries($w['series']) !== null);
                    $done[$w['id']] = array_keys($moved);
                }
            }
            return $done;
        });
    }

    /** Reihe löschen: künftige Entwürfe – mit $all auch Freigegebenes – fallen weg, Vergangenes bleibt. */
    public function removeSeries(int $id, bool $all): void {
        $s = $this->store->oneSeries($id);
        if (!$s) {
            return;
        }
        $this->store->atomic(function () use ($s, $id, $all): void {
            if ($s['kind'] === 'week') {
                // frühere Wochen-Reihe: Ihr Dienst steht bei den einzelnen Terminen – dort herausnehmen, außer er gehört ohnehin dazu
                $mon = (new \DateTimeImmutable('today', $this->settings->timezone()))->modify('monday this week')->getTimestamp();
                $weeks = [];
                foreach ($this->store->seriesEvents($id, $mon, true) as $w) {
                    $weeks[$this->weekKey($w['start'])] = true;
                }
                $own = array_column($this->store->series(), 'services', 'id');
                foreach ($weeks ? $this->store->events(time(), time() + 3 * 366 * 86400) : [] as $e) {
                    if ($e['allweek'] || $e['series'] === null || !isset($weeks[$this->weekKey($e['start'])])) {
                        continue;
                    }
                    $drop = array_filter($s['services'], fn ($sid) => array_key_exists($sid, $e['svc']) && ($all || !$e['svc'][$sid]) && !in_array($sid, $own[$e['series']] ?? [], true));
                    if ($drop) {
                        $this->store->setEventServices($e['id'], array_values(array_diff(array_keys($e['svc']), $drop)));
                    }
                }
            }
            $this->store->deleteOpenSeriesEvents($id, time(), true, $all);
            $this->store->deleteSeries($id);
        });
    }

    /** @param array<int,array> $to Termine der Woche @return bool false = jemand fände keinen Platz, es wurde nichts geändert */
    private function spreadOne(array $w, int $sid, bool $published, array $to): bool {
        $mine = $this->store->assignments([$w['id']])[$w['id']][$sid] ?? [];
        $manual = $this->store->manualSlots([$w['id']])[$w['id']][$sid] ?? [];
        $there = $this->store->assignments(array_keys($to));
        $combine = $this->teams->combine();
        $put = [];
        $seen = [];
        $open = [];
        foreach ($to as $id => $e) {
            $have = $there[$id][$sid] ?? [];
            // ein leerer Entwurf übernimmt die Freigabe des Wochen-Eintrags
            $open[$id] = $published && empty($e['svc'][$sid]) && !$have;
            foreach ($mine as $pos => $u) {
                $twice = array_filter(array_keys($have, $u, true), fn ($q) => $q !== $pos && $combine->mode($sid, $q, $sid, $pos) === '');
                if (!isset($have[$pos]) && !$twice) {
                    $put[$id][$pos] = $u;
                    $have[$pos] = $u;
                }
                if (in_array($u, $have, true) && (!$published || $open[$id] || !empty($e['svc'][$sid]))) {
                    $seen[$pos] = true;
                }
            }
        }
        if (array_diff_key($mine, $seen)) {
            return false;
        }
        $told = $this->store->toldPeople($w['id'], $sid);
        $due = array_column(array_filter($this->store->turns($w['start'] + 1, $w['start']), fn ($r) => (int)$r['event_id'] === $w['id'] && (int)$r['service_id'] === $sid), 'uid');
        foreach ($to as $id => $e) {
            if (!array_key_exists($sid, $e['svc'])) {
                $this->store->setEventServices($id, array_merge(array_keys($e['svc']), [$sid]));
            }
            if ($open[$id]) {
                $this->store->setPublished($id, $sid, true);
            }
            foreach ($put[$id] ?? [] as $pos => $u) {
                $this->store->setAssignment($id, $sid, $pos, $u, isset($manual[$pos]));
            }
            if ($due && !empty($put[$id])) {
                $this->store->setTurn($id, $sid, $due);
            }
            if ((string)$w['note'] !== '' && !str_contains((string)$e['note'], (string)$w['note'])) {
                $this->store->saveEvent($id, ['note' => mb_substr(implode(' · ', array_filter([(string)$e['note'], (string)$w['note']])), 0, 500)]);
            }
            // wer vom Wochen-Eintrag wusste, bekommt keine Nachricht „neuer Dienst“
            foreach ($open[$id] || !empty($e['svc'][$sid]) ? $told : [] as $u) {
                $rows = [];
                foreach (array_keys(($put[$id] ?? []) + ($there[$id][$sid] ?? []), $u, true) as $pos) {
                    $rows[] = ['pos' => $pos, 'start' => $e['start'], 'end' => $e['end'], 'allweek' => false, 'title' => mb_substr((string)$e['title'], 0, 200),
                        'label' => mb_substr($this->teams->slotLabel($sid, $pos), 0, 200)];
                }
                if ($rows) {
                    $this->store->setTold($u, $id, $sid, $rows, null);
                }
            }
        }
        foreach ($told as $u) {
            $this->store->setTold($u, $w['id'], $sid, [], null);
        }
        $this->store->setWeek(array_keys($to), $sid, true);
        // offene Tauschanfragen gelten für die Woche: an den nächsten Termin hängen
        $next = array_filter($to, fn ($e) => $e['end'] > time()) ?: $to;
        $this->store->moveSwaps($w['id'], $sid, (int)array_key_first($next));
        return true;
    }

    /**
     * Geänderte Reihe: Die künftigen Termine bleiben mit Einteilung, Hinweis und „Wer dient?“ erhalten und ziehen mit um
     * (neuer Wochentag in derselben Woche, neue Uhrzeit, neuer Titel). Einzeln verschobene Termine bleiben, wo sie sind.
     * Entwürfe, die nicht mehr in die Reihe passen (Ende, Rhythmus), fallen weg; Freigegebenes bleibt stehen.
     * @return int freigegebene Termine, die nicht mehr in die Reihe passen
     */
    public function moveKeptEvents(array $old, array $new): int {
        $tz = $this->settings->timezone();
        $kind = $old['kind'] === $new['kind'];
        $timed = $kind && $new['kind'] !== 'week' && ($old['start'] !== $new['start'] || $old['end'] !== $new['end'] || $old['weekday'] !== $new['weekday']);
        if ($old['weekday'] !== $new['weekday'] && ($old['nth'] !== 0 || $new['nth'] !== 0)) {
            $timed = false; // „jeden 1. Sonntag“ → „jeden 1. Samstag“: keine eindeutige Zuordnung
        }
        $svcChanged = array_diff($old['services'], $new['services']) || array_diff($new['services'], $old['services']);
        $outside = 0;
        foreach ($this->store->seriesEvents($old['id'], time(), true) as $e) {
            $draft = !in_array(true, $e['svc'], true);
            $local = fn (int $ts) => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz);
            $upd = $e['title'] === $old['title'] && $new['title'] !== $old['title'] ? ['title' => $new['title']] : [];
            if ($e['seriesTs'] === null || $e['seriesTs'] === $e['start']) {
                $day = $local($e['start']);
                if ($timed) {
                    $day = $day->modify(($new['weekday'] - (int)$day->format('N')) . ' days');
                    $st = new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $new['start'], $tz);
                    $en = new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $new['end'], $tz);
                    $en = $en <= $st ? $en->modify('+1 day') : $en;
                    $upd += ['start_ts' => $st->getTimestamp(), 'end_ts' => $en->getTimestamp(), 'series_ts' => $st->getTimestamp()];
                }
                $iso = $day->format('Y-m-d');
                if (!$kind || !$this->seriesHits($new, $day) || $iso < $new['from'] || ($new['until'] && $iso > $new['until'])) {
                    if ($draft && !$e['cancelled']) {
                        $this->store->deleteEvent($e['id']);
                        continue;
                    }
                    $outside += $e['cancelled'] ? 0 : 1;
                }
            }
            if ($upd) {
                $this->store->saveEvent($e['id'], $upd);
            }
            if ($svcChanged && $draft && !$e['cancelled']) {
                $this->store->setEventServices($e['id'], $new['services']);
            }
            if ($old['weekServices'] != $new['weekServices'] && !$e['cancelled'] && ($now = $this->store->event($e['id']))) {
                $this->saveWeek($now, $new['weekServices']);
            }
        }
        return $outside;
    }

    /**
     * Dienst in vorhandene Termine aufnehmen. Andere Dienste, Einteilungen und Freigaben der Termine bleiben unberührt.
     * @param int[] $seriesIds @param int[] $eventIds
     * @param bool $dropWeeks eigene Wochen-Einträge (Mo–So), die nur für diesen Dienst da sind, entfernen (Freigegebenes bleibt)
     * @return array{events:int,weeksLeft:int} ergänzte Termine, stehen gebliebene freigegebene Wochen-Einträge
     */
    public function attachService(int $sid, string $fromDate, array $seriesIds, array $eventIds, bool $dropWeeks): array {
        return $this->store->atomic(function () use ($sid, $fromDate, $seriesIds, $eventIds, $dropWeeks): array {
            $this->store->lockSeries();
            $tz = $this->settings->timezone();
            // Vergangenes bleibt, wie es war
            $from = max(time(), (new \DateTimeImmutable($fromDate, $tz))->getTimestamp());
            $events = [];
            $weeksLeft = 0;
            foreach ($this->store->series() as $s) {
                if ($s['kind'] === 'week') {
                    if ($dropWeeks && $s['services'] === [$sid]) {
                        $mon = (new \DateTimeImmutable('today', $tz))->modify('monday this week')->getTimestamp();
                        $this->store->deleteOpenSeriesEvents($s['id'], $mon, true);
                        $weeksLeft += count($this->store->seriesEvents($s['id'], $mon));
                        $this->store->deleteSeries($s['id']);
                    }
                    continue;
                }
                if (!in_array($s['id'], $seriesIds, true)) {
                    continue;
                }
                if (!in_array($sid, $s['services'], true)) {
                    $this->store->saveSeries($s['id'], ['services' => array_merge($s['services'], [$sid])] + $s);
                }
                $events = array_merge($events, $this->store->seriesEvents($s['id'], $from));
            }
            foreach ($eventIds as $id) {
                $e = $this->store->event($id);
                if ($e && $e['start'] >= $from && !$e['allweek']) {
                    $events[] = $e;
                }
            }
            $n = 0;
            foreach ($events as $e) {
                if (!$e['cancelled'] && !array_key_exists($sid, $e['svc'])) {
                    $this->store->setEventServices($e['id'], array_merge(array_keys($e['svc']), [$sid]));
                    $n++;
                }
            }
            return ['events' => $n, 'weeksLeft' => $weeksLeft];
        });
    }

    /** Kalenderwoche (ISO) eines Zeitpunkts, z. B. „2026-46“. */
    public function weekKey(int $ts): string {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->settings->timezone())->format('o-W');
    }

    /** @var array<string,true>|null */
    private ?array $marks = null;
    private array $marksRange = [0, 0];

    /** Hat der Dienst in dieser Woche für alle Termine dieselbe Besetzung (Wochendienst oder „ganze Woche“ beim Termin)? */
    public function isWeek(int $ts, int $sid): bool {
        if (($this->teams->service($sid)['period'] ?? '') === 'week') {
            return true;
        }
        if ($this->marks === null || $ts < $this->marksRange[0] || $ts >= $this->marksRange[1]) {
            $this->loadMarks($ts - 14 * 86400, $ts + 14 * 86400);
        }
        return isset($this->marks[$sid . '|' . $this->weekKey($ts)]);
    }

    /** „Ganze Woche“ für einen Zeitraum merken (ganze Wochen, mit Rand) */
    private function loadMarks(int $from, int $to): void {
        $this->marks = [];
        foreach ($this->store->weekMarks($from - 8 * 86400, $to + 8 * 86400) as $m) {
            $this->marks[$m['sid'] . '|' . $this->weekKey($m['start'])] = true;
        }
        $this->marksRange = [$from, $to];
    }

    /**
     * „Ganze Woche“ eines Termins speichern – gilt für alle Termine der Woche, die den Dienst brauchen.
     * @param int[] $on Dienste mit gleicher Besetzung für die ganze Woche (die übrigen des Termins: nicht)
     * @return int[] Dienste, bei denen es neu ist
     */
    public function saveWeek(array $ev, array $on): array {
        $new = [];
        $this->marks = null;
        foreach (array_keys($ev['svc']) as $sid) {
            $was = $this->isWeek($ev['start'], $sid);
            $this->store->setWeek(array_column($this->weekEvents($ev, $sid), 'id') ?: [$ev['id']], $sid, in_array($sid, $on, true));
            if (!$was && in_array($sid, $on, true)) {
                $new[] = $sid;
            }
        }
        $this->marks = null;
        return $new;
    }

    /** An wie vielen übrigen (künftigen) Terminen der Woche steht nicht dieselbe Besetzung? */
    public function weekDiffers(array $ev, int $sid): int {
        $group = $this->weekGroup($ev, $sid);
        $as = $this->store->assignments(array_column($group, 'id'));
        $mine = $as[$ev['id']][$sid] ?? [];
        return count(array_filter($group, fn ($g) => $g['id'] !== $ev['id'] && array_diff_assoc($mine, $as[$g['id']][$sid] ?? [])));
    }

    /**
     * Alle (nicht abgesagten) Termine derselben Woche, die diesen Dienst brauchen – für Wochendienste und „ganze Woche“.
     * Sonst nur der Termin selbst.
     * @return array[]
     */
    public function weekGroup(array $ev, int $sid): array {
        if (!empty($ev['allweek']) || !$this->isWeek($ev['start'], $sid)) {
            return [$ev];
        }
        return array_values(array_filter($this->weekEvents($ev, $sid), fn ($e) => !$e['allweek'])) ?: [$ev];
    }

    /** Alle (nicht abgesagten) Termine der Woche (Mo–So) eines Termins, die diesen Dienst brauchen. */
    private function weekEvents(array $ev, int $sid): array {
        $tz = $this->settings->timezone();
        $mon = (new \DateTimeImmutable('@' . $ev['start']))->setTimezone($tz)->modify('monday this week')->setTime(0, 0);
        $out = [];
        foreach ($this->store->events($mon->getTimestamp(), $mon->modify('+7 days')->getTimestamp()) as $e) {
            if (!$e['cancelled'] && array_key_exists($sid, $e['svc'])) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /**
     * Künftige Plätze einer Person frei machen (auch in Entwürfen). @param int|null $sid nur in diesem Dienst
     * @return array<int,array{ev:array,sid:int,pos:int,published:bool}>
     */
    public function freeSlots(string $uid, ?int $sid, string $by): array {
        $now = time();
        $events = array_filter($this->store->events($now - 8 * 86400, $now + 3 * 366 * 86400), fn ($e) => $e['end'] > $now);
        $assign = $this->store->assignments(array_column($events, 'id'));
        $out = [];
        foreach ($events as $ev) {
            foreach ($assign[$ev['id']] ?? [] as $s => $a) {
                foreach ($sid === null || $s === $sid ? array_keys($a, $uid, true) : [] as $pos) {
                    $this->store->setAssignment($ev['id'], $s, $pos, null);
                    foreach ($this->store->openSwapsForSlot($ev['id'], $s, $pos) as $sw) {
                        $this->store->closeSwap($sw['id'], 'void', $by);
                    }
                    if (!$ev['cancelled']) {
                        $out[] = ['ev' => $ev, 'sid' => $s, 'pos' => $pos, 'published' => !empty($ev['svc'][$s])];
                    }
                }
            }
        }
        return $out;
    }

    private function name(): callable {
        return fn ($u) => $this->settings->displayName($u);
    }

    /** Grund einer Einteilung in Worten. @param array $w aus Planner::explain() @return array{0:string,1:string} */
    private function why(array $svc, array $w): array {
        $day = fn (int $ts): string => (new \DateTimeImmutable('@' . $ts))->setTimezone($this->settings->timezone())->format('d.m.Y');
        $since = isset($w['last']) ? ' Zuletzt am ' . $day($w['last']) . '.' : ' In diesem Dienst vorher noch nicht dran.';
        if (isset($w['with'])) {
            return [$w['origin'], 'Übernimmt zusammen mit „' . ($svc['positions'][$w['with'] - 1] ?? '') . '“ auch diesen Platz.'];
        }
        $for = !isset($w['for']) ? 'Laut Reihenfolge war sonst niemand frei.' : 'Für ' . $this->settings->displayName($w['for']) . ' (' . match ($w['because']) {
            'absent' => 'abgemeldet', 'cast' => 'dient an dem Termin anderweitig', 'calendar' => 'laut Kalender belegt',
            'busy' => 'hat zur selben Zeit einen anderen Dienst', default => 'passt hier wegen einer Regel nicht',
        } . ').';
        return [$w['origin'], match ($w['origin']) {
            'turn' => 'War laut fester Reihenfolge dran.' . $since,
            'rhythm' => 'Passt zum eingestellten Rhythmus.' . $since,
            'rise' => 'Rückt auf: war beim letzten Mal auf dem Platz davor.',
            'sub' => $for . $since,
            default => 'War am ehesten dran: bis dahin ' . $w['count'] . (($w['count'] ?? 0) === 1 ? ' Einsatz' : ' Einsätze') . ' im letzten Jahr.' . $since,
        }];
    }

    /** Prüf-Planer eines Dienstes (ohne Fairness-Verlauf) für Hinweise. */
    private function checker(int $sid, Availability $avail): ?Planner {
        $svc = $this->teams->service($sid);
        return $svc ? new Planner($svc, $this->teams->usableMembers($sid), $this->store->pairs($sid), $avail, new PlanContext($this->teams->combine()), $this->settings->timezone(), $this->store->teams($sid)) : null;
    }

    /**
     * Termine im Zeitraum, so wie $uid sie sehen darf:
     * je Termin 'parts' = Dienste mit Freigabe, Besetzung und (für Verantwortliche) Hinweisen.
     */
    public function eventsFor(string $uid, int $from, int $to): array {
        $events = $this->store->eventsOverlapping($from, $to);
        $this->loadMarks($from - 7 * 86400, $to);
        $assign = $this->store->assignments(array_column($events, 'id'));
        $manualAll = $this->store->manualSlots(array_column($events, 'id'));
        $origins = $this->store->origins(array_column($events, 'id'));
        $casts = $this->cast->forEvents(array_column($events, 'id'));
        $lead = $this->settings->isLead($uid);
        $castEditor = $this->cast->editable($uid) !== [];
        $managed = array_flip($this->teams->managedServices($uid));
        $avail = null;
        if ($managed) {
            // Kalender nur von denen lesen, um die es in den Hinweisen geht: Eingeteilte und Mitglieder fester Gruppen
            $who = [];
            foreach ($assign as $bySvc) {
                foreach ($bySvc as $a) {
                    $who += array_flip($a);
                }
            }
            foreach (array_keys($managed) as $sid) {
                foreach ($this->store->teams($sid) as $t) {
                    $who += array_flip($t['uids']);
                }
            }
            $avail = $this->availability(TeamService::uids($who), $from, $to);
        }
        $checkers = [];
        // wer hat zur selben Zeit einen anderen Dienst? (dann ist die feste Gruppe zu Recht getrennt)
        $elsewhere = function (array $ev, int $sid) use ($events, $assign): array {
            $out = [];
            foreach ($ev['allweek'] ? [] : $events as $o) {
                if (!$o['allweek'] && !$o['cancelled'] && $o['start'] < $ev['end'] && $o['end'] > $ev['start']) {
                    foreach ($assign[$o['id']] ?? [] as $s => $a) {
                        $out = $o['id'] === $ev['id'] && $s === $sid ? $out : array_merge($out, array_values($a));
                    }
                }
            }
            return $out;
        };
        // Personen, die zur selben Zeit in einem anderen Dienst stehen (nicht erlaubte Kombinationen)
        $double = $managed ? $this->doubles($events, $assign) : [];
        $seriesSpecial = array_column($this->store->series(), 'special', 'id');
        $name = $this->name();
        $out = [];
        $tz = $this->settings->timezone();
        $prevOcc = []; // Dienst => letzte Besetzung (für den Hinweis zu Aufrück-Regeln)
        $turns = [];
        foreach ($managed ? $this->store->turns($to, $from - 8 * 86400) : [] as $r) {
            if ((string)$r['uid'] !== '') {
                $turns[(int)$r['event_id']][(int)$r['service_id']][] = (string)$r['uid'];
            }
        }
        $weekAssign = []; // Wochendienst: Dienst => Woche => Besetzung des ersten Termins
        foreach ($events as $ev) {
            $parts = [];
            foreach ($ev['svc'] as $sid => $published) {
                $svc = $this->teams->service($sid);
                if (!$svc) {
                    continue;
                }
                $canManage = isset($managed[$sid]);
                if (!$published && !$canManage) {
                    continue;
                }
                $a = $assign[$ev['id']][$sid] ?? [];
                $w = [];
                if ($canManage && !$ev['cancelled']) {
                    if (count($a) < count($svc['positions'])) {
                        $w[] = 'Nicht vollständig besetzt.';
                    }
                    $checkers[$sid] ??= $this->checker($sid, $avail);
                    $w = array_merge($w, $checkers[$sid]->ruleViolations($a, $name), $checkers[$sid]->splitTeams($a, $ev, $name, $elsewhere($ev, $sid)));
                    foreach ($a as $u) {
                        if (!$this->teams->isMember($u, $sid)) {
                            $w[] = $name($u) . ' gehört nicht (mehr) zu diesem Dienst.';
                        } elseif (!$this->teams->memberAt($u, $sid, $ev)) {
                            $w[] = $name($u) . ' ist an diesem Tag nicht (mehr) dabei.';
                        }
                        if ($b = $avail->blockingFor($u, $ev)) {
                            $w[] = isset($b['cast']) ? $name($u) . ' ' . $b['cast'] . ' – bitte ersetzen.' : (!empty($b['calendar'])
                                ? $name($u) . ' hat laut Kalender zu dieser Zeit einen anderen Termin.'
                                : $name($u) . ' hat sich abgemeldet' . ($b['note'] ? ' (' . $b['note'] . ')' : '') . '.');
                        }
                    }
                    foreach ($double[$ev['id']][$sid] ?? [] as $pos => $others) {
                        $w[] = $name($a[$pos]) . ' ist zur selben Zeit auch eingeteilt: ' . implode(', ', array_map(fn ($o) => $this->teams->slotLabel($o[1], $o[2]), $others)) . '.';
                    }
                    foreach ($a as $pos => $u) {
                        $allowed = $this->teams->members($sid)[$u]['allowed'] ?? [];
                        if ($allowed && !in_array((int)$pos, $allowed, true)) {
                            $w[] = $name($u) . ' ist für „' . ($svc['positions'][$pos - 1] ?? $pos) . '“ nicht vorgesehen.';
                        }
                    }
                }
                // Aufrück-Regel: wer zuletzt auf Platz „von“ war, sollte jetzt auf Platz „nach“ sein
                $isWeek = !$ev['allweek'] && $this->isWeek($ev['start'], $sid);
                $occKey = $isWeek ? 'w' . (new \DateTimeImmutable('@' . $ev['start']))->setTimezone($tz)->format('o-W') : 'e' . $ev['id'];
                $prev = $prevOcc[$sid] ?? null;
                if ($canManage && !$ev['cancelled'] && $ev['end'] > time() && $svc['rules'] && $prev && $prev['key'] !== $occKey) {
                    foreach (TeamService::slotRules($svc) as $r) {
                        $u = $prev['slots'][$r['from']] ?? null;
                        $at = $u === null ? false : array_search($u, $a, true);
                        if ($u !== null && ($at === false || $svc['kind'][$at - 1] !== $svc['kind'][$r['to'] - 1])) {
                            $w[] = 'Aufrücken: ' . $name($u) . ' war am ' . (new \DateTimeImmutable('@' . $prev['start']))->setTimezone($tz)->format('d.m.') . ' „'
                                . ($svc['positions'][$r['from'] - 1] ?? '') . '“ und wäre jetzt „' . ($svc['positions'][$r['to'] - 1] ?? '') . '“ dran.';
                        }
                    }
                }
                // Wochendienst: an allen Terminen der Woche dieselbe Besetzung?
                if ($canManage && !$ev['cancelled'] && $a && $isWeek) {
                    $first = $weekAssign[$sid][$occKey] ??= $a;
                    if ($first != $a) {
                        $w[] = 'Andere Besetzung als an den übrigen Terminen dieser Woche.';
                    }
                }
                if (!$ev['cancelled'] && $a) {
                    if (!$prev || $prev['key'] !== $occKey) {
                        $prevOcc[$sid] = ['key' => $occKey, 'start' => $ev['start'], 'slots' => $a];
                    } else {
                        $prevOcc[$sid]['slots'] = $a + $prevOcc[$sid]['slots'];
                    }
                }
                $parts[] = ['service' => $sid, 'published' => $published, 'assign' => (object)$a, 'warnings' => $w, 'week' => $isWeek]
                    + ($canManage ? ['manual' => (object)($manualAll[$ev['id']][$sid] ?? []),
                        // feste Reihenfolge: wer war dran, für wen ist jemand eingesprungen?
                        'turnOff' => $a ? array_values(array_diff($turns[$ev['id']][$sid] ?? [], $a)) : [],
                        // Herkunft je Platz: [Kennung, Bezeichnung, Grund]
                        'why' => (object)array_map(fn ($pos) => [$origins[$ev['id']][$sid][$pos]['origin'] ?? '',
                            OriginService::label($origins[$ev['id']][$sid][$pos] ?? null, isset($manualAll[$ev['id']][$sid][$pos]), in_array($a[$pos], $turns[$ev['id']][$sid] ?? [], true)),
                            OriginService::reason($origins[$ev['id']][$sid][$pos] ?? null, isset($manualAll[$ev['id']][$sid][$pos]), in_array($a[$pos], $turns[$ev['id']][$sid] ?? [], true))],
                            array_combine(array_keys($a), array_keys($a)))] : []);
            }
            if (!$parts && !($lead && !$ev['svc'])) {
                if (!$castEditor || $ev['cancelled'] || $ev['allweek']) {
                    continue;
                }
                // noch nicht freigegeben: nur zum Eintragen, wer dient (ohne Einteilung)
                $ev['castOnly'] = true;
            }
            usort($parts, fn ($x, $y) => array_search($x['service'], array_keys($this->teams->services()), true) <=> array_search($y['service'], array_keys($this->teams->services()), true));
            unset($ev['svc']);
            // Einzeltermine sind Sonderveranstaltungen, Termine einer Reihe richten sich nach ihr – außer es ist anders eingestellt
            $ev['special'] ??= $ev['series'] === null || ($seriesSpecial[$ev['series']] ?? false);
            $ev['parts'] = $parts;
            $ev['cast'] = $casts[$ev['id']] ?? [];
            $out[] = $ev;
        }
        return $out;
    }

    /**
     * Wer ist zur selben Zeit zweimal eingeteilt, obwohl sich beides nicht verträgt? Wochen-Einträge zählen nicht.
     * @param array[] $events nach Beginn sortiert @return array<int,array<int,array<int,array<int,array{0:int,1:int,2:int}>>>> Termin => Dienst => Platz => andere Plätze [Termin, Dienst, Platz]
     */
    public function doubles(array $events, array $assign): array {
        $combine = $this->teams->combine();
        $list = array_values(array_filter($events, fn ($e) => !$e['cancelled'] && !$e['allweek'] && !empty($assign[$e['id']])));
        $at = []; // Termin => Person => Plätze
        foreach ($list as $e) {
            foreach ($assign[$e['id']] as $sid => $a) {
                foreach (array_key_exists($sid, $e['svc']) ? $a : [] as $pos => $u) {
                    $at[$e['id']][$u][] = [$e['id'], $sid, $pos];
                }
            }
        }
        $out = [];
        $hit = function (array $x, array $y) use (&$out): void {
            $out[$x[0]][$x[1]][$x[2]][] = $y;
            $out[$y[0]][$y[1]][$y[2]][] = $x;
        };
        foreach ($list as $i => $e) {
            foreach ($at[$e['id']] ?? [] as $slots) {
                foreach ($slots as $k => $x) {
                    foreach (array_slice($slots, $k + 1) as $y) {
                        if ($combine->mode($x[1], $x[2], $y[1], $y[2]) === '') {
                            $hit($x, $y);
                        }
                    }
                }
            }
            for ($j = $i + 1; $j < count($list) && $list[$j]['start'] < $e['end']; $j++) {
                foreach (array_intersect_key($at[$e['id']] ?? [], $at[$list[$j]['id']] ?? []) as $u => $slots) {
                    foreach ($slots as $x) {
                        foreach ($at[$list[$j]['id']][$u] as $y) {
                            $hit($x, $y);
                        }
                    }
                }
            }
        }
        return $out;
    }

    /** Planer für einen Dienst mit Fairness-Verlauf. */
    private function planner(array $svc, int $from, Availability $avail, PlanContext $ctx, array $history, array $turns = [], ?array $people = null): Planner {
        $mine = fn (array $rows) => array_values(array_filter($rows, fn ($r) => (int)$r['service_id'] === $svc['id']));
        // Wochen, in denen „ganze Woche“ gilt
        $svc['weeks'] = [];
        foreach ($this->store->weekMarks($from - self::HISTORY_DAYS * 86400, $from + 3 * 366 * 86400) as $m) {
            if ($m['sid'] === $svc['id']) {
                $svc['weeks'][$this->weekKey($m['start'])] = true;
            }
        }
        $p = new Planner($svc, $people ?? $this->teams->activeMembers($svc['id']), $this->store->pairs($svc['id']), $avail, $ctx, $this->settings->timezone(), $this->store->teams($svc['id']));
        $p->addHistory($mine($history));
        $p->addTurns($mine($turns));
        return $p;
    }

    /**
     * Berechnung in Schritten vorbereiten: fehlende Termine anlegen und die betroffenen Termine wochenweise auflisten.
     * Ganze Wochen, weil Wochendienste eine Besetzung für alle Termine der Woche haben.
     * @param int[] $serviceIds @return int[][]
     */
    public function weeksToPlan(string $fromDate, string $toDate, array $serviceIds): array {
        $this->generateSeries($fromDate, $toDate);
        $tz = $this->settings->timezone();
        $from = (new \DateTimeImmutable($fromDate, $tz))->getTimestamp();
        $to = (new \DateTimeImmutable($toDate, $tz))->modify('+1 day')->getTimestamp();
        $weeks = [];
        foreach ($this->store->eventsOverlapping($from, $to) as $ev) {
            if (!$ev['cancelled'] && array_intersect(array_keys($ev['svc']), $serviceIds)) {
                $weeks[$this->weekKey($ev['start'])][] = $ev['id'];
            }
        }
        return array_values($weeks);
    }

    /**
     * Vorschlag für den Zeitraum und die gewählten Dienste: fehlende Serientermine anlegen,
     * alle noch nicht freigegebenen Teile dieser Dienste neu einteilen. Freigegebenes bleibt.
     * @param int[] $serviceIds
     */
    /** @param bool $keepManual von Hand gesetzte Plätze in Entwürfen behalten und drumherum planen */
    /** @param bool $includePublished auch schon freigegebene (künftige) Termine neu einteilen – sie werden wieder Entwurf */
    /** @param int[]|null $onlyEvents nur diese Termine neu einteilen (andere Entwürfe bleiben, wie sie sind) */
    /** @param int[] $later Berechnung in Schritten: diese Termine kommen erst noch dran – ihre alten Entwürfe zählen nicht mehr */
    /** @param string $order 'turnus' = feste Reihenfolge, 'fair' = gleichmäßig verteilen, '' = wie beim Dienst eingestellt */
    /** Geschrieben wird erst am Ende und auf einmal: Bricht die Berechnung ab, bleibt der bisherige Plan stehen. */
    public function propose(string $fromDate, string $toDate, array $serviceIds, bool $keepManual = false, bool $includePublished = false, ?array $onlyEvents = null, array $later = [], string $order = ''): array {
        $later = array_flip(array_map('intval', $later));
        $writes = [];
        $only = $onlyEvents === null ? null : array_flip(array_map('intval', $onlyEvents));
        $tz = $this->settings->timezone();
        $this->generateSeries($fromDate, $toDate);
        $from = (new \DateTimeImmutable($fromDate, $tz))->getTimestamp();
        $to = (new \DateTimeImmutable($toDate, $tz))->modify('+1 day')->getTimestamp();
        $planSet = array_flip($serviceIds);

        $events = $this->store->eventsOverlapping($from, $to);
        $assign = $this->store->assignments(array_column($events, 'id'));
        $manual = $keepManual ? $this->store->manualSlots(array_column($events, 'id')) : [];
        $keptManual = 0;
        $ctx = new PlanContext($this->teams->combine());
        $open = [];
        $kept = 0;
        $unpublished = 0;
        $now = time();
        // Was bleibt: andere Dienste (auch Entwürfe) und freigegebene Teile → belegt + zählt für den Abstand
        $inPlan = array_flip(array_column($events, 'id'));
        $this->loadMarks($from - 7 * 86400, $to);
        $replan = []; // wird jetzt oder später neu eingeteilt: die gemerkte Reihenfolge gilt dort nicht mehr
        // laufende Wochen-Einträge stehen schon in $events – nicht doppelt zählen
        $history = array_values(array_filter($this->store->history($from, $from - self::HISTORY_DAYS * 86400), fn ($r) => !isset($inPlan[(int)$r['event_id']])));
        foreach ($history as $r) {
            $ctx->record((string)$r['uid'], (int)$r['start_ts'], !empty($r['allweek']), (int)$r['service_id']);
        }
        foreach ($events as $ev) {
            if ($ev['cancelled']) {
                continue;
            }
            $mine = $only === null || isset($only[$ev['id']]);
            foreach ($ev['svc'] as $sid => $published) {
                $a = $assign[$ev['id']][$sid] ?? [];
                if (!$mine && isset($later[$ev['id']]) && isset($planSet[$sid]) && (!$published || ($includePublished && $ev['start'] > $now))) {
                    $replan[$ev['id'] . '|' . $sid] = true;
                    // kommt in einem späteren Schritt dran: nur von Hand Gesetztes, das bleiben soll, belegt schon die Zeit
                    $ctx->addBusy($ev['start'], $ev['end'], array_intersect_key($a, $manual[$ev['id']][$sid] ?? []), $ev['allweek'], $ev['id'], $sid);
                    continue;
                }
                if (!$mine) {
                    // nicht gewählter Termin: bleibt wie er ist (belegt und zählt)
                    foreach ($a as $pos => $u) {
                        $ctx->record($u, $ev['start'], $ev['allweek'], $sid);
                        $history[] = ['uid' => $u, 'service_id' => $sid, 'position' => $pos, 'start_ts' => $ev['start'], 'end_ts' => $ev['end'], 'event_id' => $ev['id']];
                    }
                    $ctx->addBusy($ev['start'], $ev['end'], $a, $ev['allweek'], $ev['id'], $sid);
                    continue;
                }
                if (isset($planSet[$sid]) && $published && $includePublished && $ev['start'] > $now) {
                    $writes[] = function () use ($ev, $sid): void {
                        $this->store->setPublished($ev['id'], $sid, false);
                        $this->store->voidSwaps($ev['id'], '', $sid); // Plätze werden neu vergeben: „Ersatz gesucht“ und Tauschanfragen sind hinfällig
                    };
                    $published = false;
                    $unpublished++;
                }
                if (isset($planSet[$sid]) && !$published) {
                    $fixed = array_intersect_key($a, $manual[$ev['id']][$sid] ?? []);
                    $writes[] = function () use ($ev, $sid, $fixed): void {
                        $this->store->clearAssignments($ev['id'], $sid, array_keys($fixed));
                    };
                    $keptManual += count($fixed);
                    if ($fixed) {
                        $ctx->addBusy($ev['start'], $ev['end'], $fixed, $ev['allweek'], $ev['id'], $sid);
                    }
                    $open[] = [$ev, $sid, $fixed];
                    $replan[$ev['id'] . '|' . $sid] = true;
                    continue;
                }
                if (isset($planSet[$sid])) {
                    $kept++;
                }
                foreach ($a as $pos => $u) {
                    $ctx->record($u, $ev['start'], $ev['allweek'], $sid);
                    $history[] = ['uid' => $u, 'service_id' => $sid, 'position' => $pos, 'start_ts' => $ev['start'], 'end_ts' => $ev['end'], 'event_id' => $ev['id']];
                }
                $ctx->addBusy($ev['start'], $ev['end'], $a, $ev['allweek'], $ev['id'], $sid);
            }
        }
        // Vorrang der Dienste: wichtigere Dienste zuerst einteilen (für den ganzen Zeitraum), damit sie bei
        // Überschneidungen die Personen bekommen. Gleicher Vorrang: wie bisher der Reihe nach (usort ist stabil).
        $prioOf = fn (int $sid): int => (int)($this->teams->service($sid)['priority'] ?? 2);
        usort($open, fn ($x, $y) => $prioOf($x[1]) <=> $prioOf($y[1]));
        $planners = [];
        $turns = array_values(array_filter($this->store->turns($to, $from - self::HISTORY_DAYS * 86400), fn ($r) => !isset($replan[$r['event_id'] . '|' . $r['service_id']])));
        // Kalender nur für die Zeit lesen, die jetzt eingeteilt wird
        $avail = $this->availability($open ? TeamService::uids($this->teams->everyone()) : [],
            min([$to, ...array_map(fn ($o) => $o[0]['start'], $open)]), max([$from, ...array_map(fn ($o) => $o[0]['end'], $open)]));
        $planned = 0;
        $incomplete = 0;
        // Wochendienste: alle offenen Termine eines Dienstes in derselben Woche zusammen einteilen
        $groups = [];
        foreach ($open as [$ev, $sid, $fx]) {
            $svc = $this->teams->service($sid);
            if ($svc && !$ev['allweek'] && $this->isWeek($ev['start'], $sid)) {
                $groups[$sid . '|' . $this->weekKey($ev['start'])][] = $ev;
            }
        }
        $done = [];
        $fixedOf = [];
        foreach ($open as [$ev, $sid, $fx]) {
            $fixedOf[$ev['id'] . '|' . $sid] = $fx;
        }
        // Wer ist in dieser Woche schon eingeteilt? Wochendienst: bleibende (z. B. freigegebene) Termine der Woche;
        // Dienst je Termin: ein bleibender Wochen-Eintrag (Mo–So). Neue Termine der Woche bekommen dieselbe Person.
        $weekSlots = [];
        $weekSlotsOf = function (array $ev, int $sid, array $svc) use (&$weekSlots, $fixedOf): array {
            $key = $sid . '|' . $this->weekKey($ev['start']);
            if (!isset($weekSlots[$key])) {
                $slots = [];
                $week = $this->weekEvents($ev, $sid);
                $as = $this->store->assignments(array_column($week, 'id'));
                foreach ($week as $g) {
                    if (isset($fixedOf[$g['id'] . '|' . $sid]) || (!$g['allweek'] && !$this->isWeek($g['start'], $sid))) {
                        continue; // wird gerade neu eingeteilt bzw. kein Wochen-Eintrag
                    }
                    $slots += $as[$g['id']][$sid] ?? [];
                }
                $weekSlots[$key] = $slots;
            }
            return $weekSlots[$key];
        };
        foreach ($open as [$ev, $sid, $fx]) {
            $svc = $this->teams->service($sid);
            if (!$svc) {
                continue;
            }
            if ($order !== '') {
                $svc['rhythm'] = $order === 'turnus' ? 'turnus' : '';
            }
            $group = [$ev];
            if (!$ev['allweek'] && $this->isWeek($ev['start'], $sid)) {
                $key = $sid . '|' . $this->weekKey($ev['start']);
                if (isset($done[$key])) {
                    continue;
                }
                $done[$key] = true;
                $group = $groups[$key];
            }
            // von Hand gesetzte Plätze (Woche: aus allen Terminen der Woche) bleiben fest
            $fixed = [];
            foreach ($group as $g) {
                $fixed += $fixedOf[$g['id'] . '|' . $sid] ?? [];
            }
            $planners[$sid] ??= $this->planner($svc, $from, $avail, $ctx, $history, $turns);
            // Person(en), die schon für diese Woche eingeteilt sind, übernehmen – wenn sie können
            $inherit = [];
            $notInherited = false;
            foreach ($weekSlotsOf($ev, $sid, $svc) as $pos => $u) {
                // schon auf einem anderen Platz? Nur, wenn beides zusammen erlaubt ist
                $twice = array_filter(array_keys($fixed + $inherit, $u, true), fn ($q) => $ctx->combine->mode($sid, $q, $sid, $pos) === '');
                if ($pos > count($svc['positions']) || isset($fixed[$pos]) || $twice) {
                    continue;
                }
                $ok = true;
                foreach ($group as $g) {
                    $ok = $ok && $planners[$sid]->canWork($u, $g, $pos);
                }
                if ($ok) {
                    $inherit[$pos] = $u;
                } else {
                    $notInherited = true;
                }
            }
            $r = $planners[$sid]->planEvent($ev, $group, $fixed + $inherit);
            $writes[] = function () use ($group, $sid, $svc, $r, $fixed, $fixedOf): void {
                foreach ($group as $g) {
                    $this->store->setTurn($g['id'], $sid, $r['due']);
                    foreach ($r['assign'] as $pos => $uid) {
                        if (($fixedOf[$g['id'] . '|' . $sid][$pos] ?? null) === $uid) {
                            continue; // von Hand gesetzt, steht noch da
                        }
                        $hand = isset($fixed[$pos]) && $fixed[$pos] === $uid;
                        [$origin, $reason] = isset($r['why'][$pos]) ? $this->why($svc, $r['why'][$pos])
                            : ($hand ? ['hand', 'Wie an einem anderen Termin dieser Woche von Hand gesetzt.'] : ['week', 'War in dieser Woche schon eingeteilt.']);
                        $this->store->setAssignment($g['id'], $sid, $pos, $uid, $hand, $origin, $reason);
                    }
                }
            };
            if ($ev['allweek'] && $r['assign']) {
                // Dienst je Termin: neu eingeteilter Wochen-Eintrag gilt für die übrigen Termine dieser Woche
                $weekSlots[$sid . '|' . $this->weekKey($ev['start'])] = $r['assign'];
            }
            $planned++;
            if ($r['warnings'] || $notInherited) {
                $incomplete++;
            }
        }
        $this->store->atomic(function () use ($writes): void {
            foreach ($writes as $w) {
                $w();
            }
        });
        return ['planned' => $planned, 'kept' => $kept, 'incomplete' => $incomplete, 'manualKept' => $keptManual, 'unpublished' => $unpublished];
    }

    /**
     * Teile der gewählten Dienste im Zeitraum freigeben.
     * @return array<int,int[]> event_id => neu freigegebene service_ids
     */
    public function publish(string $fromDate, string $toDate, array $serviceIds, ?array $onlyEvents = null): array {
        $tz = $this->settings->timezone();
        $from = (new \DateTimeImmutable($fromDate, $tz))->getTimestamp();
        $to = (new \DateTimeImmutable($toDate, $tz))->modify('+1 day')->getTimestamp();
        $out = [];
        $events = $this->store->eventsOverlapping($from, $to);
        $this->store->atomic(function () use ($events, $onlyEvents, $serviceIds, &$out): void {
            foreach ($events as $ev) {
                if ($onlyEvents !== null && !in_array($ev['id'], array_map('intval', $onlyEvents), true)) {
                    continue;
                }
                foreach ($ev['svc'] as $sid => $published) {
                    if (!$published && in_array($sid, $serviceIds, true)) {
                        $this->store->setPublished($ev['id'], $sid, true);
                        $out[$ev['id']][] = $sid;
                    }
                }
            }
        });
        return $out;
    }

    /** Wer passt auf diesen Platz? (für Änderungen und Ersatz) */
    public function candidates(int $eventId, int $sid, int $pos, bool $week = false): array {
        $ev = $this->store->event($eventId);
        $svc = $this->teams->service($sid);
        if (!$ev || !$svc || !array_key_exists($sid, $ev['svc'])) {
            return [];
        }
        $current = $this->store->assignments([$eventId])[$eventId][$sid] ?? [];
        $group = $week ? $this->weekGroup($ev, $sid) : [$ev]; // Wochendienst: nur dieser Termin oder alle Termine der Woche
        $gids = array_column($group, 'id');
        $gFrom = min(array_column($group, 'start'));
        $gTo = max(array_column($group, 'end'));
        $ctx = new PlanContext($this->teams->combine());
        // andere Dienste, die sich zeitlich überschneiden (auch andere Dienste desselben Termins)
        $near = $this->store->events($gFrom - 86400, $gTo + 86400);
        $na = $this->store->assignments(array_column($near, 'id'));
        foreach ($near as $o) {
            if ($o['cancelled']) {
                continue;
            }
            foreach ($na[$o['id']] ?? [] as $osid => $a) {
                if (!(in_array($o['id'], $gids, true) && $osid === $sid)) {
                    $ctx->addBusy($o['start'], $o['end'], $a, $o['allweek'], $o['id'], (int)$osid);
                }
            }
        }
        $history = $this->store->history($ev['start'] + 120 * 86400, $ev['start'] - self::HISTORY_DAYS * 86400);
        foreach ($history as $r) {
            if (!in_array((int)$r['event_id'], $gids, true)) {
                $ctx->record((string)$r['uid'], (int)$r['start_ts'], !empty($r['allweek']), (int)$r['service_id']);
            }
        }
        $avail = $this->availability(TeamService::uids($this->teams->members($sid)), $gFrom, $gTo);
        $turns = $this->store->turns($gTo, $ev['start'] - self::HISTORY_DAYS * 86400);
        $planner = $this->planner($svc, $ev['start'], $avail, $ctx,
            array_values(array_filter($history, fn ($r) => !in_array((int)$r['event_id'], $gids, true) && (int)$r['start_ts'] < $ev['start'])),
            array_values(array_filter($turns, fn ($r) => !in_array((int)$r['event_id'], $gids, true))), $this->teams->usableMembers($sid));
        $own = array_values(array_unique(array_column(array_filter($turns, fn ($r) => (int)$r['event_id'] === $eventId && (int)$r['service_id'] === $sid), 'uid')));
        $members = $this->teams->members($sid);
        $list = $planner->candidates($ev, $pos, $current, $this->name(), $group, $own ?: null);
        foreach ($list as &$c) {
            $c['name'] = $members[$c['uid']]['name'] ?? $c['uid'];
            $c['experienced'] = $members[$c['uid']]['experienced'] ?? false;
            $c['reserve'] = ($members[$c['uid']]['reserve'] ?? null) !== null;
            $c['onlyReserve'] = $c['reserve'] && !$members[$c['uid']]['active'];
            unset($c['score']);
        }
        unset($c);
        // „nur Reserve“ hinter die regulären Mitglieder, die können
        usort($list, fn ($a, $b) => [$a['available'] && !$a['violations'] ? 0 : 1, $a['onlyReserve'] ? 1 : 0] <=> [$b['available'] && !$b['violations'] ? 0 : 1, $b['onlyReserve'] ? 1 : 0]);
        return $list;
    }

    /** Anzahl Dienste je Person und Dienst im Zeitraum (nur nicht abgesagte Termine). */
    public function stats(int $from, int $to, array $serviceIds): array {
        $rows = $this->store->history($to, $from);
        $out = [];
        foreach ($serviceIds as $sid) {
            $svc = $this->teams->service($sid);
            if (!$svc) {
                continue;
            }
            $list = [];
            foreach ($this->teams->members($sid) as $uid => $m) {
                $list[$uid] = ['uid' => (string)$uid, 'total' => 0, 'pos' => array_fill(1, count($svc['positions']), 0), 'last' => null, 'next' => null];
            }
            foreach ($rows as $r) {
                if ((int)$r['service_id'] !== $sid || !isset($list[$r['uid']])) {
                    continue;
                }
                $u = $r['uid'];
                $list[$u]['total']++;
                $p = (int)$r['position'];
                $list[$u]['pos'][$p] = ($list[$u]['pos'][$p] ?? 0) + 1;
                $ts = (int)$r['start_ts'];
                if ($ts < time()) {
                    $list[$u]['last'] = max((int)$list[$u]['last'], $ts); // letzter vergangener Dienst
                } elseif ($list[$u]['next'] === null || $ts < $list[$u]['next']) {
                    $list[$u]['next'] = $ts; // nächster Dienst
                }
            }
            foreach ($list as &$l) {
                $l['pos'] = array_values($l['pos']);
            }
            $out[$sid] = array_values($list);
        }
        return $out;
    }
}
