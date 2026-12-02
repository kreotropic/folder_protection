<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Per-user etags for the mass deletion guard (see Service\DeleteGuardService).
 *
 * 2.6.0 refreshed the etags of every folder under a protected folder when the guard
 * tripped and again when the trip ended. In a Team folder the file cache is shared, so
 * every member's desktop client re-read the whole tree. The guard now changes the etags
 * only in the PROPFIND answers to the user who was stopped, and only for the folders
 * listed in folder_protection_guard_dirs.
 */
class Version002006001Date20261202000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$trips = $schema->getTable('folder_protection_guard');
		// 0: trip from 2.6.0 (its tree was re-tagged for everyone), 1: only the recorded
		// folders change for the user, 2: every folder of the protected folder does,
		// because there were more than guard_dirs_max to record.
		if (!$trips->hasColumn('salt_mode')) {
			$trips->addColumn('salt_mode', Types::SMALLINT, [
				'notnull' => true,
				'default' => 0,
			]);
		}
		// Whether ending the trip changed the user's etags (1) or left them as they were
		// (0, occ guard:end --no-touch). Null: ended before 2.6.1 or by hand.
		if (!$trips->hasColumn('end_touch')) {
			$trips->addColumn('end_touch', Types::SMALLINT, [
				'notnull' => false,
			]);
		}

		if (!$schema->hasTable('folder_protection_guard_dirs')) {
			$table = $schema->createTable('folder_protection_guard_dirs');
			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('trip_id', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
			]);
			$table->addColumn('file_id', Types::BIGINT, [
				'notnull' => true,
				'length' => 20,
			]);
			// 1: on the path to a deletion the guard refused (the user's etag changes
			// during the trip), 2: listed to the user during the trip (changes at the end).
			$table->addColumn('kind', Types::SMALLINT, [
				'notnull' => true,
				'default' => 1,
			]);
			$table->addColumn('touched_at', Types::BIGINT, [
				'notnull' => true,
				'default' => 0,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['trip_id', 'file_id'], 'fp_guard_dirs_uniq');
		}

		return $schema;
	}
}
