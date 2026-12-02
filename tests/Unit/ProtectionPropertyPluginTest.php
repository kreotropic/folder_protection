<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCA\FolderProtection\DAV\ProtectionPropertyPlugin;
use OCA\FolderProtection\ProtectionChecker;
use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\Files\FileInfo;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\Tree;
use Sabre\HTTP\Request;

/**
 * The guard's per-user etags in PROPFIND answers: only folders, only for the user who
 * was stopped; and the folder listed without the delete permission is recorded once the
 * response is out.
 */
class ProtectionPropertyPluginTest extends TestCase {

	private const ETAG = '"5f2b1c"';
	private const PERMISSIONS = 'RGDNVCK';

	private DeleteGuardService&MockObject $guard;
	private ProtectionChecker&MockObject $checker;

	protected function setUp(): void {
		$this->guard = $this->createMock(DeleteGuardService::class);
		$this->guard->method('getCurrentUserId')->willReturn('alice');
		$this->checker = $this->createMock(ProtectionChecker::class);
		$this->checker->method('normalizePath')->willReturnArgument(0);
		$this->checker->method('getProtectedAncestors')->willReturn(['/files/F']);
	}

	private function plugin(): ProtectionPropertyPlugin {
		return new ProtectionPropertyPlugin($this->checker, $this->createMock(LoggerInterface::class), $this->guard);
	}

	/**
	 * @template T of Directory|File
	 * @param class-string<T> $class
	 * @return T&MockObject
	 */
	private function node(string $class, int $id, string $internalPath): MockObject {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountPoint')->willReturn('/alice/');
		$info = $this->createMock(FileInfo::class);
		$info->method('getInternalPath')->willReturn($internalPath);
		$info->method('getMountPoint')->willReturn($mount);
		$info->method('getStorage')->willReturn($this->createMock(IStorage::class));
		$node = $this->createMock($class);
		$node->method('getId')->willReturn($id);
		$node->method('getFileInfo')->willReturn($info);
		return $node;
	}

	/** What FilesPlugin answered before us (priority 100). */
	private function propFind(): PropFind {
		$propFind = new PropFind('files/alice/F/a', ['{DAV:}getetag', '{http://owncloud.org/ns}permissions']);
		$propFind->handle('{DAV:}getetag', self::ETAG);
		$propFind->handle('{http://owncloud.org/ns}permissions', self::PERMISSIONS);
		return $propFind;
	}

	public function testStoppedUserGetsAnotherEtagForARecordedFolder(): void {
		$this->guard->method('hasEtagSalts')->willReturn(true);
		$this->guard->method('etagSaltFor')->with('alice', 30)->willReturn('fp7:1800000000');

		$propFind = $this->propFind();
		$this->plugin()->propFind($propFind, $this->node(Directory::class, 30, 'files/F/a'));

		$this->assertSame('"' . md5('5f2b1c:fp7:1800000000') . '"', $propFind->get('{DAV:}getetag'));
	}

	public function testFolderWithoutSaltKeepsItsEtag(): void {
		$this->guard->method('hasEtagSalts')->willReturn(true);
		$this->guard->method('etagSaltFor')->willReturn(null);

		$propFind = $this->propFind();
		$this->plugin()->propFind($propFind, $this->node(Directory::class, 40, 'files/F/b'));

		$this->assertSame(self::ETAG, $propFind->get('{DAV:}getetag'));
	}

	public function testUserWithoutTripsCostsNoLookupPerFolder(): void {
		$this->guard->method('hasEtagSalts')->willReturn(false);
		$this->guard->expects($this->never())->method('etagSaltFor');

		$propFind = $this->propFind();
		$this->plugin()->propFind($propFind, $this->node(Directory::class, 30, 'files/F/a'));

		$this->assertSame(self::ETAG, $propFind->get('{DAV:}getetag'));
	}

	public function testFilesNeverGetAnotherEtag(): void {
		// A file's etag also comes with GET: a different one in PROPFIND would make the
		// client download it again and again.
		$this->guard->method('hasEtagSalts')->willReturn(true);
		$this->guard->expects($this->never())->method('etagSaltFor');

		$propFind = $this->propFind();
		$this->plugin()->propFind($propFind, $this->node(File::class, 31, 'files/F/a/x.txt'));

		$this->assertSame(self::ETAG, $propFind->get('{DAV:}getetag'));
	}

	public function testEtagPollSkipsTheProtectionChecks(): void {
		// The desktop client polls the root's etag every 30 s: getetag only.
		$this->guard->method('hasEtagSalts')->willReturn(false);
		$this->checker->expects($this->never())->method('isProtected');
		$this->checker->expects($this->never())->method('hasProtectedDescendant');
		$this->guard->expects($this->never())->method('hasActiveTrips');

		$propFind = new PropFind('files/alice', ['{DAV:}getetag']);
		$propFind->handle('{DAV:}getetag', self::ETAG);
		$this->plugin()->propFind($propFind, $this->node(Directory::class, 10, 'files'));

		$this->assertSame(self::ETAG, $propFind->get('{DAV:}getetag'));
	}

	public function testListingWithoutDeleteBecauseOfATripIsRecordedAfterTheResponse(): void {
		$this->guard->method('hasEtagSalts')->willReturn(false);
		$this->guard->method('hasActiveTrips')->willReturn(true);
		$this->guard->method('tripsCovering')->willReturn([7]);

		$nodes = [
			'files/alice/F/b' => $this->node(Directory::class, 40, 'files/F/b'),
			'files/alice/F' => $this->node(Directory::class, 20, 'files/F'),
			'files/alice' => $this->node(Directory::class, 10, 'files'),
			'files' => new SimpleCollection('files'),
		];
		$tree = $this->createMock(Tree::class);
		$tree->method('getNodeForPath')->willReturnCallback(static fn (string $path) => $nodes[$path]);
		$server = new Server($tree);
		$server->setBaseUri('/');
		$server->httpRequest = new Request('PROPFIND', '/files/alice/F/b');

		$plugin = $this->plugin();
		$plugin->initialize($server);
		$propFind = $this->propFind();
		$plugin->propFind($propFind, $this->node(File::class, 41, 'files/F/b/y.txt'));
		$this->assertSame('RGNVCK', $propFind->get('{http://owncloud.org/ns}permissions'), 'The trip took the delete permission');

		$this->guard->expects($this->once())->method('recordListed')->with('alice', [7], [40, 20, 10]);
		$plugin->recordListedFolders();
		$plugin->recordListedFolders();
	}

	public function testFilesAppLearnsUntilWhenDeletingIsPaused(): void {
		$this->guard->method('hasEtagSalts')->willReturn(false);
		$this->guard->method('hasActiveTrips')->willReturn(true);
		$this->guard->method('tripsCovering')->willReturn([7]);
		$this->guard->method('pausedUntil')->with('alice', [7])->willReturn(1_800_003_600);

		$propFind = new PropFind('files/alice/F/b/y.txt', [ProtectionPropertyPlugin::PROP_DELETION_PAUSED_UNTIL]);
		$this->plugin()->propFind($propFind, $this->node(File::class, 41, 'files/F/b/y.txt'));

		$this->assertSame('1800003600', $propFind->get(ProtectionPropertyPlugin::PROP_DELETION_PAUSED_UNTIL));
	}

	public function testNothingIsPausedWithoutATrip(): void {
		$this->guard->method('hasEtagSalts')->willReturn(false);
		$this->guard->method('hasActiveTrips')->willReturn(false);
		$this->guard->expects($this->never())->method('pausedUntil');

		$propFind = new PropFind('files/alice/F/b/y.txt', [ProtectionPropertyPlugin::PROP_DELETION_PAUSED_UNTIL]);
		$this->plugin()->propFind($propFind, $this->node(File::class, 41, 'files/F/b/y.txt'));

		$this->assertSame('', $propFind->get(ProtectionPropertyPlugin::PROP_DELETION_PAUSED_UNTIL));
	}
}
