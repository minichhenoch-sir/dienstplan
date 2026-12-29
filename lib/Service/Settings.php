<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;

/** Übergreifende Einstellungen und Rechte (Gesamtverantwortliche). */
class Settings {
    public const APP = 'dienstplan';
    /** Kennung von Personen ohne Nextcloud-Konto: „ext:<id>“ */
    public const EXT = 'ext:';

    /** @var array<int,array{id:int,name:string,email:?string}>|null */
    private ?array $persons = null;

    public function __construct(
        private IAppConfig $appConfig,
        private IConfig $config,
        private IGroupManager $groups,
        private IUserManager $users,
        private Store $store,
    ) {
    }

    // ------------------------------------------------ Personen ohne Konto

    public static function isExternal(string $uid): bool {
        return str_starts_with($uid, self::EXT);
    }

    /** @return array<int,array{id:int,name:string,email:?string}> */
    public function persons(): array {
        return $this->persons ??= $this->store->persons();
    }

    public function resetPersons(): void {
        $this->persons = null;
    }

    /** Person ohne Konto zu einer Kennung „ext:<id>“ (sonst null). */
    public function person(string $uid): ?array {
        return self::isExternal($uid) ? ($this->persons()[(int)substr($uid, strlen(self::EXT))] ?? null) : null;
    }

    /** Konto oder Person ohne Konto vorhanden? */
    public function personExists(string $uid): bool {
        return self::isExternal($uid) ? $this->person($uid) !== null : $this->userExists($uid);
    }

    /** E-Mail-Adresse (Konto bzw. Person ohne Konto). */
    public function email(string $uid): ?string {
        if (self::isExternal($uid)) {
            return $this->person($uid)['email'] ?? null;
        }
        return $this->users->get($uid)?->getEMailAddress() ?: null;
    }

    /** Handynummer einer Person ohne Konto (für SMS). */
    public function personPhone(string $uid): ?string {
        return $this->person($uid)['phone'] ?? null;
    }

    /** @return string[] ausdrücklich festgelegte Gesamtverantwortliche */
    public function leads(): array {
        $v = json_decode($this->appConfig->getValueString(self::APP, 'managers', '[]'), true);
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    public function timezone(): \DateTimeZone {
        $tz = $this->appConfig->getValueString(self::APP, 'timezone', '');
        if ($tz === '') {
            $tz = $this->config->getSystemValueString('default_timezone', 'Europe/Berlin');
        }
        try {
            return new \DateTimeZone($tz);
        } catch (\Exception) {
            return new \DateTimeZone('Europe/Berlin');
        }
    }

    /**
     * Was mit Terminen passiert, die in der Kalender-App im Team- bzw. gemeinsamen Kalender angelegt werden:
     * 'create' nur anlegen · 'draft' gleich einteilen (Entwurf) · 'publish' einteilen und freigeben
     */
    public function calImport(): string {
        $v = $this->appConfig->getValueString(self::APP, 'cal_import', 'create');
        return in_array($v, ['create', 'draft', 'publish'], true) ? $v : 'create';
    }

    public function setCalImport(string $mode): void {
        $this->appConfig->setValueString(self::APP, 'cal_import', in_array($mode, ['create', 'draft', 'publish'], true) ? $mode : 'create');
    }

    /**
     * Wer darf (neben den Gesamtverantwortlichen) eintragen, wer dient?
     * managers: Verantwortliche der Dienste (alle Gruppen) · leaders: Dirigenten (nur ihre eigenen Gruppen) · people: einzelne Personen (alle Gruppen)
     * @return array{managers:bool,leaders:bool,people:string[]}
     */
    public function castEditors(): array {
        $v = json_decode($this->appConfig->getValueString(self::APP, 'cast_editors', '{}'), true) ?: [];
        return ['managers' => !empty($v['managers']), 'leaders' => !empty($v['leaders']), 'people' => array_values(array_filter((array)($v['people'] ?? []), 'is_string'))];
    }

    public function setCastEditors(bool $managers, bool $leaders, array $people): void {
        $this->appConfig->setValueString(self::APP, 'cast_editors', json_encode(['managers' => $managers, 'leaders' => $leaders, 'people' => array_values($people)]));
    }

    /** Welche Dienste darf eine Person am selben Termin zusammen übernehmen? @return array<int,array{0:int,1:int}> */
    public function combine(): array {
        $v = json_decode($this->appConfig->getValueString(self::APP, 'combine', '[]'), true);
        return array_values(array_map(fn ($p) => [(int)$p[0], (int)$p[1]], array_filter(is_array($v) ? $v : [], fn ($p) => is_array($p) && count($p) === 2)));
    }

    public function setCombine(array $pairs): void {
        $this->appConfig->setValueString(self::APP, 'combine', json_encode(array_values($pairs)));
    }

    /**
     * Druckblatt „Wer dient?“: Regeln je Standardveranstaltung. mode: '' = drucken, 'cast' = nur, wenn jemand dient oder ein Hinweis
     * dasteht, 'never' = nie; except: nicht an Tagen, an denen eine Veranstaltung mit diesem Text im Titel stattfindet.
     * @return array<string,array{mode:string,except:string}>
     */
    public function castPrint(): array {
        $v = json_decode($this->appConfig->getValueString(self::APP, 'cast_print', '{}'), true);
        $out = [];
        foreach (is_array($v) ? $v : [] as $title => $r) {
            $out[(string)$title] = ['mode' => in_array($r['mode'] ?? '', ['cast', 'never'], true) ? $r['mode'] : '', 'except' => (string)($r['except'] ?? '')];
        }
        return $out;
    }

    public function setCastPrint(array $rules): void {
        $this->appConfig->setValueString(self::APP, 'cast_print', json_encode((object)$rules));
    }

    /** Gemeinsamer Kalender aller Dienste (ein Eintrag je Termin): Besitzer ('' = aus) und Freigaben */
    public function sharedAllOwner(): string {
        return $this->appConfig->getValueString(self::APP, 'shared_all_owner', '');
    }

    public function setSharedAllOwner(string $uid): void {
        $this->appConfig->setValueString(self::APP, 'shared_all_owner', $uid);
        if ($uid === '') {
            $this->appConfig->setValueString(self::APP, 'shared_all_with', '[]');
        }
    }

    public function sharedAllWith(): array {
        $v = json_decode($this->appConfig->getValueString(self::APP, 'shared_all_with', '[]'), true);
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    public function setSharedAllWith(array $hrefs): void {
        $this->appConfig->setValueString(self::APP, 'shared_all_with', json_encode(array_values($hrefs)));
    }

    public function saveLeads(array $uids): void {
        $m = array_values(array_unique(array_filter($uids, fn ($u) => is_string($u) && $this->users->userExists($u))));
        $this->appConfig->setValueString(self::APP, 'managers', json_encode($m));
    }

    public function isAdmin(string $uid): bool {
        return $uid !== '' && $this->groups->isAdmin($uid);
    }

    /** Gesamtverantwortlich: legt Dienste und Termine an (Admins immer). */
    public function isLead(string $uid): bool {
        return $this->isAdmin($uid) || in_array($uid, $this->leads(), true);
    }

    /** @return array<string,string> uid => Anzeigename (aktive Konten einer Gruppe) */
    public function groupUsers(string $gid): array {
        if ($gid === '' || !($group = $this->groups->get($gid))) {
            return [];
        }
        $out = [];
        foreach ($group->getUsers() as $u) {
            if ($u->isEnabled()) {
                $out[$u->getUID()] = $u->getDisplayName();
            }
        }
        return $out;
    }

    /** @return string[] Nextcloud-Admins */
    public function admins(): array {
        return array_map('strval', array_keys($this->groupUsers('admin')));
    }

    public function groupList(): array {
        $out = [];
        foreach ($this->groups->search('') as $g) {
            $out[] = ['id' => $g->getGID(), 'name' => $g->getDisplayName()];
        }
        return $out;
    }

    /** Nextcloud-Konto vorhanden? (Personen ohne Konto zählen hier nicht) */
    public function userExists(string $uid): bool {
        return $uid !== '' && !self::isExternal($uid) && $this->users->userExists($uid);
    }

    public function displayName(string $uid): string {
        if (self::isExternal($uid)) {
            return $this->person($uid)['name'] ?? 'Unbekannte Person';
        }
        $u = $this->users->get($uid);
        return $u ? $u->getDisplayName() : $uid;
    }

    /** Konten suchen (für das Hinzufügen von Personen). */
    public function searchUsers(string $q, int $limit = 10): array {
        $out = [];
        foreach ($this->users->searchDisplayName($q, $limit) as $u) {
            if ($u->isEnabled()) {
                $out[] = ['uid' => $u->getUID(), 'name' => $u->getDisplayName()];
            }
        }
        return $out;
    }

    /** Personen ohne Konto suchen (Teil des Namens oder der E-Mail-Adresse). */
    public function searchPersons(string $q, int $limit = 10): array {
        $out = [];
        $q = mb_strtolower($q);
        foreach ($this->persons() as $p) {
            if (str_contains(mb_strtolower($p['name']), $q) || str_contains(mb_strtolower((string)$p['email']), $q)) {
                $out[] = ['uid' => self::EXT . $p['id'], 'name' => $p['name'], 'external' => true];
            }
        }
        return array_slice($out, 0, $limit);
    }
}
