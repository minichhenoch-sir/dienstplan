<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Push-Nachrichten an Handys/Browser (Web Push) – für alle, die es auf einem Gerät einschalten.
 * Ohne Zusatzbibliothek: VAPID-Anmeldung (RFC 8292, ES256) und Verschlüsselung aes128gcm (RFC 8291) mit openssl.
 * Der Schlüssel des Absenders wird beim ersten Gebrauch erzeugt und als vertraulich gespeichert.
 */
class PushService {
    /** DER-Vorspann eines öffentlichen P-256-Schlüssels (SubjectPublicKeyInfo) vor den 65 Byte 0x04|X|Y */
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public function __construct(
        private IAppConfig $appConfig,
        private IClientService $http,
        private IURLGenerator $url,
        private Store $store,
        private LoggerInterface $logger,
    ) {
    }

    public static function available(): bool {
        return function_exists('openssl_pkey_derive') && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    public static function b64u(string $s): string {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string {
        return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    /** Öffentlicher Schlüssel des Absenders (für pushManager.subscribe). */
    public function publicKey(): string {
        $this->keys();
        return $this->appConfig->getValueString(Settings::APP, 'vapid_public', '');
    }

    /** @return \OpenSSLAsymmetricKey privater Schlüssel des Absenders */
    private function keys(): \OpenSSLAsymmetricKey {
        $pem = $this->appConfig->getValueString(Settings::APP, 'vapid_private', '');
        $k = $pem !== '' ? openssl_pkey_get_private($pem) : false;
        if (!$k) {
            $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            openssl_pkey_export($k, $pem);
            $this->appConfig->setValueString(Settings::APP, 'vapid_private', $pem, false, true);
            $this->appConfig->setValueString(Settings::APP, 'vapid_public', self::b64u(self::rawPublic($k)));
        }
        return $k;
    }

    private static function rawPublic(\OpenSSLAsymmetricKey $k): string {
        $d = openssl_pkey_get_details($k)['ec'];
        return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function publicFromRaw(string $raw): \OpenSSLAsymmetricKey|false {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return openssl_pkey_get_public($pem);
    }

    /** ECDSA-Signatur (DER) → 64 Byte r|s für JWT ES256 */
    private static function derToRaw(string $der): string {
        $off = 3 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7f) : 0);
        $rl = ord($der[$off]);
        $r = substr($der, $off + 1, $rl);
        $off += 1 + $rl + 1;
        $sl = ord($der[$off]);
        $s = substr($der, $off + 1, $sl);
        $fix = fn ($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
        return $fix($r) . $fix($s);
    }

    private function vapidHeader(string $endpoint): string {
        $p = parse_url($endpoint);
        $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $sub = $this->url->getAbsoluteURL('/');
        if (!str_starts_with($sub, 'https://')) {
            $sub = 'mailto:dienstplan@' . (parse_url($sub, PHP_URL_HOST) ?: 'localhost');
        }
        $h = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $c = self::b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub]));
        openssl_sign($h . '.' . $c, $sig, $this->keys(), OPENSSL_ALGO_SHA256);
        return 'vapid t=' . $h . '.' . $c . '.' . self::b64u(self::derToRaw($sig)) . ', k=' . $this->publicKey();
    }

    /** Inhalt nach RFC 8291 verschlüsseln (ein Datensatz). */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret, ?\OpenSSLAsymmetricKey $eph = null, ?string $salt = null): string {
        $eph ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublic($eph);
        $peer = self::publicFromRaw($uaPublic);
        if (!$peer) {
            throw new \RuntimeException('Ungültiger Geräteschlüssel');
        }
        $shared = openssl_pkey_derive($peer, $eph, 32);
        if ($shared === false) {
            throw new \RuntimeException('Schlüsselableitung fehlgeschlagen');
        }
        $salt ??= random_bytes(16);
        $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
        $ikm = substr(hash_hmac('sha256', "WebPush: info\0" . $uaPublic . $asPublic . "\x01", $prkKey, true), 0, 32);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
        $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        return $salt . pack('N', 4096) . chr(strlen($asPublic)) . $asPublic . $ct . $tag;
    }

    /**
     * Nachricht an alle Geräte einer Person. Abgemeldete Geräte (404/410) werden entfernt.
     * @return int Anzahl erfolgreich zugestellter Nachrichten
     */
    public function send(string $uid, string $title, string $body, string $tag = 'dienstplan'): int {
        if (!self::available()) {
            return 0;
        }
        $subs = $this->store->pushSubs($uid);
        if (!$subs) {
            return 0;
        }
        $payload = json_encode([
            'title' => mb_substr($title, 0, 120),
            'body' => mb_substr($body, 0, 600),
            'tag' => $tag,
            'url' => $this->url->linkToRouteAbsolute(\OCA\Dienstplan\AppInfo\Application::APP_ID . '.page.app'),
        ], JSON_UNESCAPED_UNICODE);
        $ok = 0;
        foreach ($subs as $s) {
            try {
                $data = self::encrypt($payload, self::unb64u($s['p256dh']), self::unb64u($s['auth']));
                $this->http->newClient()->post($s['endpoint'], [
                    'headers' => [
                        'Authorization' => $this->vapidHeader($s['endpoint']),
                        'Content-Encoding' => 'aes128gcm',
                        'Content-Type' => 'application/octet-stream',
                        'TTL' => '86400',
                        'Urgency' => 'normal',
                    ],
                    'body' => $data,
                    'timeout' => 15,
                ]);
                $ok++;
            } catch (\Throwable $e) {
                $code = (int)$e->getCode();
                if (in_array($code, [404, 410], true)) {
                    $this->store->deletePushSub($s['endpoint']); // Abo im Browser beendet
                } else {
                    $this->logger->warning('Push an ' . $uid . ' fehlgeschlagen: ' . $e->getMessage(), ['app' => Settings::APP]);
                }
            }
        }
        return $ok;
    }

    /** Gerät anmelden. @return string|null Fehlermeldung */
    public function subscribe(string $uid, string $endpoint, string $p256dh, string $auth, string $device): ?string {
        $p = parse_url($endpoint);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || strlen($endpoint) > 2000) {
            return 'Ungültige Push-Adresse.';
        }
        if (strlen(self::unb64u($p256dh)) !== 65 || strlen(self::unb64u($auth)) !== 16) {
            return 'Ungültige Geräteschlüssel.';
        }
        $this->store->savePushSub($uid, $endpoint, $p256dh, $auth, mb_substr($device, 0, 100) ?: null);
        return null;
    }
}
