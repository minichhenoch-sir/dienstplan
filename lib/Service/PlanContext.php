<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** Gemeinsamer Stand aller Dienste während einer Planung (Überschneidungen, Mindestabstand). */
class PlanContext {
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
    public function addBusy(int $start, int $end, array $uids, bool $week = false): void {
        if ($uids) {
            $this->busy[] = ['start' => $start, 'end' => $end, 'uids' => array_values($uids), 'week' => $week];
        }
    }

    public function overlaps(string $uid, int $start, int $end, bool $week = false): bool {
        foreach ($this->busy as $o) {
            if ($week || !empty($o['week'])) {
                continue;
            }
            if ($o['start'] < $end && $o['end'] > $start && in_array($uid, $o['uids'], true)) {
                return true;
            }
        }
        return false;
    }
}
