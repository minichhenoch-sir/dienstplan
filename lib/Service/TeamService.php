<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;

/**
 * Dienste (Teams) mit Mitgliedern und Rechten.
 * Mitglieder = Konten der gewählten Nextcloud-Gruppen + direkt hinzugefügte Konten und Personen ohne Konto.
 */
class TeamService {
    private ?array $servicesCache = null;
    private ?Combine $combineCache = null;
    private array $membersCache = [];

    public function __construct(private Store $store, private Settings $settings) {
    }

    public function reset(): void {
        $this->servicesCache = null;
        $this->combineCache = null;
        $this->membersCache = [];
        $this->settings->resetPersons();
    }

    /** @return array<int,array> id => Dienst */
    public function services(): array {
        return $this->servicesCache ??= $this->store->services();
    }

    public function service(int $id): ?array {
        return $this->services()[$id] ?? null;
    }

    /**
     * @return array<string,array{uid:string,name:string,experienced:bool,active:bool,manual:bool,inGroup:bool}>
     */
    /** Angaben zu einer Person ohne Konto (Kontakt und Dienstplan-Zugang) */
    private static function extInfo(?array $p): array {
        return ['external' => true, 'email' => $p['email'] ?? null, 'phone' => $p['phone'] ?? null, 'login' => $p['login'] ?? null,
            'hasPassword' => $p['hasPassword'] ?? false, 'loginOff' => $p['loginOff'] ?? false, 'invited' => $p['invited'] ?? false, 'lastLogin' => $p['lastLogin'] ?? 0];
    }

    public function members(int $serviceId): array {
        if (isset($this->membersCache[$serviceId])) {
            return $this->membersCache[$serviceId];
        }
        $svc = $this->service($serviceId);
        if (!$svc) {
            return [];
        }
        $flags = $this->store->members($serviceId);
        $n = count($svc['positions']);
        $all = range(1, max(1, $n));
        // Mitglieder aus allen Gruppen; Plätze = Vereinigung der Plätze ihrer Gruppen
        $names = [];
        $gpos = [];
        $gnames = [];
        foreach ($svc['groups'] as $g) {
            foreach ($this->settings->groupUsers($g['gid']) as $uid => $name) {
                $names[$uid] = $name;
                $gpos[$uid] = array_values(array_unique(array_merge($gpos[$uid] ?? [], $g['positions'] ?: $all)));
                $gnames[$uid][] = $g['gid'];
            }
        }
        $out = [];
        foreach ($names as $uid => $name) {
            $uid = (string)$uid; // Benutzernamen nur aus Ziffern macht PHP als Schlüssel zu Zahlen
            $f = $flags[$uid] ?? ['experienced' => true, 'active' => true, 'manual' => false, 'positions' => []]; // Neulinge werden ausdrücklich markiert
            $out[$uid] = ['uid' => $uid, 'name' => $name, 'experienced' => $f['experienced'], 'active' => $f['active'], 'manual' => $f['manual'], 'inGroup' => true,
                'positions' => $f['positions'] ?? [], 'groupPositions' => $gpos[$uid], 'groups' => $gnames[$uid]] + self::rhythmPart($f);
        }
        foreach ($flags as $uid => $f) {
            $uid = (string)$uid;
            if ($f['manual'] && !isset($out[$uid]) && $this->settings->personExists($uid)) {
                $ext = Settings::isExternal($uid);
                $out[$uid] = ['uid' => $uid, 'name' => $this->settings->displayName($uid), 'experienced' => $f['experienced'], 'active' => $f['active'], 'manual' => true, 'inGroup' => false,
                    'positions' => $f['positions'] ?? [], 'groupPositions' => $all, 'groups' => []] + self::rhythmPart($f)
                    + ($ext ? self::extInfo($this->settings->person($uid)) : []);
            }
        }
        // erlaubte Plätze = Gruppen-Plätze, ggf. je Person weiter eingeschränkt (leer = alle)
        foreach ($out as &$m) {
            $allowed = $m['positions'] ? array_values(array_intersect($m['groupPositions'], $m['positions'])) : $m['groupPositions'];
            if (!$allowed) {
                $allowed = $m['groupPositions'];
            }
            sort($allowed);
            $m['allowed'] = count($allowed) >= $n ? [] : $allowed;
        }
        unset($m);
        // Turnus: in der festgelegten Reihenfolge (ohne Stelle hinten, alphabetisch), sonst alphabetisch
        $turn = $svc['rhythm'] === 'turnus';
        uasort($out, fn ($a, $b) => ($turn ? [$a['turnus'] ?? PHP_INT_MAX] <=> [$b['turnus'] ?? PHP_INT_MAX] : 0) ?: strnatcasecmp($a['name'], $b['name']));
        return $this->membersCache[$serviceId] = $out;
    }

    private static function rhythmPart(array $f): array {
        return ['rhythmWeeks' => $f['rhythmWeeks'] ?? null, 'rhythmStart' => $f['rhythmStart'] ?? null, 'turnus' => $f['turnus'] ?? null, 'from' => $f['from'] ?? null, 'until' => $f['until'] ?? null,
            'reserve' => $f['reserve'] ?? null];
    }

    /**
     * Farbe eines Platzes: eigene Farbe oder aus der Dienstfarbe abgeleitet (Platz 1 = Dienstfarbe,
     * weitere Plätze mit verschobenem Farbton). Gleiche Rechnung wie slotColor() in js/app.js.
     */
    public static function slotColor(array $svc, int $pos): string {
        $own = $svc['posColors'][$pos - 1] ?? null;
        if ($own) {
            return $own;
        }
        $base = $svc['color'] ?: '#64748b';
        $rank = self::kindRank($svc, $pos); // mehrere Personen auf demselben Platz = eine Farbe
        return $rank < 1 ? $base : self::shiftHue($base, [0, 40, -40, 80, -80, 120, -120, 180][min(7, $rank)]);
    }

    /** Die wievielte Aufgabe des Dienstes ist dieser Platz? (0 = erste) */
    public static function kindRank(array $svc, int $pos): int {
        return (int)array_search($svc['kind'][$pos - 1] ?? 1, array_values(array_unique($svc['kind'])), true);
    }

    /** Aufgaben des Dienstes: erster Platz => alle Plätze, z. B. [1 => [1], 2 => [2, 3, 4]] */
    public static function kinds(array $svc): array {
        $out = [];
        foreach ($svc['kind'] as $i => $k) {
            $out[$k][] = $i + 1;
        }
        return $out;
    }

    /** Aufrück-Regeln je Platz (bei mehreren Personen: der erste rückt auf den ersten, der zweite auf den zweiten …) */
    public static function slotRules(array $svc): array {
        $kinds = self::kinds($svc);
        $out = [];
        foreach ($svc['rules'] ?? [] as $r) {
            $to = $kinds[$svc['kind'][$r['to'] - 1]];
            foreach ($kinds[$svc['kind'][$r['from'] - 1]] as $i => $f) {
                if (isset($to[$i])) {
                    $out[] = ['from' => $f, 'to' => $to[$i]];
                }
            }
        }
        return $out;
    }

    private static function shiftHue(string $hex, int $deg): string {
        $r = hexdec(substr($hex, 1, 2)) / 255;
        $g = hexdec(substr($hex, 3, 2)) / 255;
        $b = hexdec(substr($hex, 5, 2)) / 255;
        $mx = max($r, $g, $b);
        $mn = min($r, $g, $b);
        $l = ($mx + $mn) / 2;
        $d = $mx - $mn;
        $h = 0.0;
        $s = 0.0;
        if ($d > 0) {
            $s = $d / (1 - abs(2 * $l - 1));
            $h = $mx === $r ? fmod(($g - $b) / $d + 6, 6) : ($mx === $g ? ($b - $r) / $d + 2 : ($r - $g) / $d + 4);
            $h *= 60;
        }
        if ($s < 0.15) {
            // fast grau: Farbton verschieben bringt nichts → heller/dunkler
            $s = 0.35;
        }
        $h = fmod($h + $deg + 360, 360);
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r1, $g1, $b1] = $h < 60 ? [$c, $x, 0] : ($h < 120 ? [$x, $c, 0] : ($h < 180 ? [0, $c, $x] : ($h < 240 ? [0, $x, $c] : ($h < 300 ? [$x, 0, $c] : [$c, 0, $x]))));
        return sprintf('#%02x%02x%02x', (int)round(($r1 + $m) * 255), (int)round(($g1 + $m) * 255), (int)round(($b1 + $m) * 255));
    }

    /** Was eine Person am selben Termin zusammen übernehmen darf (ganze Dienste oder einzelne Plätze) */
    public function combine(): Combine {
        return $this->combineCache ??= new Combine($this->settings->combine(), $this->services());
    }

    public function activeMembers(int $serviceId): array {
        return array_filter($this->members($serviceId), fn ($m) => $m['active']);
    }

    /** Wer eingesetzt werden kann: aktive Mitglieder und die Reserve (auch „nur Reserve“) */
    public function usableMembers(int $serviceId): array {
        return array_filter($this->members($serviceId), fn ($m) => $m['active'] || $m['reserve'] !== null);
    }

    /** Reserveliste des Dienstes in der Reihenfolge, in der gefragt wird. @return string[] */
    public function reserves(int $serviceId): array {
        $l = array_filter($this->members($serviceId), fn ($m) => $m['reserve'] !== null);
        uasort($l, fn ($a, $b) => $a['reserve'] <=> $b['reserve']);
        return self::uids($l);
    }

    /** Gehört die Person am Tag dieses Termins zum Dienst („dabei ab … bis …“)? */
    public function memberAt(string $uid, int $serviceId, array $ev): bool {
        $m = $this->members($serviceId)[$uid] ?? null;
        return $m !== null && (new Planner($this->service($serviceId), [$uid => $m], [], new Availability([], $this->settings->timezone()), new PlanContext(), $this->settings->timezone()))->inWindow($uid, $ev);
    }

    public function isMember(string $uid, int $serviceId): bool {
        return isset($this->members($serviceId)[$uid]);
    }

    /** @return int[] Dienste, in denen die Person Mitglied ist */
    public function servicesOf(string $uid): array {
        return array_values(array_filter(array_keys($this->services()), fn ($sid) => $this->isMember($uid, $sid)));
    }

    /** Alle Personen aus allen Diensten: uid => Name */
    public function everyone(): array {
        $out = [];
        foreach (array_keys($this->services()) as $sid) {
            foreach ($this->members($sid) as $uid => $m) {
                $out[$uid] = $m['name'];
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** Kennungen aus einer Liste „uid => …“ – immer als Text (Benutzernamen nur aus Ziffern macht PHP als Schlüssel zu Zahlen). @return string[] */
    public static function uids(array $byUid): array {
        return array_map('strval', array_keys($byUid));
    }

    public function canManage(string $uid, int $serviceId): bool {
        if ($this->settings->isLead($uid)) {
            return true;
        }
        $svc = $this->service($serviceId);
        return $svc !== null && in_array($uid, $svc['managers'], true);
    }

    /** @return int[] Dienste, die die Person planen darf */
    public function managedServices(string $uid): array {
        return array_values(array_filter(array_keys($this->services()), fn ($sid) => $this->canManage($uid, $sid)));
    }

    /** Wer bei einem Dienst informiert wird: dessen Verantwortliche, sonst Gesamtverantwortliche, sonst Admins. */
    public function notifyManagers(?int $serviceId): array {
        $svc = $serviceId ? $this->service($serviceId) : null;
        if ($svc && $svc['managers']) {
            return $svc['managers'];
        }
        return $this->settings->leads() ?: $this->settings->admins();
    }

    /** Bezeichnung eines Platzes, z. B. „Technik · Aufnahme“ oder nur „Klavier“. */
    public function slotLabel(int $serviceId, int $pos): string {
        $svc = $this->service($serviceId);
        if (!$svc) {
            return 'Dienst';
        }
        $p = $svc['positions'][$pos - 1] ?? ('Platz ' . $pos);
        return (count(array_unique($svc['kind'])) === 1 && mb_strtolower($p) === mb_strtolower($svc['name'])) ? $svc['name'] : $svc['name'] . ' · ' . $p;
    }
}
