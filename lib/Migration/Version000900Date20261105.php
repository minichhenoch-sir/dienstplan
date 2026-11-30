<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Grundschema der App „Dienstplan“ (beliebige Dienste/Teams). */
class Version000900Date20261105 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $id = fn ($t) => $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);

        if (!$schema->hasTable('dp_services')) {
            $t = $schema->createTable('dp_services');
            $id($t);
            $t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => true]);
            $t->addColumn('color', Types::STRING, ['length' => 7, 'notnull' => false]);
            $t->addColumn('positions', Types::TEXT, ['notnull' => false]);
            $t->addColumn('group_id', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->addColumn('managers', Types::TEXT, ['notnull' => false]);
            $t->addColumn('newbie_rule', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('min_gap_days', Types::SMALLINT, ['notnull' => true, 'default' => 6]);
            $t->addColumn('sort', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('shared_owner', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->addColumn('shared_with', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
        }
        if (!$schema->hasTable('dp_members')) {
            $t = $schema->createTable('dp_members');
            $id($t);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('experienced', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('manual', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['service_id', 'uid'], 'dp_members_su');
        }
        if (!$schema->hasTable('dp_pairs')) {
            $t = $schema->createTable('dp_pairs');
            $id($t);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('uid_a', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('uid_b', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->setPrimaryKey(['id']);
        }
        if (!$schema->hasTable('dp_series')) {
            $t = $schema->createTable('dp_series');
            $id($t);
            $t->addColumn('title', Types::STRING, ['length' => 200, 'notnull' => true]);
            $t->addColumn('weekday', Types::SMALLINT, ['notnull' => true]);
            $t->addColumn('start_time', Types::STRING, ['length' => 5, 'notnull' => true]);
            $t->addColumn('end_time', Types::STRING, ['length' => 5, 'notnull' => true]);
            $t->addColumn('interval_weeks', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('nth', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('valid_from', Types::STRING, ['length' => 10, 'notnull' => true]);
            $t->addColumn('valid_until', Types::STRING, ['length' => 10, 'notnull' => false]);
            $t->addColumn('color', Types::STRING, ['length' => 7, 'notnull' => false]);
            $t->addColumn('services', Types::STRING, ['length' => 500, 'notnull' => false]);
            $t->setPrimaryKey(['id']);
        }
        if (!$schema->hasTable('dp_events')) {
            $t = $schema->createTable('dp_events');
            $id($t);
            $t->addColumn('series_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('title', Types::STRING, ['length' => 200, 'notnull' => true]);
            $t->addColumn('start_ts', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('end_ts', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('cancelled', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('note', Types::STRING, ['length' => 500, 'notnull' => false]);
            $t->addColumn('color', Types::STRING, ['length' => 7, 'notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['start_ts'], 'dp_events_start');
            $t->addIndex(['series_id', 'start_ts'], 'dp_events_series');
        }
        if (!$schema->hasTable('dp_event_svc')) {
            // welche Dienste ein Termin braucht – und ob dieser Teil schon freigegeben ist
            $t = $schema->createTable('dp_event_svc');
            $id($t);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('published', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['event_id', 'service_id'], 'dp_evsvc_es');
            $t->addIndex(['service_id'], 'dp_evsvc_s');
        }
        if (!$schema->hasTable('dp_assign')) {
            $t = $schema->createTable('dp_assign');
            $id($t);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('position', Types::SMALLINT, ['notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['event_id', 'service_id', 'position'], 'dp_assign_slot');
            $t->addIndex(['uid'], 'dp_assign_uid');
        }
        if (!$schema->hasTable('dp_absence')) {
            $t = $schema->createTable('dp_absence');
            $id($t);
            $t->addColumn('uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('from_date', Types::STRING, ['length' => 10, 'notnull' => true]);
            $t->addColumn('to_date', Types::STRING, ['length' => 10, 'notnull' => false]);
            $t->addColumn('weekdays', Types::STRING, ['length' => 20, 'notnull' => true, 'default' => '']);
            $t->addColumn('interval_weeks', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('time_from', Types::STRING, ['length' => 5, 'notnull' => false]);
            $t->addColumn('time_to', Types::STRING, ['length' => 5, 'notnull' => false]);
            $t->addColumn('note', Types::STRING, ['length' => 200, 'notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['uid'], 'dp_absence_uid');
        }
        if (!$schema->hasTable('dp_swaps')) {
            $t = $schema->createTable('dp_swaps');
            $id($t);
            $t->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('service_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('position', Types::SMALLINT, ['notnull' => true]);
            $t->addColumn('from_uid', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('to_uid', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->addColumn('other_event_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('other_service_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('other_position', Types::SMALLINT, ['notnull' => false]);
            $t->addColumn('kind', Types::STRING, ['length' => 10, 'notnull' => true]);
            $t->addColumn('status', Types::STRING, ['length' => 10, 'notnull' => true, 'default' => 'open']);
            $t->addColumn('note', Types::STRING, ['length' => 200, 'notnull' => false]);
            $t->addColumn('created', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('decided', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('decided_by', Types::STRING, ['length' => 64, 'notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['status'], 'dp_swaps_status');
            $t->addIndex(['event_id'], 'dp_swaps_event');
        }
        if (!$schema->hasTable('dp_sent')) {
            $t = $schema->createTable('dp_sent');
            $t->addColumn('skey', Types::STRING, ['length' => 120, 'notnull' => true]);
            $t->addColumn('sent', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['skey']);
        }
        return $schema;
    }
}
