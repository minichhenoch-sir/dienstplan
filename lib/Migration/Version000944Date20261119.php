<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Dienst-Einstellung „Plätze fest“: Plätze werden nicht untereinander getauscht. */
class Version000944Date20261119 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_services');
        if (!$t->hasColumn('fixed_pos')) {
            $t->addColumn('fixed_pos', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        return $schema;
    }
}
