<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Mehrere Nextcloud-Gruppen je Dienst, jede mit eigenen Plätzen (JSON [{gid, positions}]). */
class Version000932Date20261109 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_services');
        if (!$t->hasColumn('groups_json')) {
            $t->addColumn('groups_json', Types::TEXT, ['notnull' => false, 'default' => null]);
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        // bisherige Einzel-Gruppe übernehmen (alle Plätze)
        $qb = $this->db->getQueryBuilder();
        $res = $qb->select('id', 'group_id', 'groups_json')->from('dp_services')->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        foreach ($rows as $r) {
            if (($r['groups_json'] ?? null) !== null || ($r['group_id'] ?? '') === '' || $r['group_id'] === null) {
                continue;
            }
            $u = $this->db->getQueryBuilder();
            $u->update('dp_services')->set('groups_json', $u->createNamedParameter(json_encode([['gid' => $r['group_id'], 'positions' => []]])))
                ->where($u->expr()->eq('id', $u->createNamedParameter((int)$r['id'])));
            $u->executeStatement();
        }
    }
}
