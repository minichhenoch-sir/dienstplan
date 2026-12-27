<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 1.7.0: feste Gruppen je Dienst (immer zusammen eingeteilt), Standard-/Sonderveranstaltungen. */
class Version010700Date20261227 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('dp_teams')) {
            $t = $schema->createTable('dp_teams');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => false]);
            $t->addColumn('uids', Types::TEXT, ['notnull' => false]);
            // erster Platz der Aufgabe, für die die Gruppe da ist; 0 = alle Plätze des Dienstes
            $t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['service_id'], 'dp_teams_svc');
        }
        $t = $schema->getTable('dp_series');
        if (!$t->hasColumn('special')) {
            $t->addColumn('special', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        $t = $schema->getTable('dp_events');
        if (!$t->hasColumn('special')) {
            // leer = wie die Reihe; Einzeltermine ohne Angabe sind Sonderveranstaltungen; 2 = nur Hinweiszeile
            $t->addColumn('special', Types::SMALLINT, ['notnull' => false]);
        }
        return $schema;
    }
}
