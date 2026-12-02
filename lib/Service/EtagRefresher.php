<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Service;

use OCP\Files\FileInfo;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use Psr\Log\LoggerInterface;

/**
 * Makes desktop clients re-read a folder after the server refused to delete, move or
 * create it.
 *
 * Such a refusal means the client's journal says the folder may be deleted (it was
 * synced before the folder was protected). Once the client re-reads the folder's parent
 * it gets the folder without the delete permission and restores it, with everything in
 * it (client 3.4.4 and later). It re-reads the parent only if the parent's etag changed,
 * and walks down to it only if every folder above changed too. So: a new etag for the
 * folder itself and its parents, nothing below, and never a modification time.
 *
 * These etags are in the file cache, which a Team folder shares with all its members:
 * every member's client re-reads those few folders. That is why nothing here is
 * recursive unless the admin turns on the safety net for older clients
 * (subtree_touch_max_nodes), and why a folder is refreshed at most once in a while.
 */
class EtagRefresher {

	/** App config key: entries below the folder to re-tag for clients before 3.4.4 (0 = off). */
	public const CONFIG_SUBTREE_MAX = 'subtree_touch_max_nodes';

	private const DEDUPE_SECONDS = 600;
	private const APP = 'folder_protection';

	private ICache $cache;

	public function __construct(
		ICacheFactory $cacheFactory,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('folder_protection_etags');
	}

	/**
	 * @param bool $subtree also re-tag what is below the folder when the safety net is on
	 * @return int number of cache entries that got a new etag
	 */
	public function refreshAfterRefusal(FileInfo $info, bool $subtree = false): int {
		$storage = $info->getStorage();
		$internalPath = $info->getInternalPath();

		// Many clients (or one client's retries) may hit the same refusal: once is enough.
		$key = 'refresh_' . md5($storage->getId() . "\0" . $internalPath);
		if ($this->cache instanceof IMemcache && !$this->cache->add($key, 1, self::DEDUPE_SECONDS)) {
			return 0;
		}

		$touched = 0;
		$isFolder = $info->getType() === FileInfo::TYPE_FOLDER;
		// A file's etag also comes back with GET: changing it makes every client download
		// it again. A folder's only matters for listing.
		if ($isFolder && $info->getId() !== null) {
			$storage->getCache()->update($info->getId(), ['etag' => uniqid()]);
			$touched++;
		}
		// Time 0: the propagator sets mtime = GREATEST(mtime, time), so only the etags of
		// the parents change. At the storage root there is nothing above in this storage;
		// the root's own new etag already changes the etag of the folder it is mounted in.
		if ($internalPath !== '') {
			$storage->getPropagator()->propagateChange($internalPath, 0);
			$touched += substr_count($internalPath, '/') + 1;
		}

		if ($subtree && $isFolder && $info->getId() !== null) {
			$touched += $this->refreshSubtree($info);
		}

		$this->logger->debug("FolderProtection: refreshed the etags of $touched folders above and at '$internalPath' after a refusal", ['app' => self::APP]);
		return $touched;
	}

	/**
	 * Safety net for desktop clients before 3.4.4, which restore a folder that may not be
	 * deleted but not what is inside it: a new etag (never a modification time) for the
	 * entries below, files included, which every client of every user of the storage
	 * downloads again. Off unless the admin sets subtree_touch_max_nodes, and bounded by it.
	 */
	private function refreshSubtree(FileInfo $info): int {
		$max = $this->appConfig->getValueInt(self::APP, self::CONFIG_SUBTREE_MAX, 0);
		if ($max <= 0) {
			return 0;
		}
		$cache = $info->getStorage()->getCache();
		$pending = [$info->getId()];
		$touched = 0;
		$capped = false;
		while ($pending !== [] && !$capped) {
			foreach ($cache->getFolderContentsById(array_shift($pending)) as $entry) {
				if ($touched >= $max) {
					$capped = true;
					break;
				}
				$cache->update($entry->getId(), ['etag' => uniqid()]);
				$touched++;
				if ($entry->getMimeType() === FileInfo::MIMETYPE_FOLDER) {
					$pending[] = $entry->getId();
				}
			}
		}
		$this->logger->warning("FolderProtection: re-tagged $touched entries below '{$info->getInternalPath()}' for older desktop clients"
			. ($capped ? " and stopped at the limit of $max (subtree_touch_max_nodes)" : ''), ['app' => self::APP]);
		return $touched;
	}
}
