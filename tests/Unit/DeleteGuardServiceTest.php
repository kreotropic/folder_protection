<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The mass deletion guard must never change an etag in the file cache: the folders a
 * trip records get another etag only in the PROPFIND answers to the user who was stopped
 * (DeleteGuardService::etagSaltFor()). Folder ids used below:
 *   10 the user's root, 20 the protected folder F, 30 F/a, 40 F/b, 50 a folder outside F.
 */
class DeleteGuardServiceTest extends TestCase {

	private const USER = 'alice';
	private const F = '/files/F';
	private const ROOT = 10;
	private const PROTECTED = 20;
	private const A = 30;
	private const B = 40;
	private const OUTSIDE = 50;

	private FakeGuardStore $store;
	private ArrayMemcache $cache;
	private int $now = 1_800_000_000;
	/** @var array<string, int> */
	private array $intConfig = ['guard_max_items' => 2];
	private IRootFolder&MockObject $rootFolder;
	private INotificationManager&MockObject $notificationManager;
	private IUserManager&MockObject $userManager;
	/** @var list<string> */
	private array $warnings = [];

	protected function setUp(): void {
		$this->store = new FakeGuardStore($this->createMock(IDBConnection::class));
		$this->cache = new ArrayMemcache();
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
	}

	private function service(): DeleteGuardService {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);
		$cacheFactory->method('isAvailable')->willReturn(true);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static fn (string $app, string $key, bool $default = false): bool => $default);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => $this->intConfig[$key] ?? $default);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});

		return new DeleteGuardService(
			$this->store,
			$cacheFactory,
			$appConfig,
			$this->createMock(IUserSession::class),
			$this->userManager,
			$this->createMock(IGroupManager::class),
			$this->rootFolder,
			$this->notificationManager,
			$this->createMock(IURLGenerator::class),
			$time,
			$logger,
		);
	}

	/** Trips the guard with one deletion of 5 items (limit 2) and returns the trip id. */
	private function trip(DeleteGuardService $guard): int {
		$allowed = $guard->registerDelete(self::USER, [self::F], 5, 0, false, 'a', static fn (): string => 'F');
		$this->assertFalse($allowed, 'A deletion over the limit must be refused');
		$tripId = array_key_last($this->store->trips);
		$this->assertNotNull($tripId);
		return $tripId;
	}

	/**
	 * @param list<int> $fileIds
	 * @return array<int, ?string> salt by folder id, for $user
	 */
	private function salts(DeleteGuardService $guard, array $fileIds, string $user = self::USER): array {
		$salts = [];
		foreach ($fileIds as $fileId) {
			$inside = in_array($fileId, [self::PROTECTED, self::A, self::B], true);
			$salts[$fileId] = $guard->etagSaltFor($user, $fileId, static fn (): array => $inside ? [self::F] : []);
		}
		return $salts;
	}

	private const ALL = [self::ROOT, self::PROTECTED, self::A, self::B, self::OUTSIDE];

	public function testTripChangesNothingUntilARefusalIsRecorded(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$guard = $this->service();
		$this->trip($guard);

		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL));
		$this->assertSame([], $this->store->dirs, 'Tripping must not record or touch any folder by itself');
	}

	public function testRefusedDeletionChangesOnlyTheEtagsOfItsChain(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$guard = $this->service();
		$this->trip($guard);

		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);

		$salts = $this->salts($guard, self::ALL);
		$this->assertNotNull($salts[self::A]);
		$this->assertNotNull($salts[self::PROTECTED]);
		$this->assertNotNull($salts[self::ROOT]);
		$this->assertNull($salts[self::B], 'A sibling of the refused deletion keeps its etag');
		$this->assertNull($salts[self::OUTSIDE]);
	}

	public function testANewRefusalChangesItsOwnChainAndLeavesEarlierFoldersAlone(): void {
		$guard = $this->service();
		$this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$before = $this->salts($guard, self::ALL);

		$this->now += 5;
		$guard->recordRefused(self::USER, [self::F], [self::B, self::PROTECTED, self::ROOT]);
		$after = $this->salts($guard, self::ALL);

		$this->assertSame($before[self::A], $after[self::A], 'The first chain is not re-read again');
		$this->assertNotNull($after[self::B]);
		$this->assertNotSame($before[self::PROTECTED], $after[self::PROTECTED], 'Shared parents change so that the client walks down to the new folder');
		$this->assertNotSame($before[self::ROOT], $after[self::ROOT]);
	}

	public function testParallelRefusalsInTheSameFolderAreRecordedOnce(): void {
		$guard = $this->service();
		$this->trip($guard);
		for ($i = 0; $i < 5; $i++) {
			$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		}
		$this->assertSame(1, $this->store->addDirsCalls);
	}

	public function testOtherUsersNeverSeeAnEtagChange(): void {
		$guard = $this->service();
		$this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$guard->recordListed(self::USER, array_keys($this->store->trips), [self::B, self::PROTECTED, self::ROOT]);
		$this->assertFalse($guard->hasEtagSalts('bob'));
		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL, 'bob'));

		$guard->release(array_key_last($this->store->trips), 'admin');
		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL, 'bob'));
	}

	public function testEndChangesTheEtagsOfTheRecordedFoldersOnly(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$during = $this->salts($guard, self::ALL);

		$this->now += 60;
		$this->assertTrue($guard->release($tripId, 'admin'));
		$after = $this->salts($guard, self::ALL);

		foreach ([self::A, self::PROTECTED, self::ROOT] as $fileId) {
			$this->assertNotNull($after[$fileId]);
			$this->assertNotSame($during[$fileId], $after[$fileId], "Recorded folder $fileId must be re-read at the end");
		}
		$this->assertNull($after[self::B], 'A folder the trip never recorded keeps its etag');
		$this->assertNull($after[self::OUTSIDE]);
	}

	public function testFoldersListedDuringTheTripChangeOnlyAtTheEnd(): void {
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$guard->recordListed(self::USER, [$tripId], [self::B, self::PROTECTED, self::ROOT]);

		$this->assertNull($this->salts($guard, [self::B])[self::B], 'Listing a folder does not change its etag during the trip');

		$guard->release($tripId, 'admin');
		$this->assertNotNull($this->salts($guard, [self::B])[self::B], 'Its content was stored without the delete permission: re-read it at the end');
	}

	public function testNoTouchKeepsEveryEtagAsItWas(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$guard->recordListed(self::USER, [$tripId], [self::B, self::PROTECTED, self::ROOT]);
		$during = $this->salts($guard, self::ALL);

		$this->now += 60;
		$this->assertTrue($guard->release($tripId, 'occ', false));

		$this->assertSame($during, $this->salts($guard, self::ALL));
		$this->assertNotNull($this->store->trips[$tripId]['ended_at'], 'The trip ends anyway');
		$this->assertFalse($guard->isTrippedAny(self::USER, [self::F]));
	}

	public function testTooManyFoldersFallBackToTheWholeFolderForThatUserAndWarnOnce(): void {
		$this->intConfig['guard_dirs_max'] = 3;
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$this->now += 1;
		$guard->recordRefused(self::USER, [self::F], [self::B, self::PROTECTED, self::ROOT]);
		$guard->recordListed(self::USER, [$tripId], [60, self::PROTECTED, self::ROOT]);
		$this->now += 1;
		$guard->recordRefused(self::USER, [self::F], [70, self::PROTECTED, self::ROOT]);

		$this->assertCount(3, $this->store->dirs[$tripId], 'Never more than guard_dirs_max folders');
		$this->assertSame(DeleteGuardService::SALT_WHOLE, $this->store->trips[$tripId]['salt_mode']);
		$capWarnings = array_filter($this->warnings, static fn (string $w): bool => str_contains($w, 'would record more than 3 folders'));
		$this->assertCount(1, $capWarnings, 'One warning, with the counts');
		$this->assertStringContainsString('3 recorded, 3 more', reset($capWarnings));

		$salts = $this->salts($guard, self::ALL);
		$this->assertNotNull($salts[self::B], 'Every folder inside the protected folder changes for that user');
		$this->assertNotNull($salts[self::ROOT], 'And the recorded path down to it');
		$this->assertNull($salts[self::OUTSIDE]);
		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL, 'bob'));
	}

	public function testATripFrom260CoversTheWholeFolderAtItsEnd(): void {
		$tripId = $this->store->insertTrip([
			'user_id' => self::USER, 'path' => self::F, 'visible_root' => 'F', 'deleted_count' => 3,
			'refused_item' => 'x', 'window_minutes' => 10, 'tripped_at' => $this->now - 100,
			'expires_at' => $this->now + 3600, 'salt_mode' => DeleteGuardService::SALT_LEGACY,
		]);
		$this->userManager->method('userExists')->willReturn(true);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getId')->willReturn(self::ROOT);
		$userFolder->method('getPath')->willReturn('/' . self::USER . '/files');
		$protected = $this->createMock(Folder::class);
		$protected->method('getId')->willReturn(self::PROTECTED);
		$protected->method('getPath')->willReturn('/' . self::USER . '/files/F');
		$protected->method('getParent')->willReturn($userFolder);
		$userFolder->method('get')->with('F')->willReturn($protected);
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with(self::USER)->willReturn($userFolder);

		$guard = $this->service();
		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL), '2.6.0 already re-tagged the tree when it tripped');
		$guard->release($tripId, 'admin');

		$salts = $this->salts($guard, self::ALL);
		$this->assertNotNull($salts[self::A], 'Every folder of the protected folder is re-read by that user');
		$this->assertNotNull($salts[self::B]);
		$this->assertNotNull($salts[self::ROOT], 'The path down to it is recorded');
		$this->assertNull($salts[self::OUTSIDE]);
	}

	public function testEtagsGoBackToNormalWhenTheTripIsForgotten(): void {
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$guard->release($tripId, 'admin');

		$this->now += DeleteGuardService::SALT_RETENTION_DAYS * 86400 + 1;
		$guard->endExpiredTrips();

		$this->assertSame([], $this->store->dirs);
		$this->assertSame(array_fill_keys(self::ALL, null), $this->salts($guard, self::ALL));
	}

	public function testATripEndedByHandIsTidiedOnce(): void {
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		// What an UPDATE in the database leaves: ended, admin notification still there.
		$this->store->trips[$tripId]['ended_at'] = $this->now;
		$during = $this->salts($guard, self::ALL);

		$this->notificationManager->expects($this->exactly(2))->method('markProcessed');
		$trip = $guard->getTrip($tripId);
		$this->assertTrue($guard->finishEnded($trip, true));
		$after = $this->salts($guard, self::ALL);
		$this->assertNotSame($during[self::A], $after[self::A], 'The user\'s client re-reads the recorded folders');
		$this->assertNull($after[self::B]);

		$this->assertFalse($guard->finishEnded($guard->getTrip($tripId), true), 'Only once');
		$this->assertSame($after, $this->salts($guard, self::ALL));
	}

	public function testRefusalsFromAParallelRequestFindTheNewTrip(): void {
		$guard = $this->service();
		// This request read the user's trips before another request created one.
		$this->assertFalse($guard->hasActiveTrips(self::USER));
		$other = $this->service();
		$this->trip($other);

		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$this->assertCount(3, $this->store->dirs[array_key_last($this->store->trips)]);
	}

	public function testRefusalOutsideAnyTripRecordsNothing(): void {
		$guard = $this->service();
		$guard->recordRefused(self::USER, [self::F], [self::A, self::PROTECTED, self::ROOT]);
		$this->assertSame([], $this->store->dirs);
		$this->assertSame(0, $this->store->addDirsCalls);
	}

	public function testPausedUntilIsTheEndOfTheActiveTrip(): void {
		$guard = $this->service();
		$tripId = $this->trip($guard);
		$expires = $this->store->trips[$tripId]['expires_at'];

		$this->assertGreaterThan($this->now, $expires);
		$this->assertSame($expires, $guard->pausedUntil(self::USER, [$tripId]));
		$this->assertNull($guard->pausedUntil(self::USER, [$tripId + 1]), 'Another trip');
		$this->assertNull($guard->pausedUntil('bob', [$tripId]), 'Another user');

		$guard->release($tripId, 'admin');
		$this->assertNull($this->service()->pausedUntil(self::USER, [$tripId]), 'Released');
	}
}
