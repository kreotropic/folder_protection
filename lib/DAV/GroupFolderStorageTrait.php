<?php

declare(strict_types=1);

namespace OCA\FolderProtection\DAV;

/**
 * Shared helper for traversing the storage wrapper chain to locate a GroupFolder storage.
 * Used by ProtectionPlugin, ProtectionPropertyPlugin, and LockPlugin.
 */
trait GroupFolderStorageTrait {
	private function getGroupFolderIdFromStorage($storage): ?int {
		$curr = $storage;
		$depth = 0;
		while ($curr !== null && $depth < 20) {
			if (method_exists($curr, 'getFolderId')) {
				return (int)$curr->getFolderId();
			}
			$curr = method_exists($curr, 'getWrapperStorage') ? $curr->getWrapperStorage() : null;
			$depth++;
		}
		return null;
	}

	/**
	 * Returns all DB path candidates for a DAV node, covering every storage format:
	 *  - mount-point format ('/files/team/sub', '/exttest/sub') — file-picker entries
	 *  - canonical + bare variants for home storage ('/files/x' and '/x') — backward compat
	 *  - group folder ID format ('/__groupfolders/1/sub') — admin-section entries
	 *
	 * All candidates carry a leading slash; ProtectionChecker::normalizePath() makes the
	 * leading slash irrelevant, so callers may pass them straight to isProtected() etc.
	 *
	 * Shared by ProtectionPlugin, ProtectionPropertyPlugin and LockPlugin to avoid drift
	 * between three near-identical copies of this resolution logic.
	 */
	private function getNodePathCandidates(\Sabre\DAV\INode $node): array {
		try {
			if (!method_exists($node, 'getFileInfo')) {
				return [];
			}
			$fileInfo = $node->getFileInfo();
			$internalPath = $fileInfo->getInternalPath();
			$candidates = [];

			// Primary: mount-point format — matches file-picker stored paths
			$mountSuffix = preg_replace('#^/[^/]+#', '', rtrim($fileInfo->getMountPoint()->getMountPoint(), '/'));
			if ($mountSuffix !== '') {
				$suffix = ltrim($mountSuffix, '/');
				$inner = ltrim($internalPath, '/');
				$candidates[] = '/' . (($inner === '' || $inner === '.') ? $suffix : $suffix . '/' . $inner);
			} else {
				$inner = ltrim($internalPath, '/');
				if (strpos($inner, 'files/') !== 0) {
					$candidates[] = '/files/' . $inner; // canonical /files/xxx format
					$candidates[] = '/' . $inner;       // bare /xxx format (backward compat)
				} else {
					$candidates[] = '/' . $inner;                          // /files/xxx format
					$candidates[] = '/' . substr($inner, strlen('files/')); // bare /xxx (backward compat)
				}
			}

			// Secondary: group folder ID format — matches admin-section root entries
			$folderId = $this->getGroupFolderIdFromStorage($fileInfo->getStorage());
			if ($folderId !== null) {
				$inner = ltrim($internalPath, '/');
				$idPath = '/__groupfolders/' . $folderId;
				if ($inner !== '' && $inner !== '.') {
					$idPath .= '/' . $inner;
				}
				$candidates[] = $idPath;
			}

			return array_values(array_unique($candidates));
		} catch (\Throwable $e) {
			if (isset($this->logger)) {
				$this->logger->error('FolderProtection: Error getting node path candidates', [
					'exception' => $e->getMessage(),
				]);
			}
			return [];
		}
	}

	/**
	 * File ids of the folder at $uri (when $includeSelf) and of every folder above it up to
	 * the user's root, nearest first: the folders whose etag must change for the desktop
	 * client to walk down to $uri again. Works for both DAV roots ('files/{user}/a/b' and
	 * the legacy 'a/b'); stops at the first path that is not a folder of the user.
	 *
	 * @return list<int>
	 */
	private function collectFolderChain(string $uri, bool $includeSelf): array {
		$ids = [];
		$current = trim($uri, '/');
		if (!$includeSelf) {
			$current = $this->parentUri($current);
		}
		for ($depth = 0; $current !== null && $depth < 100; $depth++) {
			try {
				$node = $this->server->tree->getNodeForPath($current);
			} catch (\Throwable $e) {
				break;
			}
			if (!$node instanceof \OCA\DAV\Connector\Sabre\Directory) {
				break;
			}
			$id = $node->getId();
			if ($id !== null) {
				$ids[] = $id;
			}
			$current = $this->parentUri($current);
		}
		return $ids;
	}

	/** Parent of a DAV path, '' for a top-level item, null above the root. */
	private function parentUri(?string $uri): ?string {
		if ($uri === null || $uri === '') {
			return null;
		}
		$parent = dirname($uri);
		return ($parent === '.' || $parent === '/') ? '' : $parent;
	}
}
