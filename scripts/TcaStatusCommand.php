<?php

declare(strict_types=1);

require_once __DIR__ . '/Command/AbstractTcaCommand.php';

use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows the stored Turnitin checks of a paper version, or the check of a Turnitin submission (spec §4.11).
 *
 * --refresh asks Turnitin at once about the latest check: about the step it is waiting for, whose answer is handled in
 * this process (as the webhook would through the worker), so that the database is up to date when the command ends;
 * otherwise about its submission, shown without changing the check.
 *
 * Usage: php scripts/console.php tca:status <docid|submission_id> [--refresh]
 */
#[AsCommand(name: 'tca:status', description: 'Show the Turnitin checks of a paper version or a Turnitin submission')]
class TcaStatusCommand extends AbstractTcaCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'DOCID of the paper version, or Turnitin submission id')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Ask Turnitin now and update the latest check');
    }

    #[\Override]
    protected function handle(SymfonyStyle $io, InputInterface $input): int
    {
        $checks = $this->find((string)$input->getArgument('id'));

        if ($checks === []) {
            $io->warning('No Turnitin check found.');
            return Command::FAILURE;
        }

        if ($input->getOption('refresh')) {
            if ($this->services()->maintenance()->isOn()) {
                $io->warning('The Turnitin maintenance mode is on: --refresh is ignored, nothing is asked to Turnitin. Local state below.');
            } else {
                $checks[0] = $this->refresh($io, $checks[0]);
            }
        }

        foreach ($checks as $check) {
            $this->print($io, $check);
        }

        return Command::SUCCESS;
    }

    /** @return list<SubmissionRecord> latest first */
    private function find(string $id): array
    {
        $repository = $this->services()->submissions();

        if (ctype_digit($id)) {
            return $repository->forDocId((int)$id);
        }

        $check = $repository->findBySubmissionId($id);

        return $check instanceof SubmissionRecord ? [$check] : [];
    }

    /**
     * Waiting for Turnitin: asks about the awaited step and handles the answer now. Otherwise (finished, blocked):
     * shows the submission status at Turnitin, without changing the check.
     *
     * @throws TcaApiException
     */
    private function refresh(SymfonyStyle $io, SubmissionRecord $check): SubmissionRecord
    {
        $services = $this->services();

        if (in_array($check->state, SubmissionState::awaitingWebhook(), true)) {
            $result = $services->poller()->pollOne($check, $services->handleNow(...));
            $io->note(sprintf('Turnitin: %s (%s).', $result->turnitinStatus, $result->outcome->value));

            return $services->submissions()->get($check->id);
        }

        if ($check->submissionId !== null) {
            $submission = $services->client()->getSubmission($check->submissionId);
            $io->note(sprintf('Turnitin submission: %s%s.', $submission->status->value, $submission->errorCode !== null ? ' (' . $submission->errorCode . ')' : ''));
        }

        return $check;
    }

    private function print(SymfonyStyle $io, SubmissionRecord $check): void
    {
        $io->section(sprintf('Check #%d, DOCID %d: %s', $check->id, $check->docId, $check->state->value));
        $io->definitionList(
            ['Turnitin submission' => $check->submissionId ?? '-'],
            ['Paper / journal' => sprintf('PAPERID %d, RVID %d', $check->paperId, $check->rvId)],
            ['Owner / submitter UID' => sprintf('%s / %s', $check->ownerUid ?? '-', $check->submitterUid ?? '-')],
            ['Blocked at step' => $check->failedStep->value ?? '-'],
            ['Error' => $check->errorCode ?? $check->lastError ?? '-'],
            ['Overall / internet / publications / submitted works' => $this->scores($check)],
            ['Report PDF' => $check->pdfPath ?? ($check->pdfId !== null ? 'requested: ' . $check->pdfId : '-')],
            ['Created' => $check->createdAt->format(DATE_ATOM)],
            ['State since' => $check->statusChangedAt->format(DATE_ATOM)],
            ['Last poll' => $check->lastPolledAt?->format(DATE_ATOM) ?? '-'],
        );

        if ($check->needsManualCheck()) {
            $io->caution('Blocked while its Turnitin submission was being created: it may be billed already. Check the Turnitin console before tca:retry --force.');
        }

        if ($check->state === SubmissionState::ERROR && $this->services()->submissions()->latestForDocId($check->docId)?->id === $check->id) {
            $io->warning(self::errorAdvice($check, $this->services()->journalSettings()->forJournal($check->rvId)->enabled));
        }
    }

    /**
     * What to do about a check ended in ERROR, which tca:retry does not resume. Only given for the latest check of the
     * version: an older one was replaced, and a new submission is billed. A new check needs the journal to have
     * switched the check on (tca:submit refuses otherwise).
     */
    private static function errorAdvice(SubmissionRecord $check, bool $journalEnabled): string
    {
        if (SubmissionErrorCode::refusesTheFile($check->errorCode)) {
            return 'The file itself cannot be checked: a new check of the same file would end the same way.';
        }

        if (!$journalEnabled) {
            return 'The journal has switched the similarity check off (journal settings): no new check can be started until it switches it on again.';
        }

        $newCheck = sprintf('tca:submit %d', $check->docId);

        if ($check->errorCode === SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE) {
            return sprintf('No manuscript could be obtained for this version. Once it is available, start a new check with %s (billable).', $newCheck);
        }

        return sprintf('Turnitin failed to process the file. This error is final: start a new check with %s (new submission, billable).', $newCheck);
    }

    private function scores(SubmissionRecord $check): string
    {
        $scores = [$check->overallMatchPercentage, $check->internetMatchPercentage, $check->publicationMatchPercentage, $check->submittedWorksMatchPercentage];

        return $check->overallMatchPercentage === null
            ? '-'
            : implode(' / ', array_map(static fn(?float $score): string => $score === null ? '-' : $score . ' %', $scores));
    }
}
