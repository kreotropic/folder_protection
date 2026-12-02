<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Tests\Unit;

use OCA\FolderProtection\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/**
 * The guard's notification links point to the server address of whoever reads them,
 * not the one stored when the guard tripped.
 */
class NotifierTest extends TestCase {

	private const READER = 'https://cloud.example.com:8443';

	/** @var list<array{0: string, 1: string}> links given to the action */
	private array $actionLinks = [];
	/** @var list<string> links given to the notification */
	private array $links = [];

	private function notifier(): Notifier {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $args = []): string => self::READER . '/' . $route . '?' . http_build_query($args));
		$urlGenerator->method('linkToOCSRouteAbsolute')->willReturnCallback(static fn (string $route, array $args = []): string => self::READER . '/ocs/' . $route . '/' . $args['id']);
		return new Notifier($factory, $urlGenerator);
	}

	/** A guard notification as stored, with the tripping request's address in its links. */
	private function stored(string $subject, string $actionLabel): INotification {
		$action = $this->createMock(IAction::class);
		$action->method('getLabel')->willReturn($actionLabel);
		$action->method('setParsedLabel')->willReturnSelf();
		$action->method('setLink')->willReturnCallback(function (string $link, string $type) use ($action): IAction {
			$this->actionLinks[] = [$link, $type];
			return $action;
		});
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('folder_protection');
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['folder' => 'team/Projects', 'user' => 'Alice', 'count' => 3, 'minutes' => 10, 'hours' => 1]);
		$notification->method('getObjectType')->willReturn('guard_trip');
		$notification->method('getObjectId')->willReturn('101');
		$notification->method('getActions')->willReturn([$action]);
		$notification->method('setLink')->willReturnCallback(function (string $link) use ($notification): INotification {
			$this->links[] = $link;
			return $notification;
		});
		$notification->method('setParsedSubject')->willReturnSelf();
		$notification->method('setParsedMessage')->willReturnSelf();
		$notification->method('addParsedAction')->willReturnSelf();
		return $notification;
	}

	public function testRestoreGoesToTheReadersAddress(): void {
		$this->notifier()->prepare($this->stored('guard_tripped', 'restore'), 'en');

		$this->assertSame([[self::READER . '/ocs/folder_protection.guardApi.restore/101', 'POST']], $this->actionLinks);
		$this->assertSame([self::READER . '/files.view.index?dir=%2Fteam%2FProjects'], $this->links);
	}

	public function testReleaseGoesToTheReadersAddress(): void {
		$this->notifier()->prepare($this->stored('guard_tripped_admin', 'release'), 'en');

		$this->assertSame([[self::READER . '/ocs/folder_protection.guardApi.release/101', 'POST']], $this->actionLinks);
		$this->assertSame([self::READER . '/settings.AdminSettings.index?section=folder_protection'], $this->links);
	}
}
