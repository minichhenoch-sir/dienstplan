<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Personen ohne Nextcloud-Konto (Kennung in den übrigen Tabellen: „ext:<id>“). */
class Version000941Date20261117 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('dp_persons')) {
            $t = $schema->createTable('dp_persons');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => true]);
            $t->addColumn('email', Types::STRING, ['length' => 254, 'notnull' => false]);
            $t->setPrimaryKey(['id']);
        }
        return $schema;
    }
}
