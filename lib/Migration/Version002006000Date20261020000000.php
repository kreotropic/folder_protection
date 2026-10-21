<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Creates folder_protection_guard: one row per time the mass deletion guard stopped
 * a user inside a protected folder (see Service\DeleteGuardService).
 *
 * The per-minute deletion counters live in the distributed cache; only a trip is
 * persisted, because it must outlive a cache flush, be listed and released by an
 * admin, and drive the "restore" action of the user's notification.
 */
class Version002006000Date20261020000000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('folder_protection_guard')) {
            return null;
        }

        $table = $schema->createTable('folder_protection_guard');
        $table->addColumn('id', Types::BIGINT, [
            'autoincrement' => true,
            'notnull' => true,
            'length' => 20,
        ]);
        $table->addColumn('user_id', Types::STRING, [
            'notnull' => true,
            'length' => 64,
        ]);
        // Protected folder in folder_protection.path format ('/files/x', '/__groupfolders/1').
        $table->addColumn('path', Types::STRING, [
            'notnull' => true,
            'length' => 4000,
        ]);
        // The same folder as the user sees it, relative to their files root ('Projects/2026').
        // Trash items record their original location in this form, so the restore action
        // matches on it. Null when it could not be resolved at trip time.
        $table->addColumn('visible_root', Types::STRING, [
            'notnull' => false,
            'length' => 4000,
        ]);
        $table->addColumn('deleted_count', Types::INTEGER, [
            'notnull' => true,
            'default' => 0,
        ]);
        // Name of the item whose deletion tripped the guard, for the notification.
        $table->addColumn('refused_item', Types::STRING, [
            'notnull' => false,
            'length' => 255,
        ]);
        $table->addColumn('window_minutes', Types::INTEGER, [
            'notnull' => true,
            'default' => 0,
        ]);
        $table->addColumn('tripped_at', Types::BIGINT, [
            'notnull' => true,
        ]);
        $table->addColumn('expires_at', Types::BIGINT, [
            'notnull' => true,
        ]);
        // Set when an admin releases the trip, or when the background job closes an
        // expired one. Either way the folder's etags are refreshed at that moment so
        // the user's desktop client picks the delete permission up again.
        $table->addColumn('ended_at', Types::BIGINT, [
            'notnull' => false,
        ]);
        $table->addColumn('ended_by', Types::STRING, [
            'notnull' => false,
            'length' => 64,
        ]);
        $table->addColumn('restored_at', Types::BIGINT, [
            'notnull' => false,
        ]);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id', 'ended_at'], 'fp_guard_user_idx');
        $table->addIndex(['ended_at', 'expires_at'], 'fp_guard_end_idx');

        return $schema;
    }
}
