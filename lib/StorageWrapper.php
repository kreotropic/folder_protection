<?php
namespace OCA\FolderProtection;

use OCA\FolderProtection\DAV\FolderLocked;
use OCA\FolderProtection\Service\NotificationService;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OC\Files\Storage\Wrapper\Wrapper;
use Psr\Log\LoggerInterface;

class StorageWrapper extends Wrapper {

    private ProtectionChecker $protectionChecker;
    private NotificationService $notificationService;
    /** @var string|null Mount point do storage (ex: '/ncadmin/') — usado para reconstruir o path DAV */
    private ?string $mountPoint;
    private ?IL10N $l10n = null;

    public function __construct($parameters) {
        parent::__construct($parameters);
        $this->protectionChecker   = $parameters['protectionChecker'];
        $this->notificationService = $parameters['notificationService'];
        $this->mountPoint          = $parameters['mountPoint'] ?? null;
    }

    /**
     * Translated error message. Resolved lazily: the wrapper is built for every storage
     * on every request, and most of them never refuse anything.
     */
    private function t(string $text): string {
        $this->l10n ??= \OCP\Server::get(IFactory::class)->get('folder_protection');
        return $this->l10n->t($text);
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
        $inner  = ltrim($internalPath, '/');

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
     * Checks both the canonical path and the bare variant (without 'files/' prefix)
     * to support DB entries stored in either format.
     */
    private function isProtectedAny(string $path): bool {
        if ($this->protectionChecker->isProtectedOrParentProtected($path)) {
            return true;
        }
        // Also check without leading 'files/' for entries stored without that prefix
        if (strpos(ltrim($path, '/'), 'files/') === 0) {
            $bare = substr(ltrim($path, '/'), strlen('files/'));
            return $this->protectionChecker->isProtectedOrParentProtected($bare);
        }
        return false;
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
        $srcPath = $this->buildCheckPath($source);
        $tgtPath = $this->buildCheckPath($target);
        // Block only when copying OUT of a protected scope; copying within the same
        // protected folder (e.g. sync temp-file pattern) must remain allowed.
        if ($this->isProtectedAny($srcPath) && !$this->isProtectedAny($tgtPath)) {
            $this->sendProtectionNotification($srcPath, 'copy');
            throw new FolderLocked($this->t('This folder is protected and cannot be copied.'));
        }
        return $this->storage->copy($source, $target);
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
        $srcPath = $this->buildCheckPath($source);
        $tgtPath = $this->buildCheckPath($target);
        if ($this->isTrashTarget($target) && $this->isDeletableByPolicy($srcPath)) {
            return;
        }
        // Block only when moving OUT of a protected scope; renaming within the same
        // protected folder (e.g. write-to-temp-then-rename sync pattern) must stay allowed.
        if ($this->isProtectedAny($srcPath) && !$this->isProtectedAny($tgtPath)) {
            \OCP\Server::get(LoggerInterface::class)->warning("FolderProtection: blocked rename/move out of protected folder: $source → $target");
            $this->sendProtectionNotification($srcPath, 'move');
            throw new FolderLocked($this->t('This folder is protected and cannot be moved.'));
        }
        if ($this->protectionChecker->isProtected($tgtPath)) {
            \OCP\Server::get(LoggerInterface::class)->warning("FolderProtection: blocked rename to protected path: $target");
            throw new FolderLocked($this->t('Cannot move to a protected folder path.'));
        }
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
        if (!empty($sourceInternalPath) && $this->isProtectedAny($sourceInternalPath)) {
            $this->sendProtectionNotification($sourceInternalPath, 'copy');
            throw new FolderLocked($this->t('This folder is protected and cannot be copied.'));
        }

        if ($this->protectionChecker->isProtected($targetInternalPath)) {
            throw new FolderLocked($this->t('Cannot copy into protected folders.'));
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
        if ($this->isProtectedAny($sourceInternalPath)) {
            $this->sendProtectionNotification($sourceInternalPath, 'move');
            throw new FolderLocked($this->t('This folder is protected and cannot be moved.'));
        }
        if ($this->protectionChecker->isProtected($targetInternalPath)) {
            throw new FolderLocked($this->t('Cannot move to a protected folder path.'));
        }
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
