<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Aufrück-Regeln je Dienst und erlaubte Plätze je Mitglied. */
class Version000931Date20261109 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $s = $schema->getTable('dp_services');
        if (!$s->hasColumn('rules')) {
            $s->addColumn('rules', Types::TEXT, ['notnull' => false, 'default' => null]);
        }
        $m = $schema->getTable('dp_members');
        if (!$m->hasColumn('positions')) {
            $m->addColumn('positions', Types::STRING, ['notnull' => false, 'default' => null, 'length' => 100]);
        }
        return $schema;
    }
}
