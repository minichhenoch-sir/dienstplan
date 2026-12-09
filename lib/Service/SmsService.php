<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * SMS-Versand für Erinnerungen. Zwei Wege:
 * - Anbieter im Internet: seven.io oder Twilio (kostet je SMS)
 * - eigenes Android-Handy mit der App „SMS Gateway for Android“ (lokal im Netz oder über deren Cloud)
 * Zugangsdaten stehen als „sensibel“ in der App-Konfiguration und gehen nie an die Oberfläche zurück.
 */
class SmsService {
    public const PROVIDERS = ['', 'seven', 'twilio', 'android', 'http'];
    /** Felder je Weg; Geheimnisse werden nie ausgegeben */
    private const FIELDS = ['seven_key', 'seven_from', 'twilio_sid', 'twilio_token', 'twilio_from', 'android_url', 'android_user', 'android_pass',
        'http_url', 'http_method', 'http_format', 'http_headers', 'http_body', 'http_user', 'http_secret', 'http_ok'];
    private const SECRET = ['seven_key', 'twilio_token', 'android_pass', 'http_secret'];

    public function __construct(
        private IAppConfig $appConfig,
        private IClientService $http,
        private LoggerInterface $logger,
    ) {
    }

    public function provider(): string {
        $p = $this->appConfig->getValueString(Settings::APP, 'sms_provider', '');
        return in_array($p, self::PROVIDERS, true) ? $p : '';
    }

    public function enabled(): bool {
        return $this->provider() !== '';
    }

    private function get(string $k): string {
        return $this->appConfig->getValueString(Settings::APP, 'sms_' . $k, '');
    }

    /** Einstellungen für die Oberfläche (nur Admins): Geheimnisse nur als „gesetzt“ */
    public function adminConfig(): array {
        $out = ['provider' => $this->provider()];
        foreach (self::FIELDS as $f) {
            $out[$f] = in_array($f, self::SECRET, true) ? '' : $this->get($f);
        }
        foreach (self::SECRET as $f) {
            $out[$f . '_set'] = $this->get($f) !== '';
        }
        return $out;
    }

    /** Leere Geheimnis-Felder lassen den gespeicherten Wert unverändert. */
    public function saveConfig(array $b): void {
        $p = (string)($b['provider'] ?? '');
        $this->appConfig->setValueString(Settings::APP, 'sms_provider', in_array($p, self::PROVIDERS, true) ? $p : '');
        foreach (self::FIELDS as $f) {
            if (!array_key_exists($f, $b)) {
                continue;
            }
            $v = trim((string)$b[$f]);
            $secret = in_array($f, self::SECRET, true);
            if ($secret && $v === '' && empty($b[$f . '_clear'])) {
                continue;
            }
            if ($f === 'http_method') {
                $v = in_array($v, ['POST', 'GET', 'PUT'], true) ? $v : 'POST';
            } elseif ($f === 'http_format') {
                $v = in_array($v, ['json', 'form', 'text'], true) ? $v : 'json';
            }
            if ($f === 'android_url') {
                $v = rtrim($v, '/');
            }
            $this->appConfig->setValueString(Settings::APP, 'sms_' . $f, mb_substr($v, 0, $f === 'http_body' || $f === 'http_headers' ? 4000 : 500), false, $secret);
        }
    }

    /**
     * Telefonnummer ins internationale Format bringen (+49…). Ohne Ländervorwahl wird Deutschland angenommen.
     * @return string|null null = keine gültige Nummer
     */
    public static function normalize(string $n): ?string {
        $n = trim($n);
        if ($n === '') {
            return null;
        }
        $plus = str_starts_with($n, '+');
        $d = preg_replace('/\D+/', '', $n);
        if ($d === '') {
            return null;
        }
        if ($plus) {
            $out = '+' . $d;
        } elseif (str_starts_with($d, '00')) {
            $out = '+' . substr($d, 2);
        } elseif (str_starts_with($d, '0')) {
            $out = '+49' . substr($d, 1);
        } else {
            $out = '+' . $d;
        }
        return preg_match('/^\+[1-9]\d{6,14}$/', $out) ? $out : null;
    }

    /** SMS senden. @return string|null Fehlermeldung, null = gesendet */
    public function send(string $to, string $text): ?string {
        $to = self::normalize($to);
        if ($to === null) {
            return 'Ungültige Handynummer.';
        }
        $text = mb_substr($text, 0, 300);
        try {
            return match ($this->provider()) {
                'seven' => $this->seven($to, $text),
                'twilio' => $this->twilio($to, $text),
                'android' => $this->android($to, $text),
                'http' => $this->custom($to, $text),
                default => 'SMS-Versand ist nicht eingerichtet.',
            };
        } catch (\Throwable $e) {
            $this->logger->warning('SMS an ' . $to . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
            return 'SMS fehlgeschlagen: ' . $e->getMessage();
        }
    }

    private function seven(string $to, string $text): ?string {
        $key = $this->get('seven_key');
        if ($key === '') {
            return 'Kein API-Schlüssel für seven.io hinterlegt.';
        }
        $form = ['to' => ltrim($to, '+'), 'text' => $text];
        if (($from = $this->get('seven_from')) !== '') {
            $form['from'] = $from;
        }
        $r = $this->http->newClient()->post('https://gateway.seven.io/api/sms', [
            'headers' => ['X-Api-Key' => $key, 'Accept' => 'application/json'],
            'form_params' => $form,
            'timeout' => 20,
        ]);
        $body = (string)$r->getBody();
        $j = json_decode($body, true);
        $code = is_array($j) ? (string)($j['success'] ?? '') : trim(strtok($body, "\n"));
        if ($code !== '100' && $code !== '101') {
            return 'seven.io meldet Fehler ' . ($code !== '' ? $code : mb_substr($body, 0, 80)) . ' (siehe docs.seven.io, Rückgabewerte).';
        }
        return null;
    }

    private function twilio(string $to, string $text): ?string {
        $sid = $this->get('twilio_sid');
        $token = $this->get('twilio_token');
        $from = $this->get('twilio_from');
        if ($sid === '' || $token === '' || $from === '') {
            return 'Für Twilio fehlen Account SID, Token oder Absender.';
        }
        $this->http->newClient()->post('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json', [
            'auth' => [$sid, $token],
            'form_params' => ['To' => $to, 'From' => $from, 'Body' => $text],
            'timeout' => 20,
        ]);
        return null; // Fehler (4xx/5xx) kommen als Ausnahme
    }

    /**
     * Eigener SMS-Dienst: Adresse, Kopfzeilen und Inhalt mit Platzhaltern
     * {nummer} (+49…), {nummer_ohne_plus} (49…), {text}, {schluessel} (gespeichertes Geheimnis).
     * In der Adresse werden die Werte URL-kodiert, im Inhalt passend zum Format (JSON, Formular, Text).
     */
    private function custom(string $to, string $text): ?string {
        $url = $this->get('http_url');
        if (!preg_match('~^https?://~i', $url)) {
            return 'Keine gültige Adresse für den eigenen SMS-Dienst hinterlegt.';
        }
        $vals = ['{nummer}' => $to, '{nummer_ohne_plus}' => ltrim($to, '+'), '{text}' => $text, '{schluessel}' => $this->get('http_secret')];
        $format = $this->get('http_format') ?: 'json';
        $fill = fn (string $tpl, callable $esc) => strtr($tpl, array_map($esc, $vals));
        $method = $this->get('http_method') ?: 'POST';
        $opts = ['timeout' => 20, 'headers' => [], 'nextcloud' => ['allow_local_address' => true]];
        foreach (preg_split('/\r?\n/', $this->get('http_headers')) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = array_map('trim', explode(':', $line, 2));
                if ($k !== '') {
                    $opts['headers'][$k] = $fill($v, fn ($x) => $x);
                }
            }
        }
        if (($u = $this->get('http_user')) !== '') {
            $opts['auth'] = [$u, $this->get('http_secret')];
        }
        $body = $this->get('http_body');
        if ($method !== 'GET' && $body !== '') {
            $esc = match ($format) {
                'json' => fn ($x) => substr(json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
                'form' => fn ($x) => rawurlencode($x),
                default => fn ($x) => $x,
            };
            $opts['body'] = $fill($body, $esc);
            $ct = ['json' => 'application/json', 'form' => 'application/x-www-form-urlencoded', 'text' => 'text/plain; charset=utf-8'][$format];
            if (!array_filter(array_keys($opts['headers']), fn ($k) => strcasecmp($k, 'Content-Type') === 0)) {
                $opts['headers']['Content-Type'] = $ct;
            }
        }
        $client = $this->http->newClient();
        $u = $fill($url, fn ($x) => rawurlencode($x));
        $r = match ($method) {
            'GET' => $client->get($u, $opts),
            'PUT' => $client->put($u, $opts),
            default => $client->post($u, $opts),
        };
        $ok = $this->get('http_ok');
        if ($ok !== '' && !str_contains((string)$r->getBody(), $ok)) {
            return 'Der SMS-Dienst hat geantwortet, aber ohne „' . $ok . '“: ' . mb_substr((string)$r->getBody(), 0, 120);
        }
        return null; // Fehler (4xx/5xx) kommen als Ausnahme
    }

    private function android(string $to, string $text): ?string {
        $url = $this->get('android_url');
        if ($url === '') {
            return 'Keine Adresse des Android-Handys hinterlegt.';
        }
        $opts = [
            'auth' => [$this->get('android_user'), $this->get('android_pass')],
            'headers' => ['Content-Type' => 'application/json'],
            'timeout' => 20,
            // Handy im eigenen Netz (z. B. http://192.168.1.50:8080) zulassen
            'nextcloud' => ['allow_local_address' => true],
        ];
        $client = $this->http->newClient();
        $bodyNew = json_encode(['textMessage' => ['text' => $text], 'phoneNumbers' => [$to]]);
        $bodyOld = json_encode(['message' => $text, 'phoneNumbers' => [$to]]);
        // neuere Versionen: /messages mit textMessage; ältere: /message mit message
        $last = null;
        foreach ([['/messages', $bodyNew], ['/message', $bodyNew], ['/message', $bodyOld]] as [$path, $body]) {
            try {
                $client->post($url . $path, $opts + ['body' => $body]);
                return null;
            } catch (\Throwable $e) {
                $last = $e;
                $code = method_exists($e, 'getCode') ? (int)$e->getCode() : 0;
                if (!in_array($code, [400, 404, 405, 422], true)) {
                    break; // z. B. nicht erreichbar oder falsches Passwort: weitere Versuche bringen nichts
                }
            }
        }
        throw $last ?? new \RuntimeException('unbekannter Fehler');
    }
}
