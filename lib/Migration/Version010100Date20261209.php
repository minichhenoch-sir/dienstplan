<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Handynummer für Personen ohne Konto (SMS-Erinnerungen). */
class Version010100Date20261209 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('dp_persons');
        if (!$t->hasColumn('phone')) {
            $t->addColumn('phone', Types::STRING, ['length' => 32, 'notnull' => false, 'default' => null]);
            return $schema;
        }
        return null;
    }
}
