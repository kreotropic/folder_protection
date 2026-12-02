<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Database access of the mass deletion guard (see DeleteGuardService): the trips and the
 * folders whose etag the stopped user's client must see change.
 *
 * Kept apart from the service so that its logic can be unit tested with an in-memory
 * store; the queries themselves are covered by the integration tests.
 */
class GuardStore {

	public const TABLE = 'folder_protection_guard';
	public const DIRS_TABLE = 'folder_protection_guard_dirs';

	/** Folder on the path to a deletion the guard refused. */
	public const KIND_REFUSED = 1;
	/** Folder whose content was listed to the user without the delete permission. */
	public const KIND_LISTED = 2;

	/** Oracle refuses more than 1000 values in an IN (). */
	private const IN_CHUNK = 1000;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	// -------------------------------------------------------------------------
	// Trips
	// -------------------------------------------------------------------------

	/**
	 * @param array{user_id: string, path: string, visible_root: ?string, deleted_count: int, refused_item: string, window_minutes: int, tripped_at: int, expires_at: int, salt_mode: int} $trip
	 */
	public function insertTrip(array $trip): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)
			->values([
				'user_id' => $qb->createNamedParameter($trip['user_id']),
				'path' => $qb->createNamedParameter($trip['path']),
				'visible_root' => $qb->createNamedParameter($trip['visible_root']),
				'deleted_count' => $qb->createNamedParameter($trip['deleted_count'], IQueryBuilder::PARAM_INT),
				'refused_item' => $qb->createNamedParameter($trip['refused_item']),
				'window_minutes' => $qb->createNamedParameter($trip['window_minutes'], IQueryBuilder::PARAM_INT),
				'tripped_at' => $qb->createNamedParameter($trip['tripped_at'], IQueryBuilder::PARAM_INT),
				'expires_at' => $qb->createNamedParameter($trip['expires_at'], IQueryBuilder::PARAM_INT),
				'salt_mode' => $qb->createNamedParameter($trip['salt_mode'], IQueryBuilder::PARAM_INT),
			]);
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	public function getTrip(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row ?: null;
	}

	/**
	 * Trips of every user that still block, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listActiveTrips(int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->isNull('ended_at'))
			->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->orderBy('tripped_at', 'DESC');
		return $this->fetchAll($qb);
	}

	/**
	 * The latest trips, ended or not, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listTrips(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->orderBy('tripped_at', 'DESC')
			->setMaxResults($limit);
		return $this->fetchAll($qb);
	}

	/**
	 * Trips whose time ran out but that were not closed yet.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listExpiredTrips(int $now): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->isNull('ended_at'))
			->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)));
		return $this->fetchAll($qb);
	}

	/**
	 * Trips of one user that still decide what their client sees: not ended (blocking
	 * or waiting for the background job), or ended at or after $endedSince.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function tripsOfUser(string $userId, int $endedSince): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('ended_at'),
				$qb->expr()->gte('ended_at', $qb->createNamedParameter($endedSince, IQueryBuilder::PARAM_INT)),
			))
			->orderBy('id');
		return $this->fetchAll($qb);
	}

	public function endTrip(int $id, int $endedAt, ?string $endedBy, int $endTouch): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('ended_at', $qb->createNamedParameter($endedAt, IQueryBuilder::PARAM_INT))
			->set('ended_by', $qb->createNamedParameter($endedBy))
			->set('end_touch', $qb->createNamedParameter($endTouch, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function setEndTouch(int $id, int $endTouch): void {
		$this->setInt($id, 'end_touch', $endTouch);
	}

	public function setSaltMode(int $id, int $saltMode): void {
		$this->setInt($id, 'salt_mode', $saltMode);
	}

	public function markRestored(int $id, int $restoredAt): void {
		$this->setInt($id, 'restored_at', $restoredAt);
	}

	private function setInt(int $id, string $column, int $value): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	// -------------------------------------------------------------------------
	// Folders of a trip
	// -------------------------------------------------------------------------

	/**
	 * Records folders for a trip. A refused deletion marks its whole chain as refused
	 * at $touchedAt, also the folders already recorded (that is what makes the client
	 * walk down to the new one, like an etag propagation). A listed folder is only
	 * added, never changes an existing row.
	 *
	 * @param list<int> $fileIds
	 * @return int number of folders that were not recorded yet
	 */
	public function addDirs(int $tripId, array $fileIds, int $kind, int $touchedAt): int {
		$added = 0;
		foreach ($fileIds as $fileId) {
			$added += $this->db->insertIgnoreConflict(self::DIRS_TABLE, [
				'trip_id' => $tripId,
				'file_id' => $fileId,
				'kind' => $kind,
				'touched_at' => $kind === self::KIND_REFUSED ? $touchedAt : 0,
			]);
		}
		if ($kind !== self::KIND_REFUSED) {
			return $added;
		}
		foreach (array_chunk($fileIds, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::DIRS_TABLE)
				->set('kind', $qb->createNamedParameter(self::KIND_REFUSED, IQueryBuilder::PARAM_INT))
				->set('touched_at', $qb->createNamedParameter($touchedAt, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('trip_id', $qb->createNamedParameter($tripId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
		return $added;
	}

	/**
	 * @param list<int> $tripIds
	 * @return array<int, int> number of folders by trip id
	 */
	public function countDirs(array $tripIds): array {
		$counts = [];
		foreach (array_chunk($tripIds, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('trip_id')
				->selectAlias($qb->func()->count('*'), 'n')
				->from(self::DIRS_TABLE)
				->where($qb->expr()->in('trip_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->groupBy('trip_id');
			foreach ($this->fetchAll($qb) as $row) {
				$counts[(int)$row['trip_id']] = (int)$row['n'];
			}
		}
		return $counts;
	}

	/**
	 * @param list<int> $tripIds
	 * @return list<array{trip_id: int, file_id: int, kind: int, touched_at: int}>
	 */
	public function dirsOfTrips(array $tripIds): array {
		$dirs = [];
		foreach (array_chunk($tripIds, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('trip_id', 'file_id', 'kind', 'touched_at')
				->from(self::DIRS_TABLE)
				->where($qb->expr()->in('trip_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->fetchAll($qb) as $row) {
				$dirs[] = [
					'trip_id' => (int)$row['trip_id'],
					'file_id' => (int)$row['file_id'],
					'kind' => (int)$row['kind'],
					'touched_at' => (int)$row['touched_at'],
				];
			}
		}
		return $dirs;
	}

	/**
	 * Forgets the folders of the trips that ended before $endedBefore.
	 *
	 * @return list<string> users whose etags change back because of it
	 */
	public function purgeDirs(int $endedBefore): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'user_id')
			->from(self::TABLE)
			->where($qb->expr()->isNotNull('ended_at'))
			->andWhere($qb->expr()->lt('ended_at', $qb->createNamedParameter($endedBefore, IQueryBuilder::PARAM_INT)));
		$trips = $this->fetchAll($qb);
		if ($trips === []) {
			return [];
		}

		$users = [];
		foreach (array_chunk($trips, self::IN_CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete(self::DIRS_TABLE)
				->where($qb->expr()->in('trip_id', $qb->createNamedParameter(
					array_map(static fn (array $t): int => (int)$t['id'], $chunk),
					IQueryBuilder::PARAM_INT_ARRAY
				)));
			if ($qb->executeStatement() > 0) {
				foreach ($chunk as $trip) {
					$users[(string)$trip['user_id']] = true;
				}
			}
		}
		return array_keys($users);
	}

	// -------------------------------------------------------------------------
	// File cache
	// -------------------------------------------------------------------------

	/**
	 * Number of cache entries under a folder (files and folders, at any depth). One
	 * indexed query (fs_storage_path_prefix), whatever the size of the tree.
	 */
	public function countEntriesUnder(int $fileId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('storage', 'path')
			->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if (!$row) {
			return 0;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from('filecache')
			->where($qb->expr()->eq('storage', $qb->createNamedParameter((int)$row['storage'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->like('path', $qb->createNamedParameter(
				$this->db->escapeLikeParameter((string)$row['path']) . '/%'
			)));
		$result = $qb->executeQuery();
		$count = (int)($result->fetch()['n'] ?? 0);
		$result->closeCursor();
		return $count;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function fetchAll(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $row;
		}
		$result->closeCursor();
		return $rows;
	}
}
