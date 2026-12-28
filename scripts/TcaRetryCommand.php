<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Operations\RetryOutcome;
use Episciences\Tca\Repository\SubmissionRecord;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Resumes failed or stalled Turnitin checks at the step they stopped at (spec §4.11), without billing a new
 * submission (see CheckRetrier).
 *
 * --force is only accepted for a single check: it resumes a check blocked during the creation of its submission, which
 * may be billed already, and creates a new one. An operator checks the Turnitin console first.
 *
 * Usage: php scripts/console.php tca:retry <docid> [--force]
 *        php scripts/console.php tca:retry --all-failed [--limit=50] [--dry-run]
 */
#[AsCommand(name: 'tca:retry', description: 'Resume failed or stalled Turnitin checks at the step they stopped at')]
class TcaRetryCommand extends AbstractTcaCommand
{
    public const int DEFAULT_LIMIT = 50;

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('docid', InputArgument::OPTIONAL, 'DOCID of the paper version whose latest check is resumed')
            ->addOption('all-failed', null, InputOption::VALUE_NONE, 'Resume every failed or stalled check')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'With --all-failed: maximum number of checks', (string)self::DEFAULT_LIMIT)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'With --all-failed: list the checks, change nothing')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Resume a check blocked during its creation (may bill a second submission)');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $docId = $input->getArgument('docid');
        $all = (bool)$input->getOption('all-failed');
        $limit = self::positiveInt($input->getOption('limit'));

        $dryRun = (bool)$input->getOption('dry-run');

        // --dry-run only lists the checks of --all-failed: with a DOCID it would be ignored and the check resumed
        if (($docId !== null) === $all || ($all && $input->getOption('force')) || ($docId !== null && $dryRun) || ($docId !== null && self::positiveInt($docId) === null) || $limit === null) {
            $io->error('Give either a DOCID (with --force if needed), or --all-failed [--limit=<n>] [--dry-run], as positive integers.');
            return Command::INVALID;
        }

        if ($this->refusedForMaintenance($io)) {
            return Command::FAILURE;
        }

        return $all
            ? $this->retryAll($io, $limit, $dryRun)
            : $this->retryOne($io, (int)$docId, (bool)$input->getOption('force'));
    }

    private function retryOne(SymfonyStyle $io, int $docId, bool $force): int
    {
        $check = $this->services()->submissions()->latestForDocId($docId);

        if (!$check instanceof SubmissionRecord) {
            $io->error(sprintf('No Turnitin check for DOCID %d.', $docId));
            return Command::FAILURE;
        }

        $outcome = $this->services()->retrier()->retry($check, $force);
        $message = sprintf('Check #%d (%s): %s', $check->id, $check->state->value, $this->describe($outcome));

        if (in_array($outcome, [RetryOutcome::REQUEUED, RetryOutcome::POLLED], true)) {
            $io->success($message);
            return Command::SUCCESS;
        }

        $io->error($message);

        return Command::FAILURE;
    }

    private function retryAll(SymfonyStyle $io, int $limit, bool $dryRun): int
    {
        $checks = $this->services()->submissions()->blocked($limit);
        $io->table(['Check', 'DOCID', 'State', 'Blocked at', 'Reason', 'Manual check'], array_map(static fn(SubmissionRecord $c): array => [
            $c->id, $c->docId, $c->state->value, $c->failedStep->value ?? '-', $c->lastError ?? '-', $c->needsManualCheck() ? 'yes' : 'no',
        ], $checks));

        if ($dryRun) {
            $io->note(sprintf('%d check(s) would be resumed (those needing a manual check excepted). Nothing changed.', count($checks)));
            return Command::SUCCESS;
        }

        $counts = array_fill_keys(array_map(static fn(RetryOutcome $o): string => $o->value, RetryOutcome::cases()), 0);

        foreach ($checks as $check) {
            $counts[$this->services()->retrier()->retry($check)->value]++;
        }

        $io->success(sprintf(
            '%d resumed, %d needing a manual check (tca:retry <docid> --force after checking the Turnitin console), %d left as they were.',
            $counts[RetryOutcome::REQUEUED->value] + $counts[RetryOutcome::POLLED->value],
            $counts[RetryOutcome::NEEDS_MANUAL_CHECK->value],
            $counts[RetryOutcome::NOTHING_TO_RETRY->value]
        ));

        return Command::SUCCESS;
    }

    private function describe(RetryOutcome $outcome): string
    {
        return match ($outcome) {
            RetryOutcome::REQUEUED => 'queued again for the worker.',
            RetryOutcome::POLLED => 'resumed; Turnitin was asked at once, the polling backstop goes on.',
            RetryOutcome::NEEDS_MANUAL_CHECK => 'blocked during the creation of its submission, which may be billed already. Check the Turnitin console, then run again with --force.',
            RetryOutcome::NOTHING_TO_RETRY => 'nothing to retry (running at Turnitin, finished, or resumed meanwhile).',
        };
    }
}
