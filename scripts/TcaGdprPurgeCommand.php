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
 * GDPR erasure (article 17, spec §4.10) of the Turnitin checks of a paper (--docid of any of its versions: every
 * version is erased) or of an author (--uid).
 *
 * Each check is erased by CheckPurger: Turnitin submission deleted for good (DELETE ?hard=true), report PDFs, webhook
 * events and scores removed, the check kept as an audit trail (PURGED: ids and dates, no UID). With --uid, the user is
 * also removed from the checks they started as an editor (submitter), which belong to other authors' papers. The TCA
 * log is not rewritten (see the GDPR procedure in the operations guide).
 *
 * Irreversible: confirmed interactively, or --force. Refused in maintenance mode (Turnitin unavailable). Exit code 1
 * when a check is left untouched (Turnitin could not delete the submission: run the command again) or when a
 * submission may remain in the Turnitin console (check interrupted during its creation).
 *
 * Usage: php scripts/console.php tca:gdpr:purge --docid=<docid> | --uid=<uid> [--force]
 */
#[AsCommand(name: 'tca:gdpr:purge', description: 'Erase the Turnitin checks of a paper or of a user (GDPR)')]
class TcaGdprPurgeCommand extends AbstractTcaCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('docid', null, InputOption::VALUE_REQUIRED, 'DOCID of a version of the paper: all its versions are erased')
            ->addOption('uid', null, InputOption::VALUE_REQUIRED, 'UID of the user (author, or editor who started checks)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $docId = self::positiveInt($input->getOption('docid'));
        $uid = self::positiveInt($input->getOption('uid'));

        if (($docId === null) === ($uid === null) || ($input->getOption('docid') !== null && $input->getOption('uid') !== null)) {
            $io->error('Give either --docid=<docid> or --uid=<uid>, as a positive integer.');
            return Command::INVALID;
        }

        if ($this->refusedForMaintenance($io)) {
            return Command::FAILURE;
        }

        $checks = $this->services()->submissions()->forErasure($docId, $uid);
        $subject = $docId !== null ? sprintf('the paper of DOCID %d (all versions)', $docId) : sprintf('UID %d', $uid);

        if (!$input->getOption('force') && !$io->confirm(sprintf('Erase for good the %d Turnitin check(s) of %s?', count($checks), $subject), false)) {
            $io->warning('Nothing erased.');
            return Command::FAILURE;
        }

        return $this->erase($io, $checks, $uid);
    }

    /**
     * @param list<SubmissionRecord> $checks
     */
    private function erase(SymfonyStyle $io, array $checks, ?int $uid): int
    {
        $outcomes = $this->services()->purger()->purgeAll($checks, 'gdpr');
        $failed = $outcomes[PurgeOutcome::FAILED->value];
        $console = $outcomes[PurgeOutcome::PURGED_CHECK_TURNITIN_CONSOLE->value];
        $filesLeft = $outcomes[PurgeOutcome::PURGED_FILES_LEFT->value];
        $anonymized = $uid !== null ? $this->services()->purger()->anonymizeSubmitter($uid) : 0;

        $io->writeln(sprintf('%d check(s) erased, %d check(s) started by this user anonymized.', count($checks) - count($failed), $anonymized));

        if ($console !== []) {
            $io->caution(sprintf(
                'Check(s) %s are erased here, but their Turnitin submission may remain (its creation was interrupted, or Turnitin refused to delete it): find and delete it in the Turnitin console (DOCID in its metadata, submission id in the tca log).',
                $this->ids($console)
            ));
        }

        if ($filesLeft !== []) {
            $io->error(sprintf(
                'Report file(s) of check(s) %s could not be deleted from the disk: the erasure is not complete. Their paths are in the tca log: delete them by hand, or fix the permissions and run the command again with --docid.',
                $this->ids($filesLeft)
            ));
        }

        if ($failed !== []) {
            $io->error(sprintf('Turnitin could not delete the submission of check(s) %s: left untouched, run the command again (see the tca log).', $this->ids($failed)));
        }

        if ($failed !== [] || $console !== [] || $filesLeft !== []) {
            return Command::FAILURE;
        }

        $io->success('Erasure complete.');

        return Command::SUCCESS;
    }

    /** @param list<SubmissionRecord> $checks */
    private function ids(array $checks): string
    {
        return implode(', ', array_map(static fn(SubmissionRecord $check): string => '#' . $check->id, $checks));
    }
}
