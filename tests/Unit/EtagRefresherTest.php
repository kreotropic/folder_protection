<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\FolderProtection\Service\EtagRefresher;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IPropagator;
use OCP\Files\FileInfo;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * After a refused delete, move or create, only the folder and the folders above it get a
 * new etag (they are shared by every client of a Team folder), never a modification time,
 * and nothing below unless the admin turned on the safety net for older clients.
 */
class EtagRefresherTest extends TestCase {

	private ICache&MockObject $fileCache;
	private IPropagator&MockObject $propagator;
	private IStorage&MockObject $storage;
	private ArrayMemcache $memcache;
	private int $subtreeMax = 0;
	/** @var list<string> */
	private array $warnings = [];

	protected function setUp(): void {
		$this->fileCache = $this->createMock(ICache::class);
		$this->propagator = $this->createMock(IPropagator::class);
		$this->storage = $this->createMock(IStorage::class);
		$this->storage->method('getId')->willReturn('local::/data/__groupfolders/7/');
		$this->storage->method('getCache')->willReturn($this->fileCache);
		$this->storage->method('getPropagator')->willReturn($this->propagator);
		$this->memcache = new ArrayMemcache();
	}

	private function refresher(): EtagRefresher {
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->memcache);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => $key === EtagRefresher::CONFIG_SUBTREE_MAX ? $this->subtreeMax : $default);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});
		return new EtagRefresher($cacheFactory, $appConfig, $logger);
	}

	private function info(string $internalPath, string $type = FileInfo::TYPE_FOLDER, int $id = 42): FileInfo&MockObject {
		$info = $this->createMock(FileInfo::class);
		$info->method('getStorage')->willReturn($this->storage);
		$info->method('getInternalPath')->willReturn($internalPath);
		$info->method('getType')->willReturn($type);
		$info->method('getId')->willReturn($id);
		return $info;
	}

	public function testFolderAndItsParentsGetANewEtagOnly(): void {
		$this->fileCache->expects($this->once())->method('update')
			->with(42, $this->callback(static fn (array $data): bool => array_keys($data) === ['etag']));
		$this->propagator->expects($this->once())->method('propagateChange')->with('files/Projects/2026', 0);
		$this->fileCache->expects($this->never())->method('getFolderContentsById');

		$touched = $this->refresher()->refreshAfterRefusal($this->info('files/Projects/2026'), true);
		$this->assertSame(1 + 3, $touched, 'The folder and its three parents in the storage');
	}

	public function testAFileKeepsItsEtag(): void {
		// A file's etag also comes back with GET: changing it would make every client
		// download it again.
		$this->fileCache->expects($this->never())->method('update');
		$this->propagator->expects($this->once())->method('propagateChange')->with('files/a/report.pdf', 0);
		$this->refresher()->refreshAfterRefusal($this->info('files/a/report.pdf', FileInfo::TYPE_FILE));
	}

	public function testStorageRootHasNoParentsToPropagateTo(): void {
		$this->fileCache->expects($this->once())->method('update');
		$this->propagator->expects($this->never())->method('propagateChange');
		$this->assertSame(1, $this->refresher()->refreshAfterRefusal($this->info('')));
	}

	public function testTheSameRefusalIsRefreshedOnceInAWhile(): void {
		$this->fileCache->expects($this->once())->method('update');
		$this->propagator->expects($this->once())->method('propagateChange');
		$refresher = $this->refresher();
		$refresher->refreshAfterRefusal($this->info('files/x'));
		$this->assertSame(0, $refresher->refreshAfterRefusal($this->info('files/x')), 'Other clients hitting the same refusal change nothing');
	}

	public function testSafetyNetIsOffByDefault(): void {
		$this->fileCache->expects($this->never())->method('getFolderContentsById');
		$this->refresher()->refreshAfterRefusal($this->info('files/x'), true);
		$this->assertSame([], $this->warnings);
	}

	public function testSafetyNetStopsAtItsLimitAndSaysSo(): void {
		$this->subtreeMax = 3;
		$entry = function (int $id, bool $folder): ICacheEntry {
			$e = $this->createMock(ICacheEntry::class);
			$e->method('getId')->willReturn($id);
			$e->method('getMimeType')->willReturn($folder ? FileInfo::MIMETYPE_FOLDER : 'text/plain');
			return $e;
		};
		$this->fileCache->method('getFolderContentsById')->willReturnCallback(fn (int $id): array => match ($id) {
			42 => [$entry(1, true), $entry(2, false)],
			1 => [$entry(3, false), $entry(4, false), $entry(5, false)],
			default => [],
		});
		$updated = [];
		$this->fileCache->method('update')->willReturnCallback(function (int $id, array $data) use (&$updated): void {
			$this->assertSame(['etag'], array_keys($data), 'Never a modification time');
			$updated[] = $id;
		});

		$touched = $this->refresher()->refreshAfterRefusal($this->info('files/x'), true);

		$this->assertSame([42, 1, 2, 3], $updated, 'The folder itself, then at most 3 entries below it');
		$this->assertSame(1 + 2 + 3, $touched, 'The folder, its two parents, three entries below');
		$this->assertCount(1, $this->warnings);
		$this->assertStringContainsString('re-tagged 3 entries', $this->warnings[0]);
		$this->assertStringContainsString('limit of 3', $this->warnings[0]);
	}
}
