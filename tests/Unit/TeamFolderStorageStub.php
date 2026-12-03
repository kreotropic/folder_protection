<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OC\Files\Storage\Storage;

/** A Team folder storage as the storage wrapper sees it under the jails: it knows its folder id. */
abstract class TeamFolderStorageStub implements Storage {
	abstract public function getFolderId(): int;
}
