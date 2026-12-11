<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Polling backstop of the Turnitin webhooks (spec §4.9), run by cron every 10 minutes: see PendingChecksPoller.
 *
 * Skipped while the maintenance mode is on: Turnitin is unavailable, and the 48-hour stall delay would run out.
 *
 * Usage: php scripts/console.php tca:check-pending [--limit=200]
 */
#[AsCommand(name: 'tca:check-pending', description: 'Poll Turnitin for the checks whose webhook did not arrive (cron)')]
class TcaCheckPendingCommand extends AbstractTcaCommand
{
    public const int DEFAULT_LIMIT = 200;

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of checks polled in this run', (string)self::DEFAULT_LIMIT);
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $limit = self::positiveInt($input->getOption('limit'));

        if ($limit === null) {
            $io->error('--limit must be a positive integer.');
            return Command::INVALID;
        }

        if ($this->skippedForMaintenance($io, 'polled')) {
            return Command::SUCCESS;
        }

        $report = $this->services()->poller()->run($this->services()->queue()->dispatch(...), $limit);
        $io->writeln(sprintf(
            'Polled: %d, finished at Turnitin: %d (webhook missing: %d), errors: %d, stalled: %d, waiting for the worker for more than 12 hours: %d.',
            $report->polled,
            $report->progressed,
            $report->missingWebhooks,
            $report->errors,
            count($report->stalled),
            count($report->stuckBeforeTurnitin)
        ));

        return Command::SUCCESS;
    }
}
