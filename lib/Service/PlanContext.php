<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** Gemeinsamer Stand aller Dienste während einer Planung (Überschneidungen, Mindestabstand). */
class PlanContext {
    public readonly Combine $combine;

    /** @param ?Combine $combine was eine Person am selben Termin zusammen übernehmen darf */
    public function __construct(?Combine $combine = null) {
        $this->combine = $combine ?? new Combine();
    }

    /** @var array<int,array{start:int,end:int,slots:array<int,string>,week:bool,event:int,sid:int}> belegte Zeiten (alle Dienste) */
    public array $busy = [];
    /** @var array<string,int[]> uid => Dienstbeginne in allen Diensten */
    public array $starts = [];

    /** @var array<string,array<int,array<int,bool>>> uid => Dienst => Wochen mit Dienst (Belastung über alle Dienste) */
    private array $weeks = [];

    /** @param bool $week Wochen-Einträge (Mo–So) zählen nicht für den Mindestabstand @param int $sid Dienst */
    public function record(string $uid, int $start, bool $week = false, int $sid = 0): void {
        $this->weeks[$uid][$sid][intdiv($start - 345600, 604800)] = true; // Wochen ab Montag; auf die Stunde genau kommt es hier nicht an
        if ($week) {
            return;
        }
        $this->starts[$uid][] = $start;
    }

    /** In wie vielen Wochen hatte die Person andere Dienste als $sid? (je Dienst gezählt) */
    public function load(string $uid, int $sid): int {
        $n = 0;
        foreach ($this->weeks[$uid] ?? [] as $s => $w) {
            $n += $s === $sid ? 0 : count($w);
        }
        return $n;
    }

    /** Hat die Person (in irgendeinem Dienst) innerhalb von $days Tagen vor oder nach $start Dienst? */
    public function tooClose(string $uid, int $start, int $days): bool {
        if ($days <= 0) {
            return false;
        }
        foreach ($this->starts[$uid] ?? [] as $s) {
            if ($s !== $start && abs($start - $s) < $days * 86400) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int,string> $slots Platz => uid
     * @param bool $week Wochen-Eintrag (Mo–So ohne Uhrzeit) – überschneidet sich nie mit Terminen
     */
    public function addBusy(int $start, int $end, array $slots, bool $week = false, int $event = 0, int $sid = 0): void {
        if ($slots) {
            $this->busy[] = ['start' => $start, 'end' => $end, 'slots' => $slots, 'week' => $week, 'event' => $event, 'sid' => $sid];
        }
    }

    /** Hat die Person an diesem Termin schon einen anderen Platz, der sich mit diesem verträgt? '' | 'need' | 'together' */
    public function servesAt(string $uid, int $event, int $sid, int $pos): string {
        $out = '';
        foreach ($this->combine->isEmpty() ? [] : $this->busy as $o) {
            if ($o['event'] !== $event) {
                continue;
            }
            foreach (array_keys($o['slots'], $uid, true) as $p) {
                $m = $this->combine->mode($o['sid'], $p, $sid, $pos);
                if ($m === 'together') {
                    return $m;
                }
                $out = $m ?: $out;
            }
        }
        return $out;
    }

    /** @param ?int $pos Platz, um den es geht: erlaubte Kombinationen am selben Termin zählen dann nicht (null = jede Überschneidung zählt) */
    public function overlaps(string $uid, int $start, int $end, bool $week = false, int $event = 0, int $sid = 0, ?int $pos = null): bool {
        if ($week) {
            return false;
        }
        foreach ($this->busy as $o) {
            if (!empty($o['week']) || $o['start'] >= $end || $o['end'] <= $start) {
                continue;
            }
            foreach (array_keys($o['slots'], $uid, true) as $p) {
                if ($pos === null || !$event || $o['event'] !== $event || $this->combine->mode($o['sid'], $p, $sid, $pos) === '') {
                    return true;
                }
            }
        }
        return false;
    }
}
