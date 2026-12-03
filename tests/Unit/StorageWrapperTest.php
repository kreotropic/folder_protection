<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OC\Files\Storage\Storage;
use OCA\FolderProtection\DAV\FolderLocked;
use OCA\FolderProtection\ProtectionChecker;
use OCA\FolderProtection\Service\NotificationService;
use OCA\FolderProtection\StorageWrapper;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

// FolderLocked is declared next to the DAV plugin, where the autoloader does not look.
require_once __DIR__ . '/../../lib/DAV/ProtectionPlugin.php';

/**
 * Files and plain folders may be copied or moved out of a protected folder (moves are
 * limited by the mass deletion guard in the DAV layer); a protected folder itself, or a
 * folder that contains one, only between protected folders. Between storages (home ↔
 * Team folder) the rules are the same as within one.
 */
class StorageWrapperTest extends TestCase {

	/** Protected paths as stored: home folders without the user, Team folders by id. */
	private const PROTECTED = ['/files/Archive', '/files/Archive/2024/Legal', '/files/Finance/Year-end 2025', '/__groupfolders/2'];

	/** @var list<array{0: string, 1: string}> */
	private array $notified = [];

	private function checker(): ProtectionChecker {
		$norm = static fn (string $p): string => '/' . trim($p, '/');
		$checker = $this->createMock(ProtectionChecker::class);
		$checker->method('isProtected')->willReturnCallback(static fn (string $p): bool => in_array($norm($p), self::PROTECTED, true));
		$checker->method('isProtectedOrParentProtected')->willReturnCallback(static function (string $p) use ($norm): bool {
			foreach (self::PROTECTED as $protected) {
				if ($norm($p) === $protected || str_starts_with($norm($p), $protected . '/')) {
					return true;
				}
			}
			return false;
		});
		$checker->method('hasProtectedDescendant')->willReturnCallback(static function (string $p) use ($norm): bool {
			foreach (self::PROTECTED as $protected) {
				if (str_starts_with($protected, rtrim($norm($p), '/') . '/')) {
					return true;
				}
			}
			return false;
		});
		return $checker;
	}

	private function wrap(Storage $inner, string $mountPoint): StorageWrapper {
		$notifications = $this->createMock(NotificationService::class);
		$notifications->method('notifyBlocked')->willReturnCallback(function (string $path, string $action): void {
			$this->notified[] = [$path, $action];
		});
		$wrapper = new StorageWrapper([
			'storage' => $inner,
			'protectionChecker' => $this->checker(),
			'notificationService' => $notifications,
			'mountPoint' => $mountPoint,
		]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		(new \ReflectionProperty(StorageWrapper::class, 'l10n'))->setValue($wrapper, $l10n);
		(new \ReflectionProperty(StorageWrapper::class, 'logger'))->setValue($wrapper, $this->createMock(LoggerInterface::class));
		return $wrapper;
	}

	private function home(): StorageWrapper {
		$inner = $this->createMock(Storage::class);
		$inner->method('getId')->willReturn('home::alice');
		$inner->method('copy')->willReturn(true);
		$inner->method('rename')->willReturn(true);
		$inner->method('copyFromStorage')->willReturn(true);
		$inner->method('moveFromStorage')->willReturn(true);
		return $this->wrap($inner, '/alice/');
	}

	/** The protected Team folder "Engineering" (id 2), mounted in the user's files. */
	private function engineering(): StorageWrapper {
		$inner = $this->createMock(TeamFolderStorageStub::class);
		$inner->method('getFolderId')->willReturn(2);
		$inner->method('getId')->willReturn('local::/data/__groupfolders/2/');
		$inner->method('copyFromStorage')->willReturn(true);
		$inner->method('moveFromStorage')->willReturn(true);
		return $this->wrap($inner, '/alice/files/Engineering/');
	}

	/** An unprotected Team folder (id 5). */
	private function marketing(): StorageWrapper {
		$inner = $this->createMock(TeamFolderStorageStub::class);
		$inner->method('getFolderId')->willReturn(5);
		$inner->method('getId')->willReturn('local::/data/__groupfolders/5/');
		$inner->method('copyFromStorage')->willReturn(true);
		$inner->method('moveFromStorage')->willReturn(true);
		return $this->wrap($inner, '/alice/files/Marketing/');
	}

	private function assertRefused(string $message, callable $operation): void {
		try {
			$operation();
			$this->fail('The copy was allowed');
		} catch (FolderLocked $e) {
			$this->assertSame($message, $e->getMessage());
		}
	}

	public function testAFileInsideAProtectedFolderCanBeCopiedOutOfIt(): void {
		$home = $this->home();
		$this->assertTrue($home->copy('files/Archive/report.csv', 'files/Documents/report.csv'));
		$this->assertTrue($home->copy('files/Archive/2023', 'files/Documents/2023'));
		$this->assertSame([], $this->notified);
	}

	public function testAProtectedFolderCannotBeCopied(): void {
		$home = $this->home();
		$this->assertRefused('This folder is protected and cannot be copied.', fn () => $home->copy('files/Archive', 'files/Archive copy'));
		$this->assertSame([['files/Archive', 'copy']], $this->notified);
	}

	public function testAFolderThatContainsAProtectedOneCannotBeCopied(): void {
		$home = $this->home();
		$this->assertRefused('This folder contains protected folders and cannot be copied.', fn () => $home->copy('files/Finance', 'files/Finance copy'));
	}

	public function testFromAHomeFolderIntoAProtectedTeamFolder(): void {
		// The 2.6.1 bug: the target's protection was never seen across storages.
		$this->assertTrue($this->engineering()->copyFromStorage($this->home(), 'files/Archive/report.csv', 'report.csv'));
		$this->assertTrue($this->engineering()->copyFromStorage($this->home(), 'files/Archive/2023', '2023'));
	}

	public function testFromAProtectedTeamFolderIntoTheHome(): void {
		$this->assertTrue($this->home()->copyFromStorage($this->engineering(), 'Docs/spec.md', 'files/spec.md'));
		$this->assertRefused('This folder is protected and cannot be copied.', fn () => $this->home()->copyFromStorage($this->engineering(), '', 'files/Engineering copy'));
	}

	public function testAFolderWithAProtectedOneInsideOnlyBetweenProtectedFolders(): void {
		$home = $this->home();
		// Finance/Year-end 2025 is protected; Finance itself is not inside a protected folder.
		$this->assertRefused('This folder contains protected folders and cannot be copied.', fn () => $this->engineering()->copyFromStorage($home, 'files/Finance', 'Finance'));
		$this->assertRefused('This folder contains protected folders and cannot be copied.', fn () => $this->marketing()->copyFromStorage($home, 'files/Finance', 'Finance'));
	}

	public function testTheContentOfAProtectedFolderCanBeMovedAnywhere(): void {
		// Limited by the mass deletion guard in the DAV layer, like a deletion.
		$home = $this->home();
		$this->assertTrue($home->rename('files/Archive/report.csv', 'files/Documents/report.csv'));
		$this->assertTrue($home->rename('files/Archive/2023', 'files/Documents/2023'));
		$this->assertTrue($this->marketing()->moveFromStorage($this->home(), 'files/Archive/report.csv', 'report.csv'));
		$this->assertTrue($this->home()->moveFromStorage($this->engineering(), 'Docs/spec.md', 'files/spec.md'));
		$this->assertTrue($this->engineering()->moveFromStorage($this->home(), 'files/Archive/report.csv', 'report.csv'));
		$this->assertSame([], $this->notified);
	}

	public function testAProtectedFolderCannotBeMovedOut(): void {
		$home = $this->home();
		$this->assertRefused('This folder is protected and cannot be moved.', fn () => $home->rename('files/Archive', 'files/Documents/Archive'));
		$this->assertRefused('This folder is protected and cannot be moved.', fn () => $this->home()->moveFromStorage($this->engineering(), '', 'files/Engineering'));
		$this->assertRefused('Cannot move to a protected folder path.', fn () => $this->home()->rename('files/Documents/x', 'files/Archive'));
	}

	public function testAFolderHoldingAProtectedOneMovesOnlyBetweenProtectedFolders(): void {
		// Archive/2024 is inside a protected folder and holds the protected Archive/2024/Legal.
		$this->assertRefused('This folder contains protected folders and cannot be moved.', fn () => $this->marketing()->moveFromStorage($this->home(), 'files/Archive/2024', '2024'));
		$this->assertTrue($this->engineering()->moveFromStorage($this->home(), 'files/Archive/2024', '2024'));
	}

	public function testMovingIntoTheTrashStillFollowsTheDeleteRule(): void {
		$home = $this->home();
		$this->assertTrue($home->rename('files/Archive/report.csv', 'files_trashbin/files/report.csv.d1'));
		$this->assertRefused('This folder is protected and cannot be moved.', fn () => $home->rename('files/Archive', 'files_trashbin/files/Archive.d1'));
	}
}
