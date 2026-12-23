<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Operations\PurgeOutcome;
use Episciences\Tca\Repository\SubmissionRecord;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * End of the retention periods (spec §4.10), run by cron:
 * - checks whose reference date is older than --years (5 by default): erased as for a GDPR request (CheckPurger); the
 *   reference date depends on the current status of the paper (SubmissionRepository::dueForRetentionPurge());
 * - received webhook events older than 12 months: deleted.
 *
 * Skipped while the maintenance mode is on: Turnitin could not delete the submissions. Exit code 1 when a check is
 * left untouched (taken again by the next run) or may leave a submission in the Turnitin console.
 *
 * Usage: php scripts/console.php tca:retention:purge [--dry-run] [--years=5] [--limit=500]
 */
#[AsCommand(name: 'tca:retention:purge', description: 'Erase the Turnitin checks and webhook events past their retention period (cron)')]
class TcaRetentionPurgeCommand extends AbstractTcaCommand
{
    public const int DEFAULT_YEARS = 5;
    public const int WEBHOOK_EVENT_MONTHS = 12;
    public const int DEFAULT_LIMIT = 500;

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List what would be erased, change nothing')
            ->addOption('years', null, InputOption::VALUE_REQUIRED, 'Retention period of the checks, in years', (string)self::DEFAULT_YEARS)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of checks erased in this run', (string)self::DEFAULT_LIMIT);
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $years = self::positiveInt($input->getOption('years'));
        $limit = self::positiveInt($input->getOption('limit'));

        if ($years === null || $limit === null) {
            $io->error('--years and --limit must be positive integers.');
            return Command::INVALID;
        }

        if ($this->skippedForMaintenance($io, 'purged')) {
            return Command::SUCCESS;
        }

        $now = new DateTimeImmutable();
        $checks = $this->services()->submissions()->dueForRetentionPurge($now->modify(sprintf('-%d years', $years)), $limit);
        $eventsBefore = $now->modify(sprintf('-%d months', self::WEBHOOK_EVENT_MONTHS));

        return $input->getOption('dry-run') ? $this->preview($io, $checks, $eventsBefore) : $this->purge($io, $checks, $eventsBefore);
    }

    /**
     * @param list<SubmissionRecord> $checks
     */
    private function preview(SymfonyStyle $io, array $checks, DateTimeImmutable $eventsBefore): int
    {
        $io->table(['Check', 'DOCID', 'State', 'Created'], array_map(static fn(SubmissionRecord $c): array => [
            $c->id, $c->docId, $c->state->value, $c->createdAt->format('Y-m-d'),
        ], $checks));
        $io->note(sprintf('%d check(s) would be erased, and the webhook events received before %s deleted. Nothing changed.', count($checks), $eventsBefore->format('Y-m-d')));

        return Command::SUCCESS;
    }

    /**
     * @param list<SubmissionRecord> $checks
     */
    private function purge(SymfonyStyle $io, array $checks, DateTimeImmutable $eventsBefore): int
    {
        $outcomes = $this->services()->purger()->purgeAll($checks, 'retention');
        $failed = count($outcomes[PurgeOutcome::FAILED->value]);
        $console = count($outcomes[PurgeOutcome::PURGED_CHECK_TURNITIN_CONSOLE->value]);
        $filesLeft = count($outcomes[PurgeOutcome::PURGED_FILES_LEFT->value]);
        $events = $this->services()->webhookEvents()->purgeReceivedBefore($eventsBefore);

        $io->writeln(sprintf(
            '%d check(s) erased (%d to check in the Turnitin console, %d with report files left on the disk: see the tca log), %d failed, %d webhook event(s) deleted.',
            count($checks) - $failed,
            $console,
            $filesLeft,
            $failed,
            $events
        ));

        return $failed === 0 && $console === 0 && $filesLeft === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
