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
 * Termine einer Reihe merken sich ihren ursprünglichen Platz in der Reihe (series_ts).
 * Sonst entstand ein verschobener Termin beim nächsten Ergänzen der Reihe doppelt.
 */
class Version000930Date20261109 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_events');
        if (!$t->hasColumn('series_ts')) {
            $t->addColumn('series_ts', Types::BIGINT, ['notnull' => false, 'default' => null]);
        }
        return $schema;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('dp_events')->set('series_ts', 'start_ts')
            ->where($qb->expr()->isNotNull('series_id'))
            ->andWhere($qb->expr()->isNull('series_ts'));
        $qb->executeStatement();
    }
}
