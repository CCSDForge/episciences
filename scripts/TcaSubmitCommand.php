<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Operations\StartRefusal;
use Episciences\Tca\TcaServices;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Starts a similarity check of a paper version (spec §4.11), as the Lot 2 button will: see CheckStarter.
 *
 * Billable: confirmed interactively, or --force. The paper author is the Turnitin owner, --uid (the editorial user)
 * the submitter (§4.4.1). Refused while a check of the version is running or blocked, in maintenance mode, and when
 * the journal has not switched the check on.
 *
 * Usage: php scripts/console.php tca:submit <docid> --uid=<uid> [--force]
 */
#[AsCommand(name: 'tca:submit', description: 'Start a Turnitin similarity check of a paper version (billable)')]
class TcaSubmitCommand extends AbstractTcaCommand
{
    /**
     * @param (Closure(int): ?array{paperId: int, rvId: int, authorUid: int})|null $papers paper version of a DOCID,
     *                                                                                    replaced by tests
     */
    public function __construct(?TcaServices $services = null, private readonly ?Closure $papers = null)
    {
        parent::__construct($services);
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('docid', InputArgument::REQUIRED, 'DOCID of the paper version')
            ->addOption('uid', null, InputOption::VALUE_REQUIRED, 'UID of the editorial user starting the check (Turnitin submitter)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation (billable submission)');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $docId = self::positiveInt($input->getArgument('docid'));
        $uid = self::positiveInt($input->getOption('uid'));

        if ($docId === null || $uid === null) {
            $io->error('A DOCID and --uid=<uid> are required, as positive integers.');
            return Command::INVALID;
        }

        $starter = $this->services()->checkStarter($this->papers);
        $refusal = $starter->refusal($docId);

        if ($refusal === null && !$input->getOption('force') && !$io->confirm(sprintf('Submit DOCID %d to Turnitin? Each submission is billed.', $docId), false)) {
            $io->warning('Nothing submitted.');
            return Command::FAILURE;
        }

        $check = $refusal ?? $starter->start($docId, $uid);

        if ($check instanceof StartRefusal) {
            $io->error($this->explain($check, $docId));
            return Command::FAILURE;
        }

        $io->success(sprintf('Check #%d of DOCID %d queued; follow it with tca:status %d.', $check->id, $docId, $docId));

        return Command::SUCCESS;
    }

    private function explain(StartRefusal $refusal, int $docId): string
    {
        return match ($refusal) {
            StartRefusal::MAINTENANCE => 'The Turnitin maintenance mode is on (tca:maintenance --off to turn it off): nothing is sent to Turnitin.',
            StartRefusal::UNKNOWN_PAPER => sprintf('No paper version with DOCID %d.', $docId),
            StartRefusal::JOURNAL_DISABLED => sprintf('The journal of DOCID %d has not switched the Turnitin similarity check on (journal settings): nothing is sent to Turnitin.', $docId),
            StartRefusal::ALREADY_OPEN => sprintf('A check of DOCID %d is already running or blocked (tca:status %d, tca:retry %d).', $docId, $docId, $docId),
        };
    }
}
