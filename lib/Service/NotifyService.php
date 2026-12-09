<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\AppInfo\Application;
use OCA\Dienstplan\Db\Store;
use OCP\Accounts\IAccountManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/** Nextcloud-Benachrichtigungen und E-Mails. Fehler beim Senden brechen nie die eigentliche Aktion ab. */
class NotifyService {
    private const WD = ['', 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.', 'So.'];

    public function __construct(
        private INotificationManager $notifications,
        private IMailer $mailer,
        private IUserManager $users,
        private IConfig $config,
        private IURLGenerator $url,
        private IDBConnection $db,
        private Settings $settings,
        private TeamService $teams,
        private Store $store,
        private LoggerInterface $logger,
        private SmsService $sms,
        private IAccountManager $accounts,
        private PushService $push,
    ) {
    }

    // ---------------------------------------------------------- Einstellungen

    /**
     * sms = Minuten vor Beginn für die SMS-Erinnerung (0 = keine SMS), phone = eigene Handynummer,
     * profilePhone = Nummer aus dem Nextcloud-Profil (wird genommen, wenn keine eigene eingetragen ist).
     */
    public function prefs(string $uid): array {
        $r = json_decode($this->config->getUserValue($uid, Settings::APP, 'reminders', 'null'), true);
        if (Settings::isExternal($uid)) {
            // Person ohne Konto: Vorgabe Mail (falls Adresse hinterlegt), Erinnerung 1 Tag vorher, SMS 1 Tag vorher wenn Handynummer da;
            // mit Dienstplan-Zugang stellt sie das selbst ein (gespeichert wie bei Konten unter der Kennung „ext:<id>“)
            $phone = $this->settings->personPhone($uid);
            return [
                'mail' => $this->config->getUserValue($uid, Settings::APP, 'notify_mail', '1') === '1',
                'reminders' => is_array($r) ? array_values(array_map('intval', $r)) : [24 * 60],
                'email' => $this->settings->email($uid),
                'sms' => (int)$this->config->getUserValue($uid, Settings::APP, 'sms_minutes', $phone ? '1440' : '0'),
                'phone' => $phone, 'profilePhone' => null, 'smsAvailable' => $this->sms->enabled(),
                'external' => true, 'pushAvailable' => PushService::available(),
            ];
        }
        return [
            'pushAvailable' => PushService::available(),
            'mail' => $this->config->getUserValue($uid, Settings::APP, 'notify_mail', '1') === '1',
            'reminders' => is_array($r) ? array_values(array_map('intval', $r)) : [24 * 60],
            'email' => $this->users->get($uid)?->getEMailAddress(),
            'sms' => (int)$this->config->getUserValue($uid, Settings::APP, 'sms_minutes', '0'),
            'phone' => $this->config->getUserValue($uid, Settings::APP, 'sms_phone', '') ?: null,
            'profilePhone' => $this->profilePhone($uid),
            'smsAvailable' => $this->sms->enabled(),
        ];
    }

    private function profilePhone(string $uid): ?string {
        try {
            $u = $this->users->get($uid);
            $v = $u ? trim((string)$this->accounts->getAccount($u)->getProperty(IAccountManager::PROPERTY_PHONE)->getValue()) : '';
            return $v !== '' ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Nummer, an die SMS gehen (eigene, sonst aus dem Profil), oder null */
    public function smsNumber(string $uid): ?string {
        $p = $this->prefs($uid);
        return SmsService::normalize((string)($p['phone'] ?? '')) ?? SmsService::normalize((string)($p['profilePhone'] ?? ''));
    }

    /**
     * @param int[] $reminders Minuten vor Beginn
     * @param int|null $sms Minuten vor Beginn für die SMS (0 = aus, null = unverändert)
     * @return string|null Fehlermeldung
     */
    public function savePrefs(string $uid, bool $mail, array $reminders, ?int $sms = null, ?string $phone = null, ?string $email = null): ?string {
        $ext = Settings::isExternal($uid);
        $pid = $ext ? (int)substr($uid, strlen(Settings::EXT)) : 0;
        if ($ext && $email !== null) {
            $email = trim($email);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return 'Die E-Mail-Adresse ist ungültig.';
            }
            $this->store->updatePerson($pid, ['email' => $email === '' ? null : mb_substr($email, 0, 254)]);
            $this->settings->resetPersons();
        }
        $r = array_values(array_unique(array_filter(array_map('intval', $reminders), fn ($m) => $m >= 5 && $m <= 14 * 24 * 60)));
        sort($r);
        $this->config->setUserValue($uid, Settings::APP, 'notify_mail', $mail ? '1' : '0');
        $this->config->setUserValue($uid, Settings::APP, 'reminders', json_encode(array_slice($r, 0, 5)));
        if ($phone !== null) {
            $phone = trim($phone);
            if ($phone !== '' && SmsService::normalize($phone) === null) {
                return 'Die Handynummer ist ungültig (z. B. 0171 1234567 oder +49 171 1234567).';
            }
            if ($ext) {
                $this->store->updatePerson($pid, ['phone' => $phone === '' ? null : SmsService::normalize($phone)]);
                $this->settings->resetPersons();
            } else {
                $this->config->setUserValue($uid, Settings::APP, 'sms_phone', $phone === '' ? '' : SmsService::normalize($phone));
            }
        }
        if ($sms !== null) {
            $sms = $sms <= 0 ? 0 : max(5, min(14 * 24 * 60, $sms));
            $this->config->setUserValue($uid, Settings::APP, 'sms_minutes', (string)$sms);
            if ($sms > 0 && !$this->smsNumber($uid)) {
                return 'Gespeichert – aber ohne Handynummer kommt keine SMS an.';
            }
        }
        return null;
    }

    /** Test-SMS an die eigene Nummer. @return string|null Fehlermeldung */
    public function testSms(string $uid): ?string {
        if (!$this->sms->enabled()) {
            return 'SMS-Versand ist nicht eingerichtet.';
        }
        $to = $this->smsNumber($uid);
        if (!$to) {
            return 'Keine Handynummer eingetragen.';
        }
        return $this->sms->send($to, 'Dienstplan: Test-SMS – der SMS-Versand funktioniert.');
    }

    // ---------------------------------------------------------------- Senden

    public function when(int $ts): string {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone($this->settings->timezone());
        return self::WD[(int)$d->format('N')] . ' ' . $d->format('d.m.Y') . ', ' . $d->format('H:i') . ' Uhr';
    }

    public function appLink(): string {
        return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.app');
    }

    /**
     * Einladung zum Dienstplan-Zugang per Mail und/oder SMS.
     * @return array{mail:bool,sms:bool}
     */
    public function sendInvite(string $uid, string $login, string $link): array {
        $res = ['mail' => false, 'sms' => false];
        $to = $this->settings->email($uid);
        if ($to) {
            try {
                $tpl = $this->mailer->createEMailTemplate(Application::APP_ID . '.invite', []);
                $tpl->setSubject('Dienstplan: Einladung zu deinem Zugang');
                $tpl->addHeader();
                $tpl->addHeading('Dein Zugang zum Dienstplan');
                $tpl->addBodyText('Hallo ' . $this->settings->displayName($uid) . ', du kannst jetzt selbst in den Dienstplan schauen, Dienste tauschen und deine Erinnerungen einstellen.');
                $tpl->addBodyText('Dein Benutzername: ' . $login);
                $tpl->addBodyText('Über den Knopf legst du dein Passwort fest (der Link gilt ' . AccessService::INVITE_DAYS . ' Tage).');
                $tpl->addBodyButton('Passwort festlegen', $link);
                $tpl->addFooter();
                $msg = $this->mailer->createMessage();
                $msg->setTo([$to => $this->settings->displayName($uid)]);
                $msg->useTemplate($tpl);
                $res['mail'] = !$this->mailer->send($msg); // Rückgabe: fehlgeschlagene Empfänger
            } catch (\Throwable $e) {
                $this->logger->warning('Einladung per Mail an ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
            }
        }
        $phone = $this->settings->personPhone($uid);
        if ($phone && $this->sms->enabled()) {
            $res['sms'] = $this->sms->send($phone, 'Dienstplan: Dein Zugang (Benutzername ' . $login . '). Passwort festlegen: ' . $link) === null;
        }
        return $res;
    }

    private function link(): string {
        return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index');
    }

    /**
     * @param string $object Kennung für spätere Aufräumarbeiten (z. B. "swap")
     */
    public function send(string $uid, string $subject, string $text, string $long = '', string $object = 'plan', string $objectId = '0', bool $mail = true): void {
        // Push an alle Geräte, auf denen die Person es eingeschaltet hat
        try {
            $this->push->send($uid, 'Dienstplan', $text . ($long !== '' ? "\n" . mb_substr($long, 0, 300) : ''), $object . ':' . $objectId);
        } catch (\Throwable $e) {
            $this->logger->warning('Push an ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
        }
        if (Settings::isExternal($uid)) {
            // Person ohne Konto: keine Nextcloud-Benachrichtigung, Mail (wenn Adresse hinterlegt und gewünscht)
            if ($mail && $this->prefs($uid)['mail']) {
                $this->mail($uid, $text, $long);
            }
            return;
        }
        if ($uid === '' || !$this->users->userExists($uid)) {
            return;
        }
        try {
            $n = $this->notifications->createNotification();
            $n->setApp(Application::APP_ID)
                ->setUser($uid)
                ->setDateTime(new \DateTime())
                ->setObject($object, $objectId)
                ->setSubject($subject, ['text' => mb_substr($text, 0, 240), 'long' => mb_substr($long, 0, 3000)])
                ->setLink($this->link());
            $this->notifications->notify($n);
        } catch (\Throwable $e) {
            $this->logger->warning('Benachrichtigung an ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
        }
        if ($mail && $this->prefs($uid)['mail']) {
            $this->mail($uid, $text, $long);
        }
    }

    public function mail(string $uid, string $text, string $long = ''): bool {
        $ext = Settings::isExternal($uid);
        $to = $this->settings->email($uid);
        if (!$to) {
            return false;
        }
        try {
            $tpl = $this->mailer->createEMailTemplate(Application::APP_ID . '.notice', []);
            $tpl->setSubject('Dienstplan: ' . $text);
            $tpl->addHeader();
            $tpl->addHeading('Dienstplan');
            $tpl->addBodyText($text);
            foreach (array_filter(explode("\n", $long)) as $line) {
                $tpl->addBodyText($line);
            }
            if (!$ext) {
                $tpl->addBodyButton('Dienstplan öffnen', $this->link());
            } elseif ($this->settings->person($uid)['login'] ?? null) {
                $tpl->addBodyButton('Dienstplan öffnen', $this->appLink()); // Dienstplan-Zugang
            }
            $tpl->addFooter();
            $msg = $this->mailer->createMessage();
            $msg->setTo([$to => $this->settings->displayName($uid)]);
            $msg->useTemplate($tpl);
            return !$this->mailer->send($msg); // Rückgabe: fehlgeschlagene Empfänger
        } catch (\Throwable $e) {
            $this->logger->warning('E-Mail an ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
            return false;
        }
    }

    public function dismiss(string $object, string $objectId, ?string $uid = null): void {
        try {
            $n = $this->notifications->createNotification();
            $n->setApp(Application::APP_ID)->setObject($object, $objectId);
            if ($uid) {
                $n->setUser($uid);
            }
            $this->notifications->markProcessed($n);
        } catch (\Throwable) {
        }
    }

    /** Verantwortliche eines Dienstes informieren (ohne die Beteiligten). */
    public function toManagers(?int $serviceId, string $subject, string $text, string $long = '', array $except = []): void {
        foreach ($this->teams->notifyManagers($serviceId) as $m) {
            if (!in_array($m, $except, true)) {
                $this->send($m, $subject, $text, $long);
            }
        }
    }

    // ------------------------------------------------------------- Anlässe

    public function slot(array $ev, int $sid, int $pos): string {
        return '„' . $this->teams->slotLabel($sid, $pos) . '“ – ' . $ev['title'] . ', ' . (!empty($ev['allweek']) ? $this->week($ev['start']) : $this->when($ev['start']));
    }

    /** „Woche Mo 09.11. – So 15.11.2026“ */
    public function week(int $ts): string {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone($this->settings->timezone());
        return 'Woche Mo ' . $d->format('d.m.') . ' – So ' . $d->modify('+6 days')->format('d.m.Y');
    }

    /**
     * Nach dem Freigeben: jede Person bekommt eine Übersicht ihrer neuen Dienste.
     * @param array<int,int[]> $published event_id => service_ids
     */
    public function published(array $published): void {
        if (!$published) {
            return;
        }
        $per = [];
        $assign = $this->store->assignments(array_keys($published));
        foreach ($published as $id => $sids) {
            $ev = $this->store->event($id);
            if (!$ev || $ev['cancelled']) {
                continue;
            }
            foreach ($sids as $sid) {
                foreach ($assign[$id][$sid] ?? [] as $pos => $uid) {
                    $per[$uid][] = $this->slot($ev, $sid, $pos);
                }
            }
        }
        foreach ($per as $uid => $lines) {
            $n = count($lines);
            $this->send($uid, 'published', 'Neuer Dienstplan: Du hast ' . $n . ' neue' . ($n === 1 ? 'n Dienst' : ' Dienste') . '.', implode("\n", $lines), 'plan', (string)time());
        }
    }

    public function assignmentChanged(array $ev, int $sid, int $pos, ?string $old, ?string $new, string $by): void {
        if (empty($ev['svc'][$sid]) || $ev['end'] < time() || $old === $new) {
            return;
        }
        if ($old && $old !== $by) {
            $this->send($old, 'changed', 'Du bist nicht mehr eingeteilt: ' . $this->slot($ev, $sid, $pos), 'Geändert von ' . $this->settings->displayName($by) . '.');
        }
        if ($new && $new !== $by) {
            $this->send($new, 'changed', 'Neuer Dienst für dich: ' . $this->slot($ev, $sid, $pos), 'Eingeteilt von ' . $this->settings->displayName($by) . '.');
        }
    }

    public function eventCancelled(array $ev, bool $cancelled): void {
        if ($ev['end'] < time()) {
            return;
        }
        foreach ($this->store->assignments([$ev['id']])[$ev['id']] ?? [] as $sid => $a) {
            if (empty($ev['svc'][$sid])) {
                continue;
            }
            foreach ($a as $pos => $uid) {
                $this->send($uid, 'cancelled', ($cancelled ? 'Abgesagt: ' : 'Findet doch statt: ') . $this->slot($ev, $sid, $pos));
            }
        }
    }

    /** Termin verschoben (Datum/Uhrzeit): alle Eingeteilten der freigegebenen Dienste benachrichtigen */
    public function eventMoved(array $ev, int $oldStart): void {
        if ($ev['end'] < time() || $ev['cancelled'] || $ev['start'] === $oldStart) {
            return;
        }
        $old = !empty($ev['allweek']) ? $this->week($oldStart) : $this->when($oldStart);
        foreach ($this->store->assignments([$ev['id']])[$ev['id']] ?? [] as $sid => $a) {
            if (empty($ev['svc'][$sid])) {
                continue;
            }
            foreach ($a as $pos => $uid) {
                $this->send($uid, 'moved', 'Verschoben: ' . $this->slot($ev, $sid, $pos), 'Vorher: ' . $old);
            }
        }
    }

    // ---------------------------------------------------------- Erinnerungen

    private function markSent(string $key): bool {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('dp_sent')->values([
                'skey' => $qb->createNamedParameter($key),
                'sent' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            return true;
        } catch (\Throwable) {
            return false; // schon gesendet (Primärschlüssel)
        }
    }

    /**
     * Nachtruhe für SMS (21–8 Uhr): fällige SMS warten bis 8 Uhr – außer der Dienst beginnt vorher.
     * Beispiel: Wochendienst ab Montag 0 Uhr, „1 Tag vorher“ → SMS am Sonntag um 8 Uhr statt um Mitternacht.
     */
    private function smsQuiet(int $now, int $start): bool {
        $d = (new \DateTimeImmutable('@' . $now))->setTimezone($this->settings->timezone());
        $h = (int)$d->format('G');
        if ($h >= 8 && $h < 21) {
            return false;
        }
        $wake = $d->setTime(8, 0);
        if ($h >= 21) {
            $wake = $wake->modify('+1 day');
        }
        return $start > $wake->getTimestamp();
    }

    /** Fällige Erinnerungen senden. @return int Anzahl */
    public function sendReminders(int $now): int {
        $events = array_filter($this->store->events($now, $now + 15 * 86400), fn ($e) => !$e['cancelled'] && in_array(true, $e['svc'], true));
        $assign = $this->store->assignments(array_column($events, 'id'));
        $count = 0;
        foreach ($events as $ev) {
            foreach ($assign[$ev['id']] ?? [] as $sid => $a) {
                if (empty($ev['svc'][$sid])) {
                    continue;
                }
                foreach ($a as $pos => $uid) {
                    $p = $this->prefs($uid);
                    $others = array_map(fn ($u) => $this->settings->displayName($u), array_values(array_filter($a, fn ($u, $op) => $op !== $pos, ARRAY_FILTER_USE_BOTH)));
                    // SMS: eigener Zeitpunkt, höchstens eine je Dienst
                    if ($p['smsAvailable'] && $p['sms'] > 0 && $ev['start'] > $now && $ev['start'] - $p['sms'] * 60 <= $now
                        && !$this->smsQuiet($now, $ev['start']) && ($to = $this->smsNumber($uid)) && $this->markSent("s:{$ev['id']}:$sid:$pos:$uid")) {
                        $err = $this->sms->send($to, 'Dienstplan – Erinnerung: ' . $this->slot($ev, $sid, $pos) . ($others ? '. Mit ' . implode(', ', $others) . '.' : ''));
                        if ($err !== null) {
                            $this->logger->warning('SMS-Erinnerung an ' . $uid . ': ' . $err, ['app' => Settings::APP]);
                        } else {
                            $count++;
                        }
                    }
                    // nur die kürzeste fällige Erinnerung senden, ältere fällige nicht nachholen
                    $due = array_filter($p['reminders'], fn ($m) => $ev['start'] - $m * 60 <= $now);
                    if (!$due) {
                        continue;
                    }
                    $m = min($due);
                    if (!$this->markSent("r:{$ev['id']}:$sid:$pos:$uid:$m")) {
                        continue;
                    }
                    foreach ($due as $d) {
                        $this->markSent("r:{$ev['id']}:$sid:$pos:$uid:$d");
                    }
                    $this->send($uid, 'reminder', 'Erinnerung: ' . $this->slot($ev, $sid, $pos),
                        $others ? 'Mit ' . implode(', ', $others) . '.' : '', 'reminder', $ev['id'] . ':' . $sid . ':' . $pos);
                    $count++;
                }
            }
        }
        // alte Einträge aufräumen
        $qb = $this->db->getQueryBuilder();
        $qb->delete('dp_sent')->where($qb->expr()->lt('sent', $qb->createNamedParameter($now - 60 * 86400, IQueryBuilder::PARAM_INT)))->executeStatement();
        return $count;
    }
}
