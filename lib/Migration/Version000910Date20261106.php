<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Wochendienste:
 * - Dienst mit Einteilung je Woche (eine Person macht alle Termine der Woche): dp_services.period = 'week'
 * - Wochen-Einträge ohne Uhrzeit (Mo–So): dp_series.kind = 'week', dp_events.allweek = 1
 */
class Version000910Date20261106 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_services');
        if (!$t->hasColumn('period')) {
            $t->addColumn('period', Types::STRING, ['length' => 8, 'notnull' => true, 'default' => 'event']);
        }
        $t = $schema->getTable('dp_series');
        if (!$t->hasColumn('kind')) {
            $t->addColumn('kind', Types::STRING, ['length' => 8, 'notnull' => true, 'default' => 'time']);
        }
        $t = $schema->getTable('dp_events');
        if (!$t->hasColumn('allweek')) {
            $t->addColumn('allweek', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        return $schema;
    }
}
