<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Command;

use OCA\FolderProtection\Service\DeleteGuardService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the mass deletion guard's trips with their IDs, which the admin page does not
 * show, for folder-protection:guard:end.
 */
class GuardList extends Command {

	private const MODES = [
		DeleteGuardService::SALT_LEGACY => 'whole folder (2.6.0)',
		DeleteGuardService::SALT_SELECTIVE => 'recorded folders',
		DeleteGuardService::SALT_WHOLE => 'whole folder',
	];

	public function __construct(
		private DeleteGuardService $deleteGuard,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('folder-protection:guard:list')
			->setDescription('List mass deletion guard trips (active ones unless --all)')
			->addOption('all', null, InputOption::VALUE_NONE, 'Include ended trips (latest 100)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$trips = $this->deleteGuard->listTrips((bool)$input->getOption('all'));
		if ($trips === []) {
			$output->writeln('<info>No trips found.</info>');
			return 0;
		}

		$rows = [];
		foreach ($trips as $trip) {
			$rows[] = [
				$trip['id'],
				$trip['userId'],
				$trip['visibleRoot'] ?? $trip['path'],
				date('Y-m-d H:i', $trip['trippedAt']),
				$trip['endedAt'] !== null
					? 'ended ' . date('Y-m-d H:i', $trip['endedAt']) . ($trip['endedBy'] !== null && $trip['endedBy'] !== '' ? ' by ' . $trip['endedBy'] : '')
					: 'until ' . date('Y-m-d H:i', $trip['expiresAt']),
				$trip['deletedCount'],
				$trip['folders'],
				self::MODES[$trip['saltMode']] ?? (string)$trip['saltMode'],
			];
		}

		$table = new Table($output);
		$table->setHeaders(['ID', 'User', 'Folder', 'Tripped', 'State', 'Deleted', 'Folders', 'Etags']);
		$table->setRows($rows);
		$table->render();
		return 0;
	}
}
