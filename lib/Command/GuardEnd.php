<?php

declare(strict_types=1);

namespace OCA\FolderProtection\Command;

use OCA\FolderProtection\Service\DeleteGuardService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Ends a mass deletion guard trip from the command line, like the admins' "Release".
 *
 * Also tidies a trip that was ended in the database by hand: the admins' notification
 * is dismissed and, unless --no-touch, the user's desktop client is told to re-read the
 * folders it saw without the delete permission. --no-touch changes no etag at all,
 * for nobody: the user's client may then keep restoring what they delete in those
 * folders until they change, or until the trip's folders are forgotten 30 days later.
 */
class GuardEnd extends Command {

	public function __construct(
		private DeleteGuardService $deleteGuard,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('folder-protection:guard:end')
			->setAliases(['folder_protection:guard:end'])
			->setDescription('End a mass deletion guard trip (see folder-protection:guard:list)')
			->addArgument('id', InputArgument::REQUIRED, 'Trip ID')
			->addOption('no-touch', null, InputOption::VALUE_NONE, 'Do not change any etag: the user\'s desktop client does not re-read anything');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('id');
		if (!is_numeric($id)) {
			$output->writeln('<error>The trip ID must be a number.</error>');
			return 1;
		}
		$trip = $this->deleteGuard->getTrip((int)$id);
		if ($trip === null) {
			$output->writeln(sprintf('<error>No trip found with ID: %d</error>', (int)$id));
			return 1;
		}
		$touch = !$input->getOption('no-touch');

		if ($trip['endedAt'] === null) {
			$this->deleteGuard->release($trip['id'], 'occ', $touch);
			$output->writeln(sprintf('<info>Trip %d ended: %s may delete in "%s" again.</info>', $trip['id'], $trip['userId'], $trip['visibleRoot'] ?? $trip['path']));
			$output->writeln($touch
				? 'Their desktop client re-reads the folders it saw without the delete permission.'
				: 'No etag was changed (--no-touch).');
			return 0;
		}

		$refreshed = $this->deleteGuard->finishEnded($trip, $touch);
		$output->writeln(sprintf('<info>Trip %d had already ended on %s; the admins\' notifications are dismissed.</info>', $trip['id'], date('Y-m-d H:i:s', $trip['endedAt'])));
		if ($refreshed) {
			$output->writeln('The user\'s desktop client now re-reads the folders it saw without the delete permission.');
		} elseif ($touch) {
			$output->writeln('The user\'s desktop client was already told when the trip ended.');
		} else {
			$output->writeln('No etag was changed (--no-touch).');
		}
		return 0;
	}
}
