<?php
declare(strict_types=1);

namespace OCA\Dienstplan\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.2.0: Dienstplan-Zugang für Personen ohne Nextcloud-Konto (Benutzername + Passwort, Einladungslink,
 * „Angemeldet bleiben“) und Push-Abos der Geräte.
 */
class Version010200Date20261209 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $p = $schema->getTable('dp_persons');
        if (!$p->hasColumn('login')) {
            $p->addColumn('login', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
        }
        if (!$p->hasColumn('pw_hash')) {
            $p->addColumn('pw_hash', Types::STRING, ['length' => 255, 'notnull' => false, 'default' => null]);
        }
        if (!$p->hasColumn('pw_set')) {
            $p->addColumn('pw_set', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        }
        if (!$p->hasColumn('invite_hash')) {
            $p->addColumn('invite_hash', Types::STRING, ['length' => 64, 'notnull' => false, 'default' => null]);
        }
        if (!$p->hasColumn('invite_until')) {
            $p->addColumn('invite_until', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        }
        if (!$p->hasColumn('login_off')) {
            $p->addColumn('login_off', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        }
        if (!$p->hasColumn('last_login')) {
            $p->addColumn('last_login', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        }
        if (!$p->hasIndex('dp_persons_login')) {
            $p->addUniqueIndex(['login'], 'dp_persons_login');
        }

        if (!$schema->hasTable('dp_logins')) {
            $t = $schema->createTable('dp_logins');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('person_id', Types::BIGINT, ['notnull' => true]);
            $t->addColumn('selector', Types::STRING, ['length' => 32, 'notnull' => true]);
            $t->addColumn('validator', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('expires', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['selector'], 'dp_logins_sel');
            $t->addIndex(['person_id'], 'dp_logins_person');
        }

        if (!$schema->hasTable('dp_push')) {
            $t = $schema->createTable('dp_push');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $t->addColumn('uid', Types::STRING, ['length' => 80, 'notnull' => true]);
            $t->addColumn('endpoint', Types::TEXT, ['notnull' => true]);
            $t->addColumn('ep_hash', Types::STRING, ['length' => 64, 'notnull' => true]);
            $t->addColumn('p256dh', Types::STRING, ['length' => 200, 'notnull' => true]);
            $t->addColumn('auth', Types::STRING, ['length' => 100, 'notnull' => true]);
            $t->addColumn('device', Types::STRING, ['length' => 100, 'notnull' => false, 'default' => null]);
            $t->addColumn('created', Types::BIGINT, ['notnull' => true]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['ep_hash'], 'dp_push_ep');
            $t->addIndex(['uid'], 'dp_push_uid');
        }
        return $schema;
    }
}
