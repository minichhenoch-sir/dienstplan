<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Feiertage und Schulferien je Bundesland.
 * Feiertage werden berechnet (kein Internet nötig), Schulferien kommen von openholidaysapi.org
 * und werden zwischengespeichert (Hintergrund-Job wöchentlich).
 */
class HolidayService {
    public const STATES = [
        'BW' => 'Baden-Württemberg', 'BY' => 'Bayern', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen',
        'HH' => 'Hamburg', 'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen',
        'NW' => 'Nordrhein-Westfalen', 'RP' => 'Rheinland-Pfalz', 'SL' => 'Saarland', 'SN' => 'Sachsen',
        'ST' => 'Sachsen-Anhalt', 'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen',
    ];
    private const APP = Settings::APP;
    private const CACHE = 'ferien_cache';
    private const FAIL = 'ferien_fail';
    private const API = 'https://openholidaysapi.org/SchoolHolidays';

    public function __construct(
        private IAppConfig $appConfig,
        private IConfig $config,
        private IClientService $http,
        private LoggerInterface $logger,
    ) {
    }

    // ------------------------------------------------------------ Einstellungen

    /** Bundesland, das für alle gilt, solange jemand nichts anderes wählt ('' = keins). */
    public function defaultState(): string {
        $s = $this->appConfig->getValueString(self::APP, 'holiday_state', '');
        return isset(self::STATES[$s]) ? $s : '';
    }

    public function saveDefault(string $state): void {
        $this->appConfig->setValueString(self::APP, 'holiday_state', isset(self::STATES[$state]) ? $state : '');
        // Ferien sofort bereitstellen, nicht erst beim ersten Anzeigen
        if (isset(self::STATES[$state]) && (time() - $this->cacheTime()) > 86400) {
            $this->refresh();
        }
    }

    /** state: 'default' (wie Voreinstellung), 'none' (aus) oder Kürzel */
    public function prefs(string $uid): array {
        $state = $this->config->getUserValue($uid, self::APP, 'holiday_state', 'default');
        if ($state !== 'default' && $state !== 'none' && !isset(self::STATES[$state])) {
            $state = 'default';
        }
        return [
            'state' => $state,
            'feiertage' => $this->config->getUserValue($uid, self::APP, 'show_feiertage', '1') === '1',
            'ferien' => $this->config->getUserValue($uid, self::APP, 'show_ferien', '1') === '1',
            'default' => $this->defaultState(),
            'states' => self::STATES,
            'ferienStand' => $this->cacheTime(),
        ];
    }

    public function savePrefs(string $uid, string $state, bool $feiertage, bool $ferien): void {
        if ($state !== 'default' && $state !== 'none' && !isset(self::STATES[$state])) {
            $state = 'default';
        }
        $this->config->setUserValue($uid, self::APP, 'holiday_state', $state);
        $this->config->setUserValue($uid, self::APP, 'show_feiertage', $feiertage ? '1' : '0');
        $this->config->setUserValue($uid, self::APP, 'show_ferien', $ferien ? '1' : '0');
    }

    public function effectiveState(string $uid): string {
        $s = $this->prefs($uid)['state'];
        return $s === 'none' ? '' : ($s === 'default' ? $this->defaultState() : $s);
    }

    /** Daten für die Oberfläche: Feiertage und Ferien der Jahre $y1..$y2 im gewählten Bundesland */
    public function forUser(string $uid, int $y1, int $y2): array {
        $p = $this->prefs($uid);
        $st = $this->effectiveState($uid);
        $ferien = [];
        if ($st !== '' && $p['ferien']) {
            foreach ($this->schoolHolidays($st) as $f) {
                if ($f['to'] >= "$y1-01-01" && $f['from'] <= "$y2-12-31") {
                    $ferien[] = $f;
                }
            }
        }
        return [
            'state' => $st,
            'stateName' => self::STATES[$st] ?? '',
            'feiertage' => $st !== '' && $p['feiertage'] ? $this->publicHolidays($st, $y1, $y2) : [],
            'ferien' => $ferien,
        ];
    }

    // ------------------------------------------------------------ Feiertage

    /** @return array<int,array{date:string,name:string}> */
    public function publicHolidays(string $st, int $y1, int $y2): array {
        $out = [];
        for ($y = $y1; $y <= $y2; $y++) {
            $e = $this->easter($y);
            $add = function (\DateTimeImmutable $d, string $name) use (&$out) {
                $out[] = ['date' => $d->format('Y-m-d'), 'name' => $name];
            };
            $fix = fn (int $m, int $d) => new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d));
            $in = fn (array $list) => in_array($st, $list, true);

            $add($fix(1, 1), 'Neujahr');
            if ($in(['BW', 'BY', 'ST'])) {
                $add($fix(1, 6), 'Heilige Drei Könige');
            }
            if (($st === 'BE' && $y >= 2019) || ($st === 'MV' && $y >= 2023)) {
                $add($fix(3, 8), 'Internationaler Frauentag');
            }
            $add($e->modify('-2 days'), 'Karfreitag');
            $add($e, 'Ostersonntag');
            $add($e->modify('+1 day'), 'Ostermontag');
            $add($fix(5, 1), 'Tag der Arbeit');
            $add($e->modify('+39 days'), 'Christi Himmelfahrt');
            $add($e->modify('+49 days'), 'Pfingstsonntag');
            $add($e->modify('+50 days'), 'Pfingstmontag');
            if ($in(['BW', 'BY', 'HE', 'NW', 'RP', 'SL'])) {
                $add($e->modify('+60 days'), 'Fronleichnam');
            }
            if ($st === 'SL') {
                $add($fix(8, 15), 'Mariä Himmelfahrt');
            }
            if ($st === 'TH' && $y >= 2019) {
                $add($fix(9, 20), 'Weltkindertag');
            }
            $add($fix(10, 3), 'Tag der Deutschen Einheit');
            if ($in(['BB', 'MV', 'SN', 'ST', 'TH']) || ($in(['HB', 'HH', 'NI', 'SH']) && $y >= 2018)) {
                $add($fix(10, 31), 'Reformationstag');
            }
            if ($in(['BW', 'BY', 'NW', 'RP', 'SL'])) {
                $add($fix(11, 1), 'Allerheiligen');
            }
            if ($st === 'SN') {
                $d = $fix(11, 22); // Mittwoch vor dem 23. November
                while ((int)$d->format('N') !== 3) {
                    $d = $d->modify('-1 day');
                }
                $add($d, 'Buß- und Bettag');
            }
            $add($fix(12, 25), '1. Weihnachtstag');
            $add($fix(12, 26), '2. Weihnachtstag');
        }
        usort($out, fn ($a, $b) => strcmp($a['date'], $b['date']));
        return $out;
    }

    /** Ostersonntag (gregorianisch, Gauß/Meeus) – ohne PHP-Erweiterung „calendar“ */
    private function easter(int $y): \DateTimeImmutable {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day));
    }

    // ------------------------------------------------------------ Schulferien

    private function cache(): array {
        $c = json_decode($this->appConfig->getValueString(self::APP, self::CACHE, ''), true);
        return is_array($c) && isset($c['data']) && is_array($c['data']) ? $c : ['time' => 0, 'data' => []];
    }

    public function cacheTime(): int {
        return (int)($this->cache()['time'] ?? 0);
    }

    /** @return array<int,array{from:string,to:string,name:string}> */
    public function schoolHolidays(string $st): array {
        $c = $this->cache();
        if (!$c['data']) {
            // noch nie geholt: einmal versuchen (bei Fehler höchstens stündlich neu)
            $fail = (int)$this->appConfig->getValueString(self::APP, self::FAIL, '0');
            if (time() - $fail > 3600) {
                $this->refresh();
                $c = $this->cache();
            }
        }
        return $c['data'][$st] ?? [];
    }

    /** Alle Bundesländer neu holen (Hintergrund-Job, Admin-Knopf). Alte Daten bleiben bei Fehlern erhalten. */
    public function refresh(): bool {
        $y = (int)date('Y');
        $client = $this->http->newClient();
        $data = [];
        try {
            foreach (array_keys(self::STATES) as $st) {
                $res = $client->get(self::API, [
                    'query' => [
                        'countryIsoCode' => 'DE', 'subdivisionCode' => 'DE-' . $st, 'languageIsoCode' => 'DE',
                        'validFrom' => ($y - 1) . '-01-01', 'validTo' => ($y + 2) . '-12-31',
                    ],
                    'headers' => ['Accept' => 'application/json'],
                    'timeout' => 8,
                ]);
                $list = json_decode((string)$res->getBody(), true);
                if (!is_array($list)) {
                    throw new \RuntimeException('Ungültige Antwort für ' . $st);
                }
                $rows = [];
                foreach ($list as $r) {
                    $from = substr((string)($r['startDate'] ?? ''), 0, 10);
                    $to = substr((string)($r['endDate'] ?? ''), 0, 10);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                        continue;
                    }
                    $name = '';
                    foreach ((array)($r['name'] ?? []) as $n) {
                        if ($name === '' || ($n['language'] ?? '') === 'DE') {
                            $name = (string)($n['text'] ?? $name);
                        }
                    }
                    $rows[] = ['from' => $from, 'to' => $to, 'name' => $name ?: 'Ferien'];
                }
                usort($rows, fn ($a, $b) => strcmp($a['from'], $b['from']));
                $data[$st] = $rows;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Schulferien konnten nicht geladen werden: ' . $e->getMessage(), ['app' => self::APP]);
            $this->appConfig->setValueString(self::APP, self::FAIL, (string)time());
            return false;
        }
        $this->appConfig->setValueString(self::APP, self::CACHE, json_encode(['time' => time(), 'data' => $data]));
        return true;
    }
}
