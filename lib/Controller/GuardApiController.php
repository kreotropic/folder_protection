<?php
declare(strict_types=1);

namespace OCA\FolderProtection\Controller;

use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The two actions of the mass deletion guard's notifications (see DeleteGuardService).
 *
 * OCS, not a plain controller route, because of the desktop client: it calls a
 * notification action with its own credentials and an Ocs-APIREQUEST header, and only
 * removes the notification when the reply is OCS XML with a success statuscode
 * (NotificationConfirmJob::finished). A JSON reply leaves the notification on screen
 * even though the action worked, so the user keeps clicking. The web notifications app
 * and the admin page call these too.
 *
 * Repeating an action that already happened answers success: the notification may
 * still be on screen (the desktop client only refreshes every few minutes) and should
 * go away, not report an error.
 */
class GuardApiController extends OCSController {

    public function __construct(
        string $appName,
        IRequest $request,
        private DeleteGuardService $deleteGuard,
        private IUserSession $userSession,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Admin only (the default, see AdminController).
     */
    public function release(int $id): DataResponse {
        $trip = $this->deleteGuard->getTrip($id);
        if ($trip === null) {
            return new DataResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
        if ($trip['endedAt'] !== null) {
            return new DataResponse(['released' => false, 'alreadyEnded' => true]);
        }
        $this->deleteGuard->release($id, $this->userSession->getUser()?->getUID() ?? '');
        return new DataResponse(['released' => true]);
    }

    /**
     * Only the user who was stopped may restore: the trash bin restores as the
     * logged-in user, into their own files.
     */
    #[NoAdminRequired]
    public function restore(int $id): DataResponse {
        $userId = $this->userSession->getUser()?->getUID();
        $trip   = $this->deleteGuard->getTrip($id);
        if ($trip === null || $userId === null || $trip['userId'] !== $userId) {
            return new DataResponse(['message' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
        if ($trip['restoredAt'] !== null) {
            return new DataResponse(['restored' => 0, 'failed' => 0, 'alreadyRestored' => true]);
        }
        try {
            return new DataResponse($this->deleteGuard->restore($trip));
        } catch (\RuntimeException $e) {
            $this->logger->warning('FolderProtection: guard restore failed: ' . $e->getMessage(), ['app' => 'folder_protection']);
            return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
        }
    }
}
