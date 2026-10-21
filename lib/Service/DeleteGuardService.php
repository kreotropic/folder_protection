<?php
declare(strict_types=1);

namespace OCA\FolderProtection\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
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
 *  - for that user the whole content is advertised without the delete permission and
 *    the folder's etags are refreshed, so the desktop client restores what Explorer
 *    removed instead of retrying the DELETE (it would retry at 25 s, 2 min, 10 min,
 *    then hourly, and succeed as soon as the trip ended);
 *  - the user is notified with a "restore" action (trash items are restored as the
 *    logged-in user, so an admin cannot do it on their behalf), and admins with a
 *    "release" action.
 * A trip ends when an admin releases it or after the configured number of hours.
 *
 * Counters live in the distributed cache (per-minute buckets); without a memory cache
 * nothing is counted and the guard stays inert, which the admin page reports.
 */
class DeleteGuardService {

    public const TABLE = 'folder_protection_guard';

    public const DEFAULT_MAX_ITEMS = 100;
    public const DEFAULT_MAX_MB = 0;
    public const DEFAULT_WINDOW_MINUTES = 10;
    public const DEFAULT_BLOCK_HOURS = 24;

    /** Same ceiling as ProtectionPlugin::TOUCH_SUBTREE_MAX_NODES, but folders only. */
    private const TOUCH_MAX_FOLDERS = 10000;

    private const APP = 'folder_protection';

    private ICache $cache;

    /** @var array<string, list<array{id: int, path: string}>> per-request memo, by user */
    private array $activeTrips = [];

    public function __construct(
        private IDBConnection $db,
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
            'enabled'           => $this->isEnabled(),
            'maxItems'          => $this->appConfig->getValueInt(self::APP, 'guard_max_items', self::DEFAULT_MAX_ITEMS),
            'maxMb'             => $this->appConfig->getValueInt(self::APP, 'guard_max_mb', self::DEFAULT_MAX_MB),
            'windowMinutes'     => $this->appConfig->getValueInt(self::APP, 'guard_window_minutes', self::DEFAULT_WINDOW_MINUTES),
            'blockHours'        => $this->appConfig->getValueInt(self::APP, 'guard_block_hours', self::DEFAULT_BLOCK_HOURS),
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

        $maxBytes  = $settings['maxMb'] * 1024 * 1024;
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
        $base   = 'cnt_' . $this->counterId($userId, $path) . '_';
        $minute = intdiv($this->timeFactory->getTime(), 60);
        $items  = 0;
        $bytes  = 0;
        for ($m = $minute - $windowMinutes + 1; $m <= $minute; $m++) {
            $items += (int)$this->cache->get($base . 'n_' . $m);
            $bytes += (int)$this->cache->get($base . 'b_' . $m);
        }
        return [$items, $bytes];
    }

    private function addToWindow(string $userId, string $path, int $items, int $bytes, int $windowMinutes): void {
        $base   = 'cnt_' . $this->counterId($userId, $path) . '_';
        $minute = intdiv($this->timeFactory->getTime(), 60);
        $ttl    = ($windowMinutes + 1) * 60;
        $this->increment($base . 'n_' . $minute, $items, $ttl);
        if ($bytes > 0) {
            $this->increment($base . 'b_' . $minute, $bytes, $ttl);
        }
    }

    /**
     * Number of cache entries under a folder (files and folders, at any depth). One
     * indexed query (fs_storage_path_prefix), whatever the size of the tree.
     */
    public function countEntriesUnder(int $fileId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('storage', 'path')
            ->from('filecache')
            ->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, \PDO::PARAM_INT)));
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        if (!$row) {
            return 0;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))
            ->from('filecache')
            ->where($qb->expr()->eq('storage', $qb->createNamedParameter((int)$row['storage'], \PDO::PARAM_INT)))
            ->andWhere($qb->expr()->like('path', $qb->createNamedParameter(
                $this->db->escapeLikeParameter((string)$row['path']) . '/%'
            )));
        $result = $qb->executeQuery();
        $count  = (int)($result->fetch()['n'] ?? 0);
        $result->closeCursor();
        return $count;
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
        $base   = 'cnt_' . $this->counterId($userId, $path) . '_';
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

        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)
            ->values([
                'user_id'        => $qb->createNamedParameter($userId),
                'path'           => $qb->createNamedParameter($path),
                'visible_root'   => $qb->createNamedParameter($visibleRoot),
                'deleted_count'  => $qb->createNamedParameter($deletedCount, \PDO::PARAM_INT),
                'refused_item'   => $qb->createNamedParameter(mb_substr($refusedItem, 0, 255)),
                'window_minutes' => $qb->createNamedParameter($settings['windowMinutes'], \PDO::PARAM_INT),
                'tripped_at'     => $qb->createNamedParameter($now, \PDO::PARAM_INT),
                'expires_at'     => $qb->createNamedParameter($now + $settings['blockHours'] * 3600, \PDO::PARAM_INT),
            ]);
        $qb->executeStatement();
        $tripId = $qb->getLastInsertId();

        $this->forgetActiveTrips($userId);
        $this->logger->warning('FolderProtection: mass deletion guard tripped', [
            'app' => self::APP, 'user' => $userId, 'path' => $path, 'deleted' => $deletedCount,
        ]);

        if ($visibleRoot !== null) {
            $this->touchTree($userId, $visibleRoot);
        }
        $this->notifyTrip($tripId, $userId, $visibleRoot ?? basename($path), $deletedCount, $refusedItem, $settings);
    }

    // -------------------------------------------------------------------------
    // Active trips
    // -------------------------------------------------------------------------

    /**
     * @param list<string> $protectedPaths
     */
    public function isTrippedAny(string $userId, array $protectedPaths): bool {
        foreach ($this->getActiveTrips($userId) as $trip) {
            if (in_array($trip['path'], $protectedPaths, true)) {
                return true;
            }
        }
        return false;
    }

    public function hasActiveTrips(string $userId): bool {
        return $this->getActiveTrips($userId) !== [];
    }

    /**
     * Read on every PROPFIND node of the user, hence the per-request memo in front of
     * the distributed cache in front of the database.
     *
     * @return list<array{id: int, path: string}>
     */
    private function getActiveTrips(string $userId): array {
        if (isset($this->activeTrips[$userId])) {
            return $this->activeTrips[$userId];
        }
        $now    = $this->timeFactory->getTime();
        $cached = $this->cache->get('trips_' . md5($userId));
        if (is_array($cached)) {
            $trips = array_values(array_filter($cached, static fn (array $t): bool => $t['expires_at'] > $now));
        } else {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'path', 'expires_at')
                ->from(self::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->isNull('ended_at'))
                ->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($now, \PDO::PARAM_INT)));
            $result = $qb->executeQuery();
            $trips  = [];
            while ($row = $result->fetch()) {
                $trips[] = ['id' => (int)$row['id'], 'path' => (string)$row['path'], 'expires_at' => (int)$row['expires_at']];
            }
            $result->closeCursor();
            $this->cache->set('trips_' . md5($userId), $trips, 60);
        }
        return $this->activeTrips[$userId] = $trips;
    }

    private function forgetActiveTrips(string $userId): void {
        unset($this->activeTrips[$userId]);
        $this->cache->remove('trips_' . md5($userId));
    }

    /**
     * Active trips of every user, for the admin page.
     */
    public function listActiveTrips(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->isNull('ended_at'))
            ->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($this->timeFactory->getTime(), \PDO::PARAM_INT)))
            ->orderBy('tripped_at', 'DESC');
        $result = $qb->executeQuery();
        $trips  = [];
        while ($row = $result->fetch()) {
            $trips[] = $this->formatTrip($row);
        }
        $result->closeCursor();
        return $trips;
    }

    public function getTrip(int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)));
        $result = $qb->executeQuery();
        $row    = $result->fetch();
        $result->closeCursor();
        return $row ? $this->formatTrip($row) : null;
    }

    private function formatTrip(array $row): array {
        $user = $this->userManager->get((string)$row['user_id']);
        return [
            'id'            => (int)$row['id'],
            'userId'        => (string)$row['user_id'],
            'userName'      => $user?->getDisplayName() ?? (string)$row['user_id'],
            'path'          => (string)$row['path'],
            'visibleRoot'   => $row['visible_root'] !== null ? (string)$row['visible_root'] : null,
            'deletedCount'  => (int)$row['deleted_count'],
            'refusedItem'   => (string)($row['refused_item'] ?? ''),
            'windowMinutes' => (int)$row['window_minutes'],
            'trippedAt'     => (int)$row['tripped_at'],
            'expiresAt'     => (int)$row['expires_at'],
            'endedAt'       => $row['ended_at'] !== null ? (int)$row['ended_at'] : null,
            'restoredAt'    => $row['restored_at'] !== null ? (int)$row['restored_at'] : null,
        ];
    }

    // -------------------------------------------------------------------------
    // Ending a trip
    // -------------------------------------------------------------------------

    public function release(int $id, string $releasedBy): bool {
        $trip = $this->getTrip($id);
        if ($trip === null || $trip['endedAt'] !== null) {
            return false;
        }
        $this->end($trip, $releasedBy);
        return true;
    }

    /**
     * Closes the trips whose time ran out. Run by the background job.
     */
    public function endExpiredTrips(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from(self::TABLE)
            ->where($qb->expr()->isNull('ended_at'))
            ->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($this->timeFactory->getTime(), \PDO::PARAM_INT)));
        $result = $qb->executeQuery();
        $rows   = [];
        while ($row = $result->fetch()) {
            $rows[] = $this->formatTrip($row);
        }
        $result->closeCursor();

        foreach ($rows as $trip) {
            $this->end($trip, null);
        }
        return count($rows);
    }

    /**
     * While tripped, the user's client stored the content without the delete
     * permission. Refresh the etags again so it re-reads the permissions; otherwise
     * it would keep restoring what the user deletes until something else changes.
     */
    private function end(array $trip, ?string $endedBy): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('ended_at', $qb->createNamedParameter($this->timeFactory->getTime(), \PDO::PARAM_INT))
            ->set('ended_by', $qb->createNamedParameter($endedBy))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($trip['id'], \PDO::PARAM_INT)));
        $qb->executeStatement();

        // Nothing left to release: drop the admins' notifications.
        $this->notificationManager->markProcessed(
            $this->notificationManager->createNotification()
                ->setApp(self::APP)
                ->setObject('guard_trip', (string)$trip['id'])
                ->setSubject('guard_tripped_admin')
        );

        $this->forgetActiveTrips($trip['userId']);
        $this->resetCounters($trip['userId'], $trip['path'], max($trip['windowMinutes'], $this->getSettings()['windowMinutes']));
        if ($trip['visibleRoot'] !== null && $this->userManager->userExists($trip['userId'])) {
            $this->touchTree($trip['userId'], $trip['visibleRoot']);
        }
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
        $from   = $trip['trippedAt'] - $trip['windowMinutes'] * 60 - 60;
        $to     = $trip['trippedAt'] + 60;
        $prefix = rtrim($trip['visibleRoot'], '/') . '/';

        $restored = 0;
        $failed   = 0;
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

        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('restored_at', $qb->createNamedParameter($this->timeFactory->getTime(), \PDO::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($trip['id'], \PDO::PARAM_INT)));
        $qb->executeStatement();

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

    /**
     * New etags for every folder under $visibleRoot (files keep theirs: the client
     * re-lists a folder whose etag changed and takes the children's permissions from
     * that listing) and for its ancestors, so the change is visible from the sync root.
     */
    private function touchTree(string $userId, string $visibleRoot): void {
        try {
            $node = $this->rootFolder->getUserFolder($userId)->get($visibleRoot);
            if (!$node instanceof Folder) {
                return;
            }
            $storage = $node->getStorage();
            $cache   = $storage->getCache();
            $pending = [$node->getId()];
            $touched = 0;
            while ($pending !== [] && $touched < self::TOUCH_MAX_FOLDERS) {
                $id = array_pop($pending);
                $cache->update($id, ['etag' => md5(uniqid((string)$id, true))]);
                $touched++;
                foreach ($cache->getFolderContentsById($id, FileInfo::MIMETYPE_FOLDER) as $entry) {
                    $pending[] = $entry->getId();
                }
            }
            if ($pending !== []) {
                $this->logger->warning("FolderProtection: guard stopped refreshing etags under '$visibleRoot' at " . self::TOUCH_MAX_FOLDERS . ' folders', ['app' => self::APP]);
            }
            $storage->getPropagator()->propagateChange($node->getInternalPath(), $this->timeFactory->getTime());
        } catch (\Throwable $e) {
            $this->logger->warning("FolderProtection: guard could not refresh etags under '$visibleRoot': " . $e->getMessage(), ['app' => self::APP]);
        }
    }

    private function notifyTrip(int $tripId, string $userId, string $folder, int $deletedCount, string $refusedItem, array $settings): void {
        $params = [
            'folder'  => $folder,
            'count'   => $deletedCount,
            'refused' => $refusedItem,
            'minutes' => $settings['windowMinutes'],
            'hours'   => $settings['blockHours'],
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
