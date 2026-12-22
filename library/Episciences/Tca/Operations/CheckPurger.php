<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

use Episciences\Tca\Client;
use Episciences\Tca\Exception\ConflictException;
use Episciences\Tca\Exception\NotFoundException;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Repository\WebhookEventRepository;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Erases a check (spec §4.10): GDPR erasure (article 17) and end of the retention period, which are handled the same.
 *
 * The worker may be working on the check meanwhile (creating, uploading, archiving the PDF): the purge never trusts a
 * copy read earlier. It reads the check, deletes its Turnitin submission (DELETE ?hard=true: file, extracted text and
 * reports destroyed), then marks it PURGED only if it still has that submission; when the worker recorded another one
 * meanwhile, it starts again. Once PURGED, the conditional transitions stop the worker, which deletes a submission it
 * creates afterwards. Then the local PDF files, the received webhook events (their payloads mirror the submission) and
 * the scores go; a PDF the worker archives at that moment is deleted by the worker itself.
 *
 * When Turnitin cannot delete the submission, nothing local is touched, so that the purge can be run again: a check
 * is never reported as erased while Turnitin still holds the text. The check stays as an audit trail (PURGED): ids and
 * dates, no UID, no score.
 */
final readonly class CheckPurger
{
    /** The worker records at most one submission per check: two rounds suffice, the third one is a safety margin. */
    private const int MAX_ROUNDS = 3;

    public function __construct(
        private Client $client,
        private SubmissionRepository $checks,
        private WebhookEventRepository $events,
        private JournalFilesReportStorage $reports,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @param list<SubmissionRecord> $checks
     * @param string $reason "gdpr" or "retention", kept in the audit log
     * @return array<string, list<SubmissionRecord>> the checks by PurgeOutcome value
     */
    public function purgeAll(array $checks, string $reason): array
    {
        $outcomes = array_fill_keys(array_map(static fn(PurgeOutcome $o): string => $o->value, PurgeOutcome::cases()), []);

        foreach ($checks as $check) {
            $outcomes[$this->purge($check, $reason)->value][] = $check;
        }

        return $outcomes;
    }

    /**
     * @param SubmissionRecord $check the check to erase; its current state is read again
     * @param string $reason "gdpr" or "retention", kept in the audit log
     */
    public function purge(SubmissionRecord $check, string $reason): PurgeOutcome
    {
        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            $current = $this->checks->find($check->id);

            if (!$current instanceof SubmissionRecord) {
                return PurgeOutcome::PURGED;
            }

            if ($current->state === SubmissionState::PURGED) {
                // Purged earlier: its local erasure may have been left incomplete, finish it
                return $this->eraseLocally($current, $reason, false, true);
            }

            $deletion = $current->submissionId !== null ? $this->deleteAtTurnitin($current, $reason) : TurnitinDeletion::DONE;

            if ($deletion === TurnitinDeletion::FAILED) {
                return PurgeOutcome::FAILED;
            }

            if ($this->checks->markPurged($current->id, $current->submissionId)) {
                return $this->eraseLocally($current, $reason, $deletion === TurnitinDeletion::REFUSED);
            }
        }

        $this->logger->error('Turnitin check not purged: it kept changing during the purge, run the purge again', $check->logContext() + ['reason' => $reason]);

        return PurgeOutcome::FAILED;
    }

    /**
     * GDPR erasure of an editorial user from the checks they started, which belong to other authors' papers: the
     * checks are kept, without the user; the received webhook events of their submissions, whose payloads name the
     * submitter, are deleted.
     *
     * @return int number of checks updated
     */
    public function anonymizeSubmitter(int $uid): int
    {
        $events = 0;

        foreach ($this->checks->submissionIdsStartedBy($uid) as $submissionId) {
            $events += $this->events->deleteForSubmission($submissionId);
        }

        $checks = $this->checks->anonymizeSubmitter($uid);
        $this->logger->info('Turnitin checks of an editorial user anonymized', ['checks_updated' => $checks, 'webhook_events_deleted' => $events]);

        return $checks;
    }

    /**
     * After PURGED: the worker can no longer record a report file, nor a webhook event be handled for the check.
     * Never reported as complete while a report file is still on the disk.
     */
    private function eraseLocally(SubmissionRecord $check, string $reason, bool $refusedByTurnitin, bool $alreadyPurged = false): PurgeOutcome
    {
        $files = $this->reports->deleteAll($check);
        $events = $check->submissionId !== null ? $this->events->deleteForSubmission($check->submissionId) : 0;
        $context = $check->logContext() + ['reason' => $reason, 'report_files_deleted' => $files, 'webhook_events_deleted' => $events];
        $toCheckInConsole = !$alreadyPurged && $this->warnTurnitinConsole($check, $context, $refusedByTurnitin);
        $left = $this->reports->remaining($check);

        if ($left !== []) {
            // Reported first: running the purge of the paper again finishes it, which a console check never does
            $this->logger->critical('Turnitin check purged, but report files could not be deleted: delete them by hand, or fix the permissions and run the purge of the paper again', $context + ['files_left' => $left]);

            return PurgeOutcome::PURGED_FILES_LEFT;
        }

        if ($toCheckInConsole) {
            return PurgeOutcome::PURGED_CHECK_TURNITIN_CONSOLE;
        }

        if ($alreadyPurged) {
            return PurgeOutcome::PURGED;
        }

        $this->logger->info('Turnitin check purged', $context);

        return PurgeOutcome::PURGED;
    }

    /**
     * Logs why the Turnitin submission of a check purged locally may remain at Turnitin.
     *
     * @param array<string, mixed> $context
     * @return bool true when it must be looked for in the Turnitin console
     */
    private function warnTurnitinConsole(SubmissionRecord $check, array $context, bool $refusedByTurnitin): bool
    {
        if ($refusedByTurnitin) {
            // Blocking the local erasure would never end: Turnitin refuses the DELETE at every run
            $this->logger->critical('Turnitin refused to delete the submission (HTTP 409): check purged locally, delete the submission in the Turnitin console', $context);

            return true;
        }

        if ($check->needsManualCheck() || $check->state === SubmissionState::CREATING) {
            // A running worker deletes the submission it creates afterwards ("purged during its creation: submission deleted")
            $this->logger->critical('Turnitin check purged during or after an interrupted creation of its submission: unless the worker logs its deletion, find and delete it in the Turnitin console', $context);

            return true;
        }

        return false;
    }

    private function deleteAtTurnitin(SubmissionRecord $check, string $reason): TurnitinDeletion
    {
        try {
            $this->client->deleteSubmission((string)$check->submissionId);
        } catch (NotFoundException) {
            // Already gone at Turnitin (deleted in its console, or by an earlier run stopped before the local purge)
        } catch (ConflictException) {
            // Documented for a submission in ERROR state (a real one was deleted with a 200 on the sandbox, 2026-12)
            return TurnitinDeletion::REFUSED;
        } catch (TcaApiException | InvalidArgumentException $e) {
            $this->logger->error('Turnitin submission not deleted: check left untouched, run the purge again', $check->logContext() + [
                'reason' => $reason,
                'cause' => SubmissionRepository::reason($e),
            ]);

            return TurnitinDeletion::FAILED;
        }

        return TurnitinDeletion::DONE;
    }
}
