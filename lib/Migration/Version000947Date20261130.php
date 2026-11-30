<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Platzfarben, Vorrang (Dienst und Platz) und Rhythmus.
 * Dienst: pos_colors (Farbe je Platz), pos_prio (Vorrang je Platz), priority (Vorrang des Dienstes),
 * rhythm ('' | target | strict | turnus), rhythm_weeks (Vorgabe „alle N Wochen“).
 * Mitglied: rhythm_weeks (eigene Wochenzahl), rhythm_start (ab Datum), turnus (Stelle in der Reihenfolge).
 */
class Version000947Date20261130 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $s = $schema->getTable('dp_services');
        if (!$s->hasColumn('pos_colors')) {
            $s->addColumn('pos_colors', Types::TEXT, ['notnull' => false, 'default' => null]);
        }
        if (!$s->hasColumn('pos_prio')) {
            $s->addColumn('pos_prio', Types::STRING, ['length' => 100, 'notnull' => false, 'default' => null]);
        }
        if (!$s->hasColumn('priority')) {
            $s->addColumn('priority', Types::SMALLINT, ['notnull' => true, 'default' => 2]);
        }
        if (!$s->hasColumn('rhythm')) {
            $s->addColumn('rhythm', Types::STRING, ['length' => 8, 'notnull' => false, 'default' => null]);
        }
        if (!$s->hasColumn('rhythm_weeks')) {
            $s->addColumn('rhythm_weeks', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        $m = $schema->getTable('dp_members');
        if (!$m->hasColumn('rhythm_weeks')) {
            $m->addColumn('rhythm_weeks', Types::SMALLINT, ['notnull' => false, 'default' => null]);
        }
        if (!$m->hasColumn('rhythm_start')) {
            $m->addColumn('rhythm_start', Types::STRING, ['length' => 10, 'notnull' => false, 'default' => null]);
        }
        if (!$m->hasColumn('turnus')) {
            $m->addColumn('turnus', Types::INTEGER, ['notnull' => false, 'default' => null]);
        }
        return $schema;
    }
}
