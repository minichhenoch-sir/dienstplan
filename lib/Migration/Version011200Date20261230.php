<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 1.12.0: „Ganze Woche“ = gleiche Person bei allen Terminen der Woche; feste Reihenfolge merkt sich, wer eigentlich dran war. */
class Version011200Date20261230 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        // dieser Dienst hat in der Woche des Termins überall dieselbe Besetzung
        $t = $schema->getTable('dp_event_svc');
        if (!$t->hasColumn('week')) {
            $t->addColumn('week', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        // Dienste, für die neue Termine der Reihe „ganze Woche“ bekommen
        $t = $schema->getTable('dp_series');
        if (!$t->hasColumn('week_services')) {
            $t->addColumn('week_services', Types::TEXT, ['notnull' => false]);
        }
        // Wer war laut fester Reihenfolge dran? (auch wenn Ersatz eingesprungen ist)
        if (!$schema->hasTable('dp_turns')) {
            $t = $schema->createTable('dp_turns');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['event_id'], 'dp_turns_ev');
        }
        return $schema;
    }
}
