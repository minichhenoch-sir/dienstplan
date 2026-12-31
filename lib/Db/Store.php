<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Schlanker Datenzugriff auf die Tabellen der App. */
class Store {
    public function __construct(private IDBConnection $db) {
    }

    private function all(string $table, array $where = [], ?string $order = null): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table);
        foreach ($where as $col => $val) {
            $qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val, $this->type($val))));
        }
        if ($order) {
            $qb->orderBy($order);
        }
        $res = $qb->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return $rows;
    }

    private function insert(string $table, array $data): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert($table);
        foreach ($data as $col => $val) {
            $qb->setValue($col, $qb->createNamedParameter($val, $this->type($val)));
        }
        $qb->executeStatement();
        return $qb->getLastInsertId();
    }

    private function update(string $table, int $id, array $data): void {
        if (!$data) {
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update($table);
        foreach ($data as $col => $val) {
            $qb->set($col, $qb->createNamedParameter($val, $this->type($val)));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /** Löschen mit beliebig vielen Bedingungen (UND). */
    private function deleteWhere(string $table, array $where): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($table);
        foreach ($where as $col => $val) {
            $qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val, $this->type($val))));
        }
        $qb->executeStatement();
    }

    /**
     * Viele Schreibvorgänge zusammen ausführen: ganz oder gar nicht – und auf langsamen Festplatten um ein Vielfaches schneller.
     * @template T @param callable():T $fn @return T
     */
    public function atomic(callable $fn) {
        $this->db->beginTransaction();
        try {
            $r = $fn();
            $this->db->commit();
            return $r;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function type($val): int {
        if ($val === null) {
            return IQueryBuilder::PARAM_NULL;
        }
        return is_int($val) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
    }

    // ---- Umzug auf eine andere Nextcloud ----
    public function dump(string $table): array {
        return $this->all($table);
    }

    public function countRows(string $table): int {
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select($qb->func()->count('*'))->from($table)->executeQuery();
        $n = (int)$res->fetchOne();
        $res->closeCursor();
        return $n;
    }

    /** Persönliche Einstellungen aller Personen. @return array<int,array{uid:string,key:string,value:string}> */
    public function userPrefs(): array {
        return array_map(fn ($r) => ['uid' => (string)$r['userid'], 'key' => (string)$r['configkey'], 'value' => (string)$r['configvalue']], $this->all('preferences', ['appid' => 'dienstplan']));
    }

    /** Alle Daten der App ersetzen; die Nummern bleiben, damit alle Verweise stimmen. In atomic() aufrufen. */
    public function replaceAll(array $tables): void {
        foreach (array_merge(array_keys($tables), ['dp_links', 'dp_logins']) as $t) {
            $this->db->getQueryBuilder()->delete($t)->executeStatement();
        }
        // Push-Geräte und Einstellungen früherer Personen ohne Konto: die Nummern gehören jetzt anderen
        foreach (['dp_push' => 'uid', 'preferences' => 'userid'] as $t => $col) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($t)->where($qb->expr()->like($col, $qb->createNamedParameter('ext:%')));
            if ($t === 'preferences') {
                $qb->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter('dienstplan')));
            }
            $qb->executeStatement();
        }
        foreach ($tables as $t => $rows) {
            foreach ($rows as $r) {
                $qb = $this->db->getQueryBuilder();
                $qb->insert($t);
                foreach ($r as $col => $val) {
                    $qb->setValue((string)$col, $qb->createNamedParameter($val, $this->type($val)));
                }
                $qb->executeStatement();
            }
            if ($rows && isset($rows[0]['id']) && $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES) {
                // PostgreSQL zählt eigene Nummern nicht mit
                $this->db->executeQuery("SELECT setval(pg_get_serial_sequence('*PREFIX*" . $t . "', 'id'), (SELECT MAX(id) FROM *PREFIX*" . $t . '))')->closeCursor();
            }
        }
    }

    private static function json(?string $s): array {
        $v = $s ? json_decode($s, true) : null;
        return is_array($v) ? $v : [];
    }

    // ---- Dienste ----
    private function serviceRow(array $r): array {
        $pos = array_values(array_filter(array_map('strval', self::json($r['positions'])), fn ($p) => $p !== ''));
        return [
            'id' => (int)$r['id'],
            'name' => $r['name'],
            'color' => $r['color'] ?: null,
            'positions' => $pos ?: [$r['name']],
            'kind' => self::kinds($pos ?: [$r['name']]),
            'groups' => self::groups($r['groups_json'] ?? null, (string)($r['group_id'] ?? ''), count($pos ?: [1])),
            'managers' => array_values(array_filter(self::json($r['managers']), 'is_string')),
            'newbieRule' => (int)$r['newbie_rule'] === 1,
            'minGapDays' => (int)$r['min_gap_days'],
            'sort' => (int)$r['sort'],
            'sharedOwner' => $r['shared_owner'] ?: '',
            'sharedWith' => array_values(array_filter(self::json($r['shared_with']), 'is_string')),
            'period' => ($r['period'] ?? 'event') === 'week' ? 'week' : 'event',
            'rules' => self::rules($r['rules'] ?? null, count($pos ?: [1])),
            'fixedPositions' => (int)($r['fixed_pos'] ?? 0) === 1,
            'posColors' => self::posColors($r['pos_colors'] ?? null, count($pos ?: [1])),
            'posPrio' => self::posPrio($r['pos_prio'] ?? null, count($pos ?: [1])),
            'priority' => self::prio($r['priority'] ?? 2),
            'rhythm' => in_array($r['rhythm'] ?? '', ['target', 'strict', 'turnus'], true) ? $r['rhythm'] : '',
            'rhythmWeeks' => max(0, min(52, (int)($r['rhythm_weeks'] ?? 0))),
        ];
    }

    /**
     * Mehrere Personen auf demselben Platz (z. B. 3 Ordner) sind aufeinanderfolgende Plätze mit gleichem Namen.
     * @return int[] je Platz der erste Platz mit dieser Aufgabe, z. B. [Schlüssel, Ordner, Ordner] → [1, 2, 2]
     */
    public static function kinds(array $positions): array {
        $out = [];
        foreach (array_values($positions) as $i => $p) {
            $out[] = $i > 0 && $positions[$i - 1] === $p ? $out[$i - 1] : $i + 1;
        }
        return $out;
    }

    /** Vorrang: 1 = hoch, 2 = normal, 3 = niedrig */
    private static function prio($v): int {
        $v = (int)$v;
        return $v >= 1 && $v <= 3 ? $v : 2;
    }

    /** Farbe je Platz (null = aus der Dienstfarbe abgeleitet) */
    private static function posColors(?string $json, int $n): array {
        $l = self::json($json);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $l[$i] ?? null;
            $out[] = is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : null;
        }
        return $out;
    }

    /** Vorrang je Platz (1 hoch, 2 normal, 3 niedrig) */
    private static function posPrio(?string $json, int $n): array {
        $l = self::json($json);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::prio($l[$i] ?? 2);
        }
        return $out;
    }

    /** Aufrück-Regeln: [['from' => Platz, 'to' => Platz], …] */
    private static function rules(?string $json, int $n): array {
        $out = [];
        foreach (self::json($json) as $r) {
            $f = (int)($r['from'] ?? 0);
            $t = (int)($r['to'] ?? 0);
            if ($f >= 1 && $t >= 1 && $f <= $n && $t <= $n && $f !== $t) {
                $out[] = ['from' => $f, 'to' => $t];
            }
        }
        return $out;
    }

    /** Gruppen je Dienst: [['gid' => …, 'positions' => [Platz …]]] (positions leer = alle) */
    private static function groups(?string $json, string $legacy, int $n): array {
        $list = $json === null ? ($legacy !== '' ? [['gid' => $legacy, 'positions' => []]] : []) : self::json($json);
        $out = [];
        foreach ($list as $g) {
            $gid = (string)($g['gid'] ?? '');
            if ($gid === '' || isset($out[$gid])) {
                continue;
            }
            $pos = array_values(array_unique(array_filter(array_map('intval', (array)($g['positions'] ?? [])), fn ($p) => $p >= 1 && $p <= $n)));
            sort($pos);
            $out[$gid] = ['gid' => $gid, 'positions' => count($pos) >= $n ? [] : $pos];
        }
        return array_values($out);
    }

    private static function posList(?string $json): array {
        return array_values(array_unique(array_filter(array_map('intval', self::json($json)), fn ($p) => $p >= 1)));
    }

    /** @return array<int,array> id => Dienst, sortiert */
    public function services(): array {
        $rows = array_map([$this, 'serviceRow'], $this->all('dp_services'));
        usort($rows, fn ($a, $b) => $a['sort'] <=> $b['sort'] ?: strnatcasecmp($a['name'], $b['name']));
        $out = [];
        foreach ($rows as $r) {
            $out[$r['id']] = $r;
        }
        return $out;
    }

    public function service(int $id): ?array {
        $rows = $this->all('dp_services', ['id' => $id]);
        return $rows ? $this->serviceRow($rows[0]) : null;
    }

    public function saveService(?int $id, array $d): int {
        $data = [];
        $map = ['name' => 'name', 'color' => 'color', 'minGapDays' => 'min_gap_days', 'sort' => 'sort', 'sharedOwner' => 'shared_owner'];
        if (array_key_exists('groups', $d)) {
            $data['groups_json'] = json_encode(array_values($d['groups']));
            $data['group_id'] = $d['groups'][0]['gid'] ?? null; // ältere Fassungen lesen nur eine Gruppe
        }
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $d)) {
                $data[$col] = $d[$k] === '' && $k !== 'name' ? null : $d[$k];
            }
        }
        foreach (['positions' => 'positions', 'managers' => 'managers', 'sharedWith' => 'shared_with', 'rules' => 'rules'] as $k => $col) {
            if (array_key_exists($k, $d)) {
                $data[$col] = json_encode(array_values($d[$k]));
            }
        }
        if (array_key_exists('newbieRule', $d)) {
            $data['newbie_rule'] = $d['newbieRule'] ? 1 : 0;
        }
        if (array_key_exists('period', $d)) {
            $data['period'] = $d['period'] === 'week' ? 'week' : 'event';
        }
        if (array_key_exists('fixedPositions', $d)) {
            $data['fixed_pos'] = $d['fixedPositions'] ? 1 : 0;
        }
        if (array_key_exists('posColors', $d)) {
            $data['pos_colors'] = array_filter($d['posColors']) ? json_encode(array_values($d['posColors'])) : null;
        }
        if (array_key_exists('posPrio', $d)) {
            $data['pos_prio'] = array_filter($d['posPrio'], fn ($x) => $x !== 2) ? json_encode(array_values($d['posPrio'])) : null;
        }
        if (array_key_exists('priority', $d)) {
            $data['priority'] = self::prio($d['priority']);
        }
        if (array_key_exists('rhythm', $d)) {
            $data['rhythm'] = $d['rhythm'] !== '' ? $d['rhythm'] : null;
        }
        if (array_key_exists('rhythmWeeks', $d)) {
            $data['rhythm_weeks'] = (int)$d['rhythmWeeks'];
        }
        if ($id) {
            $this->update('dp_services', $id, $data);
            return $id;
        }
        return $this->insert('dp_services', $data);
    }

    public function deleteService(int $id): void {
        foreach (['dp_members', 'dp_pairs', 'dp_teams', 'dp_event_svc', 'dp_assign', 'dp_turns', 'dp_swaps'] as $t) {
            $this->deleteWhere($t, ['service_id' => $id]);
        }
        foreach ($this->series() as $s) {
            if (in_array($id, $s['services'], true)) {
                $this->update('dp_series', $s['id'], ['services' => json_encode(array_values(array_diff($s['services'], [$id]))), 'week_services' => json_encode(array_values(array_diff($s['weekServices'], [$id])))]);
            }
        }
        $this->deleteWhere('dp_services', ['id' => $id]);
    }

    /**
     * Plätze eines Dienstes haben sich geändert (entfernt, eingefügt, andere Personenzahl): Einteilungen, Anfragen,
     * Mitglieder-Einstellungen und feste Gruppen ziehen auf die neuen Platznummern um.
     * @param int[] $from je neuem Platz die bisherige Nummer (0 = neu)
     * @param int[] $kind siehe kinds(), für die neuen Plätze
     */
    public function remapPositions(int $serviceId, int $oldCount, array $from, array $kind): void {
        $map = [];
        foreach ($from as $i => $old) {
            if ($old > 0) {
                $map[$old] = $i + 1;
            }
        }
        $same = true;
        for ($p = 1; $p <= $oldCount; $p++) {
            $same = $same && ($map[$p] ?? 0) === $p;
        }
        if (!$same) {
            // Anfragen zu weggefallenen Plätzen sind hinfällig
            foreach ($this->all('dp_swaps', ['status' => 'open']) as $r) {
                if (((int)$r['service_id'] === $serviceId && !isset($map[(int)$r['position']]))
                    || ((int)($r['other_service_id'] ?? 0) === $serviceId && !isset($map[(int)$r['other_position']]))) {
                    $this->closeSwap((int)$r['id'], 'void', '');
                }
            }
            // in zwei Schritten, damit sich alte und neue Nummern nicht in die Quere kommen
            $set = function (string $table, string $svcCol, string $col, int $old, int $new) use ($serviceId): void {
                $qb = $this->db->getQueryBuilder();
                $qb->update($table)->set($col, $qb->createNamedParameter($new, IQueryBuilder::PARAM_INT))
                    ->where($qb->expr()->eq($svcCol, $qb->createNamedParameter($serviceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($old, IQueryBuilder::PARAM_INT)))->executeStatement();
            };
            for ($p = 1; $p <= $oldCount; $p++) {
                if (!isset($map[$p])) {
                    $this->deleteWhere('dp_assign', ['service_id' => $serviceId, 'position' => $p]);
                }
            }
            foreach ([['dp_assign', 'service_id', 'position'], ['dp_told', 'service_id', 'position'], ['dp_swaps', 'service_id', 'position'], ['dp_swaps', 'other_service_id', 'other_position']] as [$t, $s, $c]) {
                for ($p = 1; $p <= $oldCount; $p++) {
                    $set($t, $s, $c, $p, 1000 + $p);
                }
                foreach ($map as $old => $new) {
                    $set($t, $s, $c, 1000 + $old, $new);
                }
            }
        }
        // Ein zusätzlicher Platz derselben Aufgabe gilt für alle, die diese Aufgabe schon übernehmen
        $list = function (array $old) use ($from, $kind): array {
            $kinds = [];
            foreach ($from as $i => $o) {
                if ($o > 0 && in_array($o, $old, true)) {
                    $kinds[$kind[$i]] = true;
                }
            }
            $new = array_values(array_filter(range(1, count($from)), fn ($p) => isset($kinds[$kind[$p - 1]])));
            return count($new) >= count($from) ? [] : $new;
        };
        foreach ($this->all('dp_members', ['service_id' => $serviceId]) as $r) {
            $old = self::posList($r['positions'] ?? null);
            if ($old) {
                $new = $list($old);
                $this->update('dp_members', (int)$r['id'], ['positions' => $new ? json_encode($new) : null]);
            }
        }
        foreach ($this->all('dp_teams', ['service_id' => $serviceId]) as $r) {
            $p = (int)$r['position'];
            if ($p > 0) {
                $this->update('dp_teams', (int)$r['id'], ['position' => isset($map[$p]) ? $kind[$map[$p] - 1] : 0]);
            }
        }
    }

    // ---- Feste Gruppen (immer zusammen eingeteilt) ----
    private function teamRow(array $r): array {
        return ['id' => (int)$r['id'], 'service' => (int)$r['service_id'], 'name' => (string)$r['name'],
            'uids' => array_values(array_filter(self::json($r['uids']), 'is_string')), 'position' => (int)$r['position']];
    }

    /** @return array<int,array{id:int,service:int,name:string,uids:string[],position:int}> */
    public function teams(int $serviceId): array {
        return array_map([$this, 'teamRow'], $this->all('dp_teams', ['service_id' => $serviceId], 'id'));
    }

    public function team(int $id): ?array {
        $rows = $this->all('dp_teams', ['id' => $id]);
        return $rows ? $this->teamRow($rows[0]) : null;
    }

    public function saveTeam(?int $id, int $serviceId, string $name, array $uids, int $position): int {
        $d = ['service_id' => $serviceId, 'name' => $name === '' ? null : $name, 'uids' => json_encode(array_values($uids)), 'position' => $position];
        if ($id) {
            $this->update('dp_teams', $id, $d);
            return $id;
        }
        return $this->insert('dp_teams', $d);
    }

    public function deleteTeam(int $id): void {
        $this->deleteWhere('dp_teams', ['id' => $id]);
    }

    /** Person aus festen Gruppen nehmen (eines Dienstes oder überall); Gruppen mit nur noch einer Person fallen weg */
    public function leaveTeams(string $uid, ?int $serviceId = null): void {
        foreach (array_map([$this, 'teamRow'], $this->all('dp_teams', $serviceId === null ? [] : ['service_id' => $serviceId])) as $t) {
            if (in_array($uid, $t['uids'], true)) {
                $rest = array_values(array_diff($t['uids'], [$uid]));
                if (count($rest) < 2) {
                    $this->deleteTeam($t['id']);
                } else {
                    $this->saveTeam($t['id'], $t['service'], $t['name'], $rest, $t['position']);
                }
            }
        }
    }

    // ---- Mitglieder (Einstellungen je Dienst) ----
    /** @return array<string,array{experienced:bool,active:bool,manual:bool}> */
    public function members(int $serviceId): array {
        $out = [];
        foreach ($this->all('dp_members', ['service_id' => $serviceId]) as $r) {
            $out[$r['uid']] = ['experienced' => (int)$r['experienced'] === 1, 'active' => (int)$r['active'] === 1, 'manual' => (int)$r['manual'] === 1, 'positions' => self::posList($r['positions'] ?? null)]
                + self::rhythmOf($r);
        }
        return $out;
    }

    /** Rhythmus-Angaben einer Mitglieder-Zeile */
    private static function rhythmOf(array $r): array {
        $w = $r['rhythm_weeks'] ?? null;
        $st = (string)($r['rhythm_start'] ?? '');
        $t = $r['turnus'] ?? null;
        return [
            'rhythmWeeks' => $w === null || (int)$w <= 0 ? null : min(52, (int)$w),
            'rhythmStart' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $st) ? $st : null,
            'turnus' => $t === null ? null : (int)$t,
            'from' => ($r['date_from'] ?? null) ?: null,
            'until' => ($r['date_until'] ?? null) ?: null,
            'reserve' => ($r['reserve'] ?? null) === null ? null : (int)$r['reserve'],
        ];
    }

    /** @return array<int,array<string,array>> service_id => uid => Angaben */
    public function allMembers(): array {
        $out = [];
        foreach ($this->all('dp_members') as $r) {
            $out[(int)$r['service_id']][$r['uid']] = ['experienced' => (int)$r['experienced'] === 1, 'active' => (int)$r['active'] === 1, 'manual' => (int)$r['manual'] === 1];
        }
        return $out;
    }

    /** @param int[] $positions erlaubte Plätze (leer = alle) */
    public function saveMember(int $serviceId, string $uid, bool $experienced, bool $active, bool $manual, array $positions = []): void {
        $keep = $this->members($serviceId)[$uid] ?? null; // Rhythmus-Angaben bleiben erhalten
        $this->deleteWhere('dp_members', ['service_id' => $serviceId, 'uid' => $uid]);
        $this->insert('dp_members', ['service_id' => $serviceId, 'uid' => $uid, 'experienced' => $experienced ? 1 : 0, 'active' => $active ? 1 : 0, 'manual' => $manual ? 1 : 0,
            'positions' => $positions ? json_encode(array_values($positions)) : null,
            'rhythm_weeks' => $keep['rhythmWeeks'] ?? null, 'rhythm_start' => $keep['rhythmStart'] ?? null, 'turnus' => $keep['turnus'] ?? null,
            'date_from' => $keep['from'] ?? null, 'date_until' => $keep['until'] ?? null, 'reserve' => $keep['reserve'] ?? null]);
    }

    /**
     * Rhythmus einer Person im Dienst setzen (Zeile wird bei Bedarf mit den Standardwerten angelegt).
     * @param array{rhythmWeeks?:?int,rhythmStart?:?string,turnus?:?int} $d nur die genannten Felder ändern
     */
    public function saveMemberRhythm(int $serviceId, string $uid, array $d): void {
        $cols = ['rhythmWeeks' => 'rhythm_weeks', 'rhythmStart' => 'rhythm_start', 'turnus' => 'turnus', 'from' => 'date_from', 'until' => 'date_until', 'reserve' => 'reserve'];
        $data = [];
        foreach ($cols as $k => $col) {
            if (array_key_exists($k, $d)) {
                $data[$col] = $d[$k];
            }
        }
        if (!$data) {
            return;
        }
        $rows = $this->all('dp_members', ['service_id' => $serviceId, 'uid' => $uid]);
        if ($rows) {
            $this->update('dp_members', (int)$rows[0]['id'], $data);
            return;
        }
        $this->insert('dp_members', ['service_id' => $serviceId, 'uid' => $uid, 'experienced' => 1, 'active' => 1, 'manual' => 0] + $data);
    }

    public function deleteMember(int $serviceId, string $uid): void {
        $this->deleteWhere('dp_members', ['service_id' => $serviceId, 'uid' => $uid]);
        $this->leaveTeams($uid, $serviceId);
    }

    // ---- Verknüpfungen mit Einträgen aus der Kalender-App ----
    private static function linkRow(array $r): array {
        return ['id' => (int)$r['id'], 'eventId' => (int)$r['event_id'], 'calId' => (int)$r['cal_id'], 'uri' => (string)$r['uri'], 'uid' => (string)$r['uid']];
    }

    public function link(int $calId, string $uri): ?array {
        $r = $this->all('dp_links', ['cal_id' => $calId, 'uri' => $uri]);
        return $r ? self::linkRow($r[0]) : null;
    }

    /** @return array[] alle Verknüpfungen (optional nur eines Kalenders) */
    public function links(?int $calId = null): array {
        return array_map([self::class, 'linkRow'], $this->all('dp_links', $calId === null ? [] : ['cal_id' => $calId]));
    }

    public function saveLink(int $eventId, int $calId, string $uri, string $uid): void {
        $this->deleteWhere('dp_links', ['cal_id' => $calId, 'uri' => $uri]);
        $this->insert('dp_links', ['event_id' => $eventId, 'cal_id' => $calId, 'uri' => $uri, 'uid' => $uid]);
    }

    public function deleteLink(int $id): void {
        $this->deleteWhere('dp_links', ['id' => $id]);
    }

    // ---- Personen ohne Nextcloud-Konto ----
    /** @return array<int,array{id:int,name:string,email:?string,phone:?string}> */
    public function persons(): array {
        $out = [];
        foreach ($this->all('dp_persons', [], 'name') as $r) {
            $out[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'email' => $r['email'] ?: null, 'phone' => ($r['phone'] ?? null) ?: null,
                'login' => ($r['login'] ?? null) ?: null, 'hasPassword' => !empty($r['pw_hash']), 'loginOff' => !empty($r['login_off']),
                'invited' => (int)($r['invite_until'] ?? 0) > time() && !empty($r['invite_hash']), 'lastLogin' => (int)($r['last_login'] ?? 0)];
        }
        return $out;
    }

    public function savePerson(?int $id, string $name, ?string $email, ?string $phone = null): int {
        $d = ['name' => $name, 'email' => $email, 'phone' => $phone];
        if ($id) {
            $this->update('dp_persons', $id, $d);
            return $id;
        }
        return $this->insert('dp_persons', $d);
    }

    // ---- Dienstplan-Zugang (Personen ohne Konto) ----
    /** Vollständige Zeile einer Person (mit Passwort-Hash) oder null */
    public function personRow(int $id): ?array {
        return $this->all('dp_persons', ['id' => $id])[0] ?? null;
    }

    public function personByLogin(string $login): ?array {
        return $this->all('dp_persons', ['login' => $login])[0] ?? null;
    }

    public function personByInvite(string $hash): ?array {
        return $hash === '' ? null : ($this->all('dp_persons', ['invite_hash' => $hash])[0] ?? null);
    }

    public function updatePerson(int $id, array $data): void {
        $this->update('dp_persons', $id, $data);
    }

    public function addLogin(int $personId, string $selector, string $validatorHash, int $expires): void {
        $this->insert('dp_logins', ['person_id' => $personId, 'selector' => $selector, 'validator' => $validatorHash, 'expires' => $expires]);
    }

    public function login(string $selector): ?array {
        return $this->all('dp_logins', ['selector' => $selector])[0] ?? null;
    }

    public function deleteLogin(string $selector): void {
        $this->deleteWhere('dp_logins', ['selector' => $selector]);
    }

    /** Alle „Angemeldet bleiben“-Geräte einer Person abmelden */
    public function deleteLogins(int $personId): void {
        $this->deleteWhere('dp_logins', ['person_id' => $personId]);
    }

    public function deleteExpiredLogins(int $now): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('dp_logins')->where($qb->expr()->lt('expires', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    // ---- Push-Abos ----
    /** @return array<int,array{id:int,uid:string,endpoint:string,p256dh:string,auth:string,device:?string,created:int}> */
    public function pushSubs(string $uid): array {
        return array_map(fn ($r) => ['id' => (int)$r['id'], 'uid' => $r['uid'], 'endpoint' => $r['endpoint'], 'p256dh' => $r['p256dh'], 'auth' => $r['auth'],
            'device' => $r['device'], 'created' => (int)$r['created']], $this->all('dp_push', ['uid' => $uid]));
    }

    public function savePushSub(string $uid, string $endpoint, string $p256dh, string $auth, ?string $device): void {
        $h = hash('sha256', $endpoint);
        $this->deleteWhere('dp_push', ['ep_hash' => $h]); // Gerät wechselt den Besitzer oder meldet sich neu an
        $this->insert('dp_push', ['uid' => $uid, 'endpoint' => $endpoint, 'ep_hash' => $h, 'p256dh' => $p256dh, 'auth' => $auth, 'device' => $device, 'created' => time()]);
    }

    public function deletePushSub(string $endpoint, ?string $uid = null): void {
        $this->deleteWhere('dp_push', ['ep_hash' => hash('sha256', $endpoint)] + ($uid !== null ? ['uid' => $uid] : []));
    }

    public function deletePushSubsOf(string $uid): void {
        $this->deleteWhere('dp_push', ['uid' => $uid]);
    }

    // ---- Paare ----
    private function pairRow(array $r): array {
        return ['id' => (int)$r['id'], 'service' => (int)$r['service_id'], 'a' => $r['uid_a'], 'b' => $r['uid_b']];
    }

    public function pairs(?int $serviceId = null): array {
        $rows = $serviceId === null ? $this->all('dp_pairs', [], 'id') : $this->all('dp_pairs', ['service_id' => $serviceId], 'id');
        return array_map([$this, 'pairRow'], $rows);
    }

    public function pair(int $id): ?array {
        $rows = $this->all('dp_pairs', ['id' => $id]);
        return $rows ? $this->pairRow($rows[0]) : null;
    }

    public function addPair(int $serviceId, string $a, string $b): int {
        return $this->insert('dp_pairs', ['service_id' => $serviceId, 'uid_a' => $a, 'uid_b' => $b]);
    }

    public function deletePair(int $id): void {
        $this->deleteWhere('dp_pairs', ['id' => $id]);
    }

    // ---- Regelmäßige Termine ----
    public function series(): array {
        return array_map(fn ($r) => [
            'id' => (int)$r['id'], 'title' => $r['title'], 'weekday' => (int)$r['weekday'],
            'start' => $r['start_time'], 'end' => $r['end_time'], 'interval' => (int)$r['interval_weeks'],
            'nth' => (int)$r['nth'], 'from' => $r['valid_from'], 'until' => $r['valid_until'],
            'color' => $r['color'] ?: null,
            'services' => array_values(array_map('intval', self::json($r['services']))),
            // Dienste mit „ganze Woche“: gleiche Person bei allen Terminen der Woche
            'weekServices' => array_values(array_intersect(array_map('intval', self::json($r['week_services'] ?? null)), array_map('intval', self::json($r['services'])))),
            'kind' => ($r['kind'] ?? 'time') === 'week' ? 'week' : 'time',
            'special' => (int)($r['special'] ?? 0) === 1,
        ], $this->all('dp_series', [], 'weekday'));
    }

    public function saveSeries(?int $id, array $d): int {
        $data = [
            'title' => $d['title'], 'weekday' => $d['weekday'], 'start_time' => $d['start'], 'end_time' => $d['end'],
            'interval_weeks' => $d['interval'], 'nth' => $d['nth'], 'valid_from' => $d['from'], 'valid_until' => $d['until'],
            'color' => $d['color'] ?? null, 'services' => json_encode(array_values($d['services'])),
            'kind' => ($d['kind'] ?? 'time') === 'week' ? 'week' : 'time',
            'special' => !empty($d['special']) ? 1 : 0,
            'week_services' => json_encode(array_values($d['weekServices'] ?? [])),
        ];
        if ($id) {
            $this->update('dp_series', $id, $data);
            return $id;
        }
        return $this->insert('dp_series', $data);
    }

    /**
     * Innerhalb von atomic(): Wer gleichzeitig Termine anlegen will, wartet, bis der andere fertig ist –
     * sonst legen zwei Aufrufe denselben Termin an.
     */
    public function lockSeries(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('dp_series')->set('weekday', 'weekday')->executeStatement();
    }

    public function deleteSeries(int $id): void {
        $this->deleteWhere('dp_series', ['id' => $id]);
    }

    // ---- Termine ----
    private function eventRow(array $r): array {
        return [
            'id' => (int)$r['id'], 'series' => $r['series_id'] === null ? null : (int)$r['series_id'],
            'title' => $r['title'], 'start' => (int)$r['start_ts'], 'end' => (int)$r['end_ts'],
            'cancelled' => (int)$r['cancelled'] === 1, 'note' => $r['note'],
            'color' => $r['color'] ?: null,
            'allweek' => (int)($r['allweek'] ?? 0) === 1,
            'seriesTs' => isset($r['series_ts']) && $r['series_ts'] !== null ? (int)$r['series_ts'] : null,
            // Sonderveranstaltung? null = keine eigene Angabe (dann gilt die Reihe)
            'special' => isset($r['special']) ? (int)$r['special'] >= 1 : null,
            // nur eine Hinweiszeile (z. B. „Jugendtreffen in Espelkamp“): geht im Druck über die ganze Zeile
            'line' => (int)($r['special'] ?? 0) === 2,
            // Druckblatt „Wer dient?“: null = nach den Druck-Regeln, sonst immer bzw. nie
            'print' => isset($r['print']) ? (int)$r['print'] === 1 : null,
            'svc' => [],
        ];
    }

    /** Termine im Zeitraum, jeweils mit 'svc' = [service_id => freigegeben] */
    public function events(int $from, int $to): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('dp_events')
            ->where($qb->expr()->gte('start_ts', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lt('start_ts', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('removed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('start_ts');
        $res = $qb->executeQuery();
        $rows = array_map([$this, 'eventRow'], $res->fetchAll());
        $res->closeCursor();
        $svc = $this->eventServices(array_column($rows, 'id'));
        foreach ($rows as &$e) {
            $e['svc'] = $svc[$e['id']] ?? [];
        }
        return $rows;
    }

    /**
     * Termine im Zeitraum – dazu Wochen-Einträge (Mo–So), die vor $from begonnen haben und noch laufen
     * (z. B. die laufende Woche, wenn der Zeitraum mitten in der Woche beginnt).
     */
    public function eventsOverlapping(int $from, int $to): array {
        return array_values(array_filter($this->events($from - 7 * 86400, $to),
            fn ($e) => $e['start'] >= $from || (!empty($e['allweek']) && $e['end'] > $from)));
    }

    public function event(int $id): ?array {
        $rows = $this->all('dp_events', ['id' => $id, 'removed' => 0]);
        if (!$rows) {
            return null;
        }
        $e = $this->eventRow($rows[0]);
        $e['svc'] = $this->eventServices([$id])[$id] ?? [];
        return $e;
    }

    /** @return array<int,array<int,bool>> event_id => [service_id => freigegeben] */
    public function eventServices(array $eventIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from('dp_event_svc')
                ->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $res = $qb->executeQuery();
            while ($r = $res->fetch()) {
                $out[(int)$r['event_id']][(int)$r['service_id']] = (int)$r['published'] === 1;
            }
            $res->closeCursor();
        }
        return $out;
    }

    /** Benötigte Dienste eines Termins setzen; entfernte Dienste verlieren ihre Einteilung. */
    public function setEventServices(int $eventId, array $serviceIds): void {
        $have = $this->eventServices([$eventId])[$eventId] ?? [];
        foreach ($serviceIds as $sid) {
            if (!array_key_exists($sid, $have)) {
                $this->insert('dp_event_svc', ['event_id' => $eventId, 'service_id' => (int)$sid, 'published' => 0]);
            }
        }
        foreach (array_keys($have) as $sid) {
            if (!in_array($sid, $serviceIds, true)) {
                $this->deleteWhere('dp_event_svc', ['event_id' => $eventId, 'service_id' => $sid]);
                $this->deleteWhere('dp_assign', ['event_id' => $eventId, 'service_id' => $sid]);
                $this->deleteWhere('dp_turns', ['event_id' => $eventId, 'service_id' => $sid]);
            }
        }
    }

    // ---- „Ganze Woche“: gleiche Person bei allen Terminen der Woche ----
    /** @param int[] $eventIds */
    public function setWeek(array $eventIds, int $serviceId, bool $on): void {
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->update('dp_event_svc')->set('week', $qb->createNamedParameter($on ? 1 : 0, IQueryBuilder::PARAM_INT))
                ->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('service_id', $qb->createNamedParameter($serviceId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }

    /** Termine mit „ganze Woche“ im Zeitraum. @return array<int,array{sid:int,start:int}> */
    public function weekMarks(int $from, int $to): array {
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select('s.service_id', 'e.start_ts')->from('dp_event_svc', 's')->innerJoin('s', 'dp_events', 'e', $qb->expr()->eq('s.event_id', 'e.id'))
            ->where($qb->expr()->eq('s.week', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('e.start_ts', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lt('e.start_ts', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('e.cancelled', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('e.removed', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return array_map(fn ($r) => ['sid' => (int)$r['service_id'], 'start' => (int)$r['start_ts']], $rows);
    }

    /** Frühere Wochen-Einträge (Mo–So ohne Uhrzeit), mit 'svc' */
    public function weekEntries(): array {
        $rows = array_map([$this, 'eventRow'], $this->all('dp_events', ['allweek' => 1, 'removed' => 0, 'cancelled' => 0], 'start_ts'));
        $svc = $this->eventServices(array_column($rows, 'id'));
        foreach ($rows as &$e) {
            $e['svc'] = $svc[$e['id']] ?? [];
        }
        unset($e);
        return $rows;
    }

    /** Offene Anfragen zu einem Platz an einen anderen Termin hängen */
    public function moveSwaps(int $eventId, int $serviceId, int $toEvent): void {
        foreach ([['event_id', 'service_id'], ['other_event_id', 'other_service_id']] as [$e, $s]) {
            $qb = $this->db->getQueryBuilder();
            $qb->update('dp_swaps')->set($e, $qb->createNamedParameter($toEvent, IQueryBuilder::PARAM_INT))
                ->where($qb->expr()->eq($e, $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq($s, $qb->createNamedParameter($serviceId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }

    /** Wer weiß von seinem Dienst an diesem Termin? @return string[] */
    public function toldPeople(int $eventId, int $serviceId): array {
        return array_values(array_unique(array_map('strval', array_column($this->all('dp_told', ['event_id' => $eventId, 'service_id' => $serviceId, 'gone' => 0]), 'uid'))));
    }

    // ---- Feste Reihenfolge: wer war eigentlich dran? ----
    /** @param string[] $uids */
    public function setTurn(int $eventId, int $serviceId, array $uids): void {
        $this->deleteWhere('dp_turns', ['event_id' => $eventId, 'service_id' => $serviceId]);
        foreach ($uids as $u) {
            $this->insert('dp_turns', ['event_id' => $eventId, 'service_id' => $serviceId, 'uid' => (string)$u]);
        }
    }

    /** Zeilen: uid, service_id, event_id, start_ts (nur nicht abgesagte Termine) */
    public function turns(int $before, int $since): array {
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select('t.uid', 't.service_id', 't.event_id', 'e.start_ts')->from('dp_turns', 't')->innerJoin('t', 'dp_events', 'e', $qb->expr()->eq('t.event_id', 'e.id'))
            ->where($qb->expr()->lt('e.start_ts', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('e.start_ts', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('e.cancelled', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('e.start_ts')->addOrderBy('t.id')->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return $rows;
    }

    public function setPublished(int $eventId, int $serviceId, bool $published): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('dp_event_svc')->set('published', $qb->createNamedParameter($published ? 1 : 0, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('service_id', $qb->createNamedParameter($serviceId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * Gibt es an diesem Tag schon einen Termin der Reihe? Auch abgesagte und gelöschte zählen – sonst entstünden sie
     * nach einer Änderung der Reihe neu. Verglichen wird der Tag, nicht die Uhrzeit (die Reihe kann eine neue Zeit haben).
     */
    public function eventExists(int $seriesId, int $dayStart, int $dayEnd): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('dp_events')
            ->where($qb->expr()->eq('series_id', $qb->createNamedParameter($seriesId, IQueryBuilder::PARAM_INT)))
            // ursprünglicher Platz in der Reihe (verschobene Termine), sonst der Beginn
            ->andWhere($qb->expr()->orX(
                $qb->expr()->andX($qb->expr()->gte('series_ts', $qb->createNamedParameter($dayStart, IQueryBuilder::PARAM_INT)), $qb->expr()->lt('series_ts', $qb->createNamedParameter($dayEnd, IQueryBuilder::PARAM_INT))),
                $qb->expr()->andX($qb->expr()->isNull('series_ts'), $qb->expr()->gte('start_ts', $qb->createNamedParameter($dayStart, IQueryBuilder::PARAM_INT)), $qb->expr()->lt('start_ts', $qb->createNamedParameter($dayEnd, IQueryBuilder::PARAM_INT)))
            ));
        $res = $qb->executeQuery();
        $found = $res->fetchOne() !== false;
        $res->closeCursor();
        return $found;
    }

    public function saveEvent(?int $id, array $d): int {
        if ($id) {
            $this->update('dp_events', $id, $d);
            return $id;
        }
        return $this->insert('dp_events', $d + ['cancelled' => 0]);
    }

    /** @param bool $keepMark Termin einer bestehenden Reihe: als gelöscht merken, damit er nicht neu entsteht */
    public function deleteEvent(int $id, bool $keepMark = false): void {
        foreach (['dp_assign', 'dp_turns', 'dp_event_svc', 'dp_cast', 'dp_swaps'] as $t) {
            $this->deleteWhere($t, ['event_id' => $id]);
        }
        if ($keepMark) {
            $this->update('dp_events', $id, ['removed' => 1, 'cancelled' => 1]);
        } else {
            $this->deleteWhere('dp_events', ['id' => $id]);
        }
    }

    /** Termine einer Reihe ab $fromTs (Beginn), mit 'svc'. @param bool $removed auch als gelöscht gemerkte */
    public function seriesEvents(int $seriesId, int $fromTs, bool $removed = false): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('dp_events')
            ->where($qb->expr()->eq('series_id', $qb->createNamedParameter($seriesId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('start_ts', $qb->createNamedParameter($fromTs, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lte('removed', $qb->createNamedParameter($removed ? 1 : 0, IQueryBuilder::PARAM_INT)))
            ->orderBy('start_ts');
        $res = $qb->executeQuery();
        $rows = array_map([$this, 'eventRow'], $res->fetchAll());
        $res->closeCursor();
        $svc = $this->eventServices(array_column($rows, 'id'));
        foreach ($rows as &$e) {
            $e['svc'] = $svc[$e['id']] ?? [];
        }
        return $rows;
    }

    public function oneSeries(int $id): ?array {
        foreach ($this->series() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /**
     * Künftige Termine einer Reihe entfernen, von denen noch kein Teil freigegeben ist.
     * Abgesagte und gelöschte bleiben gemerkt, solange es die Reihe gibt.
     * @param bool $seriesGone die Reihe wird gelöscht: auch abgesagte und gemerkte entfernen
     * @param bool $published auch schon freigegebene entfernen
     */
    public function deleteOpenSeriesEvents(int $seriesId, int $fromTs, bool $seriesGone = false, bool $published = false): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'cancelled')->from('dp_events')
            ->where($qb->expr()->eq('series_id', $qb->createNamedParameter($seriesId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('start_ts', $qb->createNamedParameter($fromTs, IQueryBuilder::PARAM_INT)));
        $res = $qb->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        $svc = $this->eventServices(array_map(fn ($r) => (int)$r['id'], $rows));
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            if ((int)$r['cancelled'] === 1 ? $seriesGone : ($published || !in_array(true, $svc[$id] ?? [], true))) {
                $this->deleteEvent($id);
            }
        }
    }

    // ---- Einteilungen ----
    /** @return array<int, array<int, array<int,string>>> event_id => service_id => [position => uid] */
    public function assignments(array $eventIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from('dp_assign')
                ->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $res = $qb->executeQuery();
            while ($r = $res->fetch()) {
                $out[(int)$r['event_id']][(int)$r['service_id']][(int)$r['position']] = $r['uid'];
            }
            $res->closeCursor();
        }
        foreach ($out as &$bySvc) {
            foreach ($bySvc as &$byPos) {
                ksort($byPos);
            }
        }
        return $out;
    }

    public function slot(int $eventId, int $serviceId, int $position): ?string {
        return $this->assignments([$eventId])[$eventId][$serviceId][$position] ?? null;
    }

    /** Alle Einteilungen im Zeitraum (nur nicht abgesagte Termine). Zeilen: uid, service_id, position, start_ts, end_ts, event_id */
    public function history(int $before, int $since): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('a.uid', 'a.service_id', 'a.position', 'a.event_id', 'e.start_ts', 'e.end_ts', 'e.allweek')->from('dp_assign', 'a')
            ->innerJoin('a', 'dp_events', 'e', $qb->expr()->eq('a.event_id', 'e.id'))
            ->where($qb->expr()->lt('e.start_ts', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('e.start_ts', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('e.cancelled', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('e.start_ts');
        $res = $qb->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return $rows;
    }

    /**
     * @param bool $manual von Hand gesetzt (Verantwortliche)
     * @param string $origin Herkunft, siehe OriginService::LABELS @param string $reason Grund in Worten @param string $by wer hat es ausgelöst
     */
    public function setAssignment(int $eventId, int $serviceId, int $position, ?string $uid, bool $manual = false, string $origin = '', string $reason = '', string $by = ''): void {
        $this->deleteWhere('dp_assign', ['event_id' => $eventId, 'service_id' => $serviceId, 'position' => $position]);
        if ($uid !== null && $uid !== '') {
            $this->insert('dp_assign', ['event_id' => $eventId, 'service_id' => $serviceId, 'position' => $position, 'uid' => $uid, 'manual' => $manual ? 1 : 0,
                'origin' => $origin ?: null, 'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null, 'set_by' => $by !== '' ? $by : null, 'set_at' => time()]);
        }
    }

    /** Herkunft der Einteilungen: event_id => service_id => position => {origin, reason, by, at} */
    public function origins(array $eventIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $res = $qb->select('*')->from('dp_assign')->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeQuery();
            while ($r = $res->fetch()) {
                $out[(int)$r['event_id']][(int)$r['service_id']][(int)$r['position']] = ['origin' => (string)($r['origin'] ?? ''), 'reason' => (string)($r['reason'] ?? ''),
                    'by' => (string)($r['set_by'] ?? ''), 'at' => (int)($r['set_at'] ?? 0)];
            }
            $res->closeCursor();
        }
        return $out;
    }

    /** Von Hand gesetzte Plätze: event_id => service_id => position => true */
    public function manualSlots(array $eventIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('event_id', 'service_id', 'position')->from('dp_assign')
                ->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('manual', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
            $res = $qb->executeQuery();
            while ($r = $res->fetch()) {
                $out[(int)$r['event_id']][(int)$r['service_id']][(int)$r['position']] = true;
            }
            $res->closeCursor();
        }
        return $out;
    }

    /** @param int[] $keep diese Plätze bleiben, wie sie sind */
    public function clearAssignments(int $eventId, int $serviceId, array $keep = []): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('dp_assign')->where($qb->expr()->eq('event_id', $qb->createNamedParameter($eventId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('service_id', $qb->createNamedParameter($serviceId, IQueryBuilder::PARAM_INT)));
        if ($keep) {
            $qb->andWhere($qb->expr()->notIn('position', $qb->createNamedParameter(array_values($keep), IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $qb->executeStatement();
    }

    // ---- Wer dient? ----
    /** @return array<int,array{id:int,name:string,color:?string,leaders:string[],members:string[],gid:?string,freeMembers:bool}> */
    public function castGroups(): array {
        $rows = $this->all('dp_groups');
        usort($rows, fn ($a, $b) => (int)$a['sort'] <=> (int)$b['sort'] ?: strnatcasecmp($a['name'], $b['name']));
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'color' => $r['color'] ?: null,
                'leaders' => array_values(array_filter(self::json($r['leaders']), 'is_string')), 'members' => array_values(array_filter(self::json($r['members']), 'is_string')),
                'gid' => $r['gid'] ?: null, 'freeMembers' => (int)$r['free_members'] === 1, 'musician' => (int)($r['musician'] ?? 0) === 1];
        }
        return $out;
    }

    public function saveGroup(?int $id, array $d): int {
        $data = ['name' => $d['name'], 'color' => $d['color'], 'leaders' => json_encode(array_values($d['leaders'])), 'members' => json_encode(array_values($d['members'])),
            'gid' => $d['gid'], 'free_members' => $d['freeMembers'] ? 1 : 0, 'musician' => !empty($d['musician']) ? 1 : 0];
        if ($id) {
            $this->update('dp_groups', $id, $data);
            return $id;
        }
        return $this->insert('dp_groups', $data + ['sort' => count($this->all('dp_groups'))]);
    }

    public function deleteGroup(int $id): void {
        $this->deleteWhere('dp_cast', ['group_id' => $id]);
        $this->deleteWhere('dp_groups', ['id' => $id]);
    }

    /** @return array<int,array<int,array{group:int,uids:string[]}>> event_id => Einträge */
    public function casts(array $eventIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($eventIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $res = $qb->select('*')->from('dp_cast')
                ->where($qb->expr()->in('event_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeQuery();
            while ($r = $res->fetch()) {
                $out[(int)$r['event_id']][] = ['group' => (int)$r['group_id'], 'uids' => array_values(array_filter(self::json($r['uids']), 'is_string')), 'program' => (int)($r['program'] ?? 0) === 1];
            }
            $res->closeCursor();
        }
        return $out;
    }

    /**
     * @param array<int,string[]> $entries group_id (0 = einzelne Personen) => Personen (leer = alle Dirigenten der Gruppe)
     * @param array<int,bool> $program group_id => hat ein Programm
     */
    public function setCast(int $eventId, array $entries, array $program = []): void {
        $this->deleteWhere('dp_cast', ['event_id' => $eventId]);
        foreach ($entries as $gid => $uids) {
            $this->insert('dp_cast', ['event_id' => $eventId, 'group_id' => (int)$gid, 'uids' => $uids ? json_encode(array_values($uids)) : null, 'program' => !empty($program[$gid]) ? 1 : 0]);
        }
    }

    // ---- Was die Personen über ihre Dienste wissen ----
    public function told(int $now): array {
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select('*')->from('dp_told')->where($qb->expr()->gt('end_ts', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return array_map(fn ($r) => ['uid' => (string)$r['uid'], 'event' => (int)$r['event_id'], 'sid' => (int)$r['service_id'], 'pos' => (int)$r['position'],
            'start' => (int)$r['start_ts'], 'end' => (int)$r['end_ts'], 'allweek' => (int)$r['allweek'] === 1, 'title' => (string)$r['title'], 'label' => (string)$r['label'],
            'gone' => (int)$r['gone'] === 1], $rows);
    }

    /** @param array $rows heutige Einteilungen der Person; $gone: zuletzt mitgeteilte Absage (für „Findet doch statt“) */
    public function setTold(string $uid, int $eventId, int $sid, array $rows, ?array $gone): void {
        $this->deleteWhere('dp_told', ['uid' => $uid, 'event_id' => $eventId, 'service_id' => $sid]);
        foreach ($gone ? [$gone] : $rows as $r) {
            $this->insert('dp_told', ['uid' => $uid, 'event_id' => $eventId, 'service_id' => $sid, 'position' => $r['pos'], 'start_ts' => $r['start'], 'end_ts' => $r['end'],
                'allweek' => $r['allweek'] ? 1 : 0, 'title' => $r['title'], 'label' => $r['label'], 'gone' => $gone ? 1 : 0]);
        }
    }

    public function cleanTold(int $before): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('dp_told')->where($qb->expr()->lt('end_ts', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    // ---- Abwesenheiten ----
    public function absences(?string $uid = null): array {
        $rows = $uid === null ? $this->all('dp_absence', [], 'from_date') : $this->all('dp_absence', ['uid' => $uid], 'from_date');
        return array_map(fn ($r) => [
            'id' => (int)$r['id'], 'uid' => $r['uid'], 'from' => $r['from_date'], 'to' => $r['to_date'],
            'weekdays' => $r['weekdays'] === '' ? [] : array_map('intval', explode(',', $r['weekdays'])),
            'interval' => (int)$r['interval_weeks'], 'timeFrom' => $r['time_from'], 'timeTo' => $r['time_to'], 'note' => $r['note'],
        ], $rows);
    }

    public function absence(int $id): ?array {
        $rows = $this->all('dp_absence', ['id' => $id]);
        return $rows ? ['id' => (int)$rows[0]['id'], 'uid' => $rows[0]['uid']] : null;
    }

    public function saveAbsence(array $d): int {
        return $this->insert('dp_absence', [
            'uid' => $d['uid'], 'from_date' => $d['from'], 'to_date' => $d['to'],
            'weekdays' => implode(',', $d['weekdays']), 'interval_weeks' => $d['interval'],
            'time_from' => $d['timeFrom'], 'time_to' => $d['timeTo'], 'note' => $d['note'],
        ]);
    }

    public function deleteAbsence(int $id): void {
        $this->deleteWhere('dp_absence', ['id' => $id]);
    }

    // ---- Tausch / Abgabe ----
    private function swapRow(array $r): array {
        return [
            'asked' => array_values(array_filter(self::json($r['asked'] ?? null), 'is_string')),
            'id' => (int)$r['id'], 'eventId' => (int)$r['event_id'], 'serviceId' => (int)$r['service_id'], 'position' => (int)$r['position'],
            'from' => $r['from_uid'], 'to' => $r['to_uid'],
            'otherEventId' => $r['other_event_id'] === null ? null : (int)$r['other_event_id'],
            'otherServiceId' => $r['other_service_id'] === null ? null : (int)$r['other_service_id'],
            'otherPosition' => $r['other_position'] === null ? null : (int)$r['other_position'],
            'kind' => $r['kind'], 'status' => $r['status'], 'note' => $r['note'],
            'created' => (int)$r['created'], 'decided' => $r['decided'] === null ? null : (int)$r['decided'],
            'decidedBy' => $r['decided_by'],
        ];
    }

    public function swap(int $id): ?array {
        $rows = $this->all('dp_swaps', ['id' => $id]);
        return $rows ? $this->swapRow($rows[0]) : null;
    }

    /**
     * Abgegebener Dienst: Als Nächstes ist $to gefragt (null = niemand mehr von der Reserve).
     * @param string[] $asked alle bisher Gefragten @return bool false = inzwischen erledigt oder schon jemand anders gefragt
     */
    public function askSwap(int $id, ?string $before, ?string $to, array $asked): bool {
        $qb = $this->db->getQueryBuilder();
        return $qb->update('dp_swaps')->set('to_uid', $qb->createNamedParameter($to, $this->type($to)))->set('asked', $qb->createNamedParameter(json_encode(array_values($asked))))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')))
            ->andWhere($before === null ? $qb->expr()->isNull('to_uid') : $qb->expr()->eq('to_uid', $qb->createNamedParameter($before)))
            ->executeStatement() > 0;
    }

    /** Offene Anfragen und erledigte seit $since. */
    public function swaps(int $since): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('dp_swaps')
            ->where($qb->expr()->orX(
                $qb->expr()->eq('status', $qb->createNamedParameter('open')),
                $qb->expr()->gte('created', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)),
                $qb->expr()->gte('decided', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)),
            ))
            ->orderBy('created', 'DESC');
        $res = $qb->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return array_map([$this, 'swapRow'], $rows);
    }

    public function addSwap(array $d): int {
        return $this->insert('dp_swaps', [
            'event_id' => $d['eventId'], 'service_id' => $d['serviceId'], 'position' => $d['position'], 'from_uid' => $d['from'], 'to_uid' => $d['to'],
            'other_event_id' => $d['otherEventId'], 'other_service_id' => $d['otherServiceId'], 'other_position' => $d['otherPosition'],
            'kind' => $d['kind'], 'status' => 'open', 'note' => $d['note'], 'created' => time(),
        ]);
    }

    public function closeSwap(int $id, string $status, string $by): void {
        $this->update('dp_swaps', $id, ['status' => $status, 'decided' => time(), 'decided_by' => $by]);
    }

    /** Anfrage schließen, falls sie noch offen ist. @return bool false = jemand anders war schneller */
    public function claimSwap(int $id, string $status, string $by): bool {
        $qb = $this->db->getQueryBuilder();
        return $qb->update('dp_swaps')
            ->set('status', $qb->createNamedParameter($status))
            ->set('decided', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
            ->set('decided_by', $qb->createNamedParameter($by))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')))
            ->executeStatement() > 0;
    }

    /**
     * Gelöschtes Konto überall austragen (Mitglied, Verantwortung, Paare, Abwesenheiten, Gruppen, „Wer dient?“, Push, offene Mitteilungen).
     * @return array<int,string> Dienste, deren Teamkalender diesem Konto gehörte: id => Name
     */
    public function forgetUser(string $uid): array {
        foreach (['dp_members', 'dp_absence', 'dp_push', 'dp_told'] as $t) {
            $this->deleteWhere($t, ['uid' => $uid]);
        }
        // die Stelle in der festen Reihenfolge bleibt als „jemand war dran“ stehen – sonst zählte der Ersatz und die Reihenfolge verschöbe sich
        $qb = $this->db->getQueryBuilder();
        $qb->update('dp_turns')->set('uid', $qb->createNamedParameter(''))->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))->executeStatement();
        $this->deleteWhere('dp_pairs', ['uid_a' => $uid]);
        $this->deleteWhere('dp_pairs', ['uid_b' => $uid]);
        $this->leaveTeams($uid);
        foreach ($this->all('dp_swaps', ['status' => 'open']) as $r) {
            if ($r['from_uid'] === $uid || $r['to_uid'] === $uid) {
                $this->closeSwap((int)$r['id'], 'void', '');
            }
        }
        $without = fn (array $l) => array_values(array_diff($l, [$uid]));
        foreach ($this->castGroups() as $g) {
            if (in_array($uid, $g['leaders'], true) || in_array($uid, $g['members'], true)) {
                $this->saveGroup($g['id'], ['leaders' => $without($g['leaders']), 'members' => $without($g['members'])] + $g);
            }
        }
        foreach ($this->all('dp_cast') as $r) {
            $u = self::json($r['uids']);
            if (in_array($uid, $u, true)) {
                $rest = $without($u);
                if (!$rest && (int)$r['group_id'] === 0) {
                    $this->deleteWhere('dp_cast', ['id' => (int)$r['id']]);
                } else {
                    $this->update('dp_cast', (int)$r['id'], ['uids' => $rest ? json_encode($rest) : null]);
                }
            }
        }
        $lost = [];
        foreach ($this->services() as $sid => $s) {
            $d = in_array($uid, $s['managers'], true) ? ['managers' => $without($s['managers'])] : [];
            if ($s['sharedOwner'] === $uid) {
                $lost[$sid] = $s['name'];
                $d += ['sharedOwner' => '', 'sharedWith' => []];
            }
            if ($d) {
                $this->saveService($sid, $d);
            }
        }
        return $lost;
    }

    /** Offene Anfragen zu einem Termin schließen (abgesagt oder neu eingeteilt). @param int|null $sid nur zu diesem Dienst */
    public function voidSwaps(int $eventId, string $by, ?int $sid = null): void {
        foreach ($this->all('dp_swaps', ['status' => 'open']) as $r) {
            if (((int)$r['event_id'] === $eventId && ($sid === null || (int)$r['service_id'] === $sid))
                || ((int)($r['other_event_id'] ?? 0) === $eventId && ($sid === null || (int)$r['other_service_id'] === $sid))) {
                $this->closeSwap((int)$r['id'], 'void', $by);
            }
        }
    }

    /** Offene Anfragen zu einem Platz (z. B. wenn ein Verantwortlicher umbesetzt). */
    public function openSwapsForSlot(int $eventId, int $serviceId, int $position): array {
        return array_values(array_filter(
            array_map([$this, 'swapRow'], $this->all('dp_swaps', ['status' => 'open'])),
            fn ($s) => ($s['eventId'] === $eventId && $s['serviceId'] === $serviceId && $s['position'] === $position)
                || ($s['otherEventId'] === $eventId && $s['otherServiceId'] === $serviceId && $s['otherPosition'] === $position),
        ));
    }
}
