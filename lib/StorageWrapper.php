<?php

namespace OCA\FolderProtection;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\FolderProtection\DAV\FolderLocked;
use OCA\FolderProtection\Service\NotificationService;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class StorageWrapper extends Wrapper {

	private ProtectionChecker $protectionChecker;
	private NotificationService $notificationService;
	/** @var string|null Mount point do storage (ex: '/ncadmin/') — usado para reconstruir o path DAV */
	private ?string $mountPoint;
	private ?IL10N $l10n = null;
	private ?LoggerInterface $logger = null;
	/** @var int|false|null Team folder id, false until resolved (see groupFolderId()) */
	private int|false|null $groupFolderId = false;

	public function __construct($parameters) {
		parent::__construct($parameters);
		$this->protectionChecker = $parameters['protectionChecker'];
		$this->notificationService = $parameters['notificationService'];
		$this->mountPoint = $parameters['mountPoint'] ?? null;
	}

	/**
	 * Translated error message. Resolved lazily: the wrapper is built for every storage
	 * on every request, and most of them never refuse anything.
	 */
	private function t(string $text): string {
		$this->l10n ??= \OCP\Server::get(IFactory::class)->get('folder_protection');
		return $this->l10n->t($text);
	}

	/** Resolved lazily, like the translations. */
	private function logger(): LoggerInterface {
		return $this->logger ??= \OCP\Server::get(LoggerInterface::class);
	}

	/**
	 * Reconstructs the full user-relative path from the storage-internal path.
	 *
	 * For home storage ($mountPoint = '/ncadmin/'), the internal path is already
	 * in the correct format: 'files/folder' → '/files/folder' in the DB.
	 *
	 * For external storage ($mountPoint = '/ncadmin/files/ext/'), the internal path
	 * is relative to the external storage root ('subfolder'), so we must prepend the
	 * mount-point suffix ('files/ext') → 'files/ext/subfolder' → '/files/ext/subfolder'.
	 */
	private function buildCheckPath(string $internalPath): string {
		if ($this->mountPoint === null) {
			return $internalPath;
		}
		// Strip the username (first path component) from the mount point:
		//   /ncadmin/           → ''         (home storage — internal path already correct)
		//   /ncadmin/files/ext  → /files/ext (external — prepend to internal path)
		$mountSuffix = preg_replace('#^/[^/]+#', '', rtrim($this->mountPoint, '/'));

		if ($mountSuffix === '') {
			return $internalPath;
		}

		$suffix = ltrim($mountSuffix, '/');
		$inner = ltrim($internalPath, '/');

		// Storage root (empty or '.') maps to the mount point path itself.
		// Protection of the mount point is handled by the parent (home) storage wrapper
		// via the full path (e.g. 'files/exttest'). Returning '' here means isProtected('/')
		// which is never protected, so getPermissions/isDeletable/etc. stay unrestricted
		// and operations on the storage contents remain free.
		if ($inner === '' || $inner === '.') {
			return '';
		}

		return $suffix . '/' . $inner;
	}

	/**
	 * files_trashbin "deletes" an item on the home storage by moving it to
	 * files_trashbin/files/<name>.d<timestamp> on that same storage. Such a move is a
	 * delete, not a move out of the protected scope, so it must follow the delete rules.
	 *
	 * Blocking it is not harmless: when the trash move throws, Trashbin::move2trash()
	 * falls back to unlink/rmdir on the original, so the item is deleted PERMANENTLY
	 * (and for folders the client still gets a 403). Only the home storage has this
	 * layout; for an external mount buildCheckPath() prefixes the mount point, so a
	 * folder literally named files_trashbin there never matches.
	 */
	private function isTrashTarget(string $target): bool {
		return str_starts_with(ltrim($this->buildCheckPath($target), '/'), 'files_trashbin/');
	}

	/**
	 * Same verdict as unlink()/rmdir() plus beforeUnbind: an item may be deleted unless
	 * it is itself protected or contains a protected folder.
	 */
	private function isDeletableByPolicy(string $checkPath): bool {
		return !$this->protectionChecker->isProtected($checkPath)
			&& !$this->protectionChecker->hasProtectedDescendant($checkPath);
	}

	private function sendProtectionNotification(string $path, string $action): void {
		$this->notificationService->notifyBlocked($path, $action);
	}

	// Explicitly implement trash-control methods to avoid __call forwarding
	// these to Local (which has no such methods) and crashing with a TypeError.
	// We propagate down the chain via try-catch so intermediate Wrapper layers
	// (which forward via __call) are traversed, but the error is silently
	// swallowed when the bottom of the chain (Local) doesn't implement them.
	public function disableTrash(): void {
		try {
			$this->storage->disableTrash();
		} catch (\Throwable $e) {
			// Local storage has no trash concept — ignore silently.
		}
	}

	public function enableTrash(): void {
		try {
			$this->storage->enableTrash();
		} catch (\Throwable $e) {
			// Local storage has no trash concept — ignore silently.
		}
	}

	public function isDeletable($path): bool {
		if ($this->protectionChecker->isProtected($this->buildCheckPath($path))) {
			return false;
		}
		return $this->storage->isDeletable($path);
	}

	public function isUpdatable($path): bool {
		// Protected folders are writable (content can be modified inside them).
		// Protection only prevents the folder itself from being deleted or moved,
		// which is enforced by the explicit checks in rename/unlink/rmdir and the DAV plugins.
		return $this->storage->isUpdatable($path);
	}

	public function copy($source, $target): bool {
		$this->assertCopyAllowed($this->protectionPaths($source), $this->protectionPaths($target));
		return $this->storage->copy($source, $target);
	}

	/**
	 * The paths a protection of $internalPath on this storage may be stored under: the
	 * mount-point form ('files/team/sub') with its bare variant ('team/sub'), and for a
	 * Team folder the id form ('__groupfolders/2/sub') the admin page stores. Mirrors
	 * GroupFolderStorageTrait::getNodePathCandidates() for the DAV plugins.
	 *
	 * @return list<string>
	 */
	public function protectionPaths(string $internalPath): array {
		$paths = [];
		$checkPath = ltrim($this->buildCheckPath($internalPath), '/');
		if ($checkPath !== '' && $checkPath !== '.') {
			$paths[] = $checkPath;
			if (str_starts_with($checkPath, 'files/')) {
				$paths[] = substr($checkPath, strlen('files/'));
			}
		}
		$folderId = $this->groupFolderId();
		if ($folderId !== null) {
			$inner = trim($internalPath, '/');
			$paths[] = '__groupfolders/' . $folderId . (($inner === '' || $inner === '.') ? '' : '/' . $inner);
		}
		return $paths;
	}

	/** Team folder id of this storage, or null when it is not a Team folder. */
	private function groupFolderId(): ?int {
		if ($this->groupFolderId === false) {
			$this->groupFolderId = null;
			$curr = $this->storage;
			for ($depth = 0; $curr !== null && $depth < 20; $depth++) {
				if (method_exists($curr, 'getFolderId')) {
					$this->groupFolderId = (int)$curr->getFolderId();
					break;
				}
				$curr = $curr instanceof Wrapper ? $curr->getWrapperStorage() : null;
			}
		}
		return $this->groupFolderId;
	}

	/**
	 * Protection paths of an item on another storage. A cross-storage copy or move only
	 * reaches the target's wrapper, so the source paths come from the source storage's own
	 * wrapper when it has one; otherwise the internal path is checked as it is.
	 *
	 * @return list<string>
	 */
	private function sourceProtectionPaths(\OCP\Files\Storage\IStorage $sourceStorage, string $sourceInternalPath): array {
		$curr = $sourceStorage;
		for ($depth = 0; $curr !== null && $depth < 20; $depth++) {
			if ($curr instanceof self) {
				return $curr->protectionPaths($sourceInternalPath);
			}
			$curr = $curr instanceof Wrapper ? $curr->getWrapperStorage() : null;
		}
		$path = trim($sourceInternalPath, '/');
		if ($path === '' || $path === '.') {
			return [];
		}
		return str_starts_with($path, 'files/') ? [$path, substr($path, strlen('files/'))] : [$path];
	}

	/** @param list<string> $paths */
	private function anyInScope(array $paths): bool {
		foreach ($paths as $path) {
			if ($this->protectionChecker->isProtectedOrParentProtected($path)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Same rule as ProtectionPlugin::beforeCopy(). A copy takes nothing away from the
	 * protected folder, so its content (files, and folders with no protected folder
	 * inside) may be copied anywhere. Refused: copying a protected folder itself, or a
	 * folder that contains one, unless both source and target are inside protected
	 * folders.
	 *
	 * @param list<string> $sourcePaths
	 * @param list<string> $targetPaths
	 * @throws FolderLocked
	 */
	private function assertCopyAllowed(array $sourcePaths, array $targetPaths): void {
		[$direct, $withChild, $inside] = $this->classify($sourcePaths);
		if ($direct === null && $withChild === null) {
			return;
		}
		if ($direct === null && $inside && $this->anyInScope($targetPaths)) {
			return;
		}
		$this->sendProtectionNotification($direct ?? $withChild, 'copy');
		throw new FolderLocked($direct !== null
			? $this->t('This folder is protected and cannot be copied.')
			: $this->t('This folder contains protected folders and cannot be copied.'));
	}

	/**
	 * Moving out of a protected folder takes the item away from it, like deleting it,
	 * and is limited the same way: by the mass deletion guard, which counts every MOVE
	 * whose source is inside a protected folder (ProtectionPlugin::beforeUnbind()). So the
	 * content (files, and folders with no protected folder inside) may be moved anywhere.
	 * Refused unless the target is inside a protected folder too: moving a protected
	 * folder itself, or a folder inside one that contains a protected folder.
	 *
	 * @param list<string> $sourcePaths
	 * @param list<string> $targetPaths
	 * @throws FolderLocked
	 */
	private function assertMoveAllowed(array $sourcePaths, array $targetPaths, string $source, string $target): void {
		[$direct, $withChild, $inside] = $this->classify($sourcePaths);
		$guarded = $direct ?? ($inside ? $withChild : null);
		if ($guarded !== null && !$this->anyInScope($targetPaths)) {
			$this->logger()->warning("FolderProtection: blocked rename/move out of protected folder: $source → $target");
			$this->sendProtectionNotification($guarded, 'move');
			throw new FolderLocked($direct !== null
				? $this->t('This folder is protected and cannot be moved.')
				: $this->t('This folder contains protected folders and cannot be moved.'));
		}
		foreach ($targetPaths as $path) {
			if ($this->protectionChecker->isProtected($path)) {
				$this->logger()->warning("FolderProtection: blocked rename to protected path: $target");
				throw new FolderLocked($this->t('Cannot move to a protected folder path.'));
			}
		}
	}

	/**
	 * Where an item stands: the first of its paths that is protected itself, the first
	 * that contains a protected folder, and whether it is inside a protected folder.
	 *
	 * @param list<string> $paths
	 * @return array{0: ?string, 1: ?string, 2: bool}
	 */
	private function classify(array $paths): array {
		$direct = null;
		$withChild = null;
		$inside = false;
		foreach ($paths as $path) {
			$isProtected = $this->protectionChecker->isProtected($path);
			if ($isProtected) {
				$direct ??= $path;
			} elseif ($this->protectionChecker->hasProtectedDescendant($path)) {
				$withChild ??= $path;
			}
			if (!$isProtected && $this->protectionChecker->isProtectedOrParentProtected($path)) {
				$inside = true;
			}
		}
		return [$direct, $withChild, $inside];
	}

	/**
	 * Rules for a move whose source and target are both on this storage. Shared by
	 * rename() and by moveFromStorage() when the source storage is this one, which is
	 * how Nextcloud moves a finished upload's .part file onto the real name and how
	 * files_trashbin moves a deleted item into files_trashbin/ (see isTrashTarget()).
	 *
	 * @throws FolderLocked
	 */
	private function assertSameStorageMoveAllowed(string $source, string $target): void {
		if ($this->isTrashTarget($target) && $this->isDeletableByPolicy($this->buildCheckPath($source))) {
			return;
		}
		$this->assertMoveAllowed($this->protectionPaths($source), $this->protectionPaths($target), $source, $target);
	}

	public function rename(string $source, string $target): bool {
		$this->assertSameStorageMoveAllowed($source, $target);
		return $this->storage->rename($source, $target);
	}

	public function unlink(string $path): bool {
		if ($this->protectionChecker->isProtected($this->buildCheckPath($path))) {
			$this->sendProtectionNotification($path, 'delete');
			throw new FolderLocked($this->t('This folder is protected and cannot be deleted.'));
		}
		return $this->storage->unlink($path);
	}

	public function copyFromStorage(\OCP\Files\Storage\IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		$targetPaths = $this->protectionPaths($targetInternalPath);
		$this->assertCopyAllowed($this->sourceProtectionPaths($sourceStorage, $sourceInternalPath), $targetPaths);

		foreach ($targetPaths as $path) {
			if ($this->protectionChecker->isProtected($path)) {
				throw new FolderLocked($this->t('Cannot copy into protected folders.'));
			}
		}

		return parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	public function moveFromStorage(\OCP\Files\Storage\IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($sourceStorage->getId() === $this->getId()) {
			$this->assertSameStorageMoveAllowed($sourceInternalPath, $targetInternalPath);
			return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
		}
		// Cross-storage, e.g. files_trashbin moving a deleted item from an external
		// mount into the home trash. The source path is checked as-is, like below.
		if ($this->isTrashTarget($targetInternalPath) && $this->isDeletableByPolicy($sourceInternalPath)) {
			return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
		}
		$this->assertMoveAllowed($this->sourceProtectionPaths($sourceStorage, $sourceInternalPath), $this->protectionPaths($targetInternalPath), $sourceInternalPath, $targetInternalPath);
		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}

	public function rmdir(string $path): bool {
		if ($this->protectionChecker->isProtected($this->buildCheckPath($path))) {
			$this->sendProtectionNotification($path, 'delete');
			throw new FolderLocked($this->t('This folder is protected and cannot be deleted.'));
		}
		return $this->storage->rmdir($path);
	}

	public function getPermissions($path): int {
		$checkPath = $this->buildCheckPath($path);

		// Also strip for a folder that merely *contains* a protected one: rmdir on it is
		// refused too, so advertising DELETE just invites the desktop client to try,
		// fail with 403, and sit in a sync error.
		if ($this->protectionChecker->isProtected($checkPath)
			|| $this->protectionChecker->hasProtectedDescendant($checkPath)) {
			// Strip only DELETE — the folder cannot be deleted, but its contents remain
			// writable. Clients see no 'D' in oc:permissions (also enforced by
			// ProtectionPropertyPlugin) so they will not attempt to delete the folder.
			return $this->storage->getPermissions($path) & ~\OCP\Constants::PERMISSION_DELETE;
		}
		return $this->storage->getPermissions($path);
	}

	public function mkdir(string $path): bool {
		if ($this->protectionChecker->isProtected($this->buildCheckPath($path))) {
			$this->sendProtectionNotification($path, 'create');
			throw new FolderLocked($this->t('Cannot create this folder: its path is protected or inside a protected folder.'));
		}
		return $this->storage->mkdir($path);
	}
}
