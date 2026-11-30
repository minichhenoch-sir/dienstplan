<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Verknüpfung Termin ↔ Eintrag, der in der Kalender-App im Team- bzw. gemeinsamen Kalender angelegt wurde. */
class Version000942Date20261118 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('dp_links')) {
            $t = $schema->createTable('dp_links');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('cal_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('uri', Types::STRING, ['length' => 255, 'notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 255, 'notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['event_id'], 'dp_links_event');
            $t->addIndex(['cal_id'], 'dp_links_cal');
        }
        return $schema;
    }
}
