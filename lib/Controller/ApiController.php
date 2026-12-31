<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Controller;

use OCA\Dienstplan\AppInfo\Application;
use OCA\Dienstplan\Db\Store;
use OCA\Dienstplan\Service\AccessService;
use OCA\Dienstplan\Service\CalendarService;
use OCA\Dienstplan\Service\CastService;
use OCA\Dienstplan\Service\ChangeService;
use OCA\Dienstplan\Service\Combine;
use OCA\Dienstplan\Service\HolidayService;
use OCA\Dienstplan\Service\NotifyService;
use OCA\Dienstplan\Service\PlanService;
use OCA\Dienstplan\Service\PushService;
use OCA\Dienstplan\Service\Settings;
use OCA\Dienstplan\Service\SmsService;
use OCA\Dienstplan\Service\SwapService;
use OCA\Dienstplan\Service\TeamService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ApiController extends Controller {
    private string $uid;

    public function __construct(
        IRequest $request,
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private PlanService $plan,
        private CalendarService $calendar,
        private SwapService $swaps,
        private NotifyService $notify,
        private LoggerInterface $logger,
        private IAppManager $appManager,
        private HolidayService $holidays,
        private SmsService $sms,
        private AccessService $access,
        private PushService $push,
        private \OCP\IURLGenerator $url,
        private CastService $cast,
        private ChangeService $changes,
        private \OCP\IConfig $config,
        private \OCA\Dienstplan\Service\RebalanceService $rebalance,
        private \OCA\Dienstplan\Service\ConflictService $conflicts,
    ) {
        parent::__construct(Application::APP_ID, $request);
        // Nextcloud-Konto oder Dienstplan-Zugang (Person ohne Konto)
        $this->uid = $access->uid();
    }

    /** Für Schnittstellen, die auch der Dienstplan-Zugang nutzt (#[PublicPage]): ohne Anmeldung 401. */
    private function guest(): ?JSONResponse {
        return $this->uid === '' ? new JSONResponse(['error' => 'Bitte anmelden.'], Http::STATUS_UNAUTHORIZED) : null;
    }

    // ------------------------------------------------------------ Hilfen

    private function lead(): bool {
        return $this->uid !== '' && $this->settings->isLead($this->uid);
    }

    /** Verantwortlich für irgendeinen Dienst (oder gesamtverantwortlich). */
    private function anyManager(): bool {
        return $this->lead() || $this->teams->managedServices($this->uid) !== [];
    }

    private function canService(int $sid): bool {
        return $this->uid !== '' && $this->teams->service($sid) !== null && $this->teams->canManage($this->uid, $sid);
    }

    /** Kalender nach Änderungen abgleichen – Fehler dürfen die Aktion nicht scheitern lassen. */
    private function sync(): void {
        try {
            $this->teams->reset();
            $this->plan->syncCalendars();
        } catch (\Throwable $e) {
            $this->logger->error('Kalenderabgleich fehlgeschlagen: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
        }
    }

    private function forbidden(string $msg = 'Dafür fehlt die Berechtigung.'): JSONResponse {
        return new JSONResponse(['error' => $msg], Http::STATUS_FORBIDDEN);
    }

    private function bad(string $msg): JSONResponse {
        return new JSONResponse(['error' => $msg], Http::STATUS_BAD_REQUEST);
    }

    private static function date($d): ?string {
        return (is_string($d) && $d !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $d : null;
    }

    private static function time($t): ?string {
        return (is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) ? $t : null;
    }

    private static function color($c): ?string {
        return (is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c)) ? strtolower($c) : null;
    }

    private static function bool($v): bool {
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

    private function body(): array {
        $p = $this->request->getParams();
        unset($p['_route']);
        return $p;
    }

    /** Gültige Dienst-IDs aus einer Liste. @return int[] */
    private function serviceIds($list): array {
        $valid = array_keys($this->teams->services());
        return array_values(array_unique(array_filter(array_map('intval', is_array($list) ? $list : []), fn ($s) => in_array($s, $valid, true))));
    }

    private function range(string $from, string $to): ?array {
        $f = self::date($from);
        $t = self::date($to);
        return ($f && $t && $t >= $f) ? [$f, $t] : null;
    }

    // ------------------------------------------------------------ Zustand

    #[NoAdminRequired]
    #[PublicPage]
    public function state(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $this->teams->reset();
        $lead = $this->lead();
        $services = [];
        foreach ($this->teams->services() as $sid => $s) {
            $can = $this->teams->canManage($this->uid, $sid);
            $members = [];
            foreach ($this->teams->members($sid) as $m) {
                $members[] = $can ? $m : ['uid' => $m['uid'], 'name' => $m['name'], 'active' => $m['active']];
            }
            $services[] = [
                'id' => $sid, 'name' => $s['name'], 'color' => $s['color'], 'positions' => $s['positions'], 'kind' => $s['kind'],
                'groups' => $s['groups'],
                'managers' => array_map(fn ($u) => ['uid' => $u, 'name' => $this->settings->displayName($u)], $s['managers']),
                'newbieRule' => $s['newbieRule'], 'minGapDays' => $s['minGapDays'], 'rules' => $s['rules'],
                'sharedCalendar' => $s['sharedOwner'] !== '',
                'period' => $s['period'],
                'fixedPositions' => $s['fixedPositions'],
                'posColors' => $s['posColors'], 'posPrio' => $s['posPrio'], 'priority' => $s['priority'],
                'rhythm' => $s['rhythm'], 'rhythmWeeks' => $s['rhythmWeeks'],
                'sharedOwner' => $s['sharedOwner'] === '' ? null : $this->settings->displayName($s['sharedOwner']),
                'canManage' => $can,
                'isMember' => $this->teams->isMember($this->uid, $sid),
                'members' => $members,
                'pairs' => $can ? $this->store->pairs($sid) : [],
                'teams' => $can ? $this->store->teams($sid) : [],
            ];
        }
        $data = [
            'me' => $this->uid,
            'meName' => $this->settings->displayName($this->uid),
            'isAdmin' => $this->settings->isAdmin($this->uid),
            'isLead' => $lead,
            'isManager' => $this->anyManager(),
            'myServices' => $this->teams->servicesOf($this->uid),
            'services' => $services,
            'people' => $this->teams->everyone(),
            'timezone' => $this->settings->timezone()->getName(),
            'leads' => array_map(fn ($u) => ['uid' => $u, 'name' => $this->settings->displayName($u)], $this->settings->leads()),
            'sharedAll' => $this->settings->sharedAllOwner() === '' ? null : $this->settings->displayName($this->settings->sharedAllOwner()),
            'calImport' => $this->settings->calImport(),
            'smsEnabled' => $this->sms->enabled(),
            // Dienstplan-Zugang (Person ohne Konto): keine Nextcloud-Funktionen (Kalender, Nextcloud-Benachrichtigungen)
            'external' => Settings::isExternal($this->uid),
            'accessUrl' => $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.app'),
            'push' => ['available' => PushService::available(), 'key' => PushService::available() ? $this->push->publicKey() : ''],
        ];
        $manager = $this->anyManager();
        $editable = $this->cast->editable($this->uid);
        $data['castGroups'] = array_values(array_map(fn ($g) => $lead ? $g : ['id' => $g['id'], 'name' => $g['name'], 'color' => $g['color'], 'leaders' => $manager || $editable === null || in_array($g['id'], $editable, true) ? $g['leaders'] : []], $this->cast->groups()));
        // Wer darf eintragen, wer dient? 'all' = alle Gruppen, 'own' = nur die eigenen
        $data['castEdit'] = ['mode' => $editable === null ? 'all' : ($editable ? 'own' : ''), 'groups' => $editable ?? []];
        if ($lead) {
            $data['castEditors'] = $this->settings->castEditors();
            $data['castPrint'] = (object)$this->settings->castPrint();
            $data['combine'] = $this->teams->combine()->rules();
            foreach ($data['castEditors']['people'] as $u) {
                $data['people'][$u] ??= $this->settings->displayName($u);
            }
        }
        foreach ($data['castGroups'] as $g) {
            foreach (array_merge($g['leaders'], $g['members'] ?? []) as $u) {
                $data['people'][$u] ??= $this->settings->displayName($u);
            }
        }
        if ($lead) {
            $data['groups'] = $this->settings->groupList();
        }
        if ($data['isAdmin']) {
            $data['smsConfig'] = $this->sms->adminConfig();
        }
        return new JSONResponse($data);
    }

    /**
     * Alles für die Oberfläche in einem Abruf – wird im Browser für den Offline-Betrieb gespeichert.
     * Zeitraum: 1 Monat zurück, 6 Monate voraus.
     */
    #[NoAdminRequired]
    #[PublicPage]
    public function bundle(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $tz = $this->settings->timezone();
        $from = (new \DateTimeImmutable('first day of this month', $tz))->setTime(0, 0)->modify('-1 month');
        $to = (new \DateTimeImmutable('today', $tz))->modify('+6 months +1 day');
        if ($this->lead()) {
            // fehlende Termine regelmäßiger Termine für die nächsten 6 Monate ergänzen (mitwandernd)
            $this->plan->generateSeries((new \DateTimeImmutable('today', $tz))->format('Y-m-d'), (new \DateTimeImmutable('today', $tz))->modify('+6 months')->format('Y-m-d'));
        }
        $state = $this->state()->getData();
        $events = $this->plan->eventsFor($this->uid, $from->getTimestamp(), $to->getTimestamp());
        $names = $state['people'];
        foreach ($events as $e) {
            foreach ($e['parts'] as $p) {
                foreach ((array)$p['assign'] as $u) {
                    $names[$u] ??= $this->settings->displayName($u);
                }
            }
            foreach ($e['cast'] as $c) {
                foreach ($c['uids'] as $u) {
                    $names[$u] ??= $this->settings->displayName($u);
                }
            }
        }
        $state['people'] = $names;
        $managed = $this->teams->managedServices($this->uid);
        $data = [
            'state' => $state,
            'range' => ['from' => $from->format('Y-m-d'), 'to' => $to->modify('-1 day')->format('Y-m-d')],
            'events' => $events,
            'swaps' => $this->swaps->overview($this->uid),
            'absences' => $this->absences()->getData()['absences'],
            'myCalendar' => ['prefs' => $this->calendar->prefs($this->uid), 'calendars' => $this->calendar->calendarsOf($this->uid)],
            'notify' => $this->notify->prefs($this->uid),
            'stats' => $managed ? $this->plan->stats($from->modify('-11 months')->getTimestamp(), $to->getTimestamp(), $managed) : (object)[],
            'series' => $this->store->series(),
            // Änderungen, von denen die Eingeteilten noch nichts wissen (nur für Verantwortliche)
            'pending' => $managed ? $this->changes->pending($this->uid) : [],
            'holidays' => $this->holidays->forUser($this->uid, (int)date('Y') - 1, (int)date('Y') + 2),
            'holidayPrefs' => $this->holidays->prefs($this->uid),
            'saved' => time(),
            'version' => $this->appManager->getAppVersion(Application::APP_ID),
        ];
        return new JSONResponse($data);
    }

    /** Gesamtverantwortliche festlegen (nur Nextcloud-Admins). */
    #[NoAdminRequired]
    public function saveSettings(): JSONResponse {
        if (!$this->settings->isAdmin($this->uid)) {
            return $this->forbidden('Nur Nextcloud-Admins legen die Gesamtverantwortlichen fest.');
        }
        $b = $this->body();
        if (isset($b['leads']) && is_array($b['leads'])) {
            $this->settings->saveLeads($b['leads']);
        }
        if (array_key_exists('holidayState', $b)) {
            $this->holidays->saveDefault((string)$b['holidayState']);
        }
        return $this->state();
    }

    /** Was mit Terminen passiert, die in der Kalender-App angelegt werden (create|draft|publish) – Gesamtverantwortliche. */
    #[NoAdminRequired]
    public function saveCalImport(string $mode = 'create'): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $this->settings->setCalImport($mode);
        return $this->state();
    }

    /**
     * Gemeinsamer Kalender (ein Eintrag je Termin, alle Dienste) ein/aus – Gesamtverantwortliche.
     * Auf Wunsch werden dabei die Teamkalender der einzelnen Dienste abgeschaltet (sonst steht ein Termin mehrfach im Kalender).
     */
    #[NoAdminRequired]
    public function saveSharedCalendar(bool $on = false, bool $teamOff = false): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        try {
            if ($on && $this->settings->sharedAllOwner() === '') {
                $this->settings->setSharedAllOwner($this->uid);
            } elseif (!$on && $this->settings->sharedAllOwner() !== '') {
                $this->calendar->removeAllCalendar();
            }
            if ($teamOff) {
                foreach ($this->teams->services() as $svc) {
                    $this->calendar->removeTeamCalendar($svc);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Gemeinsamer Kalender: ' . $e->getMessage(), ['app' => Application::APP_ID]);
        }
        $this->sync();
        return $this->state();
    }

    // ------------------------------------------------------------ Dienste

    #[NoAdminRequired]
    public function saveService(): JSONResponse {
        $b = $this->body();
        $id = isset($b['id']) && (int)$b['id'] > 0 ? (int)$b['id'] : null;
        $old = $id ? $this->teams->service($id) : null;
        if ($id && !$old) {
            return new JSONResponse(['error' => 'Dienst nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        if ($id ? !$this->canService($id) : !$this->lead()) {
            return $this->forbidden($id ? 'Nur Verantwortliche dieses Dienstes.' : 'Dienste legen nur Gesamtverantwortliche an.');
        }
        $lead = $this->lead();
        $d = [];
        if (array_key_exists('name', $b) && $lead) {
            $d['name'] = mb_substr(trim((string)$b['name']), 0, 100);
            if ($d['name'] === '') {
                return $this->bad('Bitte einen Namen angeben.');
            }
        } elseif (!$id) {
            return $this->bad('Bitte einen Namen angeben.');
        }
        if (array_key_exists('color', $b)) {
            $d['color'] = self::color($b['color']);
        }
        if (isset($b['positions']) && is_array($b['positions'])) {
            $pos = array_values(array_filter(array_map(fn ($p) => mb_substr(trim((string)$p), 0, 60), $b['positions']), fn ($p) => $p !== ''));
            if (!$pos || count(array_unique(Store::kinds($pos))) > 8) {
                return $this->bad('Bitte 1 bis 8 Plätze angeben.');
            }
            if (count($pos) > 24) {
                return $this->bad('Höchstens 24 Personen je Termin in einem Dienst.');
            }
            $d['positions'] = $pos;
        } elseif (!$id) {
            $d['positions'] = [$d['name']];
        }
        if ($lead && isset($b['groups']) && is_array($b['groups'])) {
            $n = count($d['positions'] ?? ($old['positions'] ?? [1]));
            $known = array_column($this->settings->groupList(), 'id');
            $gs = [];
            foreach ($b['groups'] as $g) {
                $gid = (string)($g['gid'] ?? '');
                if ($gid === '' || !in_array($gid, $known, true) || isset($gs[$gid])) {
                    continue;
                }
                $pos = array_values(array_unique(array_filter(array_map('intval', (array)($g['positions'] ?? [])), fn ($p) => $p >= 1 && $p <= $n)));
                sort($pos);
                $gs[$gid] = ['gid' => $gid, 'positions' => (!$pos || count($pos) >= $n) ? [] : $pos];
            }
            $d['groups'] = array_values($gs);
        } elseif ($lead && array_key_exists('group', $b)) {
            $d['groups'] = (string)$b['group'] !== '' ? [['gid' => (string)$b['group'], 'positions' => []]] : [];
        }
        if ($lead && isset($b['managers']) && is_array($b['managers'])) {
            $d['managers'] = array_values(array_unique(array_filter($b['managers'], fn ($u) => is_string($u) && $this->settings->userExists($u))));
        }
        if (array_key_exists('newbieRule', $b)) {
            $d['newbieRule'] = self::bool($b['newbieRule']);
        }
        if (array_key_exists('period', $b)) {
            $d['period'] = $b['period'] === 'week' ? 'week' : 'event';
        }
        if (array_key_exists('fixedPositions', $b)) {
            $d['fixedPositions'] = self::bool($b['fixedPositions']);
        }
        if (array_key_exists('minGapDays', $b)) {
            $d['minGapDays'] = max(0, min(60, (int)$b['minGapDays']));
        }
        $nPos = count($d['positions'] ?? ($old['positions'] ?? [1]));
        if (isset($b['posColors']) && is_array($b['posColors'])) {
            $d['posColors'] = array_map(fn ($i) => self::color($b['posColors'][$i] ?? null), range(0, $nPos - 1));
        }
        if (isset($b['posPrio']) && is_array($b['posPrio'])) {
            $d['posPrio'] = array_map(fn ($i) => in_array((int)($b['posPrio'][$i] ?? 2), [1, 2, 3], true) ? (int)$b['posPrio'][$i] : 2, range(0, $nPos - 1));
        }
        if ($lead && array_key_exists('priority', $b)) {
            // Vorrang zwischen Diensten betrifft alle Dienste → nur Gesamtverantwortliche
            $d['priority'] = in_array((int)$b['priority'], [1, 2, 3], true) ? (int)$b['priority'] : 2;
        }
        if (array_key_exists('rhythm', $b)) {
            $d['rhythm'] = in_array($b['rhythm'], ['target', 'strict', 'turnus'], true) ? $b['rhythm'] : '';
        }
        if (array_key_exists('rhythmWeeks', $b)) {
            $d['rhythmWeeks'] = max(0, min(52, (int)$b['rhythmWeeks']));
        }
        if (isset($b['rules']) && is_array($b['rules'])) {
            $n = count($d['positions'] ?? ($old['positions'] ?? []));
            $rules = [];
            foreach ($b['rules'] as $r) {
                $f = (int)($r['from'] ?? 0);
                $t = (int)($r['to'] ?? 0);
                if ($f >= 1 && $t >= 1 && $f <= $n && $t <= $n && $f !== $t && !in_array(['from' => $f, 'to' => $t], $rules, true)) {
                    $rules[] = ['from' => $f, 'to' => $t];
                }
            }
            $d['rules'] = $rules;
        }
        if (!$id) {
            $d['sort'] = count($this->teams->services());
        }
        $id = $this->store->saveService($id, $d);
        if ($old && isset($d['positions'])) {
            $n = count($d['positions']);
            $was = count($old['positions']);
            // posFrom: je neuem Platz die bisherige Nummer (0 = neu); ohne Angabe bleiben die Nummern
            $from = is_array($b['posFrom'] ?? null) && count($b['posFrom']) === $n ? array_map('intval', array_values($b['posFrom'])) : range(1, $n);
            $seen = [];
            foreach ($from as &$f) {
                $f = $f >= 1 && $f <= $was && !isset($seen[$f]) ? $f : 0;
                $seen[$f] = true;
            }
            unset($f);
            $kinds = Store::kinds($d['positions']);
            $this->settings->setCombine(Combine::remap($this->settings->combine(), $id, $old['kind'], $kinds, $from));
            if ($from !== range(1, $was)) {
                $this->store->remapPositions($id, $was, $from, Store::kinds($d['positions']));
            }
        }
        $this->teams->reset();
        if (array_key_exists('sharedCalendar', $b)) {
            $svc = $this->teams->service($id);
            $on = self::bool($b['sharedCalendar']);
            if ($on && $svc['sharedOwner'] === '') {
                $this->store->saveService($id, ['sharedOwner' => $this->uid, 'sharedWith' => []]);
            } elseif (!$on && $svc['sharedOwner'] !== '') {
                try {
                    $this->calendar->removeTeamCalendar($svc);
                } catch (\Throwable $e) {
                    $this->logger->error('Teamkalender nicht entfernt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
                }
            }
        }
        $this->sync();
        return new JSONResponse(['id' => $id]);
    }

    #[NoAdminRequired]
    public function deleteService(int $id): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Dienste löschen nur Gesamtverantwortliche.');
        }
        $svc = $this->teams->service($id);
        if (!$svc) {
            return new JSONResponse(['error' => 'Dienst nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        try {
            $this->calendar->removeTeamCalendar($svc);
        } catch (\Throwable $e) {
            $this->logger->error('Teamkalender nicht entfernt: ' . $e->getMessage(), ['app' => Application::APP_ID]);
        }
        $this->store->deleteService($id);
        $this->sync();
        return new JSONResponse(['ok' => true]);
    }

    /** Person in einem Dienst speichern (Flags) bzw. direkt hinzufügen. */
    #[NoAdminRequired]
    public function saveMember(int $serviceId, string $uid, bool $experienced = false, bool $active = true, ?array $positions = null): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        if (!$this->settings->personExists($uid)) {
            return $this->bad('Unbekanntes Konto.');
        }
        $m = $this->teams->members($serviceId)[$uid] ?? null;
        // direkt hinzugefügt, wenn nicht (mehr) über die Gruppe Mitglied
        $manual = $m === null ? true : ($m['manual'] || !$m['inGroup']);
        // erlaubte Plätze: ohne Angabe bleibt es, wie es war; alle angehakt = keine Einschränkung
        $n = count($this->teams->service($serviceId)['positions']);
        $pos = $positions === null ? ($m['positions'] ?? []) : array_values(array_unique(array_filter(array_map('intval', $positions), fn ($p) => $p >= 1 && $p <= $n)));
        sort($pos);
        if (count($pos) >= $n) {
            $pos = [];
        }
        $this->store->saveMember($serviceId, $uid, $experienced, $active, $manual, $pos);
        $this->teams->reset();
        if ($m === null) {
            $this->sync();
        }
        return new JSONResponse(['ok' => true]);
    }

    /** Rhythmus einer Person: eigene Wochenzahl (leer = Vorgabe des Dienstes) und Startdatum (leer = ab letztem Dienst). */
    #[NoAdminRequired]
    public function saveMemberRhythm(int $serviceId, string $uid, ?int $rhythmWeeks = null, string $rhythmStart = ''): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        if (!isset($this->teams->members($serviceId)[$uid])) {
            return $this->bad('Die Person ist nicht in diesem Dienst.');
        }
        $w = $rhythmWeeks === null || $rhythmWeeks <= 0 ? null : min(52, $rhythmWeeks);
        $this->store->saveMemberRhythm($serviceId, $uid, ['rhythmWeeks' => $w, 'rhythmStart' => self::date($rhythmStart)]);
        $this->teams->reset();
        return new JSONResponse(['ok' => true]);
    }

    /** Person ist erst ab bzw. nur bis zu einem Tag in diesem Dienst dabei (leer = unbegrenzt). */
    #[NoAdminRequired]
    public function saveMemberDates(int $serviceId, string $uid, string $from = '', string $until = ''): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        if (!$this->teams->isMember($uid, $serviceId)) {
            return $this->bad('Die Person ist nicht in diesem Dienst.');
        }
        $f = self::date($from);
        $u = self::date($until);
        if ($f && $u && $u < $f) {
            return $this->bad('Das Enddatum liegt vor dem Startdatum.');
        }
        $this->store->saveMemberRhythm($serviceId, $uid, ['from' => $f, 'until' => $u]);
        $this->teams->reset();
        return new JSONResponse(['ok' => true]);
    }

    /** Vorschlag: den schon verteilten Plan sparsam anpassen, weil diese Person dazukommt oder aufhört. */
    #[NoAdminRequired]
    public function rebalance(int $serviceId, string $uid): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        return new JSONResponse($this->rebalance->preview($serviceId, $uid));
    }

    /** Diesen Vorschlag übernehmen. */
    #[NoAdminRequired]
    public function applyRebalance(int $serviceId, array $changes = []): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $done = $this->rebalance->apply($serviceId, $changes, $this->uid);
        if ($done === null) {
            return $this->bad('Der Plan hat sich inzwischen geändert – bitte den Vorschlag neu erstellen.');
        }
        foreach ($done as [$id, $pos]) {
            $this->swaps->slotChangedByManager($id, $serviceId, $pos, $this->uid);
        }
        $this->changes->settle($this->uid, array_column($done, 0));
        $this->sync();
        return new JSONResponse(['changed' => count($changes)]);
    }

    /** Turnus-Reihenfolge eines Dienstes: uids in der gewünschten Reihenfolge (nicht genannte verlieren ihre Stelle). */
    #[NoAdminRequired]
    public function saveTurnus(int $serviceId, array $uids = []): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $members = $this->teams->members($serviceId);
        $i = 0;
        $seen = [];
        foreach ($uids as $u) {
            if (is_string($u) && isset($members[$u]) && !isset($seen[$u])) {
                $seen[$u] = true;
                $this->store->saveMemberRhythm($serviceId, $u, ['turnus' => $i++]);
            }
        }
        foreach ($members as $u => $m) {
            if (!isset($seen[$u]) && $m['turnus'] !== null) {
                $this->store->saveMemberRhythm($serviceId, (string)$u, ['turnus' => null]);
            }
        }
        $this->teams->reset();
        return new JSONResponse(['ok' => true]);
    }

    /** Alle künftigen Plätze einer Person in diesem Dienst frei machen (z. B. wenn sie aufhört). */
    #[NoAdminRequired]
    public function freeMember(int $serviceId, string $uid): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $freed = $this->plan->freeSlots($uid, $serviceId, $this->uid);
        if ($freed) {
            $this->changes->settle($this->uid, array_map(fn ($f) => $f['ev']['id'], $freed));
            $this->sync();
        }
        return new JSONResponse(['freed' => count($freed)]);
    }

    #[NoAdminRequired]
    public function removeMember(int $serviceId, string $uid): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $m = $this->teams->members($serviceId)[$uid] ?? null;
        if ($m && $m['inGroup']) {
            return $this->bad($m['name'] . ' ist über die Nextcloud-Gruppe Mitglied – bitte „aktiv“ ausschalten oder aus der Gruppe nehmen.');
        }
        $this->store->deleteMember($serviceId, $uid);
        $this->sync();
        return new JSONResponse(['ok' => true]);
    }

    /** Konten suchen (zum Hinzufügen von Mitgliedern und Verantwortlichen); ext=1: auch Personen ohne Konto. */
    #[NoAdminRequired]
    public function users(string $search = '', int $ext = 0): JSONResponse {
        if (!$this->anyManager()) {
            return $this->forbidden();
        }
        $q = trim($search);
        if (mb_strlen($q) < 2) {
            return new JSONResponse(['users' => []]);
        }
        $list = $this->settings->searchUsers($q, 10);
        if ($ext) {
            $list = array_merge($list, $this->settings->searchPersons($q, 10));
        }
        return new JSONResponse(['users' => $list]);
    }

    /**
     * Person ohne Nextcloud-Konto anlegen bzw. ändern (Name, E-Mail für Benachrichtigungen).
     * Mit serviceId wird die neue Person gleich Mitglied dieses Dienstes.
     */
    #[NoAdminRequired]
    public function savePerson(string $name = '', string $email = '', string $uid = '', int $serviceId = 0, string $phone = ''): JSONResponse {
        if (!$this->anyManager() || ($serviceId && !$this->canService($serviceId))) {
            return $this->forbidden('Nur Verantwortliche.');
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $email = trim($email);
        if ($name === '') {
            return $this->bad('Bitte einen Namen angeben.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->bad('Die E-Mail-Adresse ist ungültig.');
        }
        $phone = trim($phone);
        if ($phone !== '' && SmsService::normalize($phone) === null) {
            return $this->bad('Die Handynummer ist ungültig (z. B. 0171 1234567 oder +49 171 1234567).');
        }
        $id = null;
        if ($uid !== '') {
            if (!$this->settings->person($uid)) {
                return $this->bad('Unbekannte Person.');
            }
            $id = (int)substr($uid, strlen(Settings::EXT));
        }
        $id = $this->store->savePerson($id, mb_substr($name, 0, 100), $email === '' ? null : mb_substr($email, 0, 254), $phone === '' ? null : SmsService::normalize($phone));
        $uid = Settings::EXT . $id;
        if ($serviceId) {
            $this->store->saveMember($serviceId, $uid, true, true, true, []);
        }
        $this->teams->reset();
        return new JSONResponse(['ok' => true, 'uid' => $uid, 'name' => $name]);
    }

    /** Reserveliste eines Dienstes in der Reihenfolge, in der gefragt wird. Nur für die Reserve Hinzugefügte sind nicht aktiv. */
    #[NoAdminRequired]
    public function saveReserves(int $serviceId, array $uids = []): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $members = $this->teams->members($serviceId);
        $uids = array_values(array_unique(array_filter($uids, fn ($u) => is_string($u) && $this->settings->personExists($u))));
        $this->store->atomic(function () use ($serviceId, $uids, $members): void {
            foreach ($uids as $i => $u) {
                if (!isset($members[$u])) {
                    $this->store->saveMember($serviceId, $u, true, false, true, []);
                }
                $this->store->saveMemberRhythm($serviceId, $u, ['reserve' => $i]);
            }
            foreach ($members as $u => $m) {
                if ($m['reserve'] !== null && !in_array((string)$u, $uids, true)) {
                    $this->store->saveMemberRhythm($serviceId, (string)$u, ['reserve' => null]);
                }
            }
        });
        $this->teams->reset();
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function addPair(int $serviceId, string $a, string $b): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        if ($a === '' || $b === '' || $a === $b) {
            return $this->bad('Bitte zwei verschiedene Personen wählen.');
        }
        foreach ($this->store->pairs($serviceId) as $p) {
            if ($p['a'] === $a && $p['b'] === $b) {
                return $this->bad('Diese Regel gibt es schon.');
            }
        }
        $this->store->addPair($serviceId, $a, $b);
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function deletePair(int $id): JSONResponse {
        $p = $this->store->pair($id);
        if (!$p || !$this->canService($p['service'])) {
            return $this->forbidden();
        }
        $this->store->deletePair($id);
        return new JSONResponse(['ok' => true]);
    }

    /** Feste Gruppe anlegen oder ändern: diese Personen werden immer zusammen eingeteilt. */
    #[NoAdminRequired]
    public function saveTeam(int $serviceId, array $uids = [], string $name = '', int $position = 0, int $id = 0): JSONResponse {
        if (!$this->canService($serviceId) || ($id && ($this->store->team($id)['service'] ?? 0) !== $serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $svc = $this->teams->service($serviceId);
        $members = $this->teams->members($serviceId);
        $uids = array_values(array_unique(array_filter($uids, fn ($u) => is_string($u) && isset($members[$u]))));
        $kinds = TeamService::kinds($svc);
        $position = isset($kinds[$position]) ? $position : 0;
        $places = $position ? count($kinds[$position]) : count($svc['positions']);
        if (count($uids) < 2) {
            return $this->bad('Bitte mindestens zwei Personen wählen.');
        }
        if (count($uids) > $places) {
            return $this->bad('Die Gruppe hat ' . count($uids) . ' Personen, es gibt aber nur ' . $places . ($places === 1 ? ' Platz' : ' Plätze') . '. Bitte zuerst die Personenzahl in den Einstellungen des Dienstes erhöhen.');
        }
        foreach ($this->store->teams($serviceId) as $t) {
            if ($t['id'] !== $id && ($both = array_intersect($uids, $t['uids']))) {
                return $this->bad($members[reset($both)]['name'] . ' ist schon in einer anderen festen Gruppe dieses Dienstes.');
            }
        }
        foreach ($uids as $u) {
            $allowed = $members[$u]['allowed'];
            if ($position && $allowed && !array_intersect($allowed, $kinds[$position])) {
                return $this->bad($members[$u]['name'] . ' ist für „' . $svc['positions'][$position - 1] . '“ nicht vorgesehen (siehe Mitglieder).');
            }
        }
        return new JSONResponse(['id' => $this->store->saveTeam($id ?: null, $serviceId, mb_substr(trim($name), 0, 100), $uids, $position)]);
    }

    #[NoAdminRequired]
    public function deleteTeam(int $id): JSONResponse {
        $t = $this->store->team($id);
        if (!$t || !$this->canService($t['service'])) {
            return $this->forbidden();
        }
        $this->store->deleteTeam($id);
        return new JSONResponse(['ok' => true]);
    }

    // ------------------------------------------------------------ Kalender der Person

    #[NoAdminRequired]
    #[PublicPage]
    public function myCalendar(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return new JSONResponse(['prefs' => $this->calendar->prefs($this->uid), 'calendars' => $this->calendar->calendarsOf($this->uid)]);
    }

    #[NoAdminRequired]
    public function saveMyCalendar(bool $read = true, bool $write = true, ?array $ids = null): JSONResponse {
        $this->calendar->savePrefs($this->uid, $read, $write, $ids);
        $this->sync();
        return $this->myCalendar();
    }

    // ------------------------------------------------------------ Termine

    #[NoAdminRequired]
    public function saveSeries(): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Termine legen nur Gesamtverantwortliche an.');
        }
        $b = $this->body();
        $d = [
            'title' => mb_substr(trim((string)($b['title'] ?? '')), 0, 200),
            'weekday' => (int)($b['weekday'] ?? 0),
            'start' => self::time($b['start'] ?? null),
            'end' => self::time($b['end'] ?? null),
            'interval' => max(1, min(8, (int)($b['interval'] ?? 1))),
            'nth' => (int)($b['nth'] ?? 0),
            'from' => self::date($b['from'] ?? null),
            'until' => self::date($b['until'] ?? null),
            'color' => self::color($b['color'] ?? null),
            'services' => $this->serviceIds($b['services'] ?? []),
            'kind' => ($b['kind'] ?? 'time') === 'week' ? 'week' : 'time',
        ];
        $sid = (int)($b['id'] ?? 0);
        // ohne Angabe bleibt es, wie es ist
        $d['special'] = isset($b['special']) ? self::bool($b['special']) : ($sid > 0 && !empty($this->store->oneSeries($sid)['special']));
        if ($d['kind'] === 'week') {
            // Wochen-Eintrag: Montag bis Sonntag, ohne Uhrzeit
            $d['weekday'] = 1;
            $d['start'] = $d['end'] = '00:00';
            $d['nth'] = 0;
        }
        if ($d['title'] === '' || $d['weekday'] < 1 || $d['weekday'] > 7 || !$d['start'] || !$d['end'] || !$d['from']
            || !in_array($d['nth'], [-1, 0, 1, 2, 3, 4, 5], true)) {
            return $this->bad('Bitte Titel, Wochentag, Uhrzeiten und Beginn angeben.');
        }
        if (!$d['services']) {
            return $this->bad('Bitte mindestens einen Dienst wählen.');
        }
        $id = isset($b['id']) && (int)$b['id'] > 0 ? (int)$b['id'] : null;
        $before = $id ? $this->store->oneSeries($id) : null;
        $d['weekServices'] = array_values(array_intersect(isset($b['weekServices']) ? $this->serviceIds($b['weekServices']) : ($before['weekServices'] ?? []), $d['services']));
        $this->store->saveSeries($id, $d);
        $outside = 0;
        if ($before) {
            $outside = $this->plan->moveKeptEvents($before, $this->store->oneSeries($id));
        }
        // Termine gleich für die nächsten 6 Monate anlegen (als Entwurf, ohne Einteilung) – so sind sie sofort im Kalender
        $tz = $this->settings->timezone();
        $this->plan->generateSeries((new \DateTimeImmutable('today', $tz))->format('Y-m-d'), (new \DateTimeImmutable('today', $tz))->modify('+6 months')->format('Y-m-d'));
        $this->sync();
        return new JSONResponse(['series' => $this->store->series(), 'outside' => $outside]);
    }

    /**
     * Dienst in vorhandene Termine aufnehmen: regelmäßige (ab $from, auch künftige) und einzelne.
     * @param int[] $series @param int[] $events
     * @param bool $dropWeeks eigene Wochen-Einträge (Mo–So) nur dieses Dienstes entfernen
     */
    #[NoAdminRequired]
    public function attachService(int $service = 0, string $from = '', array $series = [], array $events = [], bool $dropWeeks = false): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Termine ändern nur Gesamtverantwortliche.');
        }
        $f = self::date($from);
        if (!$f || !$this->serviceIds([$service])) {
            return $this->bad('Bitte Dienst und Zeitraum angeben.');
        }
        if (!$series && !$events) {
            return $this->bad('Bitte mindestens einen Termin wählen.');
        }
        $res = $this->plan->attachService($service, $f, array_map('intval', $series), array_map('intval', $events), $dropWeeks);
        $this->sync();
        return new JSONResponse($res);
    }

    /** Reihe löschen; $all: auch schon freigegebene künftige Termine */
    #[NoAdminRequired]
    public function deleteSeries(int $id, bool $all = false): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Termine löschen nur Gesamtverantwortliche.');
        }
        $this->plan->removeSeries($id, $all);
        $this->sync();
        return new JSONResponse(['series' => $this->store->series()]);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function events(string $from = '', string $to = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $tz = $this->settings->timezone();
        $f = self::date($from) ?? (new \DateTimeImmutable('today', $tz))->format('Y-m-d');
        $t = self::date($to) ?? (new \DateTimeImmutable($f, $tz))->modify('+3 months')->format('Y-m-d');
        $fts = (new \DateTimeImmutable($f, $tz))->getTimestamp();
        $tts = (new \DateTimeImmutable($t, $tz))->modify('+1 day')->getTimestamp();
        return new JSONResponse(['events' => $this->plan->eventsFor($this->uid, $fts, $tts)]);
    }

    #[NoAdminRequired]
    public function saveEvent(): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Termine ändern nur Gesamtverantwortliche.');
        }
        $b = $this->body();
        $tz = $this->settings->timezone();
        $id = isset($b['id']) && (int)$b['id'] > 0 ? (int)$b['id'] : null;
        $data = [];
        if (isset($b['title'])) {
            $data['title'] = mb_substr(trim((string)$b['title']), 0, 200);
        }
        if (isset($b['note'])) {
            $data['note'] = mb_substr(trim((string)$b['note']), 0, 500);
        }
        if (array_key_exists('color', $b)) {
            $data['color'] = self::color($b['color']);
        }
        if (isset($b['special'])) {
            $data['special'] = (int)$b['special'] === 2 ? 2 : (self::bool($b['special']) ? 1 : 0);
        }
        if (array_key_exists('print', $b)) {
            $data['print'] = $b['print'] === null || $b['print'] === '' ? null : (self::bool($b['print']) ? 1 : 0);
        }
        if (isset($b['cancelled'])) {
            $data['cancelled'] = self::bool($b['cancelled']) ? 1 : 0;
        }
        $before = $id ? $this->store->event($id) : null;
        // „Ganze Woche“ hieß früher ein eigener Eintrag Mo–So. Jetzt: gleiche Person bei allen Terminen der Woche
        $entry = $before && $before['allweek'];
        $weekSvcs = isset($b['weekServices']) ? $this->serviceIds($b['weekServices']) : (!$entry && self::bool($b['allweek'] ?? false) ? $this->serviceIds($b['services'] ?? []) : null);
        if (isset($b['date']) && $entry && self::bool($b['allweek'] ?? false)) {
            // ganze Woche: Montag 0 Uhr bis nächster Montag 0 Uhr
            $date = self::date($b['date']);
            if (!$date) {
                return $this->bad('Bitte ein Datum angeben.');
            }
            $mon = (new \DateTimeImmutable($date, $tz))->modify('monday this week')->setTime(0, 0);
            $data['start_ts'] = $mon->getTimestamp();
            $data['end_ts'] = $mon->modify('+7 days')->getTimestamp();
            $data['allweek'] = 1;
        } elseif (isset($b['date'])) {
            $data['allweek'] = 0;
            $date = self::date($b['date']);
            $st = self::time($b['start'] ?? null);
            $en = self::time($b['end'] ?? null);
            if (!$date || !$st || !$en) {
                return $this->bad('Bitte Datum und Uhrzeiten angeben.');
            }
            $s = new \DateTimeImmutable("$date $st", $tz);
            $e = new \DateTimeImmutable("$date $en", $tz);
            if ($e <= $s) {
                $e = $e->modify('+1 day');
            }
            $data['start_ts'] = $s->getTimestamp();
            $data['end_ts'] = $e->getTimestamp();
        }
        $services = array_key_exists('services', $b) ? $this->serviceIds($b['services']) : null;
        if (!$id && (empty($data['title']) || !isset($data['start_ts']))) {
            return $this->bad('Bitte Titel, Datum und Uhrzeiten angeben.');
        }
        // Einzeltermine dürfen ohne Dienst sein (z. B. nur für „Wer dient?“), Reihen nicht
        if ($services !== null && !$services && $id && in_array($b['scope'] ?? '', ['following', 'all'], true)) {
            return $this->bad('Bitte mindestens einen Dienst wählen.');
        }
        if ($id && !$before) {
            return new JSONResponse(['error' => 'Termin nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        // Termin einer Reihe: „dieser und alle folgenden“ bzw. „alle“
        $scope = in_array($b['scope'] ?? '', ['following', 'all'], true) ? (string)$b['scope'] : 'one';
        if ($before && $before['series'] && $scope !== 'one' && !isset($data['cancelled'])) {
            return $this->saveSeriesEvents($before, $data, $services, $scope, $weekSvcs);
        }
        $id = $this->store->saveEvent($id, $data);
        if ($services !== null) {
            $this->store->setEventServices($id, $services);
        }
        $others = [];
        if ($weekSvcs !== null && !$entry) {
            $now = $this->store->event($id);
            foreach ($this->plan->saveWeek($now, $weekSvcs) as $s) {
                if ($n = $this->plan->weekDiffers($now, $s)) {
                    $others[] = ['service' => $s, 'events' => $n];
                }
            }
        }
        if (!empty($data['cancelled'])) {
            $this->store->voidSwaps($id, $this->uid); // offene Tauschanfragen sind damit hinfällig
        }
        $this->changes->settle($this->uid, [$id]);
        $this->sync();
        return new JSONResponse(['id' => $id, 'weekOthers' => $others]);
    }

    /**
     * Änderung eines Reihen-Termins auf weitere Termine der Reihe übertragen (wie in Outlook).
     * Titel, Farbe, Dienste und Uhrzeit (bei wöchentlichen Reihen auch der Tag) gelten für alle betroffenen Termine;
     * die Reihe selbst wird angepasst, damit künftig ergänzte Termine passen. „Folgende“ teilt die Reihe.
     */
    private function saveSeriesEvents(array $before, array $data, ?array $services, string $scope, ?array $weekSvcs = null): JSONResponse {
        $tz = $this->settings->timezone();
        $series = $this->store->oneSeries((int)$before['series']);
        if (!$series) {
            return $this->bad('Die Reihe gibt es nicht mehr.');
        }
        $local = fn (int $ts) => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz);
        $dayDelta = 0;
        $newStart = $newEnd = null;
        $timed = empty($before['allweek']) && empty($data['allweek']) && isset($data['start_ts']);
        if ($timed) {
            $ob = $local($before['start'])->setTime(0, 0);
            $nb = $local($data['start_ts'])->setTime(0, 0);
            $dayDelta = (int)$ob->diff($nb)->format('%r%a');
            $newStart = $local($data['start_ts'])->format('H:i');
            $newEnd = $local($data['end_ts'])->format('H:i');
            if ($dayDelta !== 0 && $series['nth'] !== 0) {
                return $this->bad('Bei monatlichen Reihen lässt sich das Datum nur für einen einzelnen Termin ändern.');
            }
        }
        $origDate = $local($before['start'])->format('Y-m-d');
        // neue Fassung der Reihe
        $def = $series;
        if (isset($data['title']) && $data['title'] !== '') {
            $def['title'] = $data['title'];
        }
        if (array_key_exists('color', $data)) {
            $def['color'] = $data['color'];
        }
        if ($services !== null && $services) {
            $def['services'] = $services;
        }
        $def['weekServices'] = array_values(array_intersect($weekSvcs ?? $series['weekServices'], $def['services']));
        if (isset($data['special'])) {
            $def['special'] = $data['special'] >= 1;
        }
        if ($timed) {
            $def['start'] = $newStart;
            $def['end'] = $newEnd;
            if ($dayDelta !== 0) {
                $def['weekday'] = ((($series['weekday'] - 1 + $dayDelta) % 7) + 7) % 7 + 1;
            }
        }
        $todayTs = (new \DateTimeImmutable('today', $tz))->getTimestamp();
        $fromTs = $scope === 'following' ? $before['start'] : min($todayTs, $before['start']);
        $targetSeries = $series['id'];
        if ($scope === 'following' && $series['from'] < $origDate) {
            // Reihe teilen: alte endet am Tag davor, ab hier gilt eine neue Reihe
            $old = $series;
            $old['until'] = (new \DateTimeImmutable($origDate, $tz))->modify('-1 day')->format('Y-m-d');
            $this->store->saveSeries($series['id'], $old);
            $def['from'] = (new \DateTimeImmutable($origDate, $tz))->modify(($dayDelta >= 0 ? '+' : '') . $dayDelta . ' days')->format('Y-m-d');
            $targetSeries = $this->store->saveSeries(null, $def);
        } else {
            $this->store->saveSeries($series['id'], $def);
        }
        $count = 0;
        foreach ($this->store->seriesEvents($series['id'], $fromTs, true) as $e) {
            // auch gelöschte ziehen mit um – sonst entstünden sie in der neuen Fassung der Reihe wieder
            $gone = $this->store->event($e['id']) === null;
            $upd = ['series_id' => $targetSeries];
            if (isset($data['title']) && $data['title'] !== '') {
                $upd['title'] = $data['title'];
            }
            if (array_key_exists('color', $data)) {
                $upd['color'] = $data['color'];
            }
            if (isset($data['special'])) {
                $upd['special'] = null; // gilt jetzt für die Reihe
            }
            if ($e['id'] === $before['id'] && isset($data['note'])) {
                $upd['note'] = $data['note'];
            }
            if ($e['id'] === $before['id'] && array_key_exists('print', $data)) {
                $upd['print'] = $data['print'];
            }
            if ($timed) {
                $day = $local($e['start'])->modify(($dayDelta >= 0 ? '+' : '') . $dayDelta . ' days')->format('Y-m-d');
                $st = new \DateTimeImmutable("$day $newStart", $tz);
                $en = new \DateTimeImmutable("$day $newEnd", $tz);
                if ($en <= $st) {
                    $en = $en->modify('+1 day');
                }
                $upd['start_ts'] = $st->getTimestamp();
                $upd['end_ts'] = $en->getTimestamp();
                $upd['series_ts'] = $st->getTimestamp();
            }
            $this->store->saveEvent($e['id'], $upd);
            if ($gone) {
                continue;
            }
            if ($services !== null && $services) {
                $this->store->setEventServices($e['id'], $services);
            }
            if ($weekSvcs !== null && !$e['cancelled'] && !$e['allweek']) {
                $this->plan->saveWeek($this->store->event($e['id']), $weekSvcs);
            }
            $count++;
        }
        $this->plan->generateSeries((new \DateTimeImmutable('today', $tz))->format('Y-m-d'), (new \DateTimeImmutable('today', $tz))->modify('+6 months')->format('Y-m-d'));
        $this->sync();
        return new JSONResponse(['id' => $before['id'], 'count' => $count]);
    }

    /** Zwei Plätze eines Dienstes im selben Termin tauschen (z. B. Ton ↔ Aufnahme). */
    #[NoAdminRequired]
    public function swapSlots(int $eventId, int $serviceId, int $a, int $b, bool $week = false): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $ev = $this->store->event($eventId);
        $svc = $this->teams->service($serviceId);
        $n = $svc ? count($svc['positions']) : 0;
        if (!$ev || !array_key_exists($serviceId, $ev['svc']) || $a === $b || $a < 1 || $b < 1 || $a > $n || $b > $n) {
            return $this->bad('Ungültiger Platz.');
        }
        if (!empty($svc['fixedPositions'])) {
            return $this->bad('Bei „' . $svc['name'] . '“ sind die Plätze fest – sie werden nicht untereinander getauscht.');
        }
        $ua = $this->store->slot($eventId, $serviceId, $a);
        $ub = $this->store->slot($eventId, $serviceId, $b);
        foreach ($week ? $this->plan->weekGroup($ev, $serviceId) : [$ev] as $g) {
            $this->store->setAssignment($g['id'], $serviceId, $a, $ub, true, 'hand', 'Platz getauscht.', $this->uid);
            $this->store->setAssignment($g['id'], $serviceId, $b, $ua, true, 'hand', 'Platz getauscht.', $this->uid);
            $this->swaps->slotChangedByManager($g['id'], $serviceId, $a, $this->uid);
            $this->swaps->slotChangedByManager($g['id'], $serviceId, $b, $this->uid);
        }
        $this->changes->settle($this->uid, $week ? array_column($this->plan->weekGroup($ev, $serviceId), 'id') : [$eventId]);
        if (!empty($ev['svc'][$serviceId])) {
            $this->sync();
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function deleteEvent(int $id, string $scope = 'one'): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Termine löschen nur Gesamtverantwortliche.');
        }
        $ev = $this->store->event($id);
        $series = $ev && $ev['series'] !== null ? $this->store->oneSeries($ev['series']) : null;
        if ($series && in_array($scope, ['following', 'all'], true)) {
            $day = (new \DateTimeImmutable('@' . ($ev['seriesTs'] ?? $ev['start'])))->setTimezone($this->settings->timezone());
            if ($scope === 'all' || $series['from'] >= $day->format('Y-m-d')) {
                $this->plan->removeSeries($series['id'], true);
            } else {
                // Reihe endet am Tag davor
                $this->store->saveSeries($series['id'], ['until' => $day->modify('-1 day')->format('Y-m-d')] + $series);
                $this->store->deleteOpenSeriesEvents($series['id'], max(time(), min($ev['start'], $day->getTimestamp())), true, true);
            }
            if ($this->store->event($id)) {
                $this->store->deleteEvent($id, $this->store->oneSeries($series['id']) !== null); // angetippter Termin, auch wenn er schon vorbei ist
            }
            $this->sync();
            return new JSONResponse(['ok' => true]);
        }
        if ($ev = $this->store->event($id)) {
            // Termin einer Reihe: als gelöscht merken, sonst entsteht er beim nächsten Ergänzen der Reihe neu
            $this->store->deleteEvent($id, $ev['series'] !== null && $this->store->oneSeries($ev['series']) !== null);
            $this->changes->settle($this->uid, [$id]);
            $this->sync();
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function assign(int $eventId, int $serviceId, int $position, string $uid = '', bool $week = false): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $ev = $this->store->event($eventId);
        $svc = $this->teams->service($serviceId);
        if (!$ev || !array_key_exists($serviceId, $ev['svc']) || $position < 1 || $position > count($svc['positions'])) {
            return $this->bad('Ungültiger Platz.');
        }
        if ($uid !== '' && !$this->teams->isMember($uid, $serviceId)) {
            return $this->bad('Diese Person gehört nicht zum Dienst „' . $svc['name'] . '“.');
        }
        // Wochendienst: nur dieser Termin – außer ausdrücklich „für alle Termine dieser Woche“
        foreach ($week ? $this->plan->weekGroup($ev, $serviceId) : [$ev] as $g) {
            $this->store->setAssignment($g['id'], $serviceId, $position, $uid === '' ? null : $uid, true, 'hand', '', $this->uid);
            $this->swaps->slotChangedByManager($g['id'], $serviceId, $position, $this->uid);
        }
        $this->changes->settle($this->uid, $week ? array_column($this->plan->weekGroup($ev, $serviceId), 'id') : [$eventId]);
        if (!empty($ev['svc'][$serviceId])) {
            $this->sync();
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function candidates(int $eventId, int $serviceId, int $position, bool $week = false): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $ev = $this->store->event($eventId);
        return new JSONResponse([
            'candidates' => $this->plan->candidates($eventId, $serviceId, $position, $week),
            // Wochendienst: wie viele Termine hat diese Woche (für „für alle Termine dieser Woche“)
            'weekCount' => $ev ? count($this->plan->weekGroup($ev, $serviceId)) : 1,
        ]);
    }

    // ------------------------------------------------------------ Wer dient?

    /** @return string[] bekannte Personen aus einer Liste */
    private function peopleList($list): array {
        return array_values(array_unique(array_filter(is_array($list) ? $list : [], fn ($u) => is_string($u) && $this->settings->personExists($u))));
    }

    /** Gruppe (Chor, Kinderchor, Posaunen …) anlegen oder ändern – Gesamtverantwortliche. */
    #[NoAdminRequired]
    public function saveGroup(): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $b = $this->body();
        $id = (int)($b['id'] ?? 0) ?: null;
        if ($id && !isset($this->cast->groups()[$id])) {
            return new JSONResponse(['error' => 'Gruppe nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 100);
        if ($name === '') {
            return $this->bad('Bitte einen Namen angeben.');
        }
        $gid = (string)($b['gid'] ?? '');
        $id = $this->store->saveGroup($id, ['name' => $name, 'color' => self::color($b['color'] ?? null),
            'leaders' => $this->peopleList($b['leaders'] ?? []), 'members' => $this->peopleList($b['members'] ?? []),
            'gid' => $gid !== '' && in_array($gid, array_column($this->settings->groupList(), 'id'), true) ? $gid : null,
            'freeMembers' => self::bool($b['freeMembers'] ?? false),
            'musician' => self::bool($b['musician'] ?? ($id ? $this->cast->groups()[$id]['musician'] : false))]);
        $this->cast->reset();
        $this->sync();
        return new JSONResponse(['id' => $id]);
    }

    #[NoAdminRequired]
    public function deleteGroup(int $id): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $this->store->deleteGroup($id);
        $this->cast->reset();
        $this->sync();
        return new JSONResponse(['ok' => true]);
    }

    /**
     * Wer dient an diesem Termin? groups: [{id, uids}] (uids leer = alle Dirigenten der Gruppe), people: einzelne Personen.
     * Antwort: wer dadurch doppelt eingeteilt ist.
     */
    #[NoAdminRequired]
    #[PublicPage]
    public function saveCast(int $eventId, array $groups = [], array $people = []): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $editable = $this->cast->editable($this->uid);
        if ($editable === []) {
            return $this->forbidden('Du darfst nicht eintragen, wer dient.');
        }
        if (!$this->store->event($eventId)) {
            return new JSONResponse(['error' => 'Termin nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        $known = $this->cast->groups();
        $entries = [];
        $program = [];
        foreach ($this->store->casts([$eventId])[$eventId] ?? [] as $c) {
            $program[$c['group']] = $c['program'];
        }
        if ($editable !== null) {
            // Dirigenten ändern nur ihre eigenen Gruppen – alles andere bleibt, wie es ist
            foreach ($this->store->casts([$eventId])[$eventId] ?? [] as $c) {
                if (!in_array($c['group'], $editable, true)) {
                    $entries[$c['group']] = $c['uids'];
                }
            }
        }
        foreach ($groups as $g) {
            $gid = (int)($g['id'] ?? 0);
            if (isset($known[$gid]) && ($editable === null || in_array($gid, $editable, true))) {
                $uids = $this->peopleList($g['uids'] ?? []);
                $entries[$gid] = $editable === null ? $uids : array_values(array_intersect($uids, $known[$gid]['leaders']));
                $program[$gid] = array_key_exists('program', $g) ? self::bool($g['program']) : ($program[$gid] ?? false);
            }
        }
        if ($editable === null && ($p = $this->peopleList($people))) {
            $entries[0] = $p;
        }
        $this->store->setCast($eventId, $entries, $program);
        $this->sync();
        $conflicts = $this->castConflicts($eventId);
        $this->reportConflicts($eventId, $conflicts);
        // Entwürfe anderer Dienste nicht verraten
        $svc = $this->store->event($eventId)['svc'];
        return new JSONResponse(['ok' => true, 'conflicts' => array_values(array_filter($conflicts, fn ($c) => !empty($svc[$c['service']]) || $this->canService($c['service'])))]);
    }

    /** Trägt jemand ein, der den betroffenen Dienst nicht verantwortet: dessen Verantwortliche erfahren es (ohne Mail, ohne Wiederholung). */
    private function reportConflicts(int $eventId, array $conflicts): void {
        $this->notify->dismiss('cast', (string)$eventId);
        $ev = $this->store->event($eventId);
        $to = [];
        foreach ($conflicts as $c) {
            if (!$this->canService($c['service'])) {
                foreach ($this->teams->notifyManagers($c['service']) as $m) {
                    $to[$m][] = $c['name'] . ' (' . $c['label'] . ') ' . $c['why'];
                }
            }
        }
        foreach ($to as $m => $lines) {
            $this->notify->send((string)$m, 'cast', 'Ersatz nötig: ' . $ev['title'] . ', ' . $this->notify->when($ev['start']), implode("\n", $lines), 'cast', (string)$eventId, false);
        }
    }

    /** Druck-Regeln je Standardveranstaltung für das Blatt „Wer dient?“ – Gesamtverantwortliche. @param array $rules [{title, mode, except}] */
    #[NoAdminRequired]
    public function saveCastPrint(array $rules = []): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $out = [];
        foreach (array_slice($rules, 0, 100) as $r) {
            $title = mb_substr(trim((string)($r['title'] ?? '')), 0, 200);
            $mode = in_array($r['mode'] ?? '', ['cast', 'never'], true) ? $r['mode'] : '';
            $except = mb_substr(trim((string)($r['except'] ?? '')), 0, 100);
            if ($title !== '' && ($mode !== '' || $except !== '')) {
                $out[$title] = ['mode' => $mode, 'except' => $except];
            }
        }
        $this->settings->setCastPrint($out);
        return new JSONResponse(['ok' => true]);
    }

    /** Was darf eine Person am selben Termin zusammen übernehmen? – Gesamtverantwortliche. @param array $rules [{a: [Dienst, Platz], b: [Dienst, Platz], mode}], Platz 0 = ganzer Dienst */
    #[NoAdminRequired]
    public function saveCombine(array $rules = []): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $this->settings->setCombine((new Combine(array_slice($rules, 0, 200), $this->teams->services()))->rules());
        $this->teams->reset();
        return new JSONResponse(['ok' => true]);
    }

    /** Einstellen, wer eintragen darf, wer dient – Gesamtverantwortliche. */
    #[NoAdminRequired]
    public function saveCastEditors(bool $managers = false, bool $leaders = false, array $people = []): JSONResponse {
        if (!$this->lead()) {
            return $this->forbidden('Nur Gesamtverantwortliche.');
        }
        $this->settings->setCastEditors($managers, $leaders, $this->peopleList($people));
        return new JSONResponse(['ok' => true]);
    }

    /** Eingeteilte, die an diesem Termin schon anderweitig dienen. */
    private function castConflicts(int $eventId): array {
        $ev = $this->store->event($eventId);
        if (!$ev || $ev['cancelled'] || $ev['allweek'] || $ev['end'] < time()) {
            return [];
        }
        $freed = $this->cast->freed([$eventId])[$eventId] ?? [];
        $out = [];
        foreach ($this->store->assignments([$eventId])[$eventId] ?? [] as $sid => $a) {
            foreach ($a as $pos => $u) {
                if (isset($freed[$u]) && array_key_exists($sid, $ev['svc'])) {
                    $out[] = ['service' => $sid, 'position' => $pos, 'uid' => $u, 'name' => $this->settings->displayName($u), 'label' => $this->teams->slotLabel($sid, $pos), 'why' => $freed[$u]];
                }
            }
        }
        return $out;
    }

    /** Doppelt Eingeteilte durch die am besten passende freie Person ersetzen. Passt niemand, bleibt der Platz, wie er ist. */
    #[NoAdminRequired]
    public function fixCast(int $eventId): JSONResponse {
        if (!$this->anyManager()) {
            return $this->forbidden('Nur Verantwortliche.');
        }
        $done = [];
        $open = [];
        foreach ($this->castConflicts($eventId) as $c) {
            if (!$this->canService($c['service'])) {
                continue; // Dienste anderer Verantwortlicher
            }
            $new = null;
            foreach ($this->plan->candidates($eventId, $c['service'], $c['position']) as $k) {
                if ($k['available'] && !$k['violations'] && $k['uid'] !== $c['uid']) {
                    $new = $k;
                    break;
                }
            }
            if (!$new) {
                $open[] = $c;
                continue;
            }
            $this->store->setAssignment($eventId, $c['service'], $c['position'], $new['uid'], false, 'sub', 'Für ' . $c['name'] . ' (' . $c['why'] . ').', $this->uid);
            $this->swaps->slotChangedByManager($eventId, $c['service'], $c['position'], $this->uid);
            $done[] = ['label' => $c['label'], 'old' => $c['name'], 'new' => $new['name']];
        }
        if ($done) {
            $this->changes->settle($this->uid, [$eventId]);
            $this->sync();
        }
        return new JSONResponse(['replaced' => $done, 'open' => $open]);
    }

    // ------------------------------------------------------------ Änderungen mitteilen

    /** Offene Änderungen verschicken (send) oder ohne Nachricht erledigen – für die eigenen Dienste, wahlweise nur für einzelne Personen. */
    #[NoAdminRequired]
    public function flushChanges(bool $send = true, ?array $uids = null, string $message = ''): JSONResponse {
        if (!$this->anyManager()) {
            return $this->forbidden();
        }
        return new JSONResponse($this->changes->flush($this->uid, $send, $uids, null, mb_substr(trim($message), 0, 500)));
    }

    // ------------------------------------------------------------ Abwesenheiten

    #[NoAdminRequired]
    #[PublicPage]
    public function absences(string $uid = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $list = $this->anyManager() ? $this->store->absences($uid === '' ? null : $uid) : $this->store->absences($this->uid);
        foreach ($list as &$a) {
            $a['name'] = $this->settings->displayName($a['uid']);
        }
        return new JSONResponse(['absences' => $list]);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function saveAbsence(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $b = $this->body();
        $uid = (string)($b['uid'] ?? '');
        if ($uid === '' || !$this->anyManager() || !$this->settings->personExists($uid)) {
            $uid = $this->uid;
        }
        $wd = array_values(array_unique(array_filter(array_map('intval', (array)($b['weekdays'] ?? [])), fn ($d) => $d >= 1 && $d <= 7)));
        sort($wd);
        $d = [
            'uid' => $uid,
            'from' => self::date($b['from'] ?? null),
            'to' => self::date($b['to'] ?? null),
            'weekdays' => count($wd) === 7 ? [] : $wd,
            'interval' => max(1, min(8, (int)($b['interval'] ?? 1))),
            'timeFrom' => self::time($b['timeFrom'] ?? null),
            'timeTo' => self::time($b['timeTo'] ?? null),
            'note' => mb_substr(trim((string)($b['note'] ?? '')), 0, 200) ?: null,
        ];
        if (!$d['from']) {
            return $this->bad('Bitte ein Startdatum angeben.');
        }
        if ($d['to'] && $d['to'] < $d['from']) {
            return $this->bad('Das Enddatum liegt vor dem Startdatum.');
        }
        if (($d['timeFrom'] === null) !== ($d['timeTo'] === null)) {
            return $this->bad('Bitte beide Uhrzeiten angeben oder keine (ganzer Tag).');
        }
        $this->store->saveAbsence($d);
        $this->reportAbsence($d);
        return $this->absences();
    }

    /**
     * Meldet sich jemand ab, der schon (freigegeben) eingeteilt ist: die Verantwortlichen der betroffenen Dienste sofort
     * informieren – eine Nachricht je Person, nicht an die, die es selbst eingetragen hat.
     */
    private function reportAbsence(array $d): void {
        $uid = $d['uid'];
        $now = time();
        $events = array_filter($this->store->events($now - 8 * 86400, $now + 2 * 366 * 86400), fn ($e) => $e['end'] > $now && !$e['cancelled']);
        $assign = $this->store->assignments(array_column($events, 'id'));
        $to = [];
        foreach ($events as $e) {
            $blocked = null;
            foreach ($assign[$e['id']] ?? [] as $sid => $a) {
                foreach (empty($e['svc'][$sid]) ? [] : array_keys($a, $uid, true) as $pos) {
                    $blocked ??= \OCA\Dienstplan\Service\Availability::blocks($d, $e['start'], $e['end'], $this->settings->timezone());
                    if ($blocked) {
                        foreach ($this->teams->notifyManagers($sid) as $m) {
                            $to[$m][] = $this->notify->slot($e, $sid, $pos);
                        }
                    }
                }
            }
        }
        foreach ($to as $m => $lines) {
            if ((string)$m === $this->uid) {
                continue;
            }
            $n = count($lines);
            $this->notify->send((string)$m, 'absence', $this->settings->displayName($uid) . ' hat sich abgemeldet, ist aber eingeteilt: ' . ($n === 1 ? $lines[0] : $n . ' Dienste'),
                implode("\n", array_merge($n > 1 ? $lines : [], $d['note'] ? ['Notiz: ' . $d['note']] : [], ['Bitte Ersatz einteilen, falls der Dienst nicht abgegeben wird.'])), 'absence', $uid);
        }
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function deleteAbsence(int $id): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $a = $this->store->absence($id);
        if (!$a) {
            return new JSONResponse(['error' => 'Nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        if ($a['uid'] !== $this->uid && !$this->anyManager()) {
            return $this->forbidden();
        }
        $this->store->deleteAbsence($id);
        return new JSONResponse(['ok' => true]);
    }

    // ------------------------------------------------------------ Planen

    /** Gewählte Dienste, auf die beschränkt, die man planen darf (leer = alle eigenen). */
    private function planServices($list): array {
        $managed = $this->teams->managedServices($this->uid);
        $want = $this->serviceIds($list);
        return $want ? array_values(array_intersect($want, $managed)) : $managed;
    }

    /** Vorschlag in Schritten: Termine anlegen und wochenweise auflisten (die Oberfläche ruft damit propose mehrmals auf). */
    #[NoAdminRequired]
    public function preparePlan(string $from, string $to, array $services = []): JSONResponse {
        $sids = $this->planServices($services);
        if (!$sids) {
            return $this->forbidden('Du bist für keinen Dienst verantwortlich.');
        }
        if (!($r = $this->range($from, $to))) {
            return $this->bad('Bitte einen gültigen Zeitraum wählen.');
        }
        if ($r[1] > (new \DateTimeImmutable($r[0]))->modify('+2 years')->format('Y-m-d')) {
            return $this->bad('Bitte höchstens 2 Jahre auf einmal planen.');
        }
        return new JSONResponse(['weeks' => $this->plan->weeksToPlan($r[0], $r[1], $sids)]);
    }

    /** Nach einem Vorschlag in Schritten: Kalender abgleichen (wieder zum Entwurf gewordene Dienste herausnehmen). */
    #[NoAdminRequired]
    public function finishPlan(): JSONResponse {
        if (!$this->anyManager()) {
            return $this->forbidden('Nur Verantwortliche.');
        }
        $this->sync();
        return new JSONResponse(['ok' => true]);
    }

    /** @param int[]|null $later Schritt eines größeren Vorschlags: Termine, die noch folgen (leer = letzter Schritt) */
    #[NoAdminRequired]
    public function propose(string $from, string $to, array $services = [], bool $keepManual = false, bool $includePublished = false, array $events = [], ?array $later = null, string $order = ''): JSONResponse {
        $sids = $this->planServices($services);
        if (!$sids) {
            return $this->forbidden('Du bist für keinen Dienst verantwortlich.');
        }
        if (!($r = $this->range($from, $to))) {
            return $this->bad('Bitte einen gültigen Zeitraum wählen.');
        }
        $empty = array_filter($sids, fn ($s) => !$this->teams->activeMembers($s));
        if (count($empty) === count($sids)) {
            return $this->bad('Die gewählten Dienste haben noch keine aktiven Mitglieder.');
        }
        $res = $this->plan->propose($r[0], $r[1], $sids, $keepManual, $includePublished, $events ? array_map('intval', $events) : null, $later ?? [], in_array($order, ['turnus', 'fair'], true) ? $order : '');
        if (!empty($res['unpublished']) && $later === null) {
            $this->sync(); // wieder Entwurf → aus den Kalendern nehmen, bis neu freigegeben wird
        }
        return new JSONResponse($res);
    }

    /** Nach dem Vorschlag: Wer dran wäre, aber zur selben Zeit anderswo eingeteilt ist, tauscht mit dem Nächsten. Liefert alle Fälle. */
    #[NoAdminRequired]
    public function resolvePlan(string $from, string $to, array $services = []): JSONResponse {
        $sids = $this->planServices($services);
        if (!$sids) {
            return $this->forbidden('Du bist für keinen Dienst verantwortlich.');
        }
        if (!($r = $this->range($from, $to))) {
            return $this->bad('Bitte einen gültigen Zeitraum wählen.');
        }
        return new JSONResponse(['cases' => $this->conflicts->resolve($r[0], $r[1], $sids, $this->uid)]);
    }

    /** Einen automatischen Tausch zurücknehmen. @param array $changes wie im Fall: events, position, old, new */
    #[NoAdminRequired]
    public function undoResolve(int $serviceId, array $changes = []): JSONResponse {
        if (!$this->canService($serviceId)) {
            return $this->forbidden('Nur Verantwortliche dieses Dienstes.');
        }
        $back = array_map(fn ($c) => ['events' => (array)($c['events'] ?? []), 'position' => (int)($c['position'] ?? 0), 'old' => $c['new'] ?? null, 'new' => $c['old'] ?? null], array_filter($changes, 'is_array'));
        $done = $this->rebalance->apply($serviceId, $back, $this->uid, 'sub', 'Automatischer Tausch zurückgenommen.');
        if ($done === null) {
            return $this->bad('Diese Termine haben sich inzwischen geändert – bitte von Hand ändern.');
        }
        foreach ($done as [$id, $pos]) {
            $this->swaps->slotChangedByManager($id, $serviceId, $pos, $this->uid);
        }
        $this->changes->settle($this->uid, array_column($done, 0));
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function publish(string $from, string $to, array $services = [], array $events = [], bool $notify = false): JSONResponse {
        $sids = $this->planServices($services);
        if (!$sids) {
            return $this->forbidden('Du bist für keinen Dienst verantwortlich.');
        }
        if (!($r = $this->range($from, $to))) {
            return $this->bad('Bitte einen gültigen Zeitraum wählen.');
        }
        $done = $this->plan->publish($r[0], $r[1], $sids, $events ? array_map('intval', $events) : null);
        $this->sync();
        $told = $notify && $done ? $this->changes->flush($this->uid, true, null, array_keys($done)) : ['people' => 0, 'failed' => []];
        return new JSONResponse(['published' => count($done), 'parts' => array_sum(array_map('count', $done)), 'told' => $told['people'], 'failed' => $told['failed']]);
    }

    #[NoAdminRequired]
    public function stats(string $from = '', string $to = ''): JSONResponse {
        $managed = $this->teams->managedServices($this->uid);
        if (!$managed) {
            return $this->forbidden();
        }
        $tz = $this->settings->timezone();
        $f = self::date($from) ?? (new \DateTimeImmutable('today', $tz))->modify('-1 year')->format('Y-m-d');
        $t = self::date($to) ?? (new \DateTimeImmutable('today', $tz))->modify('+1 year')->format('Y-m-d');
        $fts = (new \DateTimeImmutable($f, $tz))->getTimestamp();
        $tts = (new \DateTimeImmutable($t, $tz))->modify('+1 day')->getTimestamp();
        return new JSONResponse(['stats' => $this->plan->stats($fts, $tts, $managed)]);
    }

    // ------------------------------------------------------------ Benachrichtigungen

    #[NoAdminRequired]
    #[PublicPage]
    public function myNotify(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return new JSONResponse($this->notify->prefs($this->uid));
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function saveMyNotify(bool $mail = true, array $reminders = [], ?int $sms = null, ?string $phone = null, ?string $email = null): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $warn = $this->notify->savePrefs($this->uid, $mail, $reminders, $sms, $phone, $email);
        if ($warn !== null && str_starts_with($warn, 'Die ')) {
            return $this->bad($warn);
        }
        return new JSONResponse($this->notify->prefs($this->uid) + ($warn !== null ? ['warning' => $warn] : []));
    }

    /** Test-SMS an die eigene Handynummer. */
    #[NoAdminRequired]
    #[PublicPage]
    public function testSms(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $err = $this->notify->testSms($this->uid);
        return $err === null ? new JSONResponse(['ok' => true, 'to' => $this->notify->smsNumber($this->uid)])
            : new JSONResponse(['error' => $err], Http::STATUS_BAD_GATEWAY);
    }

    // ------------------------------------------------------------ Push

    /** Dieses Gerät für Push anmelden. */
    #[NoAdminRequired]
    #[PublicPage]
    public function pushSubscribe(string $endpoint = '', string $p256dh = '', string $auth = '', string $device = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $err = $this->push->subscribe($this->uid, $endpoint, $p256dh, $auth, $device);
        return $err === null ? new JSONResponse(['ok' => true, 'devices' => count($this->store->pushSubs($this->uid))]) : $this->bad($err);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function pushUnsubscribe(string $endpoint = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $this->store->deletePushSub($endpoint, $this->uid);
        return new JSONResponse(['ok' => true, 'devices' => count($this->store->pushSubs($this->uid))]);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function pushTest(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $n = $this->push->send($this->uid, 'Dienstplan', 'Testnachricht: Push-Nachrichten funktionieren.', 'test');
        return $n > 0 ? new JSONResponse(['ok' => true, 'sent' => $n])
            : new JSONResponse(['error' => 'Keine Push-Nachricht zugestellt – ist Push auf diesem Gerät eingeschaltet?'], Http::STATUS_BAD_GATEWAY);
    }

    // ------------------------------------------------------------ Dienstplan-Zugang

    /** Eigenes Passwort ändern (Dienstplan-Zugang). */
    #[NoAdminRequired]
    #[PublicPage]
    public function changePassword(string $old = '', string $new = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $err = $this->access->changeOwnPassword($old, $new);
        return $err === null ? new JSONResponse(['ok' => true]) : $this->bad($err);
    }

    /** Darf die angemeldete Person den Zugang dieser Person ohne Konto verwalten? (Gesamtverantwortliche oder Verantwortliche eines ihrer Dienste) */
    private function canPerson(string $uid): bool {
        if (!$this->settings->person($uid)) {
            return false;
        }
        if ($this->lead()) {
            return true;
        }
        foreach ($this->teams->managedServices($this->uid) as $sid) {
            foreach ($this->teams->members($sid) as $m) {
                if ($m['uid'] === $uid) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Dienstplan-Zugang einer Person ohne Konto verwalten (Verantwortliche).
     * action: save (Benutzername) · invite (Einladung per Mail/SMS) · link (nur Link erzeugen) · off · on
     */
    #[NoAdminRequired]
    public function personAccess(string $uid = '', string $action = 'save', string $login = ''): JSONResponse {
        if (!$this->canPerson($uid)) {
            return $this->forbidden('Nur Verantwortliche dieser Person.');
        }
        $id = (int)substr($uid, strlen(Settings::EXT));
        $row = $this->store->personRow($id);
        if (in_array($action, ['save', 'invite', 'link'], true) && $login !== '') {
            $login = AccessService::normalizeLogin($login);
            if (!AccessService::validLogin($login)) {
                return $this->bad('Benutzername: 2–64 Zeichen, Kleinbuchstaben, Ziffern und . _ - @ (am Anfang Buchstabe oder Ziffer).');
            }
            $other = $this->store->personByLogin($login);
            if ($other && (int)$other['id'] !== $id) {
                return $this->bad('Dieser Benutzername ist schon vergeben.');
            }
            if ($login !== (string)$row['login']) {
                $this->store->updatePerson($id, ['login' => $login]);
                $row['login'] = $login;
            }
        }
        $out = ['ok' => true];
        switch ($action) {
            case 'invite':
            case 'link':
                if (empty($row['login'])) {
                    return $this->bad('Bitte zuerst einen Benutzernamen festlegen.');
                }
                $this->access->setOff($id, false);
                $token = $this->access->invite($id);
                $link = $this->url->linkToRouteAbsolute(Application::APP_ID . '.access.invite', ['token' => $token]);
                $out['link'] = $link;
                $out['login'] = $row['login'];
                if ($action === 'invite') {
                    $out += $this->notify->sendInvite($uid, (string)$row['login'], $link);
                }
                break;
            case 'off':
                $this->access->setOff($id, true);
                break;
            case 'on':
                $this->access->setOff($id, false);
                break;
        }
        $this->settings->resetPersons();
        $this->teams->reset();
        $p = $this->settings->person($uid);
        return new JSONResponse($out + ['person' => $p]);
    }

    /** SMS-Versand einrichten (nur Nextcloud-Admins: Zugangsdaten zu Anbieter bzw. Android-Handy). */
    #[NoAdminRequired]
    public function saveSms(): JSONResponse {
        if (!$this->settings->isAdmin($this->uid)) {
            return $this->forbidden('Nur Nextcloud-Admins richten den SMS-Versand ein.');
        }
        $this->sms->saveConfig($this->body());
        return $this->state();
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function testNotify(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $this->notify->send($this->uid, 'test', 'Testnachricht: Benachrichtigungen funktionieren.', 'Diese Nachricht wurde im Dienstplan ausgelöst.', 'test', (string)time(), false);
        $mail = $this->notify->mail($this->uid, 'Testnachricht: E-Mails funktionieren.', 'Diese Nachricht wurde im Dienstplan ausgelöst.');
        return new JSONResponse(['notification' => true, 'mail' => $mail, 'email' => $this->notify->prefs($this->uid)['email']]
            + ($this->settings->isAdmin($this->uid) ? ['check' => $this->mailCheck()] : []));
    }

    /**
     * Warum landen Mails im Spam? Prüft die DNS-Einträge der Absender-Domain (SPF, DMARC). DKIM lässt sich ohne
     * den Namen des Schlüssels nicht nachsehen. @return array{from:string,host:string,hint:?string,free:bool,spf:?bool,dmarc:?bool}
     */
    private function mailCheck(): array {
        $domain = (string)$this->config->getSystemValue('mail_domain', '') ?: (string)parse_url($this->url->getAbsoluteURL('/'), PHP_URL_HOST);
        $from = $this->config->getSystemValue('mail_from_address', 'no-reply') . '@' . $domain;
        // Gegenprobe: Ist die Domain überhaupt auflösbar? Sonst hieße „kein Eintrag gefunden“ fälschlich „fehlt“.
        $known = (bool)@dns_get_record(implode('.', array_slice(explode('.', $domain), -2)), DNS_NS);
        $has = function (string $host, string $start) use ($known): ?bool {
            if (!$known) {
                return null;
            }
            $r = @dns_get_record($host, DNS_TXT);
            return $r === false ? null : (bool)array_filter($r, fn ($x) => stripos((string)($x['txt'] ?? ''), $start) === 0);
        };
        // Absender und Postausgang müssen zusammenpassen: Bei gmail.com, ik.me usw. dürfen nur deren eigene Server mit dieser
        // Adresse senden, und angemeldet sein muss genau dieses Konto.
        $hint = null;
        $mode = (string)$this->config->getSystemValue('mail_smtpmode', 'smtp');
        $host = strtolower((string)$this->config->getSystemValue('mail_smtphost', ''));
        $login = (string)$this->config->getSystemValue('mail_smtpname', '');
        $own = ['gmail.com' => ['gmail.com', 'google.com', 'googlemail.com'], 'googlemail.com' => ['gmail.com', 'google.com', 'googlemail.com'], 'ik.me' => ['infomaniak.com', 'infomaniak.ch', 'ik.me'],
            'gmx.de' => ['gmx.net', 'gmx.de'], 'gmx.net' => ['gmx.net', 'gmx.de'], 'web.de' => ['web.de'], 't-online.de' => ['t-online.de'], 'outlook.com' => ['outlook.com', 'office365.com'], 'icloud.com' => ['me.com', 'icloud.com']][strtolower($domain)] ?? null;
        if ($own && ($mode !== 'smtp' || !array_filter($own, fn ($d) => $host === $d || str_ends_with($host, '.' . $d)))) {
            $hint = 'server';
        } elseif (str_contains($login, '@') && strcasecmp($login, $from) !== 0) {
            $hint = 'login';
        }
        // DMARC gilt auch, wenn der Eintrag nur an der Hauptdomain steht
        $main = implode('.', array_slice(explode('.', $domain), -2));
        $dmarc = $has('_dmarc.' . $domain, 'v=DMARC1');
        return ['from' => $from, 'host' => $mode === 'smtp' ? $host : $mode, 'hint' => $hint, 'free' => $own !== null, 'spf' => $has($domain, 'v=spf1'), 'dmarc' => $dmarc || $main === $domain ? $dmarc : $has('_dmarc.' . $main, 'v=DMARC1')];
    }

    // ------------------------------------------------------------ Tauschen / Abgeben

    // ------------------------------------------------------------ Feiertage und Ferien

    #[NoAdminRequired]
    #[PublicPage]
    public function holidays(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $y = (int)date('Y');
        return new JSONResponse(['prefs' => $this->holidays->prefs($this->uid), 'holidays' => $this->holidays->forUser($this->uid, $y - 1, $y + 2)]);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function saveHolidays(string $state = 'default', bool $feiertage = true, bool $ferien = true): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        $this->holidays->savePrefs($this->uid, $state, $feiertage, $ferien);
        return $this->holidays();
    }

    /** Schulferien sofort neu holen (nur Nextcloud-Admins). */
    #[NoAdminRequired]
    public function refreshHolidays(): JSONResponse {
        if (!$this->settings->isAdmin($this->uid)) {
            return $this->forbidden();
        }
        if (!$this->holidays->refresh()) {
            return new JSONResponse(['error' => 'Schulferien konnten nicht geladen werden (keine Verbindung zu openholidaysapi.org?).'], Http::STATUS_BAD_GATEWAY);
        }
        return $this->holidays();
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function swaps(): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return new JSONResponse($this->swaps->overview($this->uid));
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function swapOptions(int $eventId, int $serviceId, int $position): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return new JSONResponse(['options' => $this->swaps->options($this->uid, $eventId, $serviceId, $position)]);
    }

    private function swapCall(callable $fn): JSONResponse {
        try {
            $r = $fn();
        } catch (\InvalidArgumentException $e) {
            return $this->bad($e->getMessage());
        }
        return new JSONResponse(['swap' => $r]);
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function requestSwap(int $eventId, int $serviceId, int $position, string $kind, string $to = '', int $otherEventId = 0, int $otherServiceId = 0, int $otherPosition = 0, string $note = ''): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return $this->swapCall(fn () => $this->swaps->request($this->uid, $eventId, $serviceId, $position,
            in_array($kind, ['ask', 'trade', 'open'], true) ? $kind : 'ask', $to ?: null, $otherEventId ?: null, $otherServiceId ?: null, $otherPosition ?: null,
            mb_substr(trim($note), 0, 200) ?: null));
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function answerSwap(int $id, bool $accept): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return $this->swapCall(fn () => $this->swaps->answer($this->uid, $id, $accept));
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function takeSwap(int $id): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return $this->swapCall(fn () => $this->swaps->take($this->uid, $id));
    }

    #[NoAdminRequired]
    #[PublicPage]
    public function cancelSwap(int $id): JSONResponse {
        if ($g = $this->guest()) {
            return $g;
        }
        return $this->swapCall(fn () => $this->swaps->cancel($this->uid, $id));
    }
}
