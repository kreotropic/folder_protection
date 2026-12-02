<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\FolderProtection\Command\GuardEnd;
use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ folder-protection:guard:end, against the real DeleteGuardService on an in-memory
 * store: what the user's client sees is what DeleteGuardService::etagSaltFor() returns.
 */
class GuardEndCommandTest extends TestCase {

	private const FOLDERS = [10, 20, 30, 40];

	private FakeGuardStore $store;
	private DeleteGuardService $guard;
	private INotificationManager&MockObject $notificationManager;
	private IRootFolder&MockObject $rootFolder;
	private int $now = 1_800_000_000;
	/** @var list<string> subjects passed to markProcessed() */
	private array $dismissed = [];

	protected function setUp(): void {
		$this->store = new FakeGuardStore($this->createMock(IDBConnection::class));
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn(new ArrayMemcache());
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static fn (string $a, string $k, bool $d = false): bool => $d);
		$appConfig->method('getValueInt')->willReturnCallback(static fn (string $a, string $k, int $d = 0): int => $k === 'guard_max_items' ? 2 : $d);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->notificationManager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			foreach (['setApp', 'setUser', 'setObject', 'setDateTime', 'setLink', 'addAction'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setSubject')->willReturnCallback(function (string $subject) use ($notification): INotification {
				$notification->method('getSubject')->willReturn($subject);
				return $notification;
			});
			return $notification;
		});
		$this->notificationManager->method('markProcessed')->willReturnCallback(function (INotification $n): void {
			$this->dismissed[] = $n->getSubject();
		});
		$this->rootFolder = $this->createMock(IRootFolder::class);

		$this->guard = new DeleteGuardService(
			$this->store, $cacheFactory, $appConfig,
			$this->createMock(IUserSession::class), $this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class), $this->rootFolder, $this->notificationManager,
			$this->createMock(IURLGenerator::class), $time, $this->createMock(LoggerInterface::class),
		);
	}

	/** A trip of alice in /files/F with a refused deletion in F/a (30) and F/b listed (40). */
	private function trip(): int {
		$this->guard->registerDelete('alice', ['/files/F'], 5, 0, false, 'a', static fn (): string => 'F');
		$tripId = (int)array_key_last($this->store->trips);
		$this->guard->recordRefused('alice', ['/files/F'], [30, 20, 10]);
		$this->guard->recordListed('alice', [$tripId], [40, 20, 10]);
		return $tripId;
	}

	/** @return array<int, ?string> */
	private function salts(): array {
		$salts = [];
		foreach (self::FOLDERS as $id) {
			$salts[$id] = $this->guard->etagSaltFor('alice', $id, static fn (): array => ['/files/F']);
		}
		return $salts;
	}

	private function runCommand(array $args): CommandTester {
		$tester = new CommandTester(new GuardEnd($this->guard));
		$tester->execute($args);
		return $tester;
	}

	public function testEndsTheTripAndTheUsersClientReReadsTheRecordedFolders(): void {
		$tripId = $this->trip();
		$during = $this->salts();
		$this->now += 60;

		$tester = $this->runCommand(['id' => (string)$tripId]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertSame('occ', $this->store->trips[$tripId]['ended_by']);
		$this->assertContains('guard_tripped_admin', $this->dismissed, 'The admins\' notification is dismissed');
		$after = $this->salts();
		foreach (self::FOLDERS as $id) {
			$this->assertNotSame($during[$id], $after[$id], "Folder $id is re-read by alice's client");
		}
	}

	public function testNoTouchChangesNoEtag(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$tripId = $this->trip();
		$during = $this->salts();
		$this->now += 60;

		$tester = $this->runCommand(['id' => (string)$tripId, '--no-touch' => true]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertNotNull($this->store->trips[$tripId]['ended_at']);
		$this->assertSame(0, $this->store->trips[$tripId]['end_touch']);
		$this->assertContains('guard_tripped_admin', $this->dismissed);
		$this->assertSame($during, $this->salts(), 'No etag seen by anyone changes');
		$this->assertStringContainsString('No etag was changed', $tester->getDisplay());
	}

	public function testATripEndedInTheDatabaseIsTidied(): void {
		$tripId = $this->trip();
		$this->store->trips[$tripId]['ended_at'] = $this->now;
		$endedAt = $this->now;
		$this->now += 3600;

		$tester = $this->runCommand(['id' => (string)$tripId]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertSame($endedAt, $this->store->trips[$tripId]['ended_at'], 'The end date stays');
		$this->assertContains('guard_tripped_admin', $this->dismissed);
		$this->assertSame(1, $this->store->trips[$tripId]['end_touch']);
		$this->assertStringContainsString('now re-reads', $tester->getDisplay());
	}

	public function testATripEndedInTheDatabaseWithNoTouch(): void {
		$tripId = $this->trip();
		$this->store->trips[$tripId]['ended_at'] = $this->now;
		$during = $this->salts();

		$tester = $this->runCommand(['id' => (string)$tripId, '--no-touch' => true]);

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertContains('guard_tripped_admin', $this->dismissed);
		$this->assertNull($this->store->trips[$tripId]['end_touch']);
		$this->assertSame($during, $this->salts());
	}

	public function testUnknownTrip(): void {
		$tester = $this->runCommand(['id' => '999']);
		$this->assertSame(1, $tester->getStatusCode());
		$this->assertSame([], $this->dismissed);
	}

	public function testOldSpellingStillWorks(): void {
		$this->assertContains('folder_protection:guard:end', (new GuardEnd($this->guard))->getAliases());
	}
}
