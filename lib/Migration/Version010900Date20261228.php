<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** 1.9.0: Mitglieder „dabei ab/bis“, Musikanten, Programm, Druck je Termin. */
class Version010900Date20261228 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $add = function (string $table, string $col, string $type, array $opt) use ($schema): void {
            $t = $schema->getTable($table);
            if (!$t->hasColumn($col)) {
                $t->addColumn($col, $type, $opt);
            }
        };
        // Person gehört erst ab bzw. nur bis zu diesem Tag zum Dienst (leer = unbegrenzt)
        $add('dp_members', 'date_from', Types::STRING, ['length' => 10, 'notnull' => false]);
        $add('dp_members', 'date_until', Types::STRING, ['length' => 10, 'notnull' => false]);
        // Gruppe steht im Druck in der gemeinsamen Spalte „Musikanten“
        $add('dp_groups', 'musician', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        // die Gruppe hat an diesem Termin ein Programm
        $add('dp_cast', 'program', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        // Druckblatt „Wer dient?“: leer = nach den Druck-Regeln, 1 = immer, 0 = nie
        $add('dp_events', 'print', Types::SMALLINT, ['notnull' => false]);
        return $schema;
    }
}
