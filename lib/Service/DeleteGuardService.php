<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IGroupManager;
use OCP\IMemcache;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Mass deletion guard.
 *
 * Content inside a protected folder can be deleted, by design: these are working
 * folders. That leaves one gap. When a protected folder is deleted in Windows
 * Explorer without the Recycle Bin (Shift+Delete, or a folder too large for it),
 * Explorer removes the files one by one, the desktop client syncs half way and sends
 * a DELETE per file, all of them legitimate on their own. Only the folder itself
 * survives. The server never sees a request for the folder, so it cannot tell this
 * apart from someone deleting files by hand, except by the volume.
 *
 * So the guard counts, per user and per protected folder, the DELETEs of items inside
 * it (and their size). Past the configured limit it "trips":
 *  - further deletions there by that user are refused (403);
 *  - for that user the whole content is advertised without the delete permission, and
 *    the folders on the path to each refused deletion get a new etag in that user's
 *    PROPFIND answers only (see etagSaltFor()), so their desktop client re-reads them
 *    and restores what Explorer removed instead of retrying the DELETE (it would retry
 *    at 25 s, 2 min, 10 min, then hourly, and succeed as soon as the trip ended);
 *  - the user is notified with a "restore" action (trash items are restored as the
 *    logged-in user, so an admin cannot do it on their behalf), and admins with a
 *    "release" action.
 * A trip ends when an admin releases it or after the configured number of hours.
 *
 * Counters live in the distributed cache (per-minute buckets); without a memory cache
 * nothing is counted and the guard stays inert, which the admin page reports.
 */
class DeleteGuardService {

	public const DEFAULT_MAX_ITEMS = 100;
	public const DEFAULT_MAX_MB = 0;
	public const DEFAULT_WINDOW_MINUTES = 10;
	public const DEFAULT_BLOCK_HOURS = 24;

	/** Folders recorded per trip before it covers the whole protected folder (app config guard_dirs_max). */
	public const DEFAULT_DIRS_MAX = 5000;
	/** How long the folders of an ended trip keep their per-user etag. */
	public const SALT_RETENTION_DAYS = 30;

	/** Trip from 2.6.0, which re-tagged the protected tree for everyone. */
	public const SALT_LEGACY = 0;
	/** Only the recorded folders change for the stopped user. */
	public const SALT_SELECTIVE = 1;
	/** Every folder of the protected folder changes for the stopped user. */
	public const SALT_WHOLE = 2;

	private const REFUSED_DEDUPE_SECONDS = 30;
	private const LISTED_DEDUPE_SECONDS = 600;

	private const APP = 'folder_protection';

	private ICache $cache;

	/** @var array<string, array{trips: list<array{id: int, path: string, expires_at: int, ended_at: ?int, end_touch: ?int, salt_mode: int}>, dirs: array<int, array<int, array{0: int, 1: int}>>}> per-request memo, by user */
	private array $states = [];

	public function __construct(
		private GuardStore $store,
		private ICacheFactory $cacheFactory,
		private IAppConfig $appConfig,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IRootFolder $rootFolder,
		private INotificationManager $notificationManager,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('folder_protection_guard');
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(self::APP, 'guard_enabled', true);
	}

	/**
	 * @return array{enabled: bool, maxItems: int, maxMb: int, windowMinutes: int, blockHours: int, countingAvailable: bool}
	 */
	public function getSettings(): array {
		return [
			'enabled' => $this->isEnabled(),
			'maxItems' => $this->appConfig->getValueInt(self::APP, 'guard_max_items', self::DEFAULT_MAX_ITEMS),
			'maxMb' => $this->appConfig->getValueInt(self::APP, 'guard_max_mb', self::DEFAULT_MAX_MB),
			'windowMinutes' => $this->appConfig->getValueInt(self::APP, 'guard_window_minutes', self::DEFAULT_WINDOW_MINUTES),
			'blockHours' => $this->appConfig->getValueInt(self::APP, 'guard_block_hours', self::DEFAULT_BLOCK_HOURS),
			'countingAvailable' => $this->cacheFactory->isAvailable(),
		];
	}

	/**
	 * maxItems or maxMb may be 0 to switch that limit off, but not both.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function saveSettings(bool $enabled, int $maxItems, int $maxMb, int $windowMinutes, int $blockHours): void {
		if ($maxItems < 0 || $maxItems > 1000000 || $maxMb < 0 || $maxMb > 100000000) {
			throw new \InvalidArgumentException('Limits out of range');
		}
		if ($enabled && $maxItems === 0 && $maxMb === 0) {
			throw new \InvalidArgumentException('Set at least one limit');
		}
		if ($windowMinutes < 1 || $windowMinutes > 1440 || $blockHours < 1 || $blockHours > 720) {
			throw new \InvalidArgumentException('Window or duration out of range');
		}
		$this->appConfig->setValueBool(self::APP, 'guard_enabled', $enabled);
		$this->appConfig->setValueInt(self::APP, 'guard_max_items', $maxItems);
		$this->appConfig->setValueInt(self::APP, 'guard_max_mb', $maxMb);
		$this->appConfig->setValueInt(self::APP, 'guard_window_minutes', $windowMinutes);
		$this->appConfig->setValueInt(self::APP, 'guard_block_hours', $blockHours);
	}

	public function getCurrentUserId(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	// -------------------------------------------------------------------------
	// Counting and tripping
	// -------------------------------------------------------------------------

	/**
	 * Called for every DELETE of an item strictly inside a protected folder.
	 *
	 * A folder counts with everything in it: the desktop client deletes a folder that
	 * went to the Recycle Bin with a single DELETE, so counting it as one item would
	 * let a whole subtree through. A deletion that would take the totals over a limit
	 * is refused before anything is deleted, with one exception: a single file may
	 * cross the size limit (when the window was still under it), otherwise a file
	 * larger than the limit could never be deleted.
	 *
	 * @param list<string> $protectedAncestors protected folders containing the item, nearest first
	 * @param int $items 1 for a file, 1 + everything inside for a folder
	 * @param int $bytes size about to be deleted, 0 if unknown
	 * @param string $itemName name of the item, for the notification when it is refused
	 * @param callable(): ?string $resolveVisibleRoot the nearest protected folder as the user sees it
	 * @return bool true when the deletion may go ahead
	 */
	public function registerDelete(string $userId, array $protectedAncestors, int $items, int $bytes, bool $isFile, string $itemName, callable $resolveVisibleRoot): bool {
		if ($protectedAncestors === [] || !$this->isEnabled()) {
			return true;
		}
		if ($this->isTrippedAny($userId, $protectedAncestors)) {
			return false;
		}

		$settings = $this->getSettings();
		$path = $protectedAncestors[0];
		[$previousItems, $previousBytes] = $this->windowTotals($userId, $path, $settings['windowMinutes']);

		$maxBytes = $settings['maxMb'] * 1024 * 1024;
		$overItems = $settings['maxItems'] > 0 && $previousItems + $items > $settings['maxItems'];
		$overBytes = $maxBytes > 0 && ($isFile
			? $previousBytes >= $maxBytes
			: $previousBytes + $bytes > $maxBytes);
		if (!$overItems && !$overBytes) {
			$this->addToWindow($userId, $path, $items, $bytes, $settings['windowMinutes']);
			return true;
		}

		// Several DELETEs arrive in parallel from the desktop client: let only one of
		// them create the trip.
		$lockKey = 'trip_lock_' . $this->counterId($userId, $path);
		if ($this->cache instanceof IMemcache && !$this->cache->add($lockKey, 1, 60)) {
			return false;
		}

		$this->trip($userId, $path, $resolveVisibleRoot(), $previousItems, $itemName, $settings);
		return false;
	}

	/**
	 * What was deleted in the window, from the per-minute buckets.
	 *
	 * @return array{0: int, 1: int} items, bytes
	 */
	private function windowTotals(string $userId, string $path, int $windowMinutes): array {
		$base = 'cnt_' . $this->counterId($userId, $path) . '_';
		$minute = intdiv($this->timeFactory->getTime(), 60);
		$items = 0;
		$bytes = 0;
		for ($m = $minute - $windowMinutes + 1; $m <= $minute; $m++) {
			$items += (int)$this->cache->get($base . 'n_' . $m);
			$bytes += (int)$this->cache->get($base . 'b_' . $m);
		}
		return [$items, $bytes];
	}

	private function addToWindow(string $userId, string $path, int $items, int $bytes, int $windowMinutes): void {
		$base = 'cnt_' . $this->counterId($userId, $path) . '_';
		$minute = intdiv($this->timeFactory->getTime(), 60);
		$ttl = ($windowMinutes + 1) * 60;
		$this->increment($base . 'n_' . $minute, $items, $ttl);
		if ($bytes > 0) {
			$this->increment($base . 'b_' . $minute, $bytes, $ttl);
		}
	}

	/**
	 * Number of cache entries under a folder (files and folders, at any depth).
	 */
	public function countEntriesUnder(int $fileId): int {
		return $this->store->countEntriesUnder($fileId);
	}

	private function increment(string $key, int $step, int $ttl): void {
		if ($this->cache instanceof IMemcache) {
			// add() sets the TTL once; inc() keeps it (Redis INCRBY, apcu_inc).
			$this->cache->add($key, 0, $ttl);
			$this->cache->inc($key, $step);
			return;
		}
		$this->cache->set($key, (int)$this->cache->get($key) + $step, $ttl);
	}

	private function resetCounters(string $userId, string $path, int $windowMinutes): void {
		$base = 'cnt_' . $this->counterId($userId, $path) . '_';
		$minute = intdiv($this->timeFactory->getTime(), 60);
		for ($m = $minute - $windowMinutes; $m <= $minute; $m++) {
			$this->cache->remove($base . 'n_' . $m);
			$this->cache->remove($base . 'b_' . $m);
		}
		$this->cache->remove('trip_lock_' . $this->counterId($userId, $path));
	}

	private function counterId(string $userId, string $path): string {
		return md5($userId . "\0" . $path);
	}

	private function trip(string $userId, string $path, ?string $visibleRoot, int $deletedCount, string $refusedItem, array $settings): void {
		$now = $this->timeFactory->getTime();
		$tripId = $this->store->insertTrip([
			'user_id' => $userId,
			'path' => $path,
			'visible_root' => $visibleRoot,
			'deleted_count' => $deletedCount,
			'refused_item' => mb_substr($refusedItem, 0, 255),
			'window_minutes' => $settings['windowMinutes'],
			'tripped_at' => $now,
			'expires_at' => $now + $settings['blockHours'] * 3600,
			'salt_mode' => self::SALT_SELECTIVE,
		]);

		$this->forgetState($userId);
		$this->logger->warning('FolderProtection: mass deletion guard tripped', [
			'app' => self::APP, 'user' => $userId, 'path' => $path, 'deleted' => $deletedCount,
		]);

		// No etag is refreshed here: the caller records the refused deletion's folders
		// (recordRefused()), and only this user's client sees their etags change.
		$this->notifyTrip($tripId, $userId, $visibleRoot ?? basename($path), $deletedCount, $refusedItem, $settings);
	}

	// -------------------------------------------------------------------------
	// Active trips and the user's etags
	// -------------------------------------------------------------------------

	/**
	 * @param list<string> $protectedPaths
	 */
	public function isTrippedAny(string $userId, array $protectedPaths): bool {
		return $this->tripsCovering($userId, $protectedPaths) !== [];
	}

	public function hasActiveTrips(string $userId): bool {
		return $this->activeTrips($userId) !== [];
	}

	/**
	 * Ids of the user's active trips on any of $protectedPaths.
	 *
	 * @param list<string> $protectedPaths
	 * @return list<int>
	 */
	public function tripsCovering(string $userId, array $protectedPaths): array {
		$ids = [];
		foreach ($this->activeTrips($userId) as $trip) {
			if (in_array($trip['path'], $protectedPaths, true)) {
				$ids[] = $trip['id'];
			}
		}
		return $ids;
	}

	/**
	 * When the last of these active trips ends by itself, or null when none is active.
	 *
	 * @param list<int> $tripIds
	 */
	public function pausedUntil(string $userId, array $tripIds): ?int {
		$until = null;
		foreach ($this->activeTrips($userId) as $trip) {
			if (in_array($trip['id'], $tripIds, true)) {
				$until = max($until ?? 0, $trip['expires_at']);
			}
		}
		return $until;
	}

	/**
	 * Whether any folder's etag may differ for this user. One cache read per request
	 * for everybody else, as before 2.6.1.
	 */
	public function hasEtagSalts(string $userId): bool {
		return $this->getState($userId)['trips'] !== [];
	}

	/**
	 * What to mix into the etag of a folder in the PROPFIND answers to this user, or null
	 * to leave it alone.
	 *
	 * The desktop client only re-reads a folder whose etag changed, and takes the delete
	 * permission of its content from that listing. Changing the etag in the file cache
	 * would make every client of every user of a Team folder re-read it (2.6.0 did that
	 * for whole trees, twice per trip). The trip is about one user, so only their answers
	 * change: during the trip, the folders on the path to a refused deletion (their client
	 * learns that the content may not be deleted and restores it); at the end, those and
	 * the folders that were listed to them during the trip (their client gets the delete
	 * permission back). Only folders: a file's etag also comes back with GET, and a
	 * different one there would make the client download it again and again.
	 *
	 * @param callable(): list<string> $protectedPathsOfNode the protected folders containing the node, itself included
	 */
	public function etagSaltFor(string $userId, int $fileId, callable $protectedPathsOfNode): ?string {
		$state = $this->getState($userId);
		$protectedPaths = null;
		$inside = static function (string $tripPath) use (&$protectedPaths, $protectedPathsOfNode): bool {
			$protectedPaths ??= $protectedPathsOfNode();
			return in_array($tripPath, $protectedPaths, true);
		};

		$parts = [];
		foreach ($state['trips'] as $trip) {
			$salt = $this->saltOf($trip, $state['dirs'][$fileId][$trip['id']] ?? null, static fn (): bool => $inside($trip['path']));
			if ($salt !== null) {
				$parts[] = $salt;
			}
		}
		return $parts === [] ? null : implode(';', $parts);
	}

	/**
	 * @param array{id: int, path: string, expires_at: int, ended_at: ?int, end_touch: ?int, salt_mode: int} $trip
	 * @param array{0: int, 1: int}|null $dir kind and touched_at when the folder is recorded for the trip
	 * @param callable(): bool $insideTrip whether the folder is the protected folder or inside it
	 */
	private function saltOf(array $trip, ?array $dir, callable $insideTrip): ?string {
		$id = $trip['id'];
		$wholeFolder = $trip['salt_mode'] === self::SALT_WHOLE;
		if ($trip['ended_at'] !== null && $trip['end_touch'] === 1) {
			$coversAll = $wholeFolder || $trip['salt_mode'] === self::SALT_LEGACY;
			return ($dir !== null || ($coversAll && $insideTrip())) ? "fp$id:e{$trip['ended_at']}" : null;
		}
		// Active, or ended without changing anything (--no-touch, or ended before 2.6.1
		// or by hand): keep what the user saw during the trip.
		if ($wholeFolder) {
			return ($dir !== null || $insideTrip()) ? "fp$id:all" : null;
		}
		return ($dir !== null && $dir[0] === GuardStore::KIND_REFUSED) ? "fp$id:{$dir[1]}" : null;
	}

	/**
	 * Records the folders of a deletion the guard refused: the refused item when it is a
	 * folder, its parent and every folder above up to the user's root. The user's client
	 * then re-reads exactly that path, sees the content without the delete permission and
	 * restores what was deleted locally.
	 *
	 * @param list<string> $protectedAncestors protected folders containing the item, nearest first
	 * @param list<int> $chain file ids of those folders
	 */
	public function recordRefused(string $userId, array $protectedAncestors, array $chain): void {
		if ($chain === []) {
			return;
		}
		$trip = $this->findActiveTrip($userId, $protectedAncestors);
		if ($trip === null) {
			// A parallel DELETE may have created the trip after this request read them.
			$this->forgetState($userId);
			$trip = $this->findActiveTrip($userId, $protectedAncestors);
		}
		// Without a trip yet, the client's next attempt at this DELETE comes back here.
		if ($trip === null || $trip['salt_mode'] === self::SALT_WHOLE) {
			return;
		}
		// The client sends many DELETEs from the same folder at once: one record is enough.
		$dedupe = 'refused_' . $trip['id'] . '_' . md5(implode(',', $chain));
		if ($this->cache instanceof IMemcache && !$this->cache->add($dedupe, 1, self::REFUSED_DEDUPE_SECONDS)) {
			return;
		}
		if (!$this->hasRoomFor($trip, $userId, count($chain))) {
			return;
		}
		$this->store->addDirs($trip['id'], $chain, GuardStore::KIND_REFUSED, $this->timeFactory->getTime());
		$this->forgetState($userId);
	}

	/**
	 * Records a folder (with the folders above it) whose content was listed to the user
	 * without the delete permission because of a trip. Their client stored that, so it
	 * must re-read the folder when the trip ends. Does not change anything until then.
	 *
	 * @param list<int> $tripIds
	 * @param list<int> $chain file ids, the listed folder first
	 */
	public function recordListed(string $userId, array $tripIds, array $chain): void {
		if ($chain === []) {
			return;
		}
		$state = $this->getState($userId);
		foreach ($state['trips'] as $trip) {
			if (!in_array($trip['id'], $tripIds, true) || $trip['ended_at'] !== null || $trip['salt_mode'] === self::SALT_WHOLE) {
				continue;
			}
			if (isset($state['dirs'][$chain[0]][$trip['id']])) {
				continue;
			}
			$dedupe = 'listed_' . $trip['id'] . '_' . $chain[0];
			if ($this->cache instanceof IMemcache && !$this->cache->add($dedupe, 1, self::LISTED_DEDUPE_SECONDS)) {
				continue;
			}
			if ($this->hasRoomFor($trip, $userId, count($chain))) {
				$this->store->addDirs($trip['id'], $chain, GuardStore::KIND_LISTED, 0);
			}
		}
	}

	/**
	 * Past guard_dirs_max folders the trip stops recording and covers every folder of
	 * the protected folder instead, still for this user only: their client re-reads it
	 * all once, which beats a table without bounds.
	 */
	private function hasRoomFor(array $trip, string $userId, int $adding): bool {
		$max = $this->appConfig->getValueInt(self::APP, 'guard_dirs_max', self::DEFAULT_DIRS_MAX);
		$recorded = $this->store->countDirs([$trip['id']])[$trip['id']] ?? 0;
		if ($recorded + $adding <= $max) {
			return true;
		}
		$this->store->setSaltMode($trip['id'], self::SALT_WHOLE);
		$this->forgetState($userId);
		$this->logger->warning("FolderProtection: guard trip {$trip['id']} would record more than $max folders ($recorded recorded, $adding more); the client of '$userId' re-reads the whole protected folder '{$trip['path']}' instead", ['app' => self::APP]);
		return false;
	}

	/**
	 * @param list<string> $protectedPaths
	 * @return array{id: int, path: string, expires_at: int, ended_at: ?int, end_touch: ?int, salt_mode: int}|null
	 */
	private function findActiveTrip(string $userId, array $protectedPaths): ?array {
		foreach ($this->activeTrips($userId) as $trip) {
			if (in_array($trip['path'], $protectedPaths, true)) {
				return $trip;
			}
		}
		return null;
	}

	/**
	 * @return list<array{id: int, path: string, expires_at: int, ended_at: ?int, end_touch: ?int, salt_mode: int}>
	 */
	private function activeTrips(string $userId): array {
		$now = $this->timeFactory->getTime();
		return array_values(array_filter(
			$this->getState($userId)['trips'],
			static fn (array $t): bool => $t['ended_at'] === null && $t['expires_at'] > $now,
		));
	}

	/**
	 * The user's trips that still decide what they see (active, waiting for the job, or
	 * ended less than SALT_RETENTION_DAYS ago) and their recorded folders. Read for every
	 * PROPFIND node of the user, hence the per-request memo in front of the distributed
	 * cache in front of the database.
	 *
	 * @return array{trips: list<array{id: int, path: string, expires_at: int, ended_at: ?int, end_touch: ?int, salt_mode: int}>, dirs: array<int, array<int, array{0: int, 1: int}>>}
	 */
	private function getState(string $userId): array {
		if (isset($this->states[$userId])) {
			return $this->states[$userId];
		}
		$cached = $this->cache->get('state_' . md5($userId));
		if (is_array($cached) && isset($cached['trips'], $cached['dirs'])) {
			return $this->states[$userId] = $cached;
		}

		$trips = [];
		$since = $this->timeFactory->getTime() - self::SALT_RETENTION_DAYS * 86400;
		foreach ($this->store->tripsOfUser($userId, $since) as $row) {
			$trips[] = [
				'id' => (int)$row['id'],
				'path' => (string)$row['path'],
				'expires_at' => (int)$row['expires_at'],
				'ended_at' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
				'end_touch' => isset($row['end_touch']) ? (int)$row['end_touch'] : null,
				'salt_mode' => (int)($row['salt_mode'] ?? self::SALT_LEGACY),
			];
		}
		$dirs = [];
		if ($trips !== []) {
			foreach ($this->store->dirsOfTrips(array_column($trips, 'id')) as $dir) {
				$dirs[$dir['file_id']][$dir['trip_id']] = [$dir['kind'], $dir['touched_at']];
			}
		}
		$state = ['trips' => $trips, 'dirs' => $dirs];
		$this->cache->set('state_' . md5($userId), $state, 60);
		return $this->states[$userId] = $state;
	}

	private function forgetState(string $userId): void {
		unset($this->states[$userId]);
		$this->cache->remove('state_' . md5($userId));
	}

	/**
	 * Active trips of every user, for the admin page.
	 */
	public function listActiveTrips(): array {
		return array_map(fn (array $row): array => $this->formatTrip($row), $this->store->listActiveTrips($this->timeFactory->getTime()));
	}

	/**
	 * Trips for occ folder-protection:guard:list, with the number of recorded folders.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function listTrips(bool $all): array {
		$rows = $all ? $this->store->listTrips(100) : $this->store->listActiveTrips($this->timeFactory->getTime());
		$trips = array_map(fn (array $row): array => $this->formatTrip($row), $rows);
		$counts = $trips === [] ? [] : $this->store->countDirs(array_column($trips, 'id'));
		foreach ($trips as &$trip) {
			$trip['folders'] = $counts[$trip['id']] ?? 0;
		}
		return $trips;
	}

	public function getTrip(int $id): ?array {
		$row = $this->store->getTrip($id);
		return $row !== null ? $this->formatTrip($row) : null;
	}

	private function formatTrip(array $row): array {
		$user = $this->userManager->get((string)$row['user_id']);
		return [
			'id' => (int)$row['id'],
			'userId' => (string)$row['user_id'],
			'userName' => $user?->getDisplayName() ?? (string)$row['user_id'],
			'path' => (string)$row['path'],
			'visibleRoot' => $row['visible_root'] !== null ? (string)$row['visible_root'] : null,
			'deletedCount' => (int)$row['deleted_count'],
			'refusedItem' => (string)($row['refused_item'] ?? ''),
			'windowMinutes' => (int)$row['window_minutes'],
			'trippedAt' => (int)$row['tripped_at'],
			'expiresAt' => (int)$row['expires_at'],
			'endedAt' => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
			'endedBy' => isset($row['ended_by']) ? (string)$row['ended_by'] : null,
			'restoredAt' => $row['restored_at'] !== null ? (int)$row['restored_at'] : null,
			'saltMode' => (int)($row['salt_mode'] ?? self::SALT_LEGACY),
			'endTouch' => isset($row['end_touch']) ? (int)$row['end_touch'] : null,
		];
	}

	// -------------------------------------------------------------------------
	// Ending a trip
	// -------------------------------------------------------------------------

	/**
	 * @param bool $touch false leaves every etag the user sees as it is (occ guard:end --no-touch)
	 */
	public function release(int $id, string $releasedBy, bool $touch = true): bool {
		$trip = $this->getTrip($id);
		if ($trip === null || $trip['endedAt'] !== null) {
			return false;
		}
		$this->end($trip, $releasedBy, $touch);
		return true;
	}

	/**
	 * For a trip that already ended (by the background job, by hand in the database, or
	 * with --no-touch): clears the admins' notifications, which an end in the database
	 * leaves behind, and, unless $touch is false, gives the user's client the end-of-trip
	 * etags if it never got them.
	 *
	 * @return bool whether the user's etags change
	 */
	public function finishEnded(array $trip, bool $touch): bool {
		$this->dismissAdminNotifications($trip['id']);
		if (!$touch || $trip['endTouch'] === 1) {
			return false;
		}
		$this->store->setEndTouch($trip['id'], 1);
		$this->prepareEndSalt($trip);
		$this->forgetState($trip['userId']);
		return true;
	}

	/**
	 * Closes the trips whose time ran out and forgets the folders of the trips that
	 * ended long ago. Run by the background job.
	 */
	public function endExpiredTrips(): int {
		$rows = $this->store->listExpiredTrips($this->timeFactory->getTime());
		foreach ($rows as $row) {
			$this->end($this->formatTrip($row), null, true);
		}

		$before = $this->timeFactory->getTime() - self::SALT_RETENTION_DAYS * 86400;
		foreach ($this->store->purgeDirs($before) as $userId) {
			$this->forgetState($userId);
		}
		return count($rows);
	}

	/**
	 * While tripped, the user's client stored the content it re-read without the delete
	 * permission. With $touch the recorded folders get a new etag for this user, so the
	 * client re-reads them and gets the permission back; otherwise it would keep
	 * restoring what the user deletes there until something else changes. Nothing is
	 * written to the file cache, so nobody else's client re-reads anything.
	 */
	private function end(array $trip, ?string $endedBy, bool $touch): void {
		$this->store->endTrip($trip['id'], $this->timeFactory->getTime(), $endedBy, $touch ? 1 : 0);

		// Nothing left to release: drop the admins' notifications.
		$this->dismissAdminNotifications($trip['id']);

		$this->resetCounters($trip['userId'], $trip['path'], max($trip['windowMinutes'], $this->getSettings()['windowMinutes']));
		if ($touch) {
			$this->prepareEndSalt($trip);
		}
		$this->forgetState($trip['userId']);
	}

	/**
	 * A trip that covers the whole protected folder (2.6.0 trips, and trips that had too
	 * many folders to record) needs the path from the user's root down to that folder
	 * recorded too, or their client would not walk down to it.
	 */
	private function prepareEndSalt(array $trip): void {
		$wholeFolder = in_array($trip['saltMode'], [self::SALT_LEGACY, self::SALT_WHOLE], true);
		if ($wholeFolder && $trip['visibleRoot'] !== null && $this->userManager->userExists($trip['userId'])) {
			try {
				$node = $this->rootFolder->getUserFolder($trip['userId'])->get($trip['visibleRoot']);
				$chain = [];
				for ($depth = 0; $depth < 100; $depth++) {
					$chain[] = $node->getId();
					if ($node->getPath() === '/' . $trip['userId'] . '/files') {
						break;
					}
					$node = $node->getParent();
				}
				$this->store->addDirs($trip['id'], $chain, GuardStore::KIND_LISTED, 0);
			} catch (\Throwable $e) {
				$this->logger->warning("FolderProtection: guard trip {$trip['id']} could not find '{$trip['visibleRoot']}' for '{$trip['userId']}': " . $e->getMessage(), ['app' => self::APP]);
			}
		}
		$recorded = $this->store->countDirs([$trip['id']])[$trip['id']] ?? 0;
		$this->logger->info($wholeFolder
			? "FolderProtection: guard trip {$trip['id']} ended; the client of '{$trip['userId']}' re-reads the whole protected folder '{$trip['path']}' once"
			: "FolderProtection: guard trip {$trip['id']} ended; the client of '{$trip['userId']}' re-reads $recorded folders", ['app' => self::APP]);
	}

	private function dismissAdminNotifications(int $tripId): void {
		$this->notificationManager->markProcessed(
			$this->notificationManager->createNotification()
				->setApp(self::APP)
				->setObject('guard_trip', (string)$tripId)
				->setSubject('guard_tripped_admin')
		);
	}

	// -------------------------------------------------------------------------
	// Restore
	// -------------------------------------------------------------------------

	/**
	 * Restores what the user deleted from the folder in the window that led to the
	 * trip. Must run as that user: Trashbin::restore() works on the logged-in user.
	 *
	 * @return array{restored: int, failed: int}
	 * @throws \RuntimeException when the trash bin is unavailable or the folder unknown
	 */
	public function restore(array $trip): array {
		$managerClass = 'OCA\\Files_Trashbin\\Trash\\ITrashManager';
		if (!interface_exists($managerClass) || $trip['visibleRoot'] === null) {
			throw new \RuntimeException('Trash bin not available');
		}
		$user = $this->userManager->get($trip['userId']);
		if ($user === null) {
			throw new \RuntimeException('User not found');
		}
		/** @var \OCA\Files_Trashbin\Trash\ITrashManager $trashManager */
		$trashManager = \OCP\Server::get($managerClass);

		// The counted deletions happened in the window before the trip; a minute of
		// slack each side for the clock of parallel requests.
		$from = $trip['trippedAt'] - $trip['windowMinutes'] * 60 - 60;
		$to = $trip['trippedAt'] + 60;
		$prefix = rtrim($trip['visibleRoot'], '/') . '/';

		$restored = 0;
		$failed = 0;
		foreach ($trashManager->listTrashRoot($user) as $item) {
			$deletedBy = $item->getDeletedBy();
			if ($deletedBy !== null && $deletedBy->getUID() !== $trip['userId']) {
				continue;
			}
			if ($item->getDeletedTime() < $from || $item->getDeletedTime() > $to) {
				continue;
			}
			if (!str_starts_with(ltrim($item->getOriginalLocation(), '/'), $prefix)) {
				continue;
			}
			try {
				$trashManager->restoreItem($item);
				$restored++;
			} catch (\Throwable $e) {
				$failed++;
				$this->logger->warning('FolderProtection: could not restore ' . $item->getOriginalLocation() . ': ' . $e->getMessage(), ['app' => self::APP]);
			}
		}

		$this->store->markRestored($trip['id'], $this->timeFactory->getTime());

		$this->notificationManager->markProcessed(
			$this->notificationManager->createNotification()
				->setApp(self::APP)
				->setUser($trip['userId'])
				->setObject('guard_trip', (string)$trip['id'])
				->setSubject('guard_tripped')
		);

		return ['restored' => $restored, 'failed' => $failed];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function notifyTrip(int $tripId, string $userId, string $folder, int $deletedCount, string $refusedItem, array $settings): void {
		$params = [
			'folder' => $folder,
			'count' => $deletedCount,
			'refused' => $refusedItem,
			'minutes' => $settings['windowMinutes'],
			'hours' => $settings['blockHours'],
		];
		// Two separate notifications, because they end at different moments: the
		// user's "restore" stays useful after the trip ends (the items are still in the
		// trash), the admins' "release" does not. An admin who trips gets both.
		try {
			$notification = $this->newTripNotification($tripId, 'guard_tripped', $params)
				->setUser($userId)
				->setLink($this->urlGenerator->linkToRouteAbsolute('files.view.index', ['dir' => '/' . ltrim($folder, '/')]));
			// Nothing went to the trash when the very first deletion was refused.
			if ($deletedCount > 0) {
				$notification->addAction($notification->createAction()
					->setLabel('restore')
					->setLink($this->urlGenerator->linkToOCSRouteAbsolute('folder_protection.guardApi.restore', ['id' => $tripId]), 'POST')
					->setPrimary(true));
			}
			$this->notificationManager->notify($notification);

			$user = $this->userManager->get($userId);
			foreach ($this->groupManager->get('admin')?->getUsers() ?? [] as $admin) {
				$adminNotification = $this->newTripNotification($tripId, 'guard_tripped_admin', $params + [
					'user' => $user?->getDisplayName() ?? $userId,
				])
					->setUser($admin->getUID())
					->setLink($this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'folder_protection']));
				$adminNotification->addAction($this->releaseAction($adminNotification, $tripId));
				$this->notificationManager->notify($adminNotification);
			}
		} catch (\Throwable $e) {
			$this->logger->error('FolderProtection: guard notification failed: ' . $e->getMessage(), ['app' => self::APP]);
		}
	}

	private function newTripNotification(int $tripId, string $subject, array $params): \OCP\Notification\INotification {
		return $this->notificationManager->createNotification()
			->setApp(self::APP)
			->setDateTime(new \DateTime('@' . $this->timeFactory->getTime()))
			->setObject('guard_trip', (string)$tripId)
			->setSubject($subject, $params);
	}

	private function releaseAction(\OCP\Notification\INotification $notification, int $tripId): \OCP\Notification\IAction {
		return $notification->createAction()
			->setLabel('release')
			->setLink($this->urlGenerator->linkToOCSRouteAbsolute('folder_protection.guardApi.release', ['id' => $tripId]), 'POST');
	}
}
