<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** Gemeinsamer Stand aller Dienste während einer Planung (Überschneidungen, Mindestabstand). */
class PlanContext {
    /** @param array<string,bool> $combine Dienste, die eine Person am selben Termin zusammen übernehmen darf („1|2“, kleinere Nummer zuerst) */
    public function __construct(private array $combine = []) {
    }

    /** @var array<int,array{start:int,end:int,uids:string[]}> belegte Zeiten (alle Dienste) */
    public array $busy = [];
    /** @var array<string,int[]> uid => Dienstbeginne in allen Diensten */
    public array $starts = [];

    /** @param bool $week Wochen-Einträge (Mo–So) zählen nicht für den Mindestabstand */
    public function record(string $uid, int $start, bool $week = false): void {
        if ($week) {
            return;
        }
        $this->starts[$uid][] = $start;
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

    /** @param bool $week Wochen-Eintrag (Mo–So ohne Uhrzeit) – überschneidet sich nie mit Terminen */
    public function addBusy(int $start, int $end, array $uids, bool $week = false, int $event = 0, int $sid = 0): void {
        if ($uids) {
            $this->busy[] = ['start' => $start, 'end' => $end, 'uids' => array_values($uids), 'week' => $week, 'event' => $event, 'sid' => $sid];
        }
    }

    private function together(array $o, int $event, int $sid): bool {
        return $event && $o['event'] === $event && isset($this->combine[min($o['sid'], $sid) . '|' . max($o['sid'], $sid)]);
    }

    /** Hat die Person an diesem Termin schon einen anderen Dienst (der sich mit diesem verträgt)? */
    public function servesAt(string $uid, int $event): bool {
        foreach ($this->combine ? $this->busy : [] as $o) {
            if ($o['event'] === $event && in_array($uid, $o['uids'], true)) {
                return true;
            }
        }
        return false;
    }

    public function overlaps(string $uid, int $start, int $end, bool $week = false, int $event = 0, int $sid = 0): bool {
        foreach ($this->busy as $o) {
            if ($week || !empty($o['week'])) {
                continue;
            }
            if ($o['start'] < $end && $o['end'] > $start && in_array($uid, $o['uids'], true) && !$this->together($o, $event, $sid)) {
                return true;
            }
        }
        return false;
    }
}
