<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\Dienstplan\Db\Store;
use OCP\IConfig;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Sabre\DAV\PropPatch;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Anbindung an die Nextcloud-Kalender (CalDAV):
 * - belegte Termine der Personen lesen (nur Zeiten, keine Inhalte nach außen)
 * - eigene Dienste (aller Dienste) in einen Kalender „Dienstplan“ je Person schreiben
 * - je Dienst ein Teamkalender (gehört einem Verantwortlichen, mit den Mitgliedern geteilt)
 */
class CalendarService {
    public const URI_PERSONAL = 'dienstplan';
    public const URI_TEAM = 'dienstplan-team-';
    public const URI_ALL = 'dienstplan-alle';
    public const UID_PREFIX = 'dienstplan-';
    /** true, während die App selbst in Kalender schreibt – die Kalender-Ereignisse dazu werden nicht als Änderung übernommen */
    public static bool $writing = false;
    /** Kalender/Einträge, die nie als „belegt“ zählen (inkl. der Vorgänger-App) */
    private const SKIP_PREFIXES = ['dienstplan', 'tontechnikplan'];

    public function __construct(
        private CalDavBackend $backend,
        private IConfig $config,
        private Settings $settings,
        private TeamService $teams,
        private Store $store,
        private IFactory $l10nFactory,
        private LoggerInterface $logger,
        private CastService $cast,
    ) {
    }

    private static function skipped(string $s): bool {
        foreach (self::SKIP_PREFIXES as $p) {
            if (str_starts_with($s, $p)) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- Lesen

    /** @return array<int,array{id:int,name:string,own:bool,color:?string,default:bool}> */
    public function calendarsOf(string $uid): array {
        if (Settings::isExternal($uid) || $uid === '') {
            return []; // Person ohne Konto (Dienstplan-Zugang) hat keinen Nextcloud-Kalender
        }
        $out = [];
        foreach ($this->backend->getCalendarsForUser('principals/users/' . $uid) as $c) {
            if ($c['uri'] === 'contact_birthdays' || self::skipped((string)$c['uri']) || !empty($c['{http://nextcloud.com/ns}deleted-at'])) {
                continue;
            }
            $comps = $c['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'] ?? null;
            if ($comps && method_exists($comps, 'getValue') && !in_array('VEVENT', $comps->getValue(), true)) {
                continue; // reine Aufgabenlisten
            }
            $owner = $c['{http://owncloud.org/ns}owner-principal'] ?? $c['principaluri'];
            $own = $owner === 'principals/users/' . $uid;
            $out[] = [
                'id' => (int)$c['id'],
                'name' => (string)($c['{DAV:}displayname'] ?? $c['uri']) . ($own ? '' : ' (geteilt)'),
                'own' => $own,
                'color' => $c['{http://apple.com/ns/ical/}calendar-color'] ?? null,
                'default' => $own,
            ];
        }
        return $out;
    }

    public function prefs(string $uid): array {
        $ids = json_decode($this->config->getUserValue($uid, Settings::APP, 'cal_ids', 'null'), true);
        return [
            'read' => $this->config->getUserValue($uid, Settings::APP, 'cal_read', '1') === '1',
            'write' => $this->config->getUserValue($uid, Settings::APP, 'cal_write', '1') === '1',
            'ids' => is_array($ids) ? array_map('intval', $ids) : null,
        ];
    }

    public function savePrefs(string $uid, bool $read, bool $write, ?array $ids): void {
        $this->config->setUserValue($uid, Settings::APP, 'cal_read', $read ? '1' : '0');
        $this->config->setUserValue($uid, Settings::APP, 'cal_write', $write ? '1' : '0');
        $this->config->setUserValue($uid, Settings::APP, 'cal_ids', json_encode($ids === null ? null : array_values(array_map('intval', $ids))));
    }

    /** Kalender, deren Termine für diese Person als „belegt“ zählen. */
    private function readCalendarIds(string $uid): array {
        $p = $this->prefs($uid);
        if (!$p['read']) {
            return [];
        }
        $cals = $this->calendarsOf($uid);
        if ($p['ids'] === null) {
            return array_column(array_filter($cals, fn ($c) => $c['default']), 'id');
        }
        $valid = array_column($cals, 'id');
        return array_values(array_intersect($p['ids'], $valid));
    }

    /**
     * Belegte Zeiten je Person im Zeitraum.
     * @param string[] $uids
     * @return array<string, array<int,array{0:int,1:int}>>
     */
    public function busy(array $uids, int $from, int $to): array {
        $out = [];
        $tz = $this->settings->timezone();
        $start = (new \DateTime('@' . $from));
        $end = (new \DateTime('@' . $to));
        foreach ($uids as $uid) {
            $out[$uid] = [];
            if (Settings::isExternal($uid)) {
                continue; // Person ohne Konto hat keinen Nextcloud-Kalender
            }
            try {
                foreach ($this->readCalendarIds($uid) as $calId) {
                    $filter = [
                        'name' => 'VCALENDAR',
                        'comp-filters' => [[
                            'name' => 'VEVENT', 'comp-filters' => [], 'prop-filters' => [], 'is-not-defined' => false,
                            'time-range' => ['start' => clone $start, 'end' => clone $end],
                        ]],
                        'prop-filters' => [], 'is-not-defined' => false, 'time-range' => null,
                    ];
                    foreach ($this->backend->calendarQuery($calId, $filter) as $objUri) {
                        $obj = $this->backend->getCalendarObject($calId, $objUri);
                        if (!$obj) {
                            continue;
                        }
                        foreach ($this->intervals((string)$obj['calendardata'], $start, $end, $tz) as $iv) {
                            $out[$uid][] = $iv;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Kalender von ' . $uid . ' konnte nicht gelesen werden: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }
        return $out;
    }

    /** @return array<int,array{0:int,1:int}> */
    private function intervals(string $data, \DateTime $start, \DateTime $end, \DateTimeZone $tz): array {
        $vcal = Reader::read($data, Reader::OPTION_FORGIVING);
        if (!$vcal instanceof VCalendar) {
            return [];
        }
        $first = $vcal->VEVENT ?? null;
        if ($first && self::skipped((string)$first->UID)) {
            return []; // eigene Diensteinträge nie als belegt werten
        }
        $exp = $vcal->expand(clone $start, clone $end, $tz);
        $out = [];
        foreach ($exp->select('VEVENT') as $ev) {
            if (strtoupper((string)($ev->TRANSP ?? '')) === 'TRANSPARENT' || strtoupper((string)($ev->STATUS ?? '')) === 'CANCELLED') {
                continue;
            }
            if (!isset($ev->DTSTART)) {
                continue;
            }
            $s = $ev->DTSTART->getDateTime($tz);
            if (isset($ev->DTEND)) {
                $e = $ev->DTEND->getDateTime($tz);
            } elseif (isset($ev->DURATION)) {
                $e = $s->add($ev->DURATION->getDateInterval());
            } elseif (!$ev->DTSTART->hasTime()) {
                $e = $s->modify('+1 day');
            } else {
                $e = $s;
            }
            if ($e->getTimestamp() > $s->getTimestamp()) {
                $out[] = [$s->getTimestamp(), $e->getTimestamp()];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------- Schreiben

    private function ensureCalendar(string $uid, string $uri, string $name, string $color): int {
        $principal = 'principals/users/' . $uid;
        $cal = $this->backend->getCalendarByUri($principal, $uri);
        if ($cal) {
            if (($cal['{DAV:}displayname'] ?? '') !== $name) {
                // Name nachziehen (z. B. Dienst umbenannt)
                $pp = new PropPatch(['{DAV:}displayname' => $name]);
                $this->backend->updateCalendar((int)$cal['id'], $pp);
                $pp->commit();
            }
            return (int)$cal['id'];
        }
        return (int)$this->backend->createCalendar($principal, $uri, [
            '{DAV:}displayname' => $name,
            '{http://apple.com/ns/ical/}calendar-color' => $color,
            '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new \Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(['VEVENT']),
        ]);
    }

    /** Kalenderinhalt auf den Sollzustand bringen. @param array<string,string> $want uri => ics */
    private function syncObjects(int $calId, array $want): void {
        $was = self::$writing;
        self::$writing = true;
        try {
            $this->syncObjectsInner($calId, $want);
        } finally {
            self::$writing = $was;
        }
    }

    private function syncObjectsInner(int $calId, array $want): void {
        $have = [];
        foreach ($this->backend->getCalendarObjects($calId) as $o) {
            $have[$o['uri']] = trim((string)$o['etag'], '"');
        }
        foreach ($want as $uri => $ics) {
            if (!isset($have[$uri])) {
                $this->backend->createCalendarObject($calId, $uri, $ics);
            } elseif ($have[$uri] !== md5($ics)) {
                $this->backend->updateCalendarObject($calId, $uri, $ics);
            }
        }
        foreach (array_keys($have) as $uri) {
            if (!isset($want[$uri]) && str_starts_with($uri, self::UID_PREFIX)) {
                $this->backend->deleteCalendarObject($calId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
            }
        }
    }

    private function ics(string $uid, int $start, int $end, string $summary, string $description, bool $allDay = false): string {
        $vcal = new VCalendar(['PRODID' => '-//Dienstplan//Nextcloud//DE']);
        $ev = $vcal->add('VEVENT', [
            'UID' => $uid,
            'DTSTAMP' => new \DateTime('@' . $start),
            'SUMMARY' => $summary,
            'DESCRIPTION' => $description,
        ]);
        if ($allDay) {
            // Wochen-Eintrag: ganztägig Mo–So
            $tz = $this->settings->timezone();
            $ev->add('DTSTART', (new \DateTime('@' . $start))->setTimezone($tz)->format('Ymd'), ['VALUE' => 'DATE']);
            $ev->add('DTEND', (new \DateTime('@' . $end))->setTimezone($tz)->format('Ymd'), ['VALUE' => 'DATE']);
            // als „frei“ eintragen: sonst gilt die Person die ganze Woche als beschäftigt (Besprechungsanfragen, Status „In einer Besprechung“)
            $ev->add('TRANSP', 'TRANSPARENT');
        } else {
            $ev->add('DTSTART', new \DateTime('@' . $start));
            $ev->add('DTEND', new \DateTime('@' . $end));
        }
        return $vcal->serialize();
    }

    /** Eintrag löschen, ohne dass das als Änderung aus der Kalender-App zählt. */
    public function deleteObject(int $calId, string $uri): void {
        $was = self::$writing;
        self::$writing = true;
        try {
            if ($this->backend->getCalendarObject($calId, $uri)) {
                $this->backend->deleteCalendarObject($calId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
            }
        } finally {
            self::$writing = $was;
        }
    }

    /**
     * Gehört der Kalender zum Dienstplan? Teamkalender eines Dienstes (beim eingetragenen Besitzer)
     * bzw. der gemeinsame Kalender. @return array{kind:string,sid:?int,owner:string}|null
     */
    public function appCalendar(array $cal): ?array {
        $uri = (string)($cal['uri'] ?? '');
        $owner = str_starts_with((string)($cal['principaluri'] ?? ''), 'principals/users/') ? substr((string)$cal['principaluri'], 17) : '';
        if ($owner === '') {
            return null;
        }
        if ($uri === self::URI_ALL && $owner === $this->settings->sharedAllOwner()) {
            return ['kind' => 'all', 'sid' => null, 'owner' => $owner];
        }
        if (str_starts_with($uri, self::URI_TEAM)) {
            $sid = (int)substr($uri, strlen(self::URI_TEAM));
            $svc = $this->teams->service($sid);
            if ($svc && $svc['sharedOwner'] === $owner) {
                return ['kind' => 'team', 'sid' => $sid, 'owner' => $owner];
            }
        }
        return null;
    }

    /**
     * Verknüpfte Einträge (in der Kalender-App angelegt) statt eigener Einträge der App schreiben:
     * gleicher Inhalt, aber unter Adresse und UID des Original-Eintrags. Fehlt der Termin oder ist er abgesagt, wird der Eintrag entfernt.
     * @param callable $stdUri Termin => Adresse des eigenen Eintrags in diesem Kalender
     */
    private function applyLinks(int $calId, array $want, callable $stdUri, array $eventsById): array {
        foreach ($this->store->links($calId) as $l) {
            $std = $stdUri($l['eventId']);
            $ev = $eventsById[$l['eventId']] ?? null;
            if (!$ev || $ev['cancelled']) {
                if ($ev || !$this->store->event($l['eventId'])) {
                    // Termin im Dienstplan gelöscht oder abgesagt → Eintrag im Kalender auch weg
                    $this->deleteObject($calId, $l['uri']);
                    $this->store->deleteLink($l['id']);
                }
                continue; // außerhalb des abgeglichenen Zeitraums: Eintrag bleibt, wie er ist
            }
            if (isset($want[$std])) {
                $ics = $want[$std];
                unset($want[$std]);
            } else {
                // (noch) nichts freigegeben: Titel, Zeit und Notiz bleiben im Kalender stehen
                $ics = $this->ics($l['uid'], $ev['start'], $ev['end'], $ev['title'], (string)($ev['note'] ?? ''), $ev['allweek']);
            }
            try {
                $vc = Reader::read($ics);
                $vc->VEVENT->UID = $l['uid'];
                $want[$l['uri']] = $vc->serialize();
            } catch (\Throwable $e) {
                $this->logger->warning('Verknüpfter Kalendereintrag nicht geschrieben: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }
        return $want;
    }

    /**
     * Alle Kalender abgleichen (persönliche Dienste + Teamkalender je Dienst).
     * Berücksichtigt freigegebene Teile ab 60 Tagen zurück.
     */
    public function syncAll(array $events, array $assign): void {
        $this->teams->reset();
        $services = $this->teams->services();
        $name = fn ($u) => $this->settings->displayName($u);
        $perUser = [];
        $team = [];
        $allOwner = $this->settings->sharedAllOwner();
        $all = []; // gemeinsamer Kalender: ein Eintrag je Termin mit allen Diensten
        $casts = $this->cast->forEvents(array_column($events, 'id'));
        foreach ($events as $ev) {
            if ($ev['cancelled']) {
                continue; // abgesagt: steht nur noch im Dienstplan, nicht mehr im Kalender
            }
            $serving = $this->cast->line($casts[$ev['id']] ?? []);
            if ($serving !== '') {
                $ev['note'] = $serving . ($ev['note'] ? "\n" . $ev['note'] : '');
            }
            if ($allOwner !== '') {
                $lines = [];
                foreach ($ev['svc'] as $sid => $published) {
                    $svc = $services[$sid] ?? null;
                    if (!$published || !$svc) {
                        continue;
                    }
                    $a = $assign[$ev['id']][$sid] ?? [];
                    $cells = [];
                    $kinds = TeamService::kinds($svc);
                    foreach ($kinds as $k => $slots) {
                        $who = $this->slotNames($a, $slots, $name);
                        $cells[] = count($kinds) > 1 ? $svc['positions'][$k - 1] . ': ' . $who : $who;
                    }
                    $lines[] = $svc['name'] . ' – ' . implode(', ', $cells);
                }
                if ($lines) {
                    $k = self::UID_PREFIX . 'alle-' . $ev['id'];
                    $all[$k . '.ics'] = $this->ics($k, $ev['start'], $ev['end'], $ev['title'],
                        implode("\n", $lines) . ($ev['note'] ? "\n" . $ev['note'] : ''), $ev['allweek']);
                }
            }
            foreach ($ev['svc'] as $sid => $published) {
                $svc = $services[$sid] ?? null;
                if (!$published || !$svc) {
                    continue;
                }
                $a = $assign[$ev['id']][$sid] ?? [];
                $key = self::UID_PREFIX . $ev['id'] . '-' . $sid;
                $posName = fn ($p) => $svc['positions'][$p - 1] ?? ('Platz ' . $p);
                foreach (array_unique($a) as $u) {
                    $others = [];
                    foreach ($a as $op => $ou) {
                        if ($ou !== $u) {
                            $others[] = $name($ou) . (count(TeamService::kinds($svc)) > 1 ? ' (' . $posName($op) . ')' : '');
                        }
                    }
                    // mehrere Plätze im selben Dienst: ein Eintrag, z. B. „Technik · Ton + Aufnahme“
                    $mine = array_keys($a, $u, true);
                    $label = $this->teams->slotLabel($sid, $mine[0]) . implode('', array_map(fn ($p) => ' + ' . $posName($p), array_slice($mine, 1)));
                    $desc = 'Dienst: ' . $label . ($others ? "\nMit: " . implode(', ', $others) : '')
                        . ($ev['note'] ? "\n" . $ev['note'] : '');
                    $perUser[$u][$key . '.ics'] = $this->ics($key . '-' . $u, $ev['start'], $ev['end'],
                        $label . ': ' . $ev['title'], $desc, $ev['allweek']);
                }
                if ($svc['sharedOwner'] !== '') {
                    $lines = [];
                    foreach (TeamService::kinds($svc) as $k => $slots) {
                        $lines[] = $posName($k) . ': ' . $this->slotNames($a, $slots, $name);
                    }
                    $short = implode(' / ', array_map($name, array_values(array_unique($a))));
                    $team[$sid][$key . '.ics'] = $this->ics($key, $ev['start'], $ev['end'],
                        $ev['title'] . ($short !== '' ? ' – ' . $short : ''), implode("\n", $lines) . ($ev['note'] ? "\n" . $ev['note'] : ''), $ev['allweek']);
                }
            }
        }

        $people = array_unique(array_merge(TeamService::uids($this->teams->everyone()), TeamService::uids($perUser)));
        foreach ($people as $uid) {
            if (Settings::isExternal($uid)) {
                continue; // ohne Konto: kein eigener Kalender
            }
            try {
                $p = $this->prefs($uid);
                $principal = 'principals/users/' . $uid;
                if ($p['write']) {
                    $calId = $this->ensureCalendar($uid, self::URI_PERSONAL, 'Dienstplan', '#3b82f6');
                    $this->syncObjects($calId, $perUser[$uid] ?? []);
                } elseif ($cal = $this->backend->getCalendarByUri($principal, self::URI_PERSONAL)) {
                    $this->syncObjects((int)$cal['id'], []);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Dienst-Kalender von ' . $uid . ' nicht abgeglichen: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }

        $eventsById = array_column($events, null, 'id');
        if ($allOwner !== '') {
            try {
                $calId = $this->ensureCalendar($allOwner, self::URI_ALL, 'Dienstplan', '#3b82f6');
                $this->syncObjects($calId, $this->applyLinks($calId, $all, fn ($id) => self::UID_PREFIX . 'alle-' . $id . '.ics', $eventsById));
                $this->shareAll($calId, $allOwner);
            } catch (\Throwable $e) {
                $this->logger->warning('Gemeinsamer Dienstplan-Kalender nicht abgeglichen: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }

        foreach ($services as $sid => $svc) {
            if ($svc['sharedOwner'] === '') {
                continue;
            }
            try {
                $calId = $this->ensureCalendar($svc['sharedOwner'], self::URI_TEAM . $sid, 'Dienstplan – ' . $svc['name'], $svc['color'] ?: '#3b82f6');
                $this->syncObjects($calId, $this->applyLinks($calId, $team[$sid] ?? [], fn ($id) => self::UID_PREFIX . $id . '-' . $sid . '.ics', $eventsById));
                $this->shareWithMembers($svc, $calId);
            } catch (\Throwable $e) {
                $this->logger->warning('Teamkalender „' . $svc['name'] . '“ nicht abgeglichen: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }
    }

    /** Teamkalender lesend mit der Gruppe des Dienstes und den direkt hinzugefügten Mitgliedern teilen. */
    private function shareWithMembers(array $svc, int $calId): void {
        $want = [];
        foreach ($svc['groups'] as $g) {
            $want[] = 'principal:principals/groups/' . rawurlencode($g['gid']);
        }
        foreach ($this->teams->members($svc['id']) as $uid => $m) {
            if (!$m['inGroup'] && empty($m['external']) && (string)$uid !== $svc['sharedOwner']) {
                $want[] = 'principal:principals/users/' . $uid;
            }
        }
        sort($want);
        $have = $svc['sharedWith'];
        sort($have);
        if ($want === $have) {
            return;
        }
        $info = $this->backend->getCalendarById($calId);
        if (!$info) {
            return;
        }
        $calendar = new Calendar($this->backend, $info, $this->l10nFactory->get('dav'), $this->config, $this->logger);
        $add = array_map(fn ($h) => ['href' => $h, 'readOnly' => true], array_values(array_diff($want, $have)));
        $remove = array_values(array_diff($have, $want));
        $this->backend->updateShares($calendar, $add, $remove);
        $this->store->saveService($svc['id'], ['sharedWith' => $want]);
        $this->teams->reset();
    }

    /** Gemeinsamen Kalender lesend mit allen Gruppen und direkt hinzugefügten Mitgliedern aller Dienste teilen. */
    private function shareAll(int $calId, string $owner): void {
        $want = [];
        foreach ($this->teams->services() as $svc) {
            foreach ($svc['groups'] as $g) {
                $want[] = 'principal:principals/groups/' . rawurlencode($g['gid']);
            }
            foreach ($this->teams->members($svc['id']) as $uid => $m) {
                if (!$m['inGroup'] && empty($m['external']) && (string)$uid !== $owner) {
                    $want[] = 'principal:principals/users/' . $uid;
                }
            }
        }
        $want = array_values(array_unique($want));
        sort($want);
        $have = $this->settings->sharedAllWith();
        sort($have);
        if ($want === $have) {
            return;
        }
        $info = $this->backend->getCalendarById($calId);
        if (!$info) {
            return;
        }
        $calendar = new Calendar($this->backend, $info, $this->l10nFactory->get('dav'), $this->config, $this->logger);
        $add = array_map(fn ($h) => ['href' => $h, 'readOnly' => true], array_values(array_diff($want, $have)));
        $this->backend->updateShares($calendar, $add, array_values(array_diff($have, $want)));
        $this->settings->setSharedAllWith($want);
    }

    /** Gemeinsamen Kalender entfernen. */
    public function removeAllCalendar(): void {
        $owner = $this->settings->sharedAllOwner();
        if ($owner !== '') {
            $cal = $this->backend->getCalendarByUri('principals/users/' . $owner, self::URI_ALL);
            if ($cal) {
                $this->backend->deleteCalendar((int)$cal['id'], true);
            }
        }
        $this->settings->setSharedAllOwner('');
    }

    /** Teamkalender eines Dienstes entfernen. */
    public function removeTeamCalendar(array $svc): void {
        if ($svc['sharedOwner'] === '') {
            return;
        }
        $cal = $this->backend->getCalendarByUri('principals/users/' . $svc['sharedOwner'], self::URI_TEAM . $svc['id']);
        if ($cal) {
            $this->backend->deleteCalendar((int)$cal['id'], true);
        }
        $this->store->saveService($svc['id'], ['sharedWith' => [], 'sharedOwner' => '']);
        $this->teams->reset();
    }

    /** Namen auf den Plätzen einer Aufgabe in einer Zeile, z. B. „Anna, Ben, 1 offen“ */
    private function slotNames(array $assign, array $slots, callable $name): string {
        $l = [];
        $open = 0;
        foreach ($slots as $p) {
            if (isset($assign[$p])) {
                $l[] = $name($assign[$p]);
            } else {
                $open++;
            }
        }
        if ($open) {
            $l[] = count($slots) > 1 ? $open . ' offen' : 'offen';
        }
        return implode(', ', $l);
    }
}
