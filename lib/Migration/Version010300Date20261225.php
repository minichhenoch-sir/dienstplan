<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.3.0: gelöschte Reihen-Termine merken (sonst entstehen sie neu), „Wer dient?“ (Gruppen mit Dirigenten),
 * und was die Personen zuletzt über ihre Dienste erfahren haben (Benachrichtigen auf Knopfdruck).
 */
class Version010300Date20261225 extends SimpleMigrationStep {
    private bool $fillTold = false;

    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_events');
        if (!$t->hasColumn('removed')) {
            $t->addColumn('removed', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        if (!$schema->hasTable('dp_told')) {
            $this->fillTold = true;
            $t = $schema->createTable('dp_told');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('position', Types::INTEGER, ['notnull' => true]);
            $t->addColumn('start_ts', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('end_ts', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('allweek', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('title', Types::STRING, ['length' => 255, 'notnull' => false]);
            $t->addColumn('label', Types::STRING, ['length' => 255, 'notnull' => false]);
            $t->addColumn('gone', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['event_id'], 'dp_told_event');
            $t->addIndex(['uid'], 'dp_told_uid');
        }
        if (!$schema->hasTable('dp_groups')) {
            $t = $schema->createTable('dp_groups');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => true]);
            $t->addColumn('color', Types::STRING, ['length' => 7, 'notnull' => false]);
            $t->addColumn('leaders', Types::TEXT, ['notnull' => false]);
            $t->addColumn('members', Types::TEXT, ['notnull' => false]);
            $t->addColumn('gid', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->addColumn('free_members', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('sort', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
        }
        if (!$schema->hasTable('dp_cast')) {
            $t = $schema->createTable('dp_cast');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            // 0 = einzelne Personen (stehen dann in uids)
            $t->addColumn('group_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            // Dirigenten an diesem Termin; leer = alle Dirigenten der Gruppe
            $t->addColumn('uids', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['event_id'], 'dp_cast_event');
        }
        return $schema;
    }

    /** Beim Update gilt der bisherige freigegebene Plan als bekannt – sonst bekämen alle eine Nachricht. */
    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        if (!$this->fillTold) {
            return;
        }
        $svc = [];
        $res = $this->db->getQueryBuilder()->select('*')->from('dp_services')->executeQuery();
        while ($r = $res->fetch()) {
            $pos = json_decode((string)$r['positions'], true) ?: [$r['name']];
            $svc[(int)$r['id']] = [$r['name'], array_values($pos)];
        }
        $res->closeCursor();
        $qb = $this->db->getQueryBuilder();
        $rows = $qb->select('a.uid', 'a.event_id', 'a.service_id', 'a.position', 'e.start_ts', 'e.end_ts', 'e.allweek', 'e.title')
            ->from('dp_assign', 'a')
            ->innerJoin('a', 'dp_events', 'e', $qb->expr()->eq('a.event_id', 'e.id'))
            ->innerJoin('a', 'dp_event_svc', 's', $qb->expr()->andX($qb->expr()->eq('a.event_id', 's.event_id'), $qb->expr()->eq('a.service_id', 's.service_id')))
            ->where($qb->expr()->eq('s.published', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('e.cancelled', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gte('e.end_ts', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->executeQuery()->fetchAll();
        foreach ($rows as $r) {
            [$name, $pos] = $svc[(int)$r['service_id']] ?? ['Dienst', []];
            $p = $pos[(int)$r['position'] - 1] ?? ('Platz ' . $r['position']);
            $label = count($pos) === 1 && mb_strtolower($p) === mb_strtolower($name) ? $name : $name . ' · ' . $p;
            $ins = $this->db->getQueryBuilder();
            $ins->insert('dp_told');
            foreach (['uid' => $r['uid'], 'title' => mb_substr((string)$r['title'], 0, 200), 'label' => mb_substr($label, 0, 200)] as $c => $v) {
                $ins->setValue($c, $ins->createNamedParameter($v));
            }
            foreach (['event_id', 'service_id', 'position', 'start_ts', 'end_ts', 'allweek'] as $c) {
                $ins->setValue($c, $ins->createNamedParameter((int)$r[$c], IQueryBuilder::PARAM_INT));
            }
            $ins->executeStatement();
        }
    }
}
