<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Controller;

use OCA\Dienstplan\AppInfo\Application;
use OCA\Dienstplan\Service\AccessService;
use OCA\Dienstplan\Service\CastService;
use OCA\Dienstplan\Service\HolidayService;
use OCA\Dienstplan\Service\IconService;
use OCA\Dienstplan\Service\PlanService;
use OCA\Dienstplan\Service\Settings;
use OCA\Dienstplan\Service\TeamService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\IURLGenerator;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

class PageController extends Controller {
    private const WD = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    private const MONTHS = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private PlanService $plan,
        private Settings $settings,
        private TeamService $teams,
        private IURLGenerator $url,
        private IAppManager $apps,
        private Defaults $defaults,
        private IconService $icons,
        private HolidayService $holidays,
        private AccessService $access,
        private CastService $cast,
        private \OCA\Dienstplan\Db\Store $store,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    private function primary(): string {
        $c = $this->defaults->getColorPrimary();
        return preg_match('/^#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', (string)$c) ? '#' . ltrim($c, '#') : '#0082c9';
    }

    private function iconUrl(string $kind, int $size): string {
        // Farbe in der Adresse: ändert sich die Nextcloud-Farbe, gibt es eine neue Datei
        return $this->url->linkToRoute(Application::APP_ID . '.page.icon', ['kind' => $kind, 'size' => $size]) . '?c=' . substr(md5($this->primary() . $this->version()), 0, 8);
    }

    private function version(): string {
        return $this->apps->getAppVersion(Application::APP_ID);
    }

    /** Daten, die die Oberfläche zum Start braucht (in beiden Fassungen gleich). */
    private function bootParams(bool $standalone): array {
        $v = $this->version();
        $asset = fn ($f) => $this->url->linkTo(Application::APP_ID, $f) . '?v=' . $v;
        $primary = $this->primary();
        return [
            'standalone' => $standalone,
            'version' => $v,
            'uid' => $this->access->uid(),
            'displayName' => $this->access->uid() !== '' ? $this->settings->displayName($this->access->uid()) : '',
            // Dienstplan-Zugang (ohne Nextcloud-Konto): eigene Anmelde- und Abmeldeseite
            'external' => $this->access->isExtSession(),
            'logoutUrl' => $this->url->linkToRoute(Application::APP_ID . '.access.logout'),
            'base' => rtrim($this->url->linkToRoute(Application::APP_ID . '.page.index'), '/'),
            'appUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.app'),
            'embeddedUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.index'),
            'swUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.sw'),
            'manifestUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.manifest'),
            'loginUrl' => $this->access->isExtSession() || ($standalone && $this->access->uid() === '')
                ? $this->url->linkToRoute(Application::APP_ID . '.access.login')
                : $this->url->linkToRoute('core.login.showLoginForm', ['redirect_url' => $this->url->linkToRoute(Application::APP_ID . '.page.app')]),
            'css' => $asset('css/app.css'),
            'js' => $asset('js/app.js'),
            'icon' => $this->iconUrl('apple', 180),
            'icon192' => $this->iconUrl('any', 192),
            'primary' => $primary,
            'primaryText' => self::contrast($primary),
            'token' => \OCP\Util::callRegister(),
        ];
    }

    private static function contrast(string $hex): string {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        [$r, $g, $b] = array_map('hexdec', str_split(substr($hex . '000000', 0, 6), 2));
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255 > 0.6 ? '#000000' : '#ffffff';
    }

    /** In Nextcloud mit Kopfleiste. */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        $p = $this->bootParams(false);
        $r = new TemplateResponse(Application::APP_ID, 'main', ['p' => $p]);
        $csp = new ContentSecurityPolicy();
        $csp->addAllowedWorkerSrcDomain("'self'");
        $r->setContentSecurityPolicy($csp);
        return $r;
    }

    /**
     * Eigenständige Seite für die installierte App (eigenes Manifest, ohne Nextcloud-Gerüst).
     * Auch für den Dienstplan-Zugang (Personen ohne Konto); ohne Anmeldung → Anmeldeseite des Dienstplans.
     */
    #[NoAdminRequired]
    #[PublicPage]
    #[NoCSRFRequired]
    public function app(): Response {
        if ($this->access->uid() === '') {
            return new RedirectResponse($this->url->linkToRoute(Application::APP_ID . '.access.login'));
        }
        $nonce = '';
        try {
            // NC 30–35: Klasse vorhanden; der Kurzaufruf über \OC::$server fehlt ab NC 35
            $nonce = \OCP\Server::get(\OC\Security\CSP\ContentSecurityPolicyNonceManager::class)->getNonce();
        } catch (\Throwable) {
        }
        $r = new TemplateResponse(Application::APP_ID, 'app', ['p' => $this->bootParams(true), 'nonce' => $nonce] + $this->themeLinks(), TemplateResponse::RENDER_AS_BLANK);
        $csp = new ContentSecurityPolicy();
        $csp->addAllowedWorkerSrcDomain("'self'");
        $csp->addAllowedConnectDomain("'self'");
        $r->setContentSecurityPolicy($csp);
        return $r;
    }

    /**
     * Nextcloud-Design auch in der installierten App: dieselben Theming-Stylesheets wie die normale Seite
     * (System hell/dunkel per media-Abfrage, dazu die vom Nutzer gewählten Themes über data-theme-*).
     * @return array{themeCss: array<int,array{href:string,media:string}>, themes: string[]}
     */
    private function themeLinks(): array {
        $themes = [];
        try {
            if ($this->apps->isEnabledForUser('theming')) {
                $svc = \OCP\Server::get('OCA\\Theming\\Service\\ThemesService');
                $themes = array_values(array_filter(array_map('strval', (array)$svc->getEnabledThemes())));
            }
        } catch (\Throwable) {
            $themes = [];
        }
        if (!$themes && !$this->apps->isEnabledForUser('theming')) {
            return ['themeCss' => [], 'themes' => []];
        }
        $v = substr(md5($this->version() . implode(',', $themes)), 0, 8);
        $u = fn (string $id, int $plain) => $this->url->linkToRoute('theming.Theming.getThemeStylesheet', ['themeId' => $id, 'plain' => $plain, 'v' => $v]);
        $css = [
            ['href' => $u('default', 1), 'media' => ''],
            ['href' => $u('light', 1), 'media' => '(prefers-color-scheme: light)'],
            ['href' => $u('dark', 1), 'media' => '(prefers-color-scheme: dark)'],
        ];
        foreach ($themes as $id) {
            if ($id !== 'default' && preg_match('/^[a-z0-9-]+$/', $id)) {
                $css[] = ['href' => $u($id, 0), 'media' => ''];
            }
        }
        return ['themeCss' => $css, 'themes' => $themes ?: ['default']];
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function manifest(): JSONResponse {
        $primary = $this->primary();
        $icon = fn ($kind, $size, $purpose = 'any') => ['src' => $this->iconUrl($kind, $size), 'sizes' => $size . 'x' . $size, 'type' => 'image/png', 'purpose' => $purpose];
        $r = new JSONResponse([
            'id' => $this->url->linkToRoute(Application::APP_ID . '.page.app'),
            'name' => 'Dienstplan',
            'short_name' => 'Dienstplan',
            'description' => 'Dienste einteilen, tauschen und im Blick behalten',
            'lang' => 'de',
            'start_url' => $this->url->linkToRoute(Application::APP_ID . '.page.app'),
            'scope' => $this->url->linkToRoute(Application::APP_ID . '.page.index'),
            'display' => 'standalone',
            'background_color' => $primary,
            'theme_color' => $primary,
            'icons' => [$icon('any', 192), $icon('any', 512), $icon('maskable', 192, 'maskable'), $icon('maskable', 512, 'maskable')],
        ]);
        $r->addHeader('Content-Type', 'application/manifest+json; charset=utf-8');
        return $r;
    }

    /** App-Symbol in der Nextcloud-Farbe (any = abgerundet, maskable/apple = vollflächig). */
    #[PublicPage]
    #[NoCSRFRequired]
    public function icon(string $kind, int $size): \OCP\AppFramework\Http\Response {
        $kind = in_array($kind, ['any', 'maskable', 'apple'], true) ? $kind : 'any';
        $size = in_array($size, [180, 192, 512], true) ? $size : 192;
        $png = $this->icons->png($size, $kind, $this->primary());
        if ($png === null) {
            $file = __DIR__ . '/../../img/' . ($kind === 'maskable' ? 'icon-maskable-512.png' : ($size >= 512 ? 'icon-512.png' : 'icon-192.png'));
            $png = (string)file_get_contents($file);
        }
        $r = new DataDisplayResponse($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=604800']);
        return $r;
    }

    /** Service Worker über eine Route, damit er für /apps/dienstplan/ gilt (statische Dateien liegen woanders). */
    #[PublicPage]
    #[NoCSRFRequired]
    public function sw(): DataDisplayResponse {
        $js = (string)file_get_contents(__DIR__ . '/../../js/sw.js');
        $js = str_replace('__VERSION__', $this->version(), $js);
        $r = new DataDisplayResponse($js, 200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'no-cache']);
        // Ein Worker erbt die Richtlinie seiner eigenen Auslieferung (Erfahrung aus Audio Archive)
        $csp = new ContentSecurityPolicy();
        $csp->addAllowedConnectDomain("'self'");
        $r->setContentSecurityPolicy($csp);
        return $r;
    }

    /**
     * Druckansicht (A4) – im Browser drucken oder „Als PDF speichern“.
     * Drei Ansichten: Tabelle (Spalte je Dienst/Platz), Monatskalender, je Person.
     */
    #[NoAdminRequired]
    #[PublicPage]
    #[NoCSRFRequired]
    public function print(string $from = '', string $to = '', string $mine = '', string $drafts = '', string $people = '1', string $service = '', string $layout = 'table', string $paper = 'A4', string $orient = 'auto', string $services = '', string $mark = '1', string $each = '', string $pos = '', string $special = '1', string $all = '', string $names = '', string $time = '1', string $group = '', string $two = '', string $program = '1', string $fit = '1'): Response {
        $uid = $this->access->uid();
        if ($uid === '') {
            return new RedirectResponse($this->url->linkToRoute(Application::APP_ID . '.access.login'));
        }
        $tz = $this->settings->timezone();
        $layout = in_array($layout, ['table', 'weeks', 'calendar', 'people', 'cast'], true) ? $layout : 'table';
        $paper = in_array($paper, ['A3', 'A4', 'A5'], true) ? $paper : 'A4';
        $orient = in_array($orient, ['auto', 'portrait', 'landscape'], true) ? $orient : 'auto';
        $valid = fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        $f = $valid($from) ? $from : (new \DateTimeImmutable('today', $tz))->format('Y-m-d');
        $t = $valid($to) && $to >= $f ? $to : (new \DateTimeImmutable($f, $tz))->modify('+3 months')->format('Y-m-d');
        $fts = (new \DateTimeImmutable($f, $tz))->getTimestamp();
        $tts = (new \DateTimeImmutable($t, $tz))->modify('+1 day')->getTimestamp();
        $withDrafts = $drafts === '1';
        // „für jede Person“: ganzer Plan je Person mit ihr markiert – „nur meine“ passt dann nicht
        $each = $each === '1';
        if ($each) {
            $mine = '';
        }
        $markOn = $mark !== '0';
        $allServices = $this->teams->services();
        // Auswahl: mehrere Dienste (services=1,2) oder einer (service=1); leer = alle
        $sel = array_values(array_filter(array_map('intval', explode(',', $services)), fn ($id) => isset($allServices[$id])));
        if (!$sel && $service !== '' && isset($allServices[(int)$service])) {
            $sel = [(int)$service];
        }
        $svc = count($sel) === 1 ? $allServices[$sel[0]] : null;
        // einzelne Plätze (pos=1:2,3:1 = Dienst 1 Platz 2 …); ein Dienst ohne Angabe = alle Plätze
        $posSel = [];
        foreach (explode(',', $pos) as $x) {
            if (preg_match('/^(\d+):(\d+)$/', trim($x), $m) && isset($allServices[(int)$m[1]]) && (int)$m[2] >= 1 && (int)$m[2] <= count($allServices[(int)$m[1]]['positions'])) {
                $posSel[(int)$m[1]][] = (int)$m[2];
            }
        }
        foreach ($posSel as $k => $l) {
            if (count(array_unique($l)) >= count($allServices[$k]['positions'])) {
                unset($posSel[$k]);
            }
        }
        $posOn = fn (int $sid, int $p): bool => !isset($posSel[$sid]) || in_array($p, $posSel[$sid], true);
        $services = $allServices;
        // Feiertage und Ferien der Person (gleiches Bundesland wie in der App)
        $hd = $this->holidays->forUser($uid, (int)substr($f, 0, 4), (int)substr($t, 0, 4));
        $feiMap = [];
        foreach ($hd['feiertage'] as $x) {
            $feiMap[$x['date']] = $x['name'];
        }
        $ferOf = function (string $iso) use ($hd): ?string {
            foreach ($hd['ferien'] as $x) {
                if ($iso >= $x['from'] && $iso <= $x['to']) {
                    return $x['name'];
                }
            }
            return null;
        };
        $castNames = $names === '1';
        $names = [];
        $name = function ($u) use (&$names) {
            return $names[$u] ??= $this->settings->displayName($u);
        };
        $posLabel = function (array $s, int $pos): string {
            $p = $s['positions'][$pos - 1] ?? ('Platz ' . $pos);
            return count(array_unique($s['kind'])) === 1 && mb_strtolower($p) === mb_strtolower($s['name']) ? '' : $p;
        };

        // „Wer dient?“: eigenes schlichtes Blatt, unabhängig von der Einteilung der Dienste
        if ($layout === 'cast') {
            return $this->printCast($uid, $f, $t, $fts, $tts, $paper === 'A3' || $two === '1' ? 'A4' : $paper, $special !== '0', $all === '1', $castNames, $time !== '0', (int)$group, $two === '1', $program !== '0', $fit !== '0');
        }

        // 1) Termine einsammeln
        $rows = [];
        $used = [];        // Dienst-IDs, die vorkommen
        $hasDrafts = false;
        foreach ($this->plan->eventsFor($uid, $fts, $tts) as $e) {
            $parts = array_values(array_filter($e['parts'], fn ($p) => ($p['published'] || $withDrafts) && (!$sel || in_array($p['service'], $sel, true)) && isset($services[$p['service']])));
            if (!$parts) {
                continue;
            }
            if ($mine === '1' && !array_filter($parts, fn ($p) => (bool)array_filter((array)$p['assign'], fn ($u, $k) => $u === $uid && $posOn($p['service'], (int)$k), ARRAY_FILTER_USE_BOTH))) {
                continue;
            }
            $s = (new \DateTimeImmutable('@' . $e['start']))->setTimezone($tz);
            $en = (new \DateTimeImmutable('@' . $e['end']))->setTimezone($tz);
            $week = !empty($e['allweek']);
            $byService = [];
            foreach ($parts as $p) {
                $used[$p['service']] = true;
                $hasDrafts = $hasDrafts || !$p['published'];
                $cells = [];
                foreach (array_keys($services[$p['service']]['positions']) as $i) {
                    if (!$posOn($p['service'], $i + 1)) {
                        continue;
                    }
                    $u = ((array)$p['assign'])[$i + 1] ?? null;
                    $cells[$i + 1] = ['name' => $u ? $name($u) : null, 'me' => $u !== null && $u === $uid, 'uid' => $u, 'color' => TeamService::slotColor($services[$p['service']], $i + 1)];
                }
                $byService[$p['service']] = ['cells' => $cells, 'draft' => !$p['published']];
            }
            $rows[] = [
                'start' => $e['start'],
                'date' => $s,
                'end' => $en,
                'week' => $week,
                'kw' => $s->format('o-W'),
                'kwLabel' => 'KW ' . (int)$s->format('W') . ' · ' . $s->modify('-' . ((int)$s->format('N') - 1) . ' days')->format('d.m.') . '–' . $s->modify('+' . (7 - (int)$s->format('N')) . ' days')->format('d.m.'),
                'day' => self::WD[(int)$s->format('N')] . ' ' . $s->format('d.m.'),
                'time' => $week ? 'ganze Woche' : $s->format('H:i'),
                'timeFull' => $week ? 'ganze Woche' : $s->format('H:i') . '–' . $en->format('H:i'),
                'title' => $e['title'],
                'hol' => $week ? null : ($feiMap[$s->format('Y-m-d')] ?? null),
                'note' => implode(' · ', array_filter([$this->cast->line($e['cast'] ?? []), $e['note']])),
                'cancelled' => $e['cancelled'],
                'svc' => $byService,
            ];
        }

        // 2) Spalten: je Dienst seine Plätze (Reihenfolge wie in der App)
        $columns = [];
        foreach ($services as $sid => $s) {
            if (empty($used[$sid])) {
                continue;
            }
            $pos = [];
            foreach (TeamService::kinds($s) as $k => $slots) {
                // mehrere Personen auf demselben Platz: eine Spalte, Namen in einer Zeile
                $slots = array_values(array_filter($slots, fn ($p) => $posOn($sid, $p)));
                if ($slots) {
                    $pos[] = ['pos' => $k, 'slots' => $slots, 'label' => $posLabel($s, $k), 'color' => TeamService::slotColor($s, $k)];
                }
            }
            $columns[] = ['id' => $sid, 'name' => $s['name'], 'color' => $s['color'] ?: '#64748b', 'positions' => $pos, 'week' => ($s['period'] ?? 'event') === 'week'];
        }
        $colCount = array_sum(array_map(fn ($c) => count($c['positions']), $columns));

        // 3a) Tabelle: nach Kalenderwoche gruppiert, Wochen-Einträge oben in der Woche
        $weeks = [];
        foreach ($rows as $r) {
            $w = &$weeks[$r['kw']];
            $w ??= ['label' => $r['kwLabel'], 'month' => self::MONTHS[(int)$r['date']->format('n')] . ' ' . $r['date']->format('Y'), 'rows' => []];
            $w['rows'][] = $r;
            unset($w);
        }
        foreach ($weeks as &$w) {
            usort($w['rows'], fn ($a, $b) => [$b['week'], $a['start']] <=> [$a['week'], $b['start']]);
        }
        unset($w);

        // 3b) Kalender: je Monat Wochen mit 7 Tagen
        $calendar = [];
        if ($layout === 'calendar') {
            $first = (new \DateTimeImmutable($f, $tz))->modify('first day of this month');
            $last = new \DateTimeImmutable($t, $tz);
            for ($m = $first; $m <= $last; $m = $m->modify('first day of next month')) {
                $mKey = $m->format('Y-m');
                $start = $m->modify('-' . ((int)$m->format('N') - 1) . ' days');
                $end = $m->modify('last day of this month');
                $wk = [];
                for ($d = $start; $d <= $end; $d = $d->modify('+7 days')) {
                    $days = [];
                    $weekItems = [];
                    for ($i = 0; $i < 7; $i++) {
                        $day = $d->modify("+$i days");
                        $iso = $day->format('Y-m-d');
                        $items = [];
                        foreach ($rows as $r) {
                            if ($r['week']) {
                                if ($i === 0 && $r['date']->format('Y-m-d') === $iso) {
                                    $weekItems[] = $r;
                                }
                            } elseif ($r['date']->format('Y-m-d') === $iso) {
                                $items[] = $r;
                            }
                        }
                        $days[] = ['n' => (int)$day->format('j'), 'out' => $day->format('Y-m') !== $mKey || $iso < $f || $iso > $t, 'items' => $items,
                            'hol' => $feiMap[$iso] ?? null, 'fer' => $ferOf($iso)];
                    }
                    if (array_filter($days, fn ($x) => !$x['out']) || $weekItems) {
                        $wk[] = ['days' => $days, 'weekItems' => $weekItems];
                    }
                }
                $calendar[] = ['title' => self::MONTHS[(int)$m->format('n')] . ' ' . $m->format('Y'), 'weeks' => $wk];
            }
        }

        // 3c) Je Person
        $perPerson = [];
        $personName = [];
        foreach ($rows as $r) {
            if ($r['cancelled']) {
                continue;
            }
            foreach ($r['svc'] as $sid => $x) {
                foreach ($x['cells'] as $pos => $c) {
                    if ($c['name'] === null) {
                        continue;
                    }
                    $pl = $posLabel($services[$sid], $pos);
                    // nach Kennung, nicht nach Namen – sonst stünden zwei Personen mit gleichem Namen zusammen
                    $personName[$c['uid']] = $c['name'];
                    $perPerson[$c['uid']][] = [
                        'day' => $r['week'] ? $r['kwLabel'] : $r['day'],
                        'time' => $r['week'] ? '' : $r['time'],
                        'title' => $r['title'],
                        'slot' => $services[$sid]['name'] . ($pl !== '' ? ' · ' . $pl : ''),
                        'color' => TeamService::slotColor($services[$sid], $pos),
                        'draft' => $x['draft'],
                    ];
                }
            }
        }
        // Reihenfolge: Turnus-Dienste in ihrer festgelegten Reihenfolge (Dienst für Dienst), danach alphabetisch
        $turnKey = function (?string $u) use ($services): array {
            $k = 0;
            foreach ($services as $sid => $s) {
                if (($s['rhythm'] ?? '') === 'turnus' && $u !== null) {
                    $m = $this->teams->members($sid)[$u] ?? null;
                    if ($m && $m['turnus'] !== null) {
                        return [$k, $m['turnus']];
                    }
                }
                $k++;
            }
            return [PHP_INT_MAX, 0];
        };
        uksort($perPerson, fn ($a, $b) => ($turnKey((string)$a) <=> $turnKey((string)$b)) ?: strnatcasecmp($personName[$a], $personName[$b]));

        // 3d) Wochenübersicht: Spalten = Kalenderwochen, Zeilen = Personen, farbige Marke je Dienst
        $matrix = null;
        if ($layout === 'weeks') {
            // nur Wochendienste: eine Woche = ein Einsatz (einzelne Termine passen hier nicht hinein)
            $wkCols = array_values(array_filter($columns, fn ($c) => $c['week']));
            $wkIds = array_flip(array_column($wkCols, 'id'));
            // Kürzel je Dienst (eindeutig, 2–4 Zeichen)
            $abbr = [];
            foreach ($wkCols as $c) {
                $base = preg_replace('/[^\p{L}\p{N}]/u', '', $c['name']) ?: 'D';
                for ($n = 2; $n <= 4; $n++) {
                    $k = mb_strtoupper(mb_substr($base, 0, 1)) . mb_strtolower(mb_substr($base, 1, $n - 1));
                    if (!in_array($k, $abbr, true)) {
                        break;
                    }
                }
                $abbr[$c['id']] = $k;
            }
            $weekCols = [];
            $mon = (new \DateTimeImmutable($f, $tz));
            $mon = $mon->modify('-' . ((int)$mon->format('N') - 1) . ' days');
            $end = new \DateTimeImmutable($t, $tz);
            for ($d = $mon; $d <= $end; $d = $d->modify('+7 days')) {
                $weekCols[$d->format('o-W')] = ['kw' => (int)$d->format('W'), 'from' => $d->format('d.m.'), 'month' => self::MONTHS[(int)$d->modify('+3 days')->format('n')]];
            }
            $people = [];
            $usedKeys = [];
            foreach ($wkCols as $c) {
                foreach ($this->teams->activeMembers($c['id']) as $mu => $m) {
                    $mu = (string)$mu;
                    if ($mine !== '1' || $mu === $uid) {
                        $people[$mu] ??= ['name' => $name($mu), 'uid' => $mu, 'cells' => [], 'total' => 0];
                    }
                }
            }
            foreach ($rows as $r) {
                if ($r['cancelled'] || !isset($weekCols[$r['kw']])) {
                    continue;
                }
                foreach ($r['svc'] as $sid => $x) {
                    if (!isset($wkIds[$sid])) {
                        continue;
                    }
                    foreach ($x['cells'] as $cpos => $cell) {
                        $mu = $cell['uid'];
                        if ($mu === null || ($mine === '1' && $mu !== $uid)) {
                            continue;
                        }
                        $people[$mu] ??= ['name' => $name($mu), 'uid' => $mu, 'cells' => [], 'total' => 0];
                        // Marke je Dienst und Platz („To Mi“)
                        $key = $sid . ':' . $services[$sid]['kind'][$cpos - 1];
                        $usedKeys[$key] = true;
                        $slot = &$people[$mu]['cells'][$r['kw']][$key];
                        if ($slot === null) {
                            $slot = ['n' => 0, 'draft' => $x['draft']];
                            $people[$mu]['total']++;
                        }
                        $slot['n'] = 1; // Wochendienst: zählt je Woche einmal
                        $slot['draft'] = $slot['draft'] && $x['draft'];
                        unset($slot);
                    }
                }
            }
            // nach Diensten gruppiert (Reihenfolge der Dienste), darin alphabetisch;
            // wer in mehreren Wochendiensten ist, steht beim ersten
            $order = array_flip(array_column($wkCols, 'id'));
            foreach ($people as $mu => &$pp) {
                $g = PHP_INT_MAX;
                foreach ($wkCols as $c) {
                    if (isset($this->teams->members($c['id'])[$mu])) {
                        $g = min($g, $order[$c['id']]);
                    }
                }
                foreach ($pp['cells'] as $byS) {
                    foreach (array_keys($byS) as $key) {
                        $g = min($g, $order[(int)$key] ?? PHP_INT_MAX);
                    }
                }
                $pp['grp'] = $g === PHP_INT_MAX ? null : $wkCols[$g]['id'];
                $pp['grpIdx'] = $g;
            }
            unset($pp);
            // innerhalb eines Dienstes: bei Turnus in dessen Reihenfolge, sonst alphabetisch
            $turnIn = function (array $pp): int {
                $sv = $pp['grp'] !== null ? $this->teams->service($pp['grp']) : null;
                if (!$sv || ($sv['rhythm'] ?? '') !== 'turnus') {
                    return 0;
                }
                return $this->teams->members($pp['grp'])[$pp['uid']]['turnus'] ?? PHP_INT_MAX;
            };
            uasort($people, fn ($a, $b) => ($a['grpIdx'] <=> $b['grpIdx']) ?: ($turnIn($a) <=> $turnIn($b)) ?: strnatcasecmp($a['name'], $b['name']));
            // Wochen je Tabelle nach Papierbreite (Wochen-Ansicht ist automatisch quer)
            $land = $orient !== 'portrait';
            $per = ['A5' => [6, 10], 'A4' => [10, 18], 'A3' => [18, 27]][$paper][$land ? 1 : 0];
            $chunks = array_chunk($weekCols, $per, true);
            // Kürzel je Platz: „To Mi“ (Mischpult), eindeutig innerhalb des Dienstes; bei einem Platz nur „To“
            $keys = array_keys($usedKeys);
            usort($keys, fn ($a, $b) => [$order[(int)$a] ?? 0, (int)explode(':', $a)[1]] <=> [$order[(int)$b] ?? 0, (int)explode(':', $b)[1]]);
            $slotInfo = [];
            foreach ($keys as $key) {
                [$ks, $kp] = array_map('intval', explode(':', $key));
                $sv = $services[$ks];
                $names = array_map(fn ($n) => preg_replace('/[^\p{L}\p{N}]/u', '', (string)$n) ?: '?', $sv['positions']);
                $pa = '';
                if (count(array_unique($sv['kind'])) > 1) {
                    $me = $names[$kp - 1];
                    $cand = $me;
                    for ($n = 2; $n <= mb_strlen($me); $n++) {
                        $cand = mb_substr($me, 0, $n);
                        if (!array_filter($names, fn ($o, $j) => $j !== $kp - 1 && $o !== $me && mb_substr($o, 0, $n) === $cand, ARRAY_FILTER_USE_BOTH)) {
                            break;
                        }
                    }
                    $pa = mb_strtoupper(mb_substr($cand, 0, 1)) . mb_substr($cand, 1);
                }
                $slotInfo[$key] = [
                    'abbr' => $abbr[$ks] . ($pa !== '' ? ' ' . $pa : ''),
                    'title' => $sv['name'] . (count(array_unique($sv['kind'])) > 1 ? ' · ' . $sv['positions'][$kp - 1] : ''),
                    'color' => TeamService::slotColor($sv, $kp),
                ];
            }
            $matrix = ['chunks' => $chunks, 'people' => $people, 'abbr' => $abbr, 'cols' => $wkCols, 'slots' => $slotInfo];
        }

        // Ausfertigungen: eine (eigene Dienste markiert oder nicht) – oder je eingeteilter Person eine
        $copies = [];
        if ($each) {
            $who = [];
            foreach ($rows as $r) {
                if ($r['cancelled']) {
                    continue;
                }
                foreach ($r['svc'] as $x) {
                    foreach ($x['cells'] as $c) {
                        if ($c['uid'] !== null) {
                            $who[$c['uid']] = $name($c['uid']);
                        }
                    }
                }
            }
            uksort($who, fn ($a, $b) => ($turnKey((string)$a) <=> $turnKey((string)$b)) ?: strnatcasecmp($who[$a], $who[$b]));
            foreach ($who as $u => $n) {
                $copies[] = ['uid' => (string)$u, 'label' => 'für ' . $n];
            }
        }
        if (!$copies) {
            $copies[] = ['uid' => $markOn ? $uid : null, 'label' => $mine === '1' ? $name($uid) : null];
        }

        $fmt = fn ($d) => (new \DateTimeImmutable($d, $tz))->format('d.m.Y');
        Util::addStyle(Application::APP_ID, 'printview');
        Util::addScript(Application::APP_ID, 'print');
        return new TemplateResponse(Application::APP_ID, 'print', [
            'layout' => $layout,
            'title' => 'Dienstplan' . (($sel && count($sel) < count($allServices)) || $posSel ? ' – ' . implode(', ', array_map(fn ($id) => $allServices[$id]['name'] . (isset($posSel[$id]) ? ' (' . implode(', ', array_unique(array_map(fn ($q) => $allServices[$id]['positions'][$q - 1], $posSel[$id]))) . ')' : ''), $sel ?: array_keys($allServices))) : ''),
            'posSel' => $posSel,
            'allServices' => array_values(array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name'], 'color' => $s['color'] ?: '#64748b', 
                'positions' => array_map(fn ($k, $slots) => ['name' => $s['positions'][$k - 1], 'slots' => $slots, 'color' => TeamService::slotColor($s, $k)], array_keys(TeamService::kinds($s)), TeamService::kinds($s))], $allServices)),
            'sel' => $sel,
            'holState' => $hd['stateName'],
            'period' => $fmt($f) . ' – ' . $fmt($t),
            'stand' => (new \DateTimeImmutable('now', $tz))->format('d.m.Y, H:i') . ' Uhr',
            'columns' => $columns,
            'wide' => $colCount > 4,
            'weeks' => $weeks,
            'calendar' => $calendar,
            'matrix' => $matrix,
            'paper' => $paper,
            'orient' => $orient,
            'perPerson' => $perPerson,
            'personName' => $personName,
            'copies' => $copies,
            'each' => $each,
            'mark' => $markOn,
            'mineOn' => $mine === '1',
            'drafts' => $hasDrafts,
            'count' => count($rows),
            'backUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.index'),
            'appUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.app'),
        ], TemplateResponse::RENDER_AS_BASE);
    }

    /**
     * Druckblatt „Wer dient?“: Datum, Veranstaltung und je Gruppe eine Spalte mit X. Der Hinweis eines Termins steht
     * quer über den freien Spalten, reine Hinweiszeilen über der ganzen Zeile.
     */
    private function printCast(string $uid, string $f, string $t, int $fts, int $tts, string $paper, bool $withSpecial, bool $all, bool $names, bool $time, int $only, bool $two, bool $program, bool $fit): Response {
        $tz = $this->settings->timezone();
        $events = array_values(array_filter($this->plan->eventsFor($uid, $fts, $tts), fn ($e) => !$e['cancelled'] && !$e['allweek'] && ($withSpecial || !$e['special'])));
        // Druck-Regeln: bestimmte regelmäßige Termine weglassen (immer, ohne Eintrag oder an Tagen mit einer anderen Veranstaltung)
        $printRules = $this->settings->castPrint();
        $onDay = [];
        foreach ($this->store->events($fts, $tts) as $e) {
            if (!$e['cancelled'] && !$e['allweek']) {
                $onDay[(new \DateTimeImmutable('@' . $e['start']))->setTimezone($tz)->format('Y-m-d')][] = $e;
            }
        }
        $hidden = function (array $e) use ($printRules, $onDay, $tz, $all, $only): bool {
            if ($e['print'] !== null) {
                return !$e['print'];
            }
            $r = $printRules[$e['title']] ?? null;
            if (!$r || $all || $only || $e['special']) {
                return false;
            }
            if ($r['mode'] === 'never' || ($r['mode'] === 'cast' && !$e['cast'] && trim((string)$e['note']) === '')) {
                return true;
            }
            if ($r['except'] !== '') {
                foreach ($onDay[(new \DateTimeImmutable('@' . $e['start']))->setTimezone($tz)->format('Y-m-d')] ?? [] as $o) {
                    if ($o['id'] !== $e['id'] && mb_stripos($o['title'], $r['except']) !== false) {
                        return true;
                    }
                }
            }
            return false;
        };
        // Veranstaltungen, bei denen im Zeitraum irgendwann jemand dient, erscheinen auch ohne Eintrag (Lücken sieht man so);
        // andere regelmäßige Termine (z. B. Proben) nur mit „Auch ohne Eintrag“
        $served = [];
        foreach ($events as $e) {
            if ($e['cast']) {
                $served[$e['title']] = true;
            }
        }
        $events = array_values(array_filter($events, fn ($e) => !$hidden($e) && ($e['print'] || $all || $e['special'] || $e['cast'] || trim((string)$e['note']) !== '' || isset($served[$e['title']]))));
        $local = fn (int $ts) => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz);
        // mehrere Veranstaltungen am selben Tag: „vm.“ / „nm.“
        $halves = [];
        foreach ($events as $e) {
            if (!$e['line']) {
                $halves[$local($e['start'])->format('Y-m-d')][(int)$local($e['start'])->format('H') < 12 ? 'vm.' : 'nm.'] = true;
            }
        }
        $groups = array_values($this->cast->groups());
        $allGroups = $groups;
        // nur eine Gruppe (z. B. zum Mitnehmen für den Chor): ihre Termine, daneben wer noch dient und der Hinweis
        $one = $this->cast->groups()[$only] ?? null;
        if ($one) {
            $events = array_values(array_filter($events, fn ($e) => in_array($only, array_column($e['cast'], 'group'), true)));
            $groups = [];
        }
        // Spalten: je Gruppe eine – Musikanten zusammen in einer, in der Zeile steht dann, welche
        $columns = [];
        $colOf = [];
        foreach ($groups as $g) {
            $k = $g['musician'] ? 'm' : 'g' . $g['id'];
            $colOf[$g['id']] = $k;
            $columns[$k] ??= $g['musician'] ? 'Musikanten' : $g['name'];
        }
        $colKeys = array_keys($columns);
        $anyProgram = false;
        $rows = [];
        $prevMonth = '';
        foreach ($events as $e) {
            $s = $local($e['start']);
            $half = (int)$s->format('H') < 12 ? 'vm.' : 'nm.';
            $title = $e['title'];
            if (!$time && !$e['line'] && count($halves[$s->format('Y-m-d')]) > 1 && !preg_match('/\b[vn]m\.?$/u', $title)) {
                $title .= ' ' . $half;
            }
            $cells = [];
            $text = [];
            foreach ($e['cast'] as $c) {
                $prog = $program && !empty($c['program']);
                $anyProgram = $anyProgram || $prog;
                $people = implode(', ', array_map(fn ($u) => $this->settings->displayName($u), $c['uids']));
                if ($one) {
                    if ($c['group'] === $only) {
                        if ($names && $people !== '') {
                            array_unshift($text, 'Leitung: ' . $people);
                        }
                        if ($prog) {
                            array_unshift($text, 'mit Programm');
                        }
                    } else {
                        $text[] = 'mit ' . ($c['group'] ? $c['name'] : $people);
                    }
                } elseif ($c['group']) {
                    $k = $colOf[$c['group']];
                    $v = $k === 'm' ? $c['name'] . ($names && $people !== '' ? ' (' . $people . ')' : '') : ($names && $people !== '' ? $people : 'X');
                    $cells[$k] = (isset($cells[$k]) ? $cells[$k] . ', ' : '') . $v . ($prog ? ' (P)' : '');
                } else {
                    $text[] = $people;
                }
            }
            if (trim((string)$e['note']) !== '') {
                $text[] = trim((string)$e['note']);
            }
            $month = $s->format('Y-m');
            $row = ['newMonth' => $rows && $month !== $prevMonth, 'day' => self::WD[(int)$s->format('N')] . ' ' . $s->format('d.m.'), 'time' => $time && !$e['line'] ? $s->format('H:i') : '', 'title' => $title, 'line' => $e['line'], 'text' => implode('; ', $text), 'cells' => [], 'span' => 0];
            $prevMonth = $month;
            // Zellen bis zur letzten Gruppe mit Eintrag, danach der Text über den übrigen Spalten
            $last = -1;
            foreach ($colKeys as $i => $k) {
                $last = isset($cells[$k]) ? $i : $last;
            }
            $cut = $row['text'] !== '' && $last < count($colKeys) - 1 ? $last + 1 : count($colKeys);
            for ($i = 0; $i < $cut; $i++) {
                $row['cells'][] = $cells[$colKeys[$i]] ?? '';
            }
            $row['span'] = count($colKeys) - $cut;
            $rows[] = $row;
        }
        $a = new \DateTimeImmutable($f, $tz);
        $b = new \DateTimeImmutable($t, $tz);
        $m1 = self::MONTHS[(int)$a->format('n')];
        $m2 = self::MONTHS[(int)$b->format('n')] . ' ' . $b->format('Y');
        $same = $a->format('Y-m') === $b->format('Y-m');
        Util::addStyle(Application::APP_ID, 'printview');
        Util::addScript(Application::APP_ID, 'print');
        return new TemplateResponse(Application::APP_ID, 'printcast', [
            'title' => ($one ? $one['name'] . ' – ' : '') . 'Dienstplan für ' . ($same ? '' : $m1 . ($a->format('Y') !== $b->format('Y') ? ' ' . $a->format('Y') : '') . '–') . $m2,
            'time' => $time, 'two' => $two, 'only' => $one ? $only : 0, 'allGroups' => array_map(fn ($g) => ['id' => $g['id'], 'name' => $g['name']], $allGroups),
            'program' => $program, 'legend' => $anyProgram && !$one, 'fit' => $fit,
            'groups' => array_values($columns), 'rows' => $rows, 'from' => $f, 'to' => $t, 'paper' => $paper,
            'special' => $withSpecial, 'all' => $all, 'names' => $names,
            'backUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.index'),
            'appUrl' => $this->url->linkToRoute(Application::APP_ID . '.page.app'),
        ], TemplateResponse::RENDER_AS_BASE);
    }
}
