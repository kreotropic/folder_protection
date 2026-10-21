<?php
declare(strict_types=1);

namespace OCA\FolderProtection\Notification;

use OCP\Notification\INotifier;
use OCP\Notification\INotification;
use OCP\L10N\IFactory;

class Notifier implements INotifier {
    protected $factory;

    public function __construct(IFactory $factory) {
        $this->factory = $factory;
    }

    public function getID(): string {
        return 'folder_protection';
    }

    public function getName(): string {
        return 'Folder Protection';
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== 'folder_protection') {
            throw new \OCP\Notification\UnknownNotificationException();
        }

        $l = $this->factory->get('folder_protection', $languageCode);
        $subject = $notification->getSubject();
        $params = $notification->getSubjectParameters();

        if ($subject === 'folder_protected') {
            // action is the internal id passed by ProtectionPlugin; never show it as is.
            $name = $params['path'];
            $notification->setParsedSubject(match ($params['action'] ?? '') {
                'delete'     => $l->t('Deleting "%s" was blocked', [$name]),
                'move'       => $l->t('Moving "%s" was blocked', [$name]),
                'copy'       => $l->t('Copying "%s" was blocked', [$name]),
                'create'     => $l->t('Creating "%s" was blocked', [$name]),
                'prop_patch' => $l->t('Changing "%s" was blocked', [$name]),
                'lock'       => $l->t('Locking "%s" was blocked', [$name]),
                default      => $l->t('An action on "%s" was blocked', [$name]),
            });
            $notification->setParsedMessage(
                $l->t('The folder "%s" is protected by the administrator, so this action is not allowed.', [$name])
            );
        } elseif ($subject === 'guard_tripped') {
            $notification->setParsedSubject(
                $l->t('Mass deletion stopped in "%s"', [$params['folder']])
            );
            // count = what was deleted before the guard stepped in; 0 when the very
            // first deletion (typically a whole subfolder) was already over the limit.
            $notification->setParsedMessage($params['count'] > 0
                ? $l->t('%1$d items were deleted from the protected folder "%2$s" within %3$d minutes, so further deletions there are paused for %4$d hours or until an administrator releases them. If this was not intended, restore the deleted items below.', [
                    $params['count'], $params['folder'], $params['minutes'], $params['hours'],
                ])
                : $l->t('Deleting "%1$s" from the protected folder "%2$s" was refused because it would delete more than allowed within %3$d minutes. Further deletions there are paused for %4$d hours or until an administrator releases them.', [
                    $params['refused'] ?? '', $params['folder'], $params['minutes'], $params['hours'],
                ])
            );
        } elseif ($subject === 'guard_tripped_admin') {
            $notification->setParsedSubject(
                $l->t('Mass deletion stopped: %1$s in "%2$s"', [$params['user'], $params['folder']])
            );
            $notification->setParsedMessage($params['count'] > 0
                ? $l->t('%1$s deleted %2$d items from the protected folder "%3$s" within %4$d minutes. Their further deletions there are paused for %5$d hours or until you release them. Only they can restore the deleted items, from their notification.', [
                    $params['user'], $params['count'], $params['folder'], $params['minutes'], $params['hours'],
                ])
                : $l->t('%1$s tried to delete "%2$s" from the protected folder "%3$s", which would delete more than allowed within %4$d minutes. The deletion was refused and their further deletions there are paused for %5$d hours or until you release them.', [
                    $params['user'], $params['refused'] ?? '', $params['folder'], $params['minutes'], $params['hours'],
                ])
            );
        } else {
            throw new \OCP\Notification\UnknownNotificationException();
        }

        foreach ($notification->getActions() as $action) {
            if ($action->getLabel() === 'restore') {
                $action->setParsedLabel($l->t('Restore deleted items'));
            } elseif ($action->getLabel() === 'release') {
                $action->setParsedLabel($l->t('Release'));
            }
            $notification->addParsedAction($action);
        }

        return $notification;
    }
}