<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Einträge aus der Nextcloud-Kalender-App übernehmen – nur in den Kalendern des Dienstplans:
 * Teamkalender eines Dienstes (Termin braucht diesen Dienst) und gemeinsamer Kalender (Termin ohne Dienst).
 *
 * - neu angelegt: Termin im Dienstplan anlegen; ein Einzeltermin bleibt als Eintrag stehen und wird verknüpft,
 *   eine Serie wird in einzelne Termine (6 Monate) aufgeteilt und der Serien-Eintrag danach entfernt.
 *   Je nach Einstellung gleich einteilen (Entwurf) bzw. einteilen und freigeben.
 * - verschoben: Zeit im Dienstplan übernehmen
 * - gelöscht oder abgesagt: Termin im Dienstplan absagen, der Eintrag verschwindet aus allen Kalendern
 * Benachrichtigt werden die Eingeteilten auf Knopfdruck im Dienstplan.
 * Gilt für verknüpfte Einträge und für die Einträge, die die App selbst schreibt.
 */
class CalendarImport {
    private const MAX_OCCURRENCES = 100;
    /** bereits behandelte Ereignisse dieses Aufrufs (Nextcloud meldet manches doppelt) */
    private static array $done = [];
    /** Nacharbeiten (Einteilen, Freigeben, Kalender abgleichen) – erst nach Ende der Kalender-Anfrage */
    private static array $later = [];
    private static bool $registered = false;
    /** Testhilfe: Nacharbeiten sofort statt am Ende der Anfrage */
    public static bool $immediate = false;

    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private PlanService $plan,
        private CalendarService $calendar,
        private NotifyService $notify,
        private ChangeService $changes,
        private LoggerInterface $logger,
    ) {
    }

    /** @param string $type created|updated|deleted */
    public function handle(string $type, int $calId, array $cal, array $obj): void {
        if (CalendarService::$writing) {
            return; // eigene Schreibvorgänge der App
        }
        $uri = (string)($obj['uri'] ?? '');
        $key = $type . '|' . $calId . '|' . $uri . '|' . ($obj['etag'] ?? '');
        if ($uri === '' || isset(self::$done[$key])) {
            return;
        }
        self::$done[$key] = true;
        try {
            $this->teams->reset();
            $app = $this->calendar->appCalendar($cal);
            if (!$app) {
                return;
            }
            match ($type) {
                'created' => $this->created($calId, $app, $obj),
                'updated' => $this->updated($calId, $app, $obj),
                'deleted' => $this->deleted($calId, $app, $obj),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->logger->warning('Kalender-Eintrag „' . $uri . '“ nicht übernommen: ' . $e->getMessage(), ['app' => Settings::APP, 'exception' => $e]);
        }
    }

    /** Darf der Besitzer des Kalenders hier Termine anlegen bzw. ändern? */
    private function allowed(array $app): bool {
        return $app['kind'] === 'all' ? $this->settings->isLead($app['owner']) : $this->teams->canManage($app['owner'], (int)$app['sid']);
    }

    /** Termin zu einem Eintrag: verknüpft oder ein von der App geschriebener Eintrag. */
    private function eventIdOf(int $calId, array $app, string $uri): ?int {
        if ($l = $this->store->link($calId, $uri)) {
            return $l['eventId'];
        }
        if ($app['kind'] === 'all' && preg_match('/^' . CalendarService::UID_PREFIX . 'alle-(\d+)\.ics$/', $uri, $m)) {
            return (int)$m[1];
        }
        if ($app['kind'] === 'team' && preg_match('/^' . CalendarService::UID_PREFIX . '(\d+)-(\d+)\.ics$/', $uri, $m) && (int)$m[2] === $app['sid']) {
            return (int)$m[1];
        }
        return null;
    }

    private static function master(string $data): ?VEvent {
        $vc = Reader::read($data);
        foreach ($vc->select('VEVENT') as $ve) {
            if (!isset($ve->{'RECURRENCE-ID'})) {
                return $ve;
            }
        }
        return null;
    }

    /** Beginn/Ende eines VEVENT. Ganztägig: Mo–So genau = Wochen-Eintrag, sonst 0–24 Uhr. */
    private function times(VEvent $ve): ?array {
        if (!isset($ve->DTSTART)) {
            return null;
        }
        $tz = $this->settings->timezone();
        $allDay = !$ve->DTSTART->hasTime();
        $s = \DateTimeImmutable::createFromInterface($ve->DTSTART->getDateTime($tz));
        if (isset($ve->DTEND)) {
            $e = \DateTimeImmutable::createFromInterface($ve->DTEND->getDateTime($tz));
        } elseif (isset($ve->DURATION)) {
            $e = $s->add($ve->DURATION->getDateInterval());
        } else {
            $e = $allDay ? $s->modify('+1 day') : $s->modify('+1 hour');
        }
        if ($allDay) {
            $s = $s->setTimezone($tz)->setTime(0, 0);
            $e = $e->setTimezone($tz)->setTime(0, 0);
            if ($e <= $s) {
                $e = $s->modify('+1 day');
            }
        }
        if ($e <= $s) {
            $e = $s->modify('+1 hour');
        }
        $week = $allDay && (int)$s->format('N') === 1 && $e == $s->modify('+7 days');
        return ['start' => $s->getTimestamp(), 'end' => $e->getTimestamp(), 'allweek' => $week];
    }

    private function newEvent(string $title, ?string $note, array $t, ?int $sid, bool $regular = false): int {
        $id = $this->store->saveEvent(null, [
            'title' => mb_substr($title, 0, 100), 'start_ts' => $t['start'], 'end_ts' => $t['end'],
            'allweek' => $t['allweek'] ? 1 : 0, 'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 500) : null,
        ] + ($regular ? ['special' => 0] : []));
        $this->store->setEventServices($id, $sid ? [$sid] : []);
        return $id;
    }

    private function created(int $calId, array $app, array $obj): void {
        $uri = (string)$obj['uri'];
        if (str_starts_with($uri, CalendarService::UID_PREFIX) || $this->store->link($calId, $uri)) {
            return;
        }
        if (!$this->allowed($app)) {
            $this->logger->info('Kalender-Eintrag nicht übernommen: ' . $app['owner'] . ' darf hier keine Termine anlegen.', ['app' => Settings::APP]);
            return;
        }
        $vc = Reader::read((string)$obj['calendardata']);
        $ve = self::master((string)$obj['calendardata']);
        if (!$ve || strtoupper((string)($ve->STATUS ?? '')) === 'CANCELLED') {
            return;
        }
        $title = trim((string)($ve->SUMMARY ?? '')) ?: 'Termin';
        $note = trim((string)($ve->DESCRIPTION ?? '')) ?: null;
        $sid = $app['sid'];
        $ids = [];
        if (isset($ve->RRULE) || isset($ve->RDATE)) {
            // Serie: in einzelne Termine aufteilen (ab heute, 6 Monate), Serien-Eintrag danach entfernen
            $tz = $this->settings->timezone();
            $exp = $vc->expand(new \DateTime('today', $tz), new \DateTime('+6 months', $tz));
            foreach ($exp->select('VEVENT') as $occ) {
                if (count($ids) >= self::MAX_OCCURRENCES) {
                    break;
                }
                if (strtoupper((string)($occ->STATUS ?? '')) === 'CANCELLED' || !($t = $this->times($occ))) {
                    continue;
                }
                $ids[] = $this->newEvent(trim((string)($occ->SUMMARY ?? '')) ?: $title, $note, $t, $sid, true);
            }
            $owner = $app['owner'];
            $n = count($ids);
            $this->defer(function () use ($calId, $uri, $owner, $title, $n): void {
                $this->calendar->deleteObject($calId, $uri);
                $this->notify->send($owner, 'calimport', 'Serie „' . $title . '“ in den Dienstplan übernommen: ' . $n . ' Termine',
                    'Die Serie steht jetzt als einzelne Termine (die nächsten 6 Monate) im Dienstplan. Im Kalender erscheinen sie wieder, sobald sie freigegeben sind.', 'calimport', '0', false);
            });
        } else {
            $t = $this->times($ve);
            if (!$t) {
                return;
            }
            $id = $this->newEvent($title, $note, $t, $sid);
            $this->store->saveLink($id, $calId, $uri, trim((string)($ve->UID ?? '')) ?: $uri);
            $ids[] = $id;
        }
        if (!$ids) {
            return;
        }
        $mode = $this->settings->calImport();
        $owner = $app['owner'];
        $this->defer(function () use ($ids, $sid, $mode, $owner): void {
            // ganztägig Mo–So: gilt für die Termine dieser Woche
            $week = $this->plan->spreadWeeks();
            $ids = array_values(array_unique(array_merge(...array_map(fn ($i) => $week[$i] ?? [$i], $ids))));
            if ($sid && $mode !== 'create') {
                $evs = array_filter(array_map(fn ($i) => $this->store->event($i), $ids));
                $tz = $this->settings->timezone();
                $day = fn ($ts) => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d');
                $from = $day(min(array_column($evs, 'start')));
                $to = $day(max(array_column($evs, 'start')));
                $this->plan->propose($from, $to, [$sid], true, false, $ids);
                if ($mode === 'publish') {
                    $this->plan->publish($from, $to, [$sid], $ids);
                    $this->remind($owner, $ids, 'freigegeben');
                }
            }
        });
    }

    private function updated(int $calId, array $app, array $obj): void {
        $uri = (string)$obj['uri'];
        $id = $this->eventIdOf($calId, $app, $uri);
        if ($id === null) {
            // nicht verknüpfter Eintrag (z. B. von vor dieser Version) – wie neu behandeln
            $this->created($calId, $app, $obj);
            return;
        }
        $ev = $this->store->event($id);
        if (!$ev || !$this->allowed($app)) {
            return;
        }
        $ve = self::master((string)$obj['calendardata']);
        if (!$ve) {
            return;
        }
        if (strtoupper((string)($ve->STATUS ?? '')) === 'CANCELLED') {
            if (!$ev['cancelled']) {
                $this->cancel($ev, $app['owner']);
            }
            return;
        }
        $t = $this->times($ve);
        // ein vorhandener Termin wird nicht zum Wochen-Eintrag
        if (!$t || ($t['allweek'] && !$ev['allweek']) || ($t['start'] === $ev['start'] && $t['end'] === $ev['end'] && $t['allweek'] === $ev['allweek'])) {
            $this->defer(fn () => null); // nur Inhalt geändert: beim Abgleich wieder auf den Stand der App bringen
            return;
        }
        $this->store->saveEvent($id, ['start_ts' => $t['start'], 'end_ts' => $t['end'], 'allweek' => $t['allweek'] ? 1 : 0]);
        $owner = $app['owner'];
        $this->defer(fn () => $this->remind($owner, [$id], 'verschoben'));
    }

    private function deleted(int $calId, array $app, array $obj): void {
        $uri = (string)$obj['uri'];
        $id = $this->eventIdOf($calId, $app, $uri);
        if ($id === null) {
            return;
        }
        if ($l = $this->store->link($calId, $uri)) {
            $this->store->deleteLink($l['id']); // Eintrag ist weg
        }
        $ev = $this->store->event($id);
        if ($ev && !$ev['cancelled'] && $this->allowed($app)) {
            $this->cancel($ev, $app['owner']);
        } else {
            $this->defer(fn () => null);
        }
    }

    private function cancel(array $ev, string $owner): void {
        $this->store->saveEvent($ev['id'], ['cancelled' => 1]);
        $this->store->voidSwaps($ev['id'], $owner);
        $id = $ev['id'];
        $this->defer(fn () => $this->remind($owner, [$id], 'abgesagt'));
    }

    /**
     * Im Kalender geändert: Die Eingeteilten erfahren es erst auf Knopfdruck im Dienstplan –
     * daran erinnert den Besitzer eine Nextcloud-Benachrichtigung (ohne Mail).
     */
    private function remind(string $owner, array $ids, string $what): void {
        $this->changes->settle($owner, $ids);
        $n = $this->changes->count($ids);
        if ($n) {
            $this->notify->send($owner, 'calimport', 'Termin im Kalender ' . $what . ': ' . $n . ($n === 1 ? ' Person weiß' : ' Personen wissen') . ' noch nichts davon.',
                'Im Dienstplan oben auf „Ansehen und senden“ tippen.', 'calimport', '0', false);
        }
    }

    /** Nacharbeit vormerken; am Ende der Anfrage einmal ausführen und danach die Kalender abgleichen. */
    private function defer(callable $fn): void {
        self::$later[] = $fn;
        if (self::$immediate) {
            $this->runLater();
            return;
        }
        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function(fn () => $this->runLater());
        }
    }

    public function runLater(): void {
        $jobs = self::$later;
        self::$later = [];
        self::$registered = false;
        if (!$jobs) {
            return;
        }
        foreach ($jobs as $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $this->logger->warning('Übernahme aus dem Kalender: ' . $e->getMessage(), ['app' => Settings::APP, 'exception' => $e]);
            }
        }
        try {
            $this->teams->reset();
            $this->plan->syncCalendars();
        } catch (\Throwable $e) {
            $this->logger->warning('Kalender-Abgleich nach Übernahme: ' . $e->getMessage(), ['app' => Settings::APP]);
        }
    }
}
