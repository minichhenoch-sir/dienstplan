<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Von Hand gesetzte Einteilungen markieren (bleiben bei neuem Vorschlag auf Wunsch erhalten). */
class Version000920Date20261106 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_assign');
        if (!$t->hasColumn('manual')) {
            $t->addColumn('manual', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        return $schema;
    }
}
