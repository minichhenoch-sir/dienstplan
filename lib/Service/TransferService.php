<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Service;

use OCA\Dienstplan\Db\Store;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Umzug auf eine andere Nextcloud: alle Daten der App in eine Datei schreiben und dort wieder einlesen.
 * Konten gehören nicht zur App – beim Einlesen wird jedes Konto einem dortigen zugeordnet oder als Person ohne Konto übernommen.
 */
class TransferService {
    public const FORMAT = 'dienstplan-umzug';
    /** Alles, was zur App gehört. Nicht dabei (gilt nur auf dem alten Server): dp_links, dp_push, dp_logins */
    public const TABLES = ['dp_services', 'dp_members', 'dp_pairs', 'dp_teams', 'dp_series', 'dp_events', 'dp_event_svc', 'dp_assign', 'dp_turns',
        'dp_absence', 'dp_swaps', 'dp_persons', 'dp_groups', 'dp_cast', 'dp_told', 'dp_sent'];
    /** App-Einstellungen, die Nextcloud selbst verwaltet oder die nur auf diesem Server gelten */
    private const CONFIG_SKIP = ['installed_version', 'enabled', 'types', 'vapid_private', 'vapid_public', 'ferien_cache', 'ferien_fail'];
    /** persönliche Einstellungen, die Nummern dieses Servers enthalten */
    private const PREFS_SKIP = ['cal_ids'];

    public function __construct(
        private Store $store,
        private Settings $settings,
        private TeamService $teams,
        private CastService $cast,
        private CalendarService $calendar,
        private IAppConfig $appConfig,
        private IConfig $config,
        private IUserManager $users,
        private IGroupManager $groups,
        private IAppManager $apps,
    ) {
    }

    private function version(): string {
        return $this->apps->getAppVersion(Settings::APP);
    }

    // ---------------------------------------------------------------- Ausgeben

    /** @param bool $secrets Passwörter und Zugänge (Dienstplan-Zugang, SMS-Dienst) mitnehmen */
    public function export(bool $secrets = true): array {
        $data = ['tables' => [], 'config' => [], 'prefs' => []];
        foreach (self::TABLES as $t) {
            $data['tables'][$t] = $this->store->dump($t);
        }
        foreach ($this->appConfig->getKeys(Settings::APP) as $k) {
            if (!in_array($k, self::CONFIG_SKIP, true)) {
                $data['config'][$k] = ['value' => $this->appConfig->getValueString(Settings::APP, $k, ''), 'secret' => $this->appConfig->isSensitive(Settings::APP, $k)];
            }
        }
        foreach ($this->store->userPrefs() as $p) {
            if (!in_array($p['key'], self::PREFS_SKIP, true)) {
                $data['prefs'][] = $p;
            }
        }
        if (!$secrets) {
            foreach ($data['tables']['dp_persons'] as &$r) {
                foreach (['pw_hash' => null, 'invite_hash' => null, 'invite_until' => 0] as $c => $v) {
                    if (array_key_exists($c, $r)) {
                        $r[$c] = $v;
                    }
                }
            }
            unset($r);
            $data['config'] = array_filter($data['config'], fn ($c, $k) => !$c['secret'] && !str_starts_with((string)$k, 'sms_'), ARRAY_FILTER_USE_BOTH);
        }
        // Gruppen mit ihren Mitgliedern: Gibt es die Gruppe drüben nicht, kommen die Personen trotzdem mit
        $groups = [];
        $uids = [];
        foreach ($this->groupIds($data['tables']) as $gid) {
            $members = array_map('strval', array_keys($this->settings->groupUsers($gid)));
            $groups[] = ['gid' => $gid, 'name' => $this->groups->get($gid)?->getDisplayName() ?? $gid, 'members' => $members];
            $uids += array_flip($members);
        }
        self::mapPeople($data, function (string $u) use (&$uids): string {
            $uids[$u] = true;
            return $u;
        });
        $accounts = [];
        foreach (array_map('strval', array_keys($uids)) as $u) {
            if (!Settings::isExternal($u) && $u !== '') {
                $accounts[] = ['uid' => $u, 'name' => $this->settings->displayName($u), 'email' => $this->settings->email($u)];
            }
        }
        usort($accounts, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return ['format' => self::FORMAT, 'formatVersion' => 1, 'appVersion' => $this->version(), 'created' => gmdate('c'), 'secrets' => $secrets] + $this->readable($data['tables']) + [
            'counts' => array_map('count', $data['tables']), 'accounts' => $accounts, 'groups' => $groups] + $data;
    }

    /**
     * Der Teil der Datei zum Lesen: jeder Dienst mit seinen Regeln und jede Einteilung mit Namen, Herkunft und Grund.
     * Beim Einlesen zählen nur die Tabellen weiter unten in der Datei.
     */
    private function readable(array $tables): array {
        $tz = $this->settings->timezone();
        $when = fn (int $ts, string $f): string => (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format($f);
        $events = [];
        foreach ($tables['dp_events'] as $r) {
            if (!(int)$r['cancelled'] && !(int)($r['removed'] ?? 0)) {
                $events[(int)$r['id']] = $r;
            }
        }
        $published = [];
        foreach ($tables['dp_event_svc'] as $r) {
            $published[$r['event_id'] . '|' . $r['service_id']] = (int)$r['published'] === 1;
        }
        $due = [];
        foreach ($tables['dp_turns'] as $r) {
            $due[$r['event_id'] . '|' . $r['service_id']][] = (string)$r['uid'];
        }
        $rows = [];
        $sum = [];
        foreach ($tables['dp_assign'] as $r) {
            $ev = $events[(int)$r['event_id']] ?? null;
            $key = $r['event_id'] . '|' . $r['service_id'];
            $svc = $this->teams->service((int)$r['service_id']);
            if (!$ev || !$svc || !isset($published[$key])) {
                continue;
            }
            $o = ['origin' => (string)($r['origin'] ?? ''), 'reason' => (string)($r['reason'] ?? '')];
            $hand = (int)$r['manual'] === 1;
            $turn = in_array((string)$r['uid'], $due[$key] ?? [], true);
            $name = $this->settings->displayName((string)$r['uid']);
            $place = $svc['positions'][(int)$r['position'] - 1] ?? '';
            $rows[] = [(int)$ev['start_ts'], $svc['sort'], (int)$r['position'], [
                'datum' => $when((int)$ev['start_ts'], 'Y-m-d'), 'uhrzeit' => (int)($ev['allweek'] ?? 0) ? '' : $when((int)$ev['start_ts'], 'H:i'), 'termin' => (string)$ev['title'],
                'dienst' => $svc['name'], 'platz' => $place, 'person' => $name, 'stand' => $published[$key] ? 'freigegeben' : 'Entwurf',
                'herkunft' => OriginService::label($o, $hand, $turn), 'grund' => OriginService::reason($o, $hand, $turn),
                'laut_reihenfolge_dran' => implode(', ', array_map(fn ($u) => $this->settings->displayName($u), array_filter($due[$key] ?? [], fn ($u) => $u !== ''))),
                'eingetragen_von' => ($r['set_by'] ?? '') ? $this->settings->displayName((string)$r['set_by']) : '', 'eingetragen_am' => ($r['set_at'] ?? 0) ? $when((int)$r['set_at'], 'Y-m-d H:i') : '']];
            $k = $svc['name'] . '|' . $place . '|' . $r['uid'];
            $sum[$k] ??= ['dienst' => $svc['name'], 'platz' => $place, 'person' => $name, 'termine' => 0, 'wochen' => []];
            $sum[$k]['termine']++;
            $sum[$k]['wochen'][$when((int)$ev['start_ts'], 'o-W')] = true;
        }
        usort($rows, fn ($a, $b) => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));
        $sum = array_map(fn ($s) => ['wochen' => count($s['wochen'])] + $s, array_values($sum));
        usort($sum, fn ($a, $b) => [$a['dienst'], $a['platz'], -$a['wochen'], $a['person']] <=> [$b['dienst'], $b['platz'], -$b['wochen'], $b['person']]);
        $rules = ['' => 'gleichmäßig verteilen', 'target' => 'alle N Wochen (Ziel)', 'strict' => 'alle N Wochen (fest)', 'turnus' => 'feste Reihenfolge'];
        $services = array_map(function (array $s) use ($rules): array {
            $m = $this->teams->members($s['id']);
            $n = fn (string $u): string => $m[$u]['name'] ?? $this->settings->displayName($u);
            $places = fn (array $x): array => array_values(array_unique(array_map(fn ($p) => $s['positions'][$p - 1] ?? '', $x['allowed'] ?: array_keys(array_fill(1, count($s['positions']), 1)))));
            return ['name' => $s['name'], 'plaetze' => $s['positions'], 'besetzung' => $s['period'] === 'week' ? 'eine Besetzung je Woche' : 'je Termin', 'verteilung' => $rules[$s['rhythm']],
                'wochen' => in_array($s['rhythm'], ['target', 'strict'], true) ? $s['rhythmWeeks'] : null, 'mindestabstand_tage' => $s['minGapDays'],
                'mitglieder' => array_values(array_map(fn ($x) => ['name' => $x['name'], 'aktiv' => $x['active'], 'plaetze' => $places($x)], $m)),
                'nur_zusammen' => array_map(fn ($p) => $n($p['a']) . ' nur zusammen mit ' . $n($p['b']), $this->store->pairs($s['id'])),
                'feste_gruppen' => array_map(fn ($t) => array_map($n, $t['uids']), $this->store->teams($s['id'])),
                'reserve' => array_map($n, $this->teams->reserves($s['id']))];
        }, array_values($this->teams->services()));
        return ['lesen' => ['Dienstplan-Export. „dienste“, „einteilungen“ und „haeufigkeit“ sind zum Lesen da: wer ist wann eingeteilt, woher kommt es und warum.',
            'Zum Einlesen auf einer anderen Nextcloud: Dienstplan → Mehr → Einstellungen → „Datei einlesen“. Dabei zählen nur „tables“, „config“, „prefs“, „accounts“ und „groups“.',
            'Herkunft: ' . implode(' · ', OriginService::LABELS)],
            'dienste' => $services, 'einteilungen' => array_column($rows, 3), 'haeufigkeit' => array_map(fn ($s) => ['dienst' => $s['dienst'], 'platz' => $s['platz'], 'person' => $s['person'], 'termine' => $s['termine'], 'wochen' => $s['wochen']], $sum)];
    }

    /** @return string[] Nextcloud-Gruppen, aus denen Mitglieder kommen */
    private function groupIds(array $tables): array {
        $out = [];
        foreach ($tables['dp_services'] as $r) {
            foreach (self::serviceGroups($r) as $g) {
                $out[] = $g['gid'];
            }
        }
        foreach ($tables['dp_groups'] as $r) {
            $out[] = (string)($r['gid'] ?? '');
        }
        return array_values(array_unique(array_filter($out, fn ($g) => $g !== '')));
    }

    /** @return array<int,array{gid:string,positions:int[]}> */
    private static function serviceGroups(array $row): array {
        $json = $row['groups_json'] ?? null;
        $list = $json === null ? (($row['group_id'] ?? '') ? [['gid' => $row['group_id']]] : []) : self::json($json);
        return array_values(array_filter(array_map(fn ($g) => ['gid' => (string)($g['gid'] ?? ''), 'positions' => array_map('intval', (array)($g['positions'] ?? []))], $list), fn ($g) => $g['gid'] !== ''));
    }

    private static function json($s): array {
        $v = is_string($s) && $s !== '' ? json_decode($s, true) : null;
        return is_array($v) ? $v : [];
    }

    /** Jede Kennung einer Person in den Daten durch $f ersetzen. */
    private static function mapPeople(array &$data, callable $f): void {
        $one = fn ($u) => $u === null || $u === '' ? $u : $f((string)$u);
        $list = fn (array $l) => array_values(array_unique(array_map(fn ($u) => $f((string)$u), array_filter($l, fn ($u) => is_string($u) || is_int($u)))));
        $cols = ['dp_members' => ['uid'], 'dp_pairs' => ['uid_a', 'uid_b'], 'dp_assign' => ['uid', 'set_by'], 'dp_turns' => ['uid'], 'dp_absence' => ['uid'], 'dp_told' => ['uid'],
            'dp_swaps' => ['from_uid', 'to_uid', 'decided_by'], 'dp_services' => ['shared_owner']];
        foreach ($cols as $t => $names) {
            foreach ($data['tables'][$t] as &$r) {
                foreach ($names as $c) {
                    $r[$c] = $one($r[$c] ?? null);
                }
            }
            unset($r);
        }
        foreach (['dp_services' => ['managers'], 'dp_teams' => ['uids'], 'dp_groups' => ['leaders', 'members'], 'dp_cast' => ['uids'], 'dp_swaps' => ['asked']] as $t => $names) {
            foreach ($data['tables'][$t] as &$r) {
                foreach ($names as $c) {
                    if (($r[$c] ?? null) !== null) {
                        $r[$c] = json_encode($list(self::json($r[$c])));
                    }
                }
            }
            unset($r);
        }
        // schon verschickte Erinnerungen: „r:Termin:Dienst:Platz:Person:Minuten“ bzw. „s:Termin:Dienst:Platz:Person“
        foreach ($data['tables']['dp_sent'] as &$r) {
            if (preg_match('/^(r:\d+:\d+:\d+:)(.+)(:\d+)$/', (string)$r['skey'], $m) || preg_match('/^(s:\d+:\d+:\d+:)(.+)()$/', (string)$r['skey'], $m)) {
                $r['skey'] = $m[1] . $f($m[2]) . $m[3];
            }
        }
        unset($r);
        foreach ($data['config'] as $k => &$c) {
            if ($k === 'managers') {
                $c['value'] = json_encode($list(self::json($c['value'])));
            } elseif ($k === 'shared_all_owner') {
                $c['value'] = (string)$one($c['value']);
            } elseif ($k === 'cast_editors') {
                $v = self::json($c['value']);
                $v['people'] = $list((array)($v['people'] ?? []));
                $c['value'] = json_encode($v);
            }
        }
        unset($c);
        foreach ($data['prefs'] as &$p) {
            $p['uid'] = $f((string)$p['uid']);
        }
        unset($p);
    }

    // ---------------------------------------------------------------- Einlesen

    /** @throws \InvalidArgumentException */
    private function check(array $file): void {
        if (($file['format'] ?? '') !== self::FORMAT || (int)($file['formatVersion'] ?? 0) !== 1) {
            throw new \InvalidArgumentException('Das ist keine Umzugsdatei des Dienstplans.');
        }
        if (version_compare((string)($file['appVersion'] ?? '0'), $this->version(), '>')) {
            throw new \InvalidArgumentException('Die Datei stammt aus Version ' . $file['appVersion'] . '. Bitte hier zuerst den Dienstplan aktualisieren (installiert ist ' . $this->version() . ').');
        }
        foreach ([$file['accounts'] ?? null, $file['groups'] ?? null] as $list) {
            if (!is_array($list)) {
                throw new \InvalidArgumentException('Die Datei ist unvollständig.');
            }
        }
    }

    /** Welche Konten und Gruppen der Datei gibt es hier? (die Datei ohne Tabellen genügt) */
    public function preview(array $file): array {
        $this->check($file);
        $accounts = [];
        $taken = [];
        foreach ($file['accounts'] as $a) {
            $u = $this->users->get((string)$a['uid']);
            if ($u) {
                $taken[$u->getUID()] = true;
            }
        }
        foreach ($file['accounts'] as $a) {
            $u = $this->users->get((string)$a['uid']);
            $how = $u ? 'uid' : '';
            if (!$u && !empty($a['email'])) {
                $hit = $this->users->getByEmail((string)$a['email']);
                $u = count($hit) === 1 ? reset($hit) : null;
                $how = $u ? 'email' : '';
            }
            if (!$u) {
                $hit = array_filter($this->users->searchDisplayName((string)$a['name'], 20), fn ($x) => mb_strtolower($x->getDisplayName()) === mb_strtolower((string)$a['name']));
                $u = count($hit) === 1 ? reset($hit) : null;
                $how = $u ? 'name' : '';
            }
            if ($u && $how !== 'uid') {
                if (isset($taken[$u->getUID()])) {
                    $u = null;
                    $how = '';
                } else {
                    $taken[$u->getUID()] = true;
                }
            }
            $accounts[] = ['uid' => (string)$a['uid'], 'name' => (string)$a['name'], 'to' => $u?->getUID() ?? '', 'toName' => $u?->getDisplayName() ?? '', 'how' => $how,
                // gleicher Benutzername, aber anderer Mensch? → bitte ansehen
                'check' => $u !== null && $how === 'uid' && mb_strtolower($u->getDisplayName()) !== mb_strtolower((string)$a['name'])];
        }
        $groups = [];
        foreach ($file['groups'] as $g) {
            $here = $this->groups->get((string)$g['gid']);
            $groups[] = ['gid' => (string)$g['gid'], 'name' => (string)($g['name'] ?? $g['gid']), 'exists' => $here !== null, 'members' => count($g['members'] ?? []),
                'here' => $here ? count($this->settings->groupUsers((string)$g['gid'])) : 0];
        }
        return ['accounts' => $accounts, 'groups' => $groups, 'existing' => ['services' => $this->store->countRows('dp_services'), 'events' => $this->store->countRows('dp_events')]];
    }

    /**
     * Alles einlesen; was hier schon im Dienstplan steht, wird ersetzt. Ganz oder gar nicht.
     * @param array<string,string> $map Konto in der Datei => Konto hier ('' = als Person ohne Konto übernehmen)
     * @return array{counts:array<string,int>,noAccount:int,notes:string[]}
     * @throws \InvalidArgumentException
     */
    public function import(array $file, array $map): array {
        $this->check($file);
        $data = ['tables' => [], 'config' => $file['config'] ?? null, 'prefs' => $file['prefs'] ?? null];
        foreach (self::TABLES as $t) {
            // Dateien vor 1.12.0 kennen die gemerkte Reihenfolge noch nicht
            $old = $t === 'dp_turns' && !isset($file['tables'][$t]) && !isset($file['counts'][$t]);
            $rows = $old ? [] : ($file['tables'][$t] ?? null);
            if (!is_array($rows) || (!$old && count($rows) !== (int)($file['counts'][$t] ?? -1))) {
                throw new \InvalidArgumentException('Die Datei ist unvollständig oder beschädigt (' . $t . ').');
            }
            foreach ($rows as $r) {
                foreach (is_array($r) ? $r : ['' => 0] as $c => $v) {
                    if (!preg_match('/^[a-z][a-z0-9_]*$/', (string)$c) || !($v === null || is_scalar($v))) {
                        throw new \InvalidArgumentException('Die Datei ist beschädigt (' . $t . ').');
                    }
                }
            }
            $data['tables'][$t] = $rows;
        }
        if (!is_array($data['config']) || !is_array($data['prefs'])) {
            throw new \InvalidArgumentException('Die Datei ist unvollständig (Einstellungen).');
        }
        $names = array_column($file['accounts'], null, 'uid');
        $used = [];
        foreach ($names as $u => $a) {
            $to = (string)($map[$u] ?? '');
            if ($to === '') {
                continue;
            }
            if (!$this->settings->userExists($to)) {
                throw new \InvalidArgumentException('Das Konto „' . $to . '“ gibt es hier nicht.');
            }
            if (isset($used[$to])) {
                throw new \InvalidArgumentException('„' . $this->settings->displayName($to) . '“ ist zweimal ausgewählt. Bitte jede Person einem eigenen Konto zuordnen.');
            }
            $used[$to] = true;
        }

        $phones = [];
        foreach ($data['prefs'] as $p) {
            if (($p['key'] ?? '') === 'sms_phone' && ($p['value'] ?? '') !== '') {
                $phones[(string)$p['uid']] = (string)$p['value'];
            }
        }
        // Wer hier kein Konto hat, wird Person ohne Konto – mit Name, E-Mail und Handynummer
        $next = max([0, ...array_map(fn ($r) => (int)$r['id'], $data['tables']['dp_persons'])]) + 1;
        $new = [];
        $people = [];
        $f = function (string $u) use (&$new, &$next, &$people, $map, $names, $phones): string {
            if (Settings::isExternal($u)) {
                return $u;
            }
            if (($map[$u] ?? '') !== '') {
                return (string)$map[$u];
            }
            if (!isset($new[$u])) {
                $people[] = ['id' => $next, 'name' => mb_substr((string)($names[$u]['name'] ?? $u), 0, 100), 'email' => ($names[$u]['email'] ?? '') ?: null, 'phone' => $phones[$u] ?? null];
                $new[$u] = Settings::EXT . $next++;
            }
            return $new[$u];
        };
        $notes = [];
        self::mapPeople($data, $f);
        $this->placeGroups($data['tables'], $file['groups'], $f, $notes);
        $this->rightsNeedAccount($data, $notes);
        array_push($data['tables']['dp_persons'], ...$people);
        // Freigaben der Kalender entstehen hier neu
        foreach ($data['tables']['dp_services'] as &$r) {
            $r['shared_with'] = '[]';
        }
        unset($r, $data['config']['shared_all_with']);

        $this->store->atomic(function () use ($data): void {
            if ($this->teams->services()) {
                // bisherige Einträge und Teamkalender des hier vorhandenen Plans entfernen
                $this->calendar->syncAll([], []);
                foreach ($this->teams->services() as $svc) {
                    $this->calendar->removeTeamCalendar($svc);
                }
                $this->calendar->removeAllCalendar();
            }
            $this->store->replaceAll($data['tables']);
            foreach ($this->appConfig->getKeys(Settings::APP) as $k) {
                if (!in_array($k, self::CONFIG_SKIP, true)) {
                    $this->appConfig->deleteKey(Settings::APP, $k);
                }
            }
            foreach ($data['config'] as $k => $c) {
                if (!in_array($k, self::CONFIG_SKIP, true)) {
                    $this->appConfig->setValueString(Settings::APP, (string)$k, (string)($c['value'] ?? ''), false, !empty($c['secret']));
                }
            }
            foreach ($data['prefs'] as $p) {
                if (!in_array($p['key'], self::PREFS_SKIP, true)) {
                    $this->config->setUserValue((string)$p['uid'], Settings::APP, (string)$p['key'], (string)$p['value']);
                }
            }
            // Gegenprobe: Ist wirklich jede Zeile angekommen?
            foreach ($data['tables'] as $t => $rows) {
                if ($this->store->countRows($t) !== count($rows)) {
                    throw new \RuntimeException('Beim Übernehmen fehlen Daten (' . $t . '). Es wurde nichts geändert.');
                }
            }
        });
        $this->teams->reset();
        $this->cast->reset();
        return ['counts' => array_map('count', $data['tables']), 'noAccount' => count($new), 'notes' => array_values(array_unique($notes))];
    }

    /** Mitglieder aus Nextcloud-Gruppen: Fehlt die Gruppe hier (oder jemand darin), kommen die Personen direkt in den Dienst. */
    private function placeGroups(array &$tables, array $fileGroups, callable $f, array &$notes): void {
        $old = array_column($fileGroups, null, 'gid');
        $here = [];
        $missing = function (string $gid) use (&$here, $old, $f, &$notes): array {
            if (!isset($here[$gid])) {
                $exists = $this->groups->groupExists($gid);
                $has = $exists ? $this->settings->groupUsers($gid) : [];
                $all = array_map(fn ($u) => $f((string)$u), $old[$gid]['members'] ?? []);
                $here[$gid] = [$exists, array_values(array_filter($all, fn ($u) => !isset($has[$u])))];
                if (!$exists) {
                    $notes[] = 'Die Gruppe „' . ($old[$gid]['name'] ?? $gid) . '“ gibt es hier nicht – ihre Mitglieder sind jetzt direkt eingetragen.';
                }
            }
            return $here[$gid];
        };
        $id = max([0, ...array_map(fn ($r) => (int)$r['id'], $tables['dp_members'])]) + 1;
        $rows = [];
        foreach ($tables['dp_members'] as $i => $r) {
            $rows[$r['service_id'] . '|' . $r['uid']] = $i;
        }
        foreach ($tables['dp_services'] as &$s) {
            $keep = [];
            $add = []; // uid => Plätze (leer = alle)
            foreach (self::serviceGroups($s) as $g) {
                [$exists, $people] = $missing($g['gid']);
                if ($exists) {
                    $keep[] = $g;
                }
                foreach ($people as $u) {
                    $add[$u] = isset($add[$u]) ? ($add[$u] && $g['positions'] ? array_values(array_unique(array_merge($add[$u], $g['positions']))) : []) : $g['positions'];
                }
            }
            $s['groups_json'] = json_encode($keep);
            $s['group_id'] = null;
            foreach ($add as $u => $pos) {
                $u = (string)$u;
                $k = $s['id'] . '|' . $u;
                if (isset($rows[$k])) {
                    $r = &$tables['dp_members'][$rows[$k]];
                    $own = array_map('intval', self::json($r['positions'] ?? null));
                    // eigene Einschränkung gilt innerhalb der Plätze der Gruppe
                    $both = $own && $pos ? (array_values(array_intersect($pos, $own)) ?: $pos) : ($own ?: $pos);
                    if (!(int)$r['manual']) {
                        $r['positions'] = $both ? json_encode($both) : null;
                    }
                    $r['manual'] = 1;
                    unset($r);
                } else {
                    $tables['dp_members'][] = ['id' => $id++, 'service_id' => $s['id'], 'uid' => $u, 'experienced' => 1, 'active' => 1, 'manual' => 1, 'positions' => $pos ? json_encode($pos) : null];
                }
            }
        }
        unset($s);
        foreach ($tables['dp_groups'] as &$g) {
            if (($g['gid'] ?? '') !== null && ($g['gid'] ?? '') !== '') {
                [$exists, $people] = $missing((string)$g['gid']);
                $g['members'] = json_encode(array_values(array_unique(array_merge(self::json($g['members'] ?? null), $people))));
                $g['gid'] = $exists ? $g['gid'] : null;
            }
        }
        unset($g);
    }

    /** Verantwortliche und Kalender-Besitzer brauchen ein Nextcloud-Konto. */
    private function rightsNeedAccount(array &$data, array &$notes): void {
        $ok = fn (array $l) => array_values(array_filter($l, fn ($u) => !Settings::isExternal((string)$u)));
        foreach ($data['tables']['dp_services'] as &$s) {
            $m = self::json($s['managers'] ?? null);
            if (count($ok($m)) < count($m)) {
                $notes[] = 'Dienst „' . $s['name'] . '“: Verantwortliche ohne Konto hier bitte neu festlegen.';
                $s['managers'] = json_encode($ok($m));
            }
            if (Settings::isExternal((string)($s['shared_owner'] ?? ''))) {
                $notes[] = 'Dienst „' . $s['name'] . '“: Der Teamkalender ist aus, weil sein Besitzer hier kein Konto hat. Bitte neu einschalten.';
                $s['shared_owner'] = null;
            }
        }
        unset($s);
        if (isset($data['config']['managers'])) {
            $m = self::json($data['config']['managers']['value']);
            if (count($ok($m)) < count($m)) {
                $notes[] = 'Gesamtverantwortliche ohne Konto hier bitte neu festlegen.';
                $data['config']['managers']['value'] = json_encode($ok($m));
            }
        }
        if (Settings::isExternal((string)($data['config']['shared_all_owner']['value'] ?? ''))) {
            $notes[] = 'Der gemeinsame Kalender ist aus, weil sein Besitzer hier kein Konto hat. Bitte neu einschalten.';
            unset($data['config']['shared_all_owner']);
        }
    }
}
