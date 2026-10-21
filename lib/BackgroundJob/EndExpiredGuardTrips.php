<?php
declare(strict_types=1);

namespace OCA\FolderProtection\BackgroundJob;

use OCA\FolderProtection\Service\DeleteGuardService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Closes mass deletion guard trips whose time ran out. A trip already stops blocking
 * at expires_at on its own; this job refreshes the folder's etags at that point so the
 * user's desktop client re-reads the delete permission (see DeleteGuardService::end()).
 */
class EndExpiredGuardTrips extends TimedJob {

    public function __construct(
        ITimeFactory $time,
        private DeleteGuardService $deleteGuard,
    ) {
        parent::__construct($time);
        $this->setInterval(5 * 60);
        $this->setTimeSensitivity(self::TIME_SENSITIVE);
    }

    protected function run($argument): void {
        $this->deleteGuard->endExpiredTrips();
    }
}
