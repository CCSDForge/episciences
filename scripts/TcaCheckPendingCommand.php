<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\TcaServices;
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
 * A run never overlaps the previous one (RunLock), and asks Turnitin once per check, without the retries of the
 * client: during an outage, five attempts per check would make a run last longer than the 10 minutes between two
 * runs. A check not answered is asked again 30 minutes later (PendingChecksPoller::POLL_INTERVAL).
 *
 * Usage: php scripts/console.php tca:check-pending [--limit=200]
 */
#[AsCommand(name: 'tca:check-pending', description: 'Poll Turnitin for the checks whose webhook did not arrive (cron)')]
class TcaCheckPendingCommand extends AbstractTcaCommand
{
    public const int DEFAULT_LIMIT = 200;
    public const string LOCK = 'tca_check_pending';

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of checks polled in this run', (string)self::DEFAULT_LIMIT);
    }

    #[\Override]
    protected function createServices(): TcaServices
    {
        return TcaServices::fromConstants(new RetryPolicy(maxAttempts: 1));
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

        $lock = $this->services()->runLock();

        if (!$lock->acquire(self::LOCK)) {
            $io->note('Another tca:check-pending run is in progress: nothing polled.');
            return Command::SUCCESS;
        }

        try {
            $report = $this->services()->poller()->run($this->services()->queue()->dispatch(...), $limit);
        } finally {
            $lock->release(self::LOCK);
        }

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
