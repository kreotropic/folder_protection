<?php
declare(strict_types=1);

namespace OCA\FolderProtection\Controller;

use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Mass deletion guard endpoints (see DeleteGuardService).
 *
 * Admin only (see AdminController for why there is no AdminRequired attribute). The
 * release and restore actions live in GuardApiController (OCS).
 */
class GuardController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private DeleteGuardService $deleteGuard,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoCSRFRequired]
    public function index(): JSONResponse {
        return new JSONResponse([
            'settings' => $this->deleteGuard->getSettings(),
            'trips'    => $this->deleteGuard->listActiveTrips(),
        ]);
    }

    public function saveSettings(bool $enabled, int $maxItems, int $maxMb, int $windowMinutes, int $blockHours): JSONResponse {
        try {
            $this->deleteGuard->saveSettings($enabled, $maxItems, $maxMb, $windowMinutes, $blockHours);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['settings' => $this->deleteGuard->getSettings()]);
    }
}
