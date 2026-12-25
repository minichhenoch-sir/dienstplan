<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

/** Prüft, ob eine Person laut eingetragener Abwesenheiten zu einem Termin kann. */
class Availability {
    /** @var array<string, array> uid => Abwesenheiten */
    private array $byUid = [];

    /**
     * @param array<string,array<int,array{0:int,1:int}>> $busy belegte Zeiten aus dem Kalender
     */
    /** @param array<string,array<int,array{0:int,1:int,2:string}>> $cast Zeiten, in denen die Person anderweitig dient („Wer dient?“) */
    public function __construct(array $absences, private \DateTimeZone $tz, private array $busy = [], private array $cast = []) {
        foreach ($absences as $a) {
            $this->byUid[$a['uid']][] = $a;
        }
    }

    /** Liefert die Abwesenheit, die den Termin blockiert, oder null. */
    public function blocking(string $uid, int $start, int $end): ?array {
        foreach ($this->cast[$uid] ?? [] as [$s, $e, $why]) {
            if ($s < $end && $e > $start) {
                return ['cast' => $why, 'note' => $why];
            }
        }
        foreach ($this->byUid[$uid] ?? [] as $a) {
            if (self::blocks($a, $start, $end, $this->tz)) {
                return $a;
            }
        }
        foreach ($this->busy[$uid] ?? [] as [$s, $e]) {
            if ($s < $end && $e > $start) {
                return ['calendar' => true, 'note' => 'Termin im Kalender'];
            }
        }
        return null;
    }

    /** Nur eingetragene Abwesenheiten (ohne Kalender) – für Wochen-Einträge. */
    public function blockingAbsence(string $uid, int $start, int $end): ?array {
        foreach ($this->byUid[$uid] ?? [] as $a) {
            if (self::blocks($a, $start, $end, $this->tz)) {
                return $a;
            }
        }
        return null;
    }

    /** Prüfung passend zur Art des Termins (Wochen-Eintrag: nur Abwesenheiten, der Kalender zählt dort nicht). */
    public function blockingFor(string $uid, array $ev): ?array {
        return !empty($ev['allweek']) ? $this->blockingAbsence($uid, $ev['start'], $ev['end']) : $this->blocking($uid, $ev['start'], $ev['end']);
    }

    public static function blocks(array $a, int $start, int $end, \DateTimeZone $tz): bool {
        $s = (new \DateTimeImmutable('@' . $start))->setTimezone($tz);
        $e = (new \DateTimeImmutable('@' . max($start, $end - 1)))->setTimezone($tz);
        // Termin kann über Mitternacht gehen: jeden betroffenen Tag prüfen
        for ($day = $s->setTime(0, 0); $day <= $e; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            if ($date < $a['from'] || ($a['to'] && $date > $a['to'])) {
                continue;
            }
            if ($a['weekdays'] && !in_array((int)$day->format('N'), $a['weekdays'], true)) {
                continue;
            }
            if ($a['interval'] > 1) {
                $anchor = (new \DateTimeImmutable($a['from'], $tz))->modify('monday this week');
                $mon = $day->modify('monday this week');
                $weeks = intdiv((int)round(($mon->getTimestamp() - $anchor->getTimestamp()) / 86400), 7);
                if ($weeks % $a['interval'] !== 0) {
                    continue;
                }
            }
            if (!$a['timeFrom'] || !$a['timeTo']) {
                return true; // ganzer Tag
            }
            // Zeitfenster an diesem Tag (über Mitternacht: bis zum nächsten Tag)
            [$fh, $fm] = array_map('intval', explode(':', $a['timeFrom']));
            [$th, $tm] = array_map('intval', explode(':', $a['timeTo']));
            $wFrom = $day->setTime($fh, $fm);
            $wTo = $day->setTime($th, $tm);
            if ($wTo <= $wFrom) {
                $wTo = $wTo->modify('+1 day');
            }
            if ($start < $wTo->getTimestamp() && $end > $wFrom->getTimestamp()) {
                return true;
            }
        }
        return false;
    }
}
