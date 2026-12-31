<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 1.13.0: Herkunft und Grund je Einteilung, Reserveliste je Dienst. */
class Version011300Date20261231 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        // Woher kommt die Einteilung? (siehe OriginService)
        $t = $schema->getTable('dp_assign');
        if (!$t->hasColumn('origin')) {
            $t->addColumn('origin', Types::STRING, ['length' => 16, 'notnull' => false]);
            $t->addColumn('reason', Types::STRING, ['length' => 500, 'notnull' => false]);
            $t->addColumn('set_by', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->addColumn('set_at', Types::BIGINT, ['notnull' => false]);
        }
        // Stelle auf der Reserveliste des Dienstes (leer = keine Reserve)
        $t = $schema->getTable('dp_members');
        if (!$t->hasColumn('reserve')) {
            $t->addColumn('reserve', Types::INTEGER, ['notnull' => false]);
        }
        // abgegebener Dienst: wer von der Reserve wurde schon gefragt? (to_uid = wer gerade gefragt ist)
        $t = $schema->getTable('dp_swaps');
        if (!$t->hasColumn('asked')) {
            $t->addColumn('asked', Types::TEXT, ['notnull' => false]);
        }
        return $schema;
    }
}
