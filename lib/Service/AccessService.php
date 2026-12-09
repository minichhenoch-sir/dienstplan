<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;

/**
 * Dienstplan-Zugang für Personen ohne Nextcloud-Konto.
 * Sie melden sich auf der eigenen Anmeldeseite des Dienstplans mit Benutzername und Passwort an und kommen
 * nur in den Dienstplan – für Nextcloud selbst sind sie nicht angemeldet.
 *
 * Sitzung: Wert in der Nextcloud-Sitzung (Person + Stand des Passworts). „Angemeldet bleiben“: eigenes Cookie
 * „Selektor:Prüfwert“, in der Datenbank nur der Hash des Prüfwerts. Neues Passwort oder Sperre meldet überall ab.
 */
class AccessService {
    public const COOKIE = 'dienstplan_login';
    public const REMEMBER_DAYS = 90;
    public const INVITE_DAYS = 14;
    public const MIN_PASSWORD = 8;
    private const KEY = 'dienstplan_ext';

    private ?string $uid = null;

    public function __construct(
        private IUserSession $userSession,
        private ISession $session,
        private IRequest $request,
        private Store $store,
        private IHasher $hasher,
        private ISecureRandom $random,
    ) {
    }

    /** Angemeldete Person: Nextcloud-Konto (uid) oder Dienstplan-Zugang („ext:<id>“), sonst ''. */
    public function uid(): string {
        if ($this->uid !== null) {
            return $this->uid;
        }
        $nc = $this->userSession->getUser()?->getUID();
        if ($nc) {
            return $this->uid = $nc;
        }
        return $this->uid = $this->extFromSession() ?? $this->extFromCookie() ?? '';
    }

    public function isExtSession(): bool {
        return Settings::isExternal($this->uid());
    }

    private function valid(?array $row): bool {
        return $row !== null && !empty($row['login']) && !empty($row['pw_hash']) && empty($row['login_off']);
    }

    private function extFromSession(): ?string {
        $v = json_decode((string)$this->session->get(self::KEY), true);
        if (!is_array($v) || !isset($v['id'], $v['v'])) {
            return null;
        }
        $row = $this->store->personRow((int)$v['id']);
        if (!$this->valid($row) || (int)$row['pw_set'] !== (int)$v['v']) {
            $this->session->remove(self::KEY);
            return null;
        }
        return Settings::EXT . (int)$row['id'];
    }

    private function extFromCookie(): ?string {
        $c = (string)$this->request->getCookie(self::COOKIE);
        if (!preg_match('/^([A-Za-z0-9]{16,32}):([A-Za-z0-9]{32,64})$/', $c, $m)) {
            return null;
        }
        $l = $this->store->login($m[1]);
        if (!$l || (int)$l['expires'] < time() || !hash_equals((string)$l['validator'], hash('sha256', $m[2]))) {
            return null;
        }
        $row = $this->store->personRow((int)$l['person_id']);
        if (!$this->valid($row)) {
            return null;
        }
        $this->startSession($row);
        return Settings::EXT . (int)$row['id'];
    }

    private function startSession(array $row): void {
        $this->session->set(self::KEY, json_encode(['id' => (int)$row['id'], 'v' => (int)$row['pw_set']]));
    }

    public static function normalizeLogin(string $l): string {
        return mb_strtolower(trim($l));
    }

    public static function validLogin(string $l): bool {
        return (bool)preg_match('/^[a-z0-9][a-z0-9._@-]{1,63}$/', $l);
    }

    /**
     * Anmelden. @return array{uid:string,cookie:?array{value:string,expires:\DateTime}}|null null = falsch
     */
    public function login(string $login, string $password, bool $remember): ?array {
        $row = $this->store->personByLogin(self::normalizeLogin($login));
        if (!$this->valid($row) || !$this->hasher->verify($password, (string)$row['pw_hash'], $newHash)) {
            return null;
        }
        if ($newHash) {
            $this->store->updatePerson((int)$row['id'], ['pw_hash' => $newHash]);
        }
        return $this->finishLogin($row, $remember);
    }

    private function finishLogin(array $row, bool $remember): array {
        try {
            $this->session->regenerateId(true, true); // keine fremde Sitzung übernehmen
        } catch (\Throwable) {
        }
        $this->startSession($row);
        $this->store->updatePerson((int)$row['id'], ['last_login' => time()]);
        $this->uid = Settings::EXT . (int)$row['id'];
        $cookie = null;
        if ($remember) {
            $sel = $this->random->generate(24, ISecureRandom::CHAR_ALPHANUMERIC);
            $val = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
            $exp = time() + self::REMEMBER_DAYS * 86400;
            $this->store->deleteExpiredLogins(time());
            $this->store->addLogin((int)$row['id'], $sel, hash('sha256', $val), $exp);
            $cookie = ['value' => $sel . ':' . $val, 'expires' => new \DateTime('@' . $exp)];
        }
        return ['uid' => $this->uid, 'cookie' => $cookie];
    }

    /** Abmelden (dieses Gerät). */
    public function logout(): void {
        $c = (string)$this->request->getCookie(self::COOKIE);
        if (str_contains($c, ':')) {
            $this->store->deleteLogin(explode(':', $c, 2)[0]);
        }
        $this->session->remove(self::KEY);
        $this->uid = null;
    }

    // ------------------------------------------------------------ Einladung

    /** Neuen Einladungslink erzeugen (alter verfällt). @return string Schlüssel für den Link */
    public function invite(int $personId): string {
        $t = $this->random->generate(40, ISecureRandom::CHAR_ALPHANUMERIC);
        $this->store->updatePerson($personId, ['invite_hash' => hash('sha256', $t), 'invite_until' => time() + self::INVITE_DAYS * 86400]);
        return $t;
    }

    /** Person zu einem gültigen Einladungsschlüssel. */
    public function invited(string $token): ?array {
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }
        $row = $this->store->personByInvite(hash('sha256', $token));
        return $row && (int)$row['invite_until'] >= time() && !empty($row['login']) && empty($row['login_off']) ? $row : null;
    }

    /** Passwort über die Einladung setzen und gleich anmelden. @return string|array Fehlermeldung oder Anmeldung */
    public function acceptInvite(string $token, string $password, bool $remember): string|array {
        $row = $this->invited($token);
        if (!$row) {
            return 'Der Einladungslink ist ungültig oder abgelaufen. Bitte frag nach einem neuen.';
        }
        if (($err = self::passwordProblem($password)) !== null) {
            return $err;
        }
        $this->setPassword((int)$row['id'], $password);
        return $this->finishLogin($this->store->personRow((int)$row['id']), $remember);
    }

    public static function passwordProblem(string $pw): ?string {
        return mb_strlen($pw) < self::MIN_PASSWORD ? 'Das Passwort muss mindestens ' . self::MIN_PASSWORD . ' Zeichen haben.' : null;
    }

    /** Passwort setzen: alle anderen Sitzungen und gemerkten Anmeldungen enden. */
    public function setPassword(int $personId, string $password): void {
        $this->store->updatePerson($personId, ['pw_hash' => $this->hasher->hash($password), 'pw_set' => time(), 'invite_hash' => null, 'invite_until' => 0]);
        $this->store->deleteLogins($personId);
        if ($this->uid === Settings::EXT . $personId) {
            $this->startSession($this->store->personRow($personId)); // eigenes Gerät bleibt angemeldet
        }
    }

    /** Eigenes Passwort ändern (angemeldete Person ohne Konto). */
    public function changeOwnPassword(string $old, string $new): ?string {
        if (!$this->isExtSession()) {
            return 'Nur für den Dienstplan-Zugang.';
        }
        $id = (int)substr($this->uid(), strlen(Settings::EXT));
        $row = $this->store->personRow($id);
        if (!$row || !$this->hasher->verify($old, (string)$row['pw_hash'])) {
            return 'Das bisherige Passwort stimmt nicht.';
        }
        if (($err = self::passwordProblem($new)) !== null) {
            return $err;
        }
        $this->setPassword($id, $new);
        return null;
    }

    /** Zugang sperren bzw. entsperren; Sperren meldet überall ab. */
    public function setOff(int $personId, bool $off): void {
        $this->store->updatePerson($personId, ['login_off' => $off ? 1 : 0] + ($off ? ['pw_set' => time()] : []));
        if ($off) {
            $this->store->deleteLogins($personId);
        }
    }
}
