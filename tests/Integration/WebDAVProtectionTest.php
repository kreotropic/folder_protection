<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Integration tests that simulate the exact WebDAV operations performed by the
 * Nextcloud Windows desktop client when interacting with protected folders.
 *
 * Prerequisites (set via environment variables):
 *   FP_TEST_BASE_URL  — Nextcloud base URL  (default: http://localhost:8080)
 *   FP_TEST_USER      — Admin user           (default: ncadmin)
 *   FP_TEST_PASSWORD  — Admin password       (REQUIRED — tests are skipped if absent)
 *
 * Run with:
 *   vendor/bin/phpunit -c phpunit.integration.xml
 */
class WebDAVProtectionTest extends TestCase {

	private string $baseUrl;
	private string $user;
	private string $password;
	private string $davBase;   // WebDAV root for the test user
	private string $apiBase;   // Folder Protection REST API base

	/** IDs of protections created during tests — cleaned up in tearDown */
	private array $createdProtectionIds = [];

	/** WebDAV paths created during tests — cleaned up in tearDown */
	private array $createdDavPaths = [];

	/** Unique suffix to avoid name collisions between test runs */
	private string $runId;

	/** @var list<callable(): mixed> undone in tearDown, last first (users, groups, Team folder access) */
	private array $cleanups = [];

	// -------------------------------------------------------------------------
	// PHPUnit lifecycle
	// -------------------------------------------------------------------------

	protected function setUp(): void {
		$password = getenv('FP_TEST_PASSWORD');
		if ($password === false || $password === '') {
			$this->markTestSkipped(
				'Set FP_TEST_PASSWORD to run integration tests. '
				. 'Example: FP_TEST_PASSWORD=secret vendor/bin/phpunit -c phpunit.integration.xml'
			);
		}

		$this->baseUrl = rtrim(getenv('FP_TEST_BASE_URL') ?: 'http://localhost:8080', '/');
		$this->user = getenv('FP_TEST_USER') ?: 'ncadmin';
		$this->password = $password;
		$this->runId = substr(md5((string)microtime(true)), 0, 6);
		$this->davBase = $this->baseUrl . '/remote.php/dav/files/' . $this->user;
		$this->apiBase = $this->baseUrl . '/apps/folder_protection';

		// Verify the server is reachable
		$status = $this->dav('PROPFIND', '/', [], null, 1);
		if ($status['http_code'] === 0) {
			$this->markTestSkipped("Nextcloud server not reachable at {$this->baseUrl}");
		}
	}

	protected function tearDown(): void {
		// Remove protections created during tests
		foreach ($this->createdProtectionIds as $id) {
			$this->api('POST', '/api/unprotect', ['id' => $id]);
		}
		$this->createdProtectionIds = [];

		// Delete folders created during tests (reverse order for nested paths)
		foreach (array_reverse($this->createdDavPaths) as $path) {
			$this->dav('DELETE', $path);
		}
		$this->createdDavPaths = [];

		foreach (array_reverse($this->cleanups) as $cleanup) {
			$cleanup();
		}
		$this->cleanups = [];
	}

	// -------------------------------------------------------------------------
	// Tests — DELETE
	// -------------------------------------------------------------------------

	public function testDeleteProtectedFolderIsBlocked(): void {
		$this->setupProtectedFolder("/TestProt_Delete_{$this->runId}");

		$response = $this->dav('DELETE', "/TestProt_Delete_{$this->runId}");

		$this->assertSame(403, $response['http_code'],
			'DELETE of protected folder must return 403');
		$this->assertFolderExists("/TestProt_Delete_{$this->runId}",
			'Protected folder must still exist after blocked DELETE');
	}

	// -------------------------------------------------------------------------
	// Tests — MOVE
	// -------------------------------------------------------------------------

	public function testMoveProtectedFolderOutOfScopeIsBlocked(): void {
		$this->createFolder("/TestProt_Move_Parent_{$this->runId}");
		$this->createFolder("/TestProt_Move_Parent_{$this->runId}/Protected");
		$this->protectPath("/files/TestProt_Move_Parent_{$this->runId}/Protected");

		$response = $this->dav('MOVE', "/TestProt_Move_Parent_{$this->runId}/Protected", [
			'Destination' => $this->davBase . "/TestProt_Move_Parent_{$this->runId}/Protected_Moved",
		]);
		// Cleanup: the destination may or may not have been created
		$this->createdDavPaths[] = "/TestProt_Move_Parent_{$this->runId}/Protected_Moved";

		$this->assertSame(403, $response['http_code'],
			'MOVE of protected folder must return 403');
		$this->assertFolderExists("/TestProt_Move_Parent_{$this->runId}/Protected",
			'Protected folder must remain at original location');
	}

	public function testMoveProtectedFolderIntoNormalFolderIsBlocked(): void {
		$this->createFolder("/TestProt_MoveIntoNormal_Protected_{$this->runId}");
		$this->createFolder("/TestProt_MoveIntoNormal_Target_{$this->runId}");
		$this->protectPath("/files/TestProt_MoveIntoNormal_Protected_{$this->runId}");

		$response = $this->dav('MOVE', "/TestProt_MoveIntoNormal_Protected_{$this->runId}", [
			'Destination' => $this->davBase . "/TestProt_MoveIntoNormal_Target_{$this->runId}/TestProt_MoveIntoNormal_Protected_{$this->runId}",
		]);
		$this->createdDavPaths[] = "/TestProt_MoveIntoNormal_Target_{$this->runId}/TestProt_MoveIntoNormal_Protected_{$this->runId}";

		$this->assertSame(403, $response['http_code'],
			'Dragging a protected folder into a normal folder must return 403');
		$this->assertFolderExists("/TestProt_MoveIntoNormal_Protected_{$this->runId}",
			'Protected folder must remain at original location');
		$this->assertFolderNotExists("/TestProt_MoveIntoNormal_Target_{$this->runId}/TestProt_MoveIntoNormal_Protected_{$this->runId}",
			'Protected folder must not appear inside the target folder');
	}

	public function testMoveNestedProtectedFolderIntoNormalFolderIsBlocked(): void {
		// Protected folder is NOT at root: /Parent/Sub/Protected
		$this->createFolder("/TestProt_NestedParent_{$this->runId}");
		$this->createFolder("/TestProt_NestedParent_{$this->runId}/Sub");
		$this->createFolder("/TestProt_NestedParent_{$this->runId}/Sub/Protected");
		$this->createFolder("/TestProt_NestedTarget_{$this->runId}");
		$this->protectPath("/files/TestProt_NestedParent_{$this->runId}/Sub/Protected");

		$response = $this->dav('MOVE', "/TestProt_NestedParent_{$this->runId}/Sub/Protected", [
			'Destination' => $this->davBase . "/TestProt_NestedTarget_{$this->runId}/Protected",
		]);
		$this->createdDavPaths[] = "/TestProt_NestedTarget_{$this->runId}/Protected";

		$this->assertSame(403, $response['http_code'],
			'MOVE of nested protected folder into normal folder must return 403');
		$this->assertFolderExists("/TestProt_NestedParent_{$this->runId}/Sub/Protected",
			'Protected folder must remain at original nested location');
		$this->assertFolderNotExists("/TestProt_NestedTarget_{$this->runId}/Protected",
			'No copy must be created at destination');
	}

	public function testMoveProtectedSubfolderInsideTeamFolderIsBlocked(): void {
		// Uses the existing "team" group folder (mount point: /team/)
		// Path in DB: /files/team/Sub (no username)
		$sub = '/team/TestProt_TeamSub_' . $this->runId;
		$this->createFolder($sub);
		$this->protectPath('/files/team/TestProt_TeamSub_' . $this->runId);

		$this->createFolder('/TestProt_TeamTarget_' . $this->runId);

		$response = $this->dav('MOVE', $sub, [
			'Destination' => $this->davBase . '/TestProt_TeamTarget_' . $this->runId . '/TestProt_TeamSub_' . $this->runId,
		]);
		$this->createdDavPaths[] = '/TestProt_TeamTarget_' . $this->runId . '/TestProt_TeamSub_' . $this->runId;

		$this->assertSame(403, $response['http_code'],
			'MOVE of protected subfolder inside team folder into normal folder must return 403');
		$this->assertFolderExists($sub,
			'Protected subfolder must remain inside the team folder');
		$this->assertFolderNotExists('/TestProt_TeamTarget_' . $this->runId . '/TestProt_TeamSub_' . $this->runId,
			'No copy must be created outside the team folder');
	}

	public function testMoveProtectedSubfolderInsideExternalStorageIsBlocked(): void {
		// Uses the existing "exttest" external storage (Local, mount point: /exttest/)
		// Path in DB: /files/exttest/Sub (no username, same convention as group folders)
		$sub = '/exttest/TestProt_ExtSub_' . $this->runId;
		$this->createFolder($sub);
		$this->protectPath('/files/exttest/TestProt_ExtSub_' . $this->runId);

		$this->createFolder('/TestProt_ExtTarget_' . $this->runId);

		$response = $this->dav('MOVE', $sub, [
			'Destination' => $this->davBase . '/TestProt_ExtTarget_' . $this->runId . '/TestProt_ExtSub_' . $this->runId,
		]);
		$this->createdDavPaths[] = '/TestProt_ExtTarget_' . $this->runId . '/TestProt_ExtSub_' . $this->runId;

		$this->assertSame(403, $response['http_code'],
			'MOVE of protected subfolder inside external storage into normal folder must return 403');
		$this->assertFolderExists($sub,
			'Protected subfolder must remain inside external storage');
		$this->assertFolderNotExists('/TestProt_ExtTarget_' . $this->runId . '/TestProt_ExtSub_' . $this->runId,
			'No copy must be created outside the external storage');
	}

	public function testMoveInsideProtectedFolderIsAllowed(): void {
		// Renaming a file that already exists INSIDE a protected folder must still work.
		$this->createFolder("/TestProt_MoveInside_{$this->runId}");
		$this->createFile("/TestProt_MoveInside_{$this->runId}/original.txt", 'content');
		$this->protectPath("/files/TestProt_MoveInside_{$this->runId}");

		$response = $this->dav('MOVE', "/TestProt_MoveInside_{$this->runId}/original.txt", [
			'Destination' => $this->davBase . "/TestProt_MoveInside_{$this->runId}/renamed.txt",
		]);
		$this->createdDavPaths[] = "/TestProt_MoveInside_{$this->runId}/renamed.txt";

		$this->assertContains($response['http_code'], [201, 204],
			'MOVE within protected folder scope must be allowed');
	}

	public function testMoveInsideProtectedTeamFolderIsAllowed(): void {
		// Regression test for issue #18. Protecting a Team folder through the
		// admin picker always stores it as /__groupfolders/{id} — AdminController
		// itself calls the /files/{mountPoint} form "incomplete protection"
		// that "does NOT protect the actual group folder from DAV operations"
		// (see listGroupFolders()) — so this test protects the same way a real
		// admin does, unlike testMoveProtectedSubfolderInsideTeamFolderIsBlocked
		// above, which predates this test and uses the /files/team/ form.
		//
		// With only the folder's root protected in that (correct) format,
		// renaming something inside it — not itself protected — was wrongly
		// rejected. Cause: the MOVE destination doesn't exist yet, so
		// getNodeForPath() fails and path-candidate resolution fell back to
		// the mount-point form only — never producing the /__groupfolders/{id}
		// form the protection is actually stored under — so the "same
		// protected scope" carve-out in beforeMove() could never match for a
		// destination inside a Team folder, even though the equivalent
		// personal-folder case (testMoveInsideProtectedFolderIsAllowed)
		// always worked.
		$groupFolderPath = $this->resolveGroupFolderPath('team');
		$sub = '/team/TestProt_TeamMoveInside_' . $this->runId;
		$this->createFolder($sub);
		$this->createFile($sub . '/original.txt', 'content');
		$this->protectPath($groupFolderPath . '/TestProt_TeamMoveInside_' . $this->runId);

		$response = $this->dav('MOVE', $sub . '/original.txt', [
			'Destination' => $this->davBase . $sub . '/renamed.txt',
		]);
		$this->createdDavPaths[] = $sub . '/renamed.txt';
		$this->createdDavPaths[] = $sub;

		$this->assertContains($response['http_code'], [201, 204],
			'MOVE within a protected Team folder scope must be allowed');
		$this->assertFolderNotExists($sub . '/original.txt',
			'Original file must be gone after a successful rename');
	}

	// -------------------------------------------------------------------------
	// Tests — COPY
	// -------------------------------------------------------------------------

	public function testContentOfAProtectedFolderCanBeCopiedOut(): void {
		// A copy takes nothing away from the protected folder.
		$folder = "/TestProt_CopyOut_{$this->runId}";
		$this->setupProtectedFolder($folder);
		$this->createFile("$folder/a.txt", 'content');
		$this->createFolder("$folder/Sub");
		$this->createFile("$folder/Sub/b.txt", 'content');

		$file = $this->dav('COPY', "$folder/a.txt", ['Destination' => $this->davBase . "/TestFree_CopyOut_{$this->runId}.txt"]);
		$this->createdDavPaths[] = "/TestFree_CopyOut_{$this->runId}.txt";
		$sub = $this->dav('COPY', "$folder/Sub", ['Destination' => $this->davBase . "/TestFree_CopyOutSub_{$this->runId}"]);
		$this->createdDavPaths[] = "/TestFree_CopyOutSub_{$this->runId}";

		$this->assertSame(201, $file['http_code'], 'A file can be copied out of a protected folder');
		$this->assertSame(201, $sub['http_code'], 'So can a folder with no protected folder inside');
		$this->assertFolderExists("/TestFree_CopyOutSub_{$this->runId}/b.txt");
		$this->assertFolderExists("$folder/Sub/b.txt", 'The source stays where it was');
	}

	public function testFolderContainingAProtectedOneCannotBeCopied(): void {
		$parent = "/TestProt_CopyParent_{$this->runId}";
		$this->createFolder($parent);
		$this->setupProtectedFolder("$parent/Prot");

		$response = $this->dav('COPY', $parent, ['Destination' => $this->davBase . "/TestProt_CopyParent_{$this->runId}_Dest"]);
		$this->createdDavPaths[] = "/TestProt_CopyParent_{$this->runId}_Dest";

		$this->assertSame(423, $response['http_code']);
		$this->assertStringContainsString('contains protected folders and cannot be copied', $response['body']);
		$this->assertFolderNotExists("/TestProt_CopyParent_{$this->runId}_Dest");
	}

	public function testCopyAndMoveFromAProtectedFolderIntoAProtectedTeamFolder(): void {
		// Home storage → Team folder storage: the storage layer used to look at the
		// source only, and refused what the DAV layer had allowed.
		$folder = "/TestProt_CopyToTeam_{$this->runId}";
		$this->setupProtectedFolder($folder);
		$this->createFile("$folder/a.txt", 'content');
		$this->createFile("$folder/b.txt", 'content');
		$name = "TestProt_CopyTeamDst_{$this->runId}";
		$this->createFolder("/team/$name");
		$this->protectPath($this->resolveGroupFolderPath('team') . "/$name");

		$copy = $this->dav('COPY', "$folder/a.txt", ['Destination' => $this->davBase . "/team/$name/a.txt"]);
		$move = $this->dav('MOVE', "$folder/b.txt", ['Destination' => $this->davBase . "/team/$name/b.txt"]);
		$this->createdDavPaths[] = "/team/$name/a.txt";
		$this->createdDavPaths[] = "/team/$name/b.txt";

		$this->assertSame(201, $copy['http_code'], 'COPY between protected folders across storages: ' . $copy['body']);
		$this->assertSame(201, $move['http_code'], 'MOVE between protected folders across storages: ' . $move['body']);
		$this->assertFolderExists("/team/$name/a.txt");
		$this->assertFolderExists("/team/$name/b.txt");
	}

	// -------------------------------------------------------------------------
	// Tests — content of a protected folder (upload / delete into the trash bin)
	// -------------------------------------------------------------------------

	public function testUploadIntoProtectedFolderIsAllowed(): void {
		// A PUT writes a .part file next to the target and then moves it onto the real
		// name with moveFromStorage(); that move must count as "inside the scope".
		$folder = "/TestProt_Upload_{$this->runId}";
		$this->setupProtectedFolder($folder);

		$response = $this->dav('PUT', "$folder/new.txt", ['Content-Type' => 'text/plain'], 'content');
		$this->createdDavPaths[] = "$folder/new.txt";

		$this->assertSame(201, $response['http_code'],
			'Uploading a new file into a protected folder must be allowed');
	}

	public function testDeleteFileInsideProtectedFolderGoesToTrash(): void {
		// files_trashbin "deletes" by moving the item into files_trashbin/. If that move
		// is refused, the trash bin deletes the original permanently instead.
		$folder = "/TestProt_TrashFile_{$this->runId}";
		$file = "doomed_{$this->runId}.txt";
		$this->createFolder($folder);
		$this->createFile("$folder/$file", 'content');
		$this->protectPath('/files' . $folder);

		$response = $this->dav('DELETE', "$folder/$file");

		$this->assertSame(204, $response['http_code'],
			'Deleting a file inside a protected folder must succeed');
		$this->assertInTrash($file, 'The deleted file must be in the trash bin, not gone for good');
		$this->assertFolderExists($folder, 'The protected folder itself must survive');
	}

	public function testDeleteSubfolderInsideProtectedFolderGoesToTrash(): void {
		$folder = "/TestProt_TrashDir_{$this->runId}";
		$sub = "Sub_{$this->runId}";
		$this->createFolder($folder);
		$this->createFolder("$folder/$sub");
		$this->createFile("$folder/$sub/inner.txt", 'content');
		$this->protectPath('/files' . $folder);

		$response = $this->dav('DELETE', "$folder/$sub");

		$this->assertSame(204, $response['http_code'],
			'Deleting a subfolder of a protected folder must succeed (not 403 after deleting it)');
		$this->assertInTrash($sub, 'The deleted subfolder must be in the trash bin, not gone for good');
	}

	// -------------------------------------------------------------------------
	// Tests — mass deletion guard
	// -------------------------------------------------------------------------

	public function testGuardStopsMassDeletionAndRestores(): void {
		$folder = "/TestProt_Guard_{$this->runId}";
		$this->createFolder($folder);
		for ($i = 1; $i <= 5; $i++) {
			$this->createFile("$folder/f$i.txt", "content $i");
		}
		$this->protectPath('/files' . $folder);

		$this->withGuard(3, 0, function () use ($folder): void {
			for ($i = 1; $i <= 3; $i++) {
				$this->assertSame(204, $this->dav('DELETE', "$folder/f$i.txt")['http_code'], "Deletion $i is under the limit");
			}
			$this->assertSame(403, $this->dav('DELETE', "$folder/f4.txt")['http_code'], 'Deletion past the limit must be refused');
			$this->assertFolderExists("$folder/f4.txt", 'The refused file must still exist');

			// The desktop client must see the content as non-deletable, so it restores
			// instead of retrying the DELETE.
			$this->assertStringNotContainsString('D', $this->permissionsOf("$folder/f5.txt"));

			$trip = $this->findTrip('/files' . $folder);
			$this->assertNotNull($trip, 'The trip must be listed for the admin');
			$this->assertSame(ltrim($folder, '/'), $trip['visibleRoot']);
			$this->assertSame(3, $trip['deletedCount']);

			$restore = json_decode($this->ocs('POST', "/api/v1/guard/{$trip['id']}/restore", true)['body'], true);
			$this->assertSame(3, $restore['ocs']['data']['restored'] ?? null, 'The three deleted files must be restored');
			$this->assertFolderExists("$folder/f1.txt", 'f1 must be back');

			$this->assertSame(200, $this->ocs('POST', "/api/v1/guard/{$trip['id']}/release")['http_code']);
			$this->assertStringContainsString('D', $this->permissionsOf("$folder/f5.txt"), 'Delete permission must be back after release');
			$this->assertSame(204, $this->dav('DELETE', "$folder/f5.txt")['http_code'], 'Deleting must work again after release');
		});
	}

	public function testContentOfAProtectedFolderCanBeMovedOut(): void {
		$folder = "/TestProt_MoveOut_{$this->runId}";
		$this->setupProtectedFolder($folder);
		$this->createFile("$folder/a.txt", 'content');
		$this->createFolder("$folder/Sub");
		$this->createFile("$folder/Sub/b.txt", 'content');

		$file = $this->dav('MOVE', "$folder/a.txt", ['Destination' => $this->davBase . "/TestFree_MoveOut_{$this->runId}.txt"]);
		$this->createdDavPaths[] = "/TestFree_MoveOut_{$this->runId}.txt";
		$sub = $this->dav('MOVE', "$folder/Sub", ['Destination' => $this->davBase . "/TestFree_MoveOutSub_{$this->runId}"]);
		$this->createdDavPaths[] = "/TestFree_MoveOutSub_{$this->runId}";

		$this->assertSame(201, $file['http_code'], 'A file can be moved out of a protected folder: ' . $file['body']);
		$this->assertSame(201, $sub['http_code'], 'So can a folder with no protected folder inside: ' . $sub['body']);
		$this->assertFolderExists("/TestFree_MoveOutSub_{$this->runId}/b.txt");
		$this->assertFolderNotExists("$folder/a.txt");
	}

	public function testGuardCountsMovesOutOfAProtectedFolder(): void {
		// Moving out takes items away from the protected folder like deleting them.
		$folder = "/TestProt_GuardMove_{$this->runId}";
		$this->createFolder($folder);
		for ($i = 1; $i <= 5; $i++) {
			$this->createFile("$folder/f$i.txt", "content $i");
		}
		$this->protectPath('/files' . $folder);

		$this->withGuard(3, 0, function () use ($folder): void {
			for ($i = 1; $i <= 3; $i++) {
				$response = $this->dav('MOVE', "$folder/f$i.txt", ['Destination' => $this->davBase . "/TestFree_GuardMove_{$this->runId}_f$i.txt"]);
				$this->createdDavPaths[] = "/TestFree_GuardMove_{$this->runId}_f$i.txt";
				$this->assertSame(201, $response['http_code'], "Move $i is under the limit");
			}
			$refused = $this->dav('MOVE', "$folder/f4.txt", ['Destination' => $this->davBase . "/TestFree_GuardMove_{$this->runId}_f4.txt"]);
			$this->createdDavPaths[] = "/TestFree_GuardMove_{$this->runId}_f4.txt";
			$this->assertSame(403, $refused['http_code'], 'A move past the limit must be refused');
			$this->assertStringContainsString('Too many deletions', $refused['body']);
			$this->assertFolderExists("$folder/f4.txt", 'The refused file stays in place');
			$this->assertFolderNotExists("/TestFree_GuardMove_{$this->runId}_f4.txt");

			$trip = $this->findTrip('/files' . $folder);
			$this->assertNotNull($trip);
			$this->assertSame(3, $trip['deletedCount']);
		});
	}

	public function testGuardCountsRenamesInsideAProtectedFolder(): void {
		// By design: a mass rename (ransomware through a sync client) is stopped too.
		$folder = "/TestProt_GuardRename_{$this->runId}";
		$this->createFolder($folder);
		for ($i = 1; $i <= 4; $i++) {
			$this->createFile("$folder/f$i.txt", "content $i");
		}
		$this->protectPath('/files' . $folder);

		$this->withGuard(3, 0, function () use ($folder): void {
			for ($i = 1; $i <= 3; $i++) {
				$this->assertSame(201, $this->dav('MOVE', "$folder/f$i.txt", ['Destination' => $this->davBase . "$folder/r$i.txt"])['http_code'], "Rename $i is under the limit");
			}
			$this->assertSame(403, $this->dav('MOVE', "$folder/f4.txt", ['Destination' => $this->davBase . "$folder/r4.txt"])['http_code'], 'A rename past the limit must be refused');
			$this->assertFolderExists("$folder/f4.txt");
		});
	}

	public function testGuardSizeLimitLetsTheCrossingDeletionThrough(): void {
		$folder = "/TestProt_GuardSize_{$this->runId}";
		$this->createFolder($folder);
		$this->createFile("$folder/big.bin", str_repeat('x', 1536 * 1024));
		$this->createFile("$folder/small.txt", 'small');
		$this->protectPath('/files' . $folder);

		$this->withGuard(0, 1, function () use ($folder): void {
			$this->assertSame(204, $this->dav('DELETE', "$folder/big.bin")['http_code'],
				'A single file over the size limit must still be deletable');
			$this->assertSame(403, $this->dav('DELETE', "$folder/small.txt")['http_code'],
				'The deletion after the size limit was crossed must be refused');
		});
	}

	public function testGuardCountsEverythingInsideADeletedSubfolder(): void {
		// A folder sent to the Recycle Bin in Explorer reaches the server as ONE DELETE.
		$folder = "/TestProt_GuardSub_{$this->runId}";
		$this->createFolder($folder);
		$this->createFolder("$folder/Sub");
		for ($i = 1; $i <= 4; $i++) {
			$this->createFile("$folder/Sub/f$i.txt", "content $i");
		}
		$this->protectPath('/files' . $folder);

		$this->withGuard(3, 0, function () use ($folder): void {
			$this->assertSame(403, $this->dav('DELETE', "$folder/Sub")['http_code'],
				'A subfolder holding more items than the limit must be refused as a whole');
			$this->assertFolderExists("$folder/Sub/f4.txt", 'Nothing inside it may be deleted');
			$trip = $this->findTrip('/files' . $folder);
			$this->assertSame(0, $trip['deletedCount'] ?? null);
			$this->assertSame('Sub', $trip['refusedItem'] ?? null);
		});
	}

	public function testGuardRefusesASubfolderOverTheSizeLimit(): void {
		$folder = "/TestProt_GuardSubSize_{$this->runId}";
		$this->createFolder($folder);
		$this->createFolder("$folder/Sub");
		$this->createFile("$folder/Sub/big.bin", str_repeat('x', 1536 * 1024));
		$this->protectPath('/files' . $folder);

		$this->withGuard(0, 1, function () use ($folder): void {
			$this->assertSame(403, $this->dav('DELETE', "$folder/Sub")['http_code'],
				'Unlike a single file, a subfolder over the size limit must be refused');
			$this->assertFolderExists("$folder/Sub/big.bin");
		});
	}

	public function testGuardNotificationActionsAnswerWhatTheDesktopClientExpects(): void {
		// The desktop client removes a notification only when the action's reply is OCS
		// XML with a success statuscode; a repeated click must succeed too.
		$folder = "/TestProt_GuardOcs_{$this->runId}";
		$this->createFolder($folder);
		$this->createFolder("$folder/Sub");
		$this->createFile("$folder/Sub/a.txt", 'a');
		$this->createFile("$folder/Sub/b.txt", 'b');
		$this->protectPath('/files' . $folder);

		$this->withGuard(1, 0, function () use ($folder): void {
			$this->assertSame(403, $this->dav('DELETE', "$folder/Sub")['http_code']);
			$trip = $this->findTrip('/files' . $folder);
			$this->assertNotNull($trip);

			foreach (['first click', 'second click'] as $attempt) {
				$reply = $this->ocs('POST', "/api/v1/guard/{$trip['id']}/release");
				$this->assertStringContainsString('<?xml version="1.0"?>', $reply['body'], $attempt);
				$this->assertMatchesRegularExpression('#<statuscode>(100|200|202)</statuscode>#', $reply['body'], $attempt);
			}
		});
	}

	public function testGuardDoesNotCountMissingItems(): void {
		$folder = "/TestProt_GuardMissing_{$this->runId}";
		$this->createFolder($folder);
		$this->createFile("$folder/real.txt", 'content');
		$this->protectPath('/files' . $folder);

		$this->withGuard(2, 0, function () use ($folder): void {
			for ($i = 1; $i <= 3; $i++) {
				$this->assertSame(404, $this->dav('DELETE', "$folder/missing$i.txt")['http_code']);
			}
			$this->assertSame(204, $this->dav('DELETE', "$folder/real.txt")['http_code'],
				'A DELETE answered with 404 deletes nothing and must not count');
		});
	}

	// -------------------------------------------------------------------------
	// Tests: etags (2.6.1). In a Team folder or a share the file cache is shared,
	// so an etag change there makes every client of every user re-read the folder.
	// -------------------------------------------------------------------------

	public function testGuardTripChangesNoEtagSeenByAnotherUserOfTheFolder(): void {
		$folder = "/TestProt_GuardIso_{$this->runId}";
		$this->createGuardTree($folder);
		$this->protectPath('/files' . $folder);
		[$other, $otherPassword] = $this->createUser();
		$target = $this->shareWith($folder, $other);

		$this->assertGuardOnlyChangesTheStoppedUsersEtags($folder, '/files' . $folder, $other, $otherPassword, $target);
	}

	public function testGuardTripInTeamFolderChangesNoEtagSeenByOtherMembers(): void {
		// The incident of 2026-12-02: a trip in a Team folder re-tagged it for every member.
		$gfPath = $this->resolveGroupFolderPath('team');
		$name = "TestProt_GuardIsoTeam_{$this->runId}";
		$folder = "/team/$name";
		$this->createGuardTree($folder);
		$this->protectPath($gfPath . '/' . $name);
		[$other, $otherPassword] = $this->createUser();
		$this->addToTeamFolder((int)substr($gfPath, strlen('/__groupfolders/')), $other);

		$this->assertGuardOnlyChangesTheStoppedUsersEtags($folder, $gfPath . '/' . $name, $other, $otherPassword, $folder);
	}

	public function testRefusedDeleteOfAFolderHoldingAProtectedOneTouchesOnlyItsPath(): void {
		$folder = "/TestProt_RefuseEtag_{$this->runId}";
		$this->createFolder($folder);
		$this->createFolder("$folder/C");
		$this->createFolder("$folder/C/Prot");
		$this->createFolder("$folder/C/Prot/Deep");
		$this->createFile("$folder/C/Prot/f.txt", 'f');
		$this->createFile("$folder/C/other.txt", 'o');
		$this->protectPath("/files$folder/C/Prot");
		[$other, $otherPassword] = $this->createUser();
		$target = $this->shareWith($folder, $other);

		$paths = ['', '/C', '/C/Prot', '/C/Prot/Deep', '/C/Prot/f.txt', '/C/other.txt'];
		$before = $this->stateOf($target, $paths, $other, $otherPassword);

		$this->assertSame(403, $this->dav('DELETE', "$folder/C")['http_code']);

		$after = $this->stateOf($target, $paths, $other, $otherPassword);
		$this->assertNotSame($before['/C']['etag'], $after['/C']['etag'], 'The refused folder is re-read');
		$this->assertNotSame($before['']['etag'], $after['']['etag'], 'And the folders above it, so that clients walk down to it');
		foreach (['/C/Prot', '/C/Prot/Deep', '/C/Prot/f.txt', '/C/other.txt'] as $path) {
			$this->assertSame($before[$path]['etag'], $after[$path]['etag'], "Nothing below the refused folder changes ($path)");
		}
		foreach ($paths as $path) {
			$this->assertSame($before[$path]['modified'], $after[$path]['modified'], "No modification time changes ($path)");
		}
	}

	public function testCopyProtectedFolderIsBlocked(): void {
		$this->setupProtectedFolder("/TestProt_Copy_{$this->runId}");

		$response = $this->dav('COPY', "/TestProt_Copy_{$this->runId}", [
			'Destination' => $this->davBase . "/TestProt_Copy_{$this->runId}_Dest",
		]);
		$this->createdDavPaths[] = "/TestProt_Copy_{$this->runId}_Dest";

		$this->assertSame(423, $response['http_code'],
			'COPY of protected folder must return 423 Locked');
		$this->assertFolderNotExists("/TestProt_Copy_{$this->runId}_Dest",
			'Copy destination must not be created');
	}

	// -------------------------------------------------------------------------
	// Tests — MKCOL name reuse
	// -------------------------------------------------------------------------

	/**
	 * Protection is path-based, so a protected folder at /Parent/Name must not
	 * reserve the name "Name" anywhere else on the server. This used to be blocked
	 * to stop the Windows client leaving a stepping-stone folder behind; that is
	 * now handled by deleting the empty stepping-stone when the MOVE is rejected
	 * (see testWindowsClientMoveSequenceNoOrphanedFolder), which does not punish
	 * every unrelated user who wants a folder with the same name.
	 */
	public function testMKCOLWithSameBasenameAsProtectedFolderIsAllowed(): void {
		$this->createFolder("/TestProt_BasenameParent_{$this->runId}");
		$this->createFolder("/TestProt_BasenameParent_{$this->runId}/UniqueFolder99_{$this->runId}");
		$this->protectPath("/files/TestProt_BasenameParent_{$this->runId}/UniqueFolder99_{$this->runId}");

		// Same basename, different location — unrelated to the protected path
		$response = $this->dav('MKCOL', "/UniqueFolder99_{$this->runId}");
		$this->createdDavPaths[] = "/UniqueFolder99_{$this->runId}";

		$this->assertContains($response['http_code'], [201, 405],
			'MKCOL reusing a protected folder name elsewhere must be allowed');
		$this->assertFolderExists("/UniqueFolder99_{$this->runId}",
			'Folder reusing the name must actually be created');
	}

	/**
	 * Creating a subfolder INSIDE a protected folder must remain allowed.
	 */
	public function testMKCOLInsideProtectedFolderIsAllowed(): void {
		$this->setupProtectedFolder("/TestProt_InternalMKCOL_{$this->runId}");

		$response = $this->dav('MKCOL', "/TestProt_InternalMKCOL_{$this->runId}/SubFolder");
		$this->createdDavPaths[] = "/TestProt_InternalMKCOL_{$this->runId}/SubFolder";

		$this->assertContains($response['http_code'], [201, 405],
			'MKCOL inside protected folder must be allowed (201) or already exists (405)');
	}

	// -------------------------------------------------------------------------
	// Tests — Full Windows client sequence (MKCOL + MOVE)
	// -------------------------------------------------------------------------

	/**
	 * Simulates the exact sequence the Windows desktop client uses when moving
	 * a protected folder:
	 *   1. MKCOL at destination (pre-creates empty stepping-stone)
	 *   2. MOVE source → destination
	 *
	 * Step 1 is allowed — the server cannot tell an innocent new folder from a
	 * stepping-stone until the MOVE arrives. Step 2 is rejected, and rejecting it
	 * takes the now-pointless empty folder with it, so nothing is left behind.
	 */
	public function testWindowsClientMoveSequenceNoOrphanedFolder(): void {
		// Setup: create /Tests_Win_{$this->runId}/ProtectedFolder_{$this->runId} and protect it
		$this->createFolder("/Tests_Win_{$this->runId}");
		$this->createFolder("/Tests_Win_{$this->runId}/ProtectedFolder_{$this->runId}");
		$this->protectPath("/files/Tests_Win_{$this->runId}/ProtectedFolder_{$this->runId}");

		// Step 1 (Windows client): MKCOL destination at root — allowed
		$mkcolResponse = $this->dav('MKCOL', "/ProtectedFolder_{$this->runId}");
		$this->createdDavPaths[] = "/ProtectedFolder_{$this->runId}";

		$this->assertContains($mkcolResponse['http_code'], [201, 405],
			'Step 1 — MKCOL at the destination is allowed');

		// Step 2 (Windows client): MOVE — must be BLOCKED
		$moveResponse = $this->dav('MOVE', "/Tests_Win_{$this->runId}/ProtectedFolder_{$this->runId}", [
			'Destination' => $this->davBase . "/ProtectedFolder_{$this->runId}",
		]);

		$this->assertSame(403, $moveResponse['http_code'],
			'Step 2 — Windows MOVE must be blocked');
		$this->assertFolderExists("/Tests_Win_{$this->runId}/ProtectedFolder_{$this->runId}",
			'Step 2 — Original folder must still exist at source');
		$this->assertFolderNotExists("/ProtectedFolder_{$this->runId}",
			'Step 2 — Empty stepping-stone must be cleaned up at destination');
	}

	// -------------------------------------------------------------------------
	// Tests — Regression: unprotected folders work normally
	// -------------------------------------------------------------------------

	public function testUnprotectedFolderCanBeMoved(): void {
		$this->createFolder("/TestFree_Move_Src_{$this->runId}");

		$response = $this->dav('MOVE', "/TestFree_Move_Src_{$this->runId}", [
			'Destination' => $this->davBase . "/TestFree_Move_Dst_{$this->runId}",
		]);
		$this->createdDavPaths[] = "/TestFree_Move_Dst_{$this->runId}";

		$this->assertContains($response['http_code'], [201, 204],
			'MOVE of unprotected folder must succeed');
	}

	public function testUnprotectedFolderCanBeCopied(): void {
		$this->createFolder("/TestFree_Copy_Src_{$this->runId}");

		$response = $this->dav('COPY', "/TestFree_Copy_Src_{$this->runId}", [
			'Destination' => $this->davBase . "/TestFree_Copy_Dst_{$this->runId}",
		]);
		$this->createdDavPaths[] = "/TestFree_Copy_Dst_{$this->runId}";

		$this->assertContains($response['http_code'], [201, 204],
			'COPY of unprotected folder must succeed');
	}

	public function testUnprotectedFolderCanBeDeleted(): void {
		$this->createFolder("/TestFree_Delete_{$this->runId}");

		$response = $this->dav('DELETE', "/TestFree_Delete_{$this->runId}");

		$this->assertContains($response['http_code'], [204, 404],
			'DELETE of unprotected folder must succeed');
		// Remove from cleanup list since it was already deleted
		$this->createdDavPaths = array_filter(
			$this->createdDavPaths,
			fn ($p) => $p !== "/TestFree_Delete_{$this->runId}"
		);
	}

	// -------------------------------------------------------------------------
	// Setup helpers
	// -------------------------------------------------------------------------

	/** Create a folder and register it for cleanup. */
	private function createFolder(string $davPath): void {
		$this->dav('MKCOL', $davPath);
		$this->createdDavPaths[] = $davPath;
	}

	/** Create a text file and register it for cleanup. */
	private function createFile(string $davPath, string $content = ''): void {
		$this->dav('PUT', $davPath, ['Content-Type' => 'text/plain'], $content);
		$this->createdDavPaths[] = $davPath;
	}

	/** Create a folder and protect it via the admin API. */
	private function setupProtectedFolder(string $davPath): void {
		$this->createFolder($davPath);
		$this->protectPath('/files' . $davPath);
	}

	/** Protect a path via the admin API and register the protection ID for cleanup. */
	private function protectPath(string $path, string $reason = 'integration-test'): void {
		$this->api('POST', '/api/protect', ['path' => $path, 'reason' => $reason]);

		// The protect endpoint doesn't return the new ID, so always fetch it via the list.
		// This also handles the case where the path was already protected (e.g. from a
		// previous test run that didn't clean up), ensuring tearDown can always unprotect it.
		$list = json_decode($this->api('GET', '/api/list')['body'], true);
		foreach ($list['folders'] ?? [] as $folder) {
			if ($folder['path'] === $path && !in_array((int)$folder['id'], $this->createdProtectionIds, true)) {
				$this->createdProtectionIds[] = (int)$folder['id'];
				break;
			}
		}
	}

	/**
	 * Resolves a group folder's mount point (e.g. "team") to its
	 * /__groupfolders/{id} path — the form the admin picker actually stores,
	 * as opposed to the /files/{mountPoint} form some older tests use.
	 */
	private function resolveGroupFolderPath(string $mountPoint): string {
		$response = $this->api('GET', '/api/groupfolders');
		$data = json_decode($response['body'], true);
		foreach ($data['folders'] ?? [] as $folder) {
			if ($folder['mountPoint'] === $mountPoint) {
				return $folder['path'];
			}
		}
		$this->fail("Group folder with mount point '$mountPoint' not found — is the fixture set up?");
	}

	// -------------------------------------------------------------------------
	// Assertion helpers
	// -------------------------------------------------------------------------

	private function assertFolderExists(string $davPath, string $message = ''): void {
		$response = $this->dav('PROPFIND', $davPath, [], null, 0);
		$this->assertSame(207, $response['http_code'],
			($message ?: "Folder $davPath should exist") . " (PROPFIND returned {$response['http_code']})");
	}

	private function assertFolderNotExists(string $davPath, string $message = ''): void {
		$response = $this->dav('PROPFIND', $davPath, [], null, 0);
		$this->assertSame(404, $response['http_code'],
			($message ?: "Folder $davPath should NOT exist") . " (PROPFIND returned {$response['http_code']})");
	}

	private function assertInTrash(string $basename, string $message = ''): void {
		$url = $this->baseUrl . '/remote.php/dav/trashbin/' . $this->user . '/trash';
		$response = $this->request('PROPFIND', $url, ['Depth' => '1']);
		$this->assertSame(207, $response['http_code'], 'Trash bin PROPFIND failed');
		$this->assertMatchesRegularExpression(
			'#/trash/' . preg_quote(rawurlencode($basename), '#') . '\.d\d+/?<#',
			$response['body'],
			$message ?: "$basename should be in the trash bin"
		);
	}

	/**
	 * Runs $test with the guard set to the given limits, then releases this user's trips
	 * and puts the previous settings back, whatever happened.
	 */
	private function withGuard(int $maxItems, int $maxMb, callable $test): void {
		$previous = json_decode($this->api('GET', '/api/guard')['body'], true)['settings'];
		if (!($previous['countingAvailable'] ?? true)) {
			$this->markTestSkipped('No memory cache: the guard cannot count deletions');
		}
		$this->api('POST', '/api/guard/settings', [
			'enabled' => true, 'maxItems' => $maxItems, 'maxMb' => $maxMb,
			'windowMinutes' => 10, 'blockHours' => 1,
		]);
		try {
			$test();
		} finally {
			foreach (json_decode($this->api('GET', '/api/guard')['body'], true)['trips'] as $trip) {
				if ($trip['userId'] === $this->user) {
					$this->ocs('POST', "/api/v1/guard/{$trip['id']}/release");
				}
			}
			$this->api('POST', '/api/guard/settings', [
				'enabled' => $previous['enabled'], 'maxItems' => $previous['maxItems'], 'maxMb' => $previous['maxMb'],
				'windowMinutes' => $previous['windowMinutes'], 'blockHours' => $previous['blockHours'],
			]);
		}
	}

	/**
	 * F with a/{x1,x2,x3,x4} and b/y, deleted down to the guard limit of 2 so that the next
	 * deletion trips it.
	 */
	private function createGuardTree(string $folder): void {
		$this->createFolder($folder);
		$this->createFolder("$folder/a");
		$this->createFolder("$folder/b");
		for ($i = 1; $i <= 4; $i++) {
			$this->createFile("$folder/a/x$i.txt", "x$i");
		}
		$this->createFile("$folder/b/y.txt", 'y');
	}

	/**
	 * Trips the guard in $folder as the test user and checks, before the trip, during it
	 * and after the release, that $other (who sees the folder at $otherPath) never sees an
	 * etag change, while the test user's client is sent exactly down the path of the
	 * refused deletion, and at the end also to what it listed during the trip.
	 */
	private function assertGuardOnlyChangesTheStoppedUsersEtags(string $folder, string $protectedPath, string $other, string $otherPassword, string $otherPath): void {
		$this->withGuard(2, 0, function () use ($folder, $protectedPath, $other, $otherPassword, $otherPath): void {
			$this->assertSame(204, $this->dav('DELETE', "$folder/a/x1.txt")['http_code']);
			$this->assertSame(204, $this->dav('DELETE', "$folder/a/x2.txt")['http_code']);
			$paths = ['', '/a', '/b'];
			$mine = $this->stateOf($folder, $paths);
			$theirs = $this->stateOf($otherPath, $paths, $other, $otherPassword);

			$this->assertSame(403, $this->dav('DELETE', "$folder/a/x3.txt")['http_code'], 'The third deletion trips the guard');
			$this->assertNotNull($this->findTrip($protectedPath));

			$this->assertSame($theirs, $this->stateOf($otherPath, $paths, $other, $otherPassword), 'Another user sees no etag change when the guard trips');
			$during = $this->stateOf($folder, $paths);
			$this->assertNotSame($mine['/a']['etag'], $during['/a']['etag'], 'The folder of the refused deletion is re-read by the stopped user');
			$this->assertNotSame($mine['']['etag'], $during['']['etag'], 'And the folders above it');
			$this->assertSame($mine['/b']['etag'], $during['/b']['etag'], 'A sibling is not re-read');

			// The stopped user's client lists b: it stores its content without D.
			$this->assertStringNotContainsString('D', $this->permissionsOf("$folder/b/y.txt"));
			$this->dav('PROPFIND', "$folder/b", ['Content-Type' => 'application/xml'],
				'<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:permissions/></d:prop></d:propfind>', 1);

			$trip = $this->findTrip($protectedPath);
			$this->assertSame(200, $this->ocs('POST', "/api/v1/guard/{$trip['id']}/release")['http_code']);

			$this->assertSame($theirs, $this->stateOf($otherPath, $paths, $other, $otherPassword), 'Another user sees no etag change when the trip ends');
			$after = $this->stateOf($folder, $paths);
			$this->assertNotSame($during['/a']['etag'], $after['/a']['etag'], 'The stopped user re-reads the recorded folders at the end');
			$this->assertNotSame($during['/b']['etag'], $after['/b']['etag'], 'And the folder it listed during the trip');
			$this->assertStringContainsString('D', $this->permissionsOf("$folder/b/y.txt"));
		});
	}

	/**
	 * Etag and modification time of $base . $path for each path, as $user sees them
	 * (the test user by default).
	 *
	 * @param list<string> $paths
	 * @return array<string, array{etag: string, modified: string}>
	 */
	private function stateOf(string $base, array $paths, ?string $user = null, ?string $password = null): array {
		$user ??= $this->user;
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/><d:getlastmodified/></d:prop></d:propfind>';
		$state = [];
		foreach ($paths as $path) {
			$url = $this->baseUrl . '/remote.php/dav/files/' . rawurlencode($user) . implode('/', array_map('rawurlencode', explode('/', $base . $path)));
			$response = $this->request('PROPFIND', $url, ['Depth' => '0', 'Content-Type' => 'application/xml'], $body, $password !== null ? [$user, $password] : null);
			$this->assertSame(207, $response['http_code'], "PROPFIND $base$path as $user failed");
			preg_match('#<d:getetag>([^<]*)</d:getetag>#', $response['body'], $etag);
			preg_match('#<d:getlastmodified>([^<]*)</d:getlastmodified>#', $response['body'], $modified);
			$state[$path] = ['etag' => $etag[1] ?? '', 'modified' => $modified[1] ?? ''];
		}
		return $state;
	}

	/**
	 * A throwaway user, created through the provisioning API and deleted in tearDown.
	 *
	 * @return array{0: string, 1: string} user id and password
	 */
	private function createUser(): array {
		$userId = "fp_it_{$this->runId}";
		$password = 'Fp-' . bin2hex(random_bytes(8)) . '-9x';
		$response = $this->ocsAdmin('POST', '/cloud/users', ['userid' => $userId, 'password' => $password]);
		if ($response['http_code'] !== 200) {
			$this->markTestSkipped("Could not create a second user (HTTP {$response['http_code']})");
		}
		$this->cleanups[] = fn () => $this->ocsAdmin('DELETE', '/cloud/users/' . rawurlencode($userId));
		return [$userId, $password];
	}

	/** Shares a folder of the test user with $userId; returns where it shows up for them. */
	private function shareWith(string $davPath, string $userId): string {
		$response = $this->ocsAdmin('POST', '/apps/files_sharing/api/v1/shares', [
			'path' => $davPath, 'shareType' => 0, 'shareWith' => $userId, 'permissions' => 31,
		]);
		$target = json_decode($response['body'], true)['ocs']['data']['file_target'] ?? null;
		if ($response['http_code'] !== 200 || !is_string($target)) {
			$this->markTestSkipped("Could not share $davPath (HTTP {$response['http_code']})");
		}
		return $target;
	}

	/** Gives $userId access to a Team folder through a throwaway group. */
	private function addToTeamFolder(int $folderId, string $userId): void {
		$group = "fp_it_{$this->runId}";
		if ($this->ocsAdmin('POST', '/cloud/groups', ['groupid' => $group])['http_code'] !== 200) {
			$this->markTestSkipped('Could not create a group');
		}
		$this->cleanups[] = fn () => $this->ocsAdmin('DELETE', '/cloud/groups/' . rawurlencode($group));
		$this->ocsAdmin('POST', '/cloud/users/' . rawurlencode($userId) . '/groups', ['groupid' => $group]);

		$url = $this->baseUrl . "/index.php/apps/groupfolders/folders/$folderId/groups";
		$headers = ['OCS-APIREQUEST' => 'true', 'Content-Type' => 'application/x-www-form-urlencoded'];
		if ($this->request('POST', $url, $headers, http_build_query(['group' => $group]))['http_code'] !== 200) {
			$this->markTestSkipped('Could not add a group to the Team folder (groupfolders API)');
		}
		$this->cleanups[] = fn () => $this->request('DELETE', "$url/" . rawurlencode($group), $headers);
	}

	/**
	 * Core OCS API (provisioning, sharing) as the test user, who is an admin.
	 *
	 * @param array<string, mixed> $form
	 * @return array{http_code: int, body: string}
	 */
	private function ocsAdmin(string $method, string $endpoint, array $form = []): array {
		$headers = ['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'];
		return $this->request($method, $this->baseUrl . '/ocs/v2.php' . $endpoint, $headers, $form !== [] ? http_build_query($form) : null);
	}

	private function findTrip(string $protectedPath): ?array {
		foreach (json_decode($this->api('GET', '/api/guard')['body'], true)['trips'] as $trip) {
			if ($trip['path'] === $protectedPath && $trip['userId'] === $this->user) {
				return $trip;
			}
		}
		return null;
	}

	private function permissionsOf(string $davPath): string {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
			. '<d:prop><oc:permissions/></d:prop></d:propfind>';
		$response = $this->dav('PROPFIND', $davPath, ['Content-Type' => 'application/xml'], $body, 0);
		$this->assertSame(207, $response['http_code'], "PROPFIND $davPath failed");
		preg_match('#<oc:permissions>([^<]*)</oc:permissions>#', $response['body'], $m);
		return $m[1] ?? '';
	}

	// -------------------------------------------------------------------------
	// HTTP helpers
	// -------------------------------------------------------------------------

	/**
	 * Send a WebDAV request.
	 *
	 * @param string $method HTTP method
	 * @param string $path Path relative to davBase (e.g. '/folder')
	 * @param array<string,string> $headers Extra headers
	 * @param string|null $body Request body
	 * @param int $depth WebDAV Depth header (default 0)
	 * @return array{http_code: int, body: string}
	 */
	private function dav(
		string $method,
		string $path,
		array $headers = [],
		?string $body = null,
		int $depth = 0,
	): array {
		$url = $this->davBase . $path;
		return $this->request($method, $url, array_merge(['Depth' => (string)$depth], $headers), $body);
	}

	/**
	 * Call the Folder Protection admin REST API.
	 *
	 * @param string $method HTTP method
	 * @param string $endpoint Endpoint path (e.g. '/api/protect')
	 * @param array<string,mixed> $data POST body data (JSON-encoded)
	 * @return array{http_code: int, body: string}
	 */
	private function api(string $method, string $endpoint, array $data = []): array {
		$url = $this->apiBase . $endpoint;
		$headers = ['Content-Type' => 'application/json', 'OCS-APIREQUEST' => 'true'];
		$body = $data !== [] ? json_encode($data) : null;
		return $this->request($method, $url, $headers, $body);
	}

	/**
	 * Call one of the app's OCS endpoints the way the desktop client calls a
	 * notification action: Ocs-APIREQUEST header, form content type, and no Accept
	 * header, so the reply is XML unless $json is set.
	 *
	 * @return array{http_code: int, body: string}
	 */
	private function ocs(string $method, string $endpoint, bool $json = false): array {
		$headers = ['OCS-APIREQUEST' => 'true', 'Content-Type' => 'application/x-www-form-urlencoded'];
		if ($json) {
			$headers['Accept'] = 'application/json';
		}
		return $this->request($method, $this->baseUrl . '/ocs/v2.php/apps/folder_protection' . $endpoint, $headers);
	}

	/**
	 * Execute an HTTP request using curl.
	 *
	 * @param array{0: string, 1: string}|null $auth user and password, the test user by default
	 * @return array{http_code: int, body: string}
	 */
	private function request(string $method, string $url, array $headers = [], ?string $body = null, ?array $auth = null): array {
		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => $url,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_USERPWD => $auth !== null ? $auth[0] . ':' . $auth[1] : $this->user . ':' . $this->password,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_FOLLOWLOCATION => false,
		]);

		$headerLines = [];
		foreach ($headers as $name => $value) {
			$headerLines[] = "$name: $value";
		}
		if ($headerLines !== []) {
			curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
		}

		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}

		$responseBody = curl_exec($ch);
		$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		// No curl_close(): it has had no effect since PHP 8.0 and is deprecated
		// since 8.5, which NC 34 ships. The handle is freed when $ch goes out of scope.

		return [
			'http_code' => $httpCode,
			'body' => $responseBody ?: '',
		];
	}
}
