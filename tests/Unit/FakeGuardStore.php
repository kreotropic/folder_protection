<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\FolderProtection\Service\GuardStore;
use OCP\IDBConnection;

/**
 * GuardStore in memory, so that DeleteGuardService's logic can be tested without a
 * database. The real queries are covered by the integration tests.
 */
class FakeGuardStore extends GuardStore {

	/** @var array<int, array<string, mixed>> */
	public array $trips = [];
	/** @var array<int, array<int, array{kind: int, touched_at: int}>> trip id => file id => row */
	public array $dirs = [];
	/** Number of addDirs() calls, to check deduplication. */
	public int $addDirsCalls = 0;
	private int $nextId = 1;

	public function __construct(IDBConnection $db) {
		parent::__construct($db);
	}

	public function insertTrip(array $trip): int {
		$id = $this->nextId++;
		$this->trips[$id] = $trip + [
			'id' => $id,
			'ended_at' => null,
			'ended_by' => null,
			'restored_at' => null,
			'end_touch' => null,
		];
		return $id;
	}

	public function getTrip(int $id): ?array {
		return $this->trips[$id] ?? null;
	}

	public function listActiveTrips(int $now): array {
		return array_values(array_filter($this->trips, static fn (array $t): bool => $t['ended_at'] === null && $t['expires_at'] > $now));
	}

	public function listTrips(int $limit): array {
		return array_slice(array_reverse(array_values($this->trips)), 0, $limit);
	}

	public function listExpiredTrips(int $now): array {
		return array_values(array_filter($this->trips, static fn (array $t): bool => $t['ended_at'] === null && $t['expires_at'] <= $now));
	}

	public function tripsOfUser(string $userId, int $endedSince): array {
		return array_values(array_filter($this->trips, static fn (array $t): bool => $t['user_id'] === $userId
			&& ($t['ended_at'] === null || $t['ended_at'] >= $endedSince)));
	}

	public function endTrip(int $id, int $endedAt, ?string $endedBy, int $endTouch): void {
		$this->trips[$id]['ended_at'] = $endedAt;
		$this->trips[$id]['ended_by'] = $endedBy;
		$this->trips[$id]['end_touch'] = $endTouch;
	}

	public function setEndTouch(int $id, int $endTouch): void {
		$this->trips[$id]['end_touch'] = $endTouch;
	}

	public function setSaltMode(int $id, int $saltMode): void {
		$this->trips[$id]['salt_mode'] = $saltMode;
	}

	public function markRestored(int $id, int $restoredAt): void {
		$this->trips[$id]['restored_at'] = $restoredAt;
	}

	public function addDirs(int $tripId, array $fileIds, int $kind, int $touchedAt): int {
		$this->addDirsCalls++;
		$added = 0;
		foreach ($fileIds as $fileId) {
			if (!isset($this->dirs[$tripId][$fileId])) {
				$this->dirs[$tripId][$fileId] = ['kind' => $kind, 'touched_at' => $kind === self::KIND_REFUSED ? $touchedAt : 0];
				$added++;
			} elseif ($kind === self::KIND_REFUSED) {
				$this->dirs[$tripId][$fileId] = ['kind' => $kind, 'touched_at' => $touchedAt];
			}
		}
		return $added;
	}

	public function countDirs(array $tripIds): array {
		$counts = [];
		foreach ($tripIds as $tripId) {
			if (isset($this->dirs[$tripId])) {
				$counts[$tripId] = count($this->dirs[$tripId]);
			}
		}
		return $counts;
	}

	public function dirsOfTrips(array $tripIds): array {
		$rows = [];
		foreach ($tripIds as $tripId) {
			foreach ($this->dirs[$tripId] ?? [] as $fileId => $dir) {
				$rows[] = ['trip_id' => $tripId, 'file_id' => $fileId, 'kind' => $dir['kind'], 'touched_at' => $dir['touched_at']];
			}
		}
		return $rows;
	}

	public function purgeDirs(int $endedBefore): array {
		$users = [];
		foreach ($this->trips as $id => $trip) {
			if ($trip['ended_at'] !== null && $trip['ended_at'] < $endedBefore && isset($this->dirs[$id])) {
				unset($this->dirs[$id]);
				$users[$trip['user_id']] = true;
			}
		}
		return array_keys($users);
	}

	public function countEntriesUnder(int $fileId): int {
		return 0;
	}
}
