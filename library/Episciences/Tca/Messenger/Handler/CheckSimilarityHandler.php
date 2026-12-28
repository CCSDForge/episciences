<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use DateInterval;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Contract\ManuscriptFile;
use Episciences\Tca\Contract\ManuscriptSourceInterface;
use Episciences\Tca\Contract\ManuscriptTooLargeException;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Exception\FileAlreadyUploadedException;
use Episciences\Tca\Exception\InvalidResponseException;
use Episciences\Tca\Exception\OutcomeUnknownException;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences\Tca\Submission\SubmissionRequestBuilder;

/**
 * Starts a similarity check (spec §4.1, steps 4 to 15): fetch the manuscript, create the Turnitin submission,
 * upload the file.
 *
 * - The request is built and the manuscript fetched before anything is sent to Turnitin: no billable submission
 *   without a file (§2.1), and no download for a check that cannot be submitted.
 * - CREATING is recorded just before POST /submissions. A message finding its check in CREATING was interrupted
 *   during the creation: Turnitin may have billed a submission whose id is unknown, so the check is blocked for a
 *   manual check instead of creating a second one.
 * - A check found in CREATED (submission created, upload failed) is resumed by uploading to the same submission
 *   (§2.1): the manuscript is fetched again, the submission is not created again.
 */
final class CheckSimilarityHandler extends AbstractTcaHandler
{
    /**
     * How long a creation may last: POST /submissions with the retries of the client, at most
     * RetryPolicy::MAX_ATTEMPTS attempts of Client::CONNECT_TIMEOUT + Client::TIMEOUT (5 × 70 s) and
     * RetryPolicy::MAX_ATTEMPTS - 1 waits of RetryPolicy::MAX_DELAY (4 × 600 s, a Retry-After header included):
     * about 46 minutes. To raise if these delays are raised (a test compares them).
     */
    public const int CREATION_TIMEOUT_SECONDS = 3600;

    public function __construct(
        HandlerContext $context,
        private readonly ManuscriptSourceInterface $manuscripts,
        private readonly SubmissionRequestBuilder $requests,
        private readonly JournalSettingsRepository $journals
    ) {
        parent::__construct($context);
    }

    public function __invoke(CheckSimilarityMessage $message): void
    {
        if ($this->deferredForMaintenance($message)) {
            return;
        }

        $check = $this->context->checks->find($message->checkId);

        if (!$check instanceof SubmissionRecord) {
            $this->context->logger->warning('Turnitin check not found, message dropped', ['check_id' => $message->checkId]);
            return;
        }

        match ($check->state) {
            SubmissionState::QUEUED => $this->run($check, fn() => $this->createAndUpload($check)),
            SubmissionState::CREATED => $this->run($check, fn() => $this->resumeUpload($check)),
            SubmissionState::CREATING => $this->interruptedOrCreatingElsewhere($check, $message),
            default => $this->context->logger->info('Turnitin check already past this step', $check->logContext()),
        };
    }

    /**
     * A check in CREATING: another worker may be creating its submission right now (a second message for the same
     * check, sent by tca:retry, taken by another worker while the first one waits for POST /submissions), or the
     * creation was interrupted (worker killed). Only past CREATION_TIMEOUT_SECONDS is it surely interrupted, and
     * blocked for a manual check: the submission may have been created and billed.
     */
    private function interruptedOrCreatingElsewhere(SubmissionRecord $check, CheckSimilarityMessage $message): void
    {
        $timeout = new DateInterval('PT' . self::CREATION_TIMEOUT_SECONDS . 'S');

        if ($check->statusChangedAt > $this->context->now()->sub($timeout)) {
            $this->context->queue->defer($message, self::CREATION_TIMEOUT_SECONDS);
            $this->context->logger->info('Turnitin check being created, maybe by another worker: message deferred', $check->logContext());
            return;
        }

        $this->fail($check, new OutcomeUnknownException('POST /submissions: interrupted, the submission may have been created', 'POST /submissions'));
    }

    private function createAndUpload(SubmissionRecord $check): void
    {
        if (!$this->journals->forJournal($check->rvId)->enabled) {
            // Switched off by the journal while the check waited: nothing is sent, nothing billed
            $this->endInError($check, SubmissionErrorCode::JOURNAL_DISABLED);
            return;
        }

        $request = $this->requests->build($check);

        if (!$request instanceof SubmissionRequest) {
            // The paper version no longer exists, or the check lost its author (purged)
            $this->endInError($check, SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE);
            return;
        }

        $file = $this->fetch($check);

        if (!$file instanceof ManuscriptFile) {
            return;
        }

        if (!$this->context->checks->markCreating($check->id)) {
            $file->stream->close();
            return;
        }

        $submissionId = $this->create($check, $request, $file);

        if ($submissionId !== null) {
            $this->upload($check, $submissionId, $file);
        }
    }

    /**
     * @return string|null the Turnitin submission id, null when the check must not go on
     */
    private function create(SubmissionRecord $check, SubmissionRequest $request, ManuscriptFile $file): ?string
    {
        try {
            $submission = $this->context->client->createSubmission($request);
        } catch (OutcomeUnknownException | InvalidResponseException $e) {
            // May have been created: stays CREATING, blocked for a manual check
            $file->stream->close();
            $this->fail($check, $e);

            return null;
        } catch (TcaApiException $e) {
            // Surely not created (refused, or unreachable before sending): the next attempt may create it
            $file->stream->close();
            $this->context->checks->abortCreation($check->id);

            throw $e;
        }

        // Logged before anything else: if the database fails now, the billed submission can still be found (tca:status)
        $this->context->logger->info('Turnitin submission created', ['submission_id' => $submission->id] + $check->logContext());

        if ($this->context->checks->markCreated($check->id, $submission->id)) {
            return $submission->id;
        }

        $file->stream->close();
        $this->createdMeanwhile($check, $submission->id);

        return null;
    }

    /**
     * The check left CREATING while the submission was being created: blocked meanwhile (redelivered message, stall
     * detection), or purged by an erasure request.
     */
    private function createdMeanwhile(SubmissionRecord $check, string $submissionId): void
    {
        if ($this->context->checks->recordLateCreation($check->id, $submissionId)) {
            // Resumable from CREATED with this submission: no manual check, no second creation
            $this->context->logger->warning('Turnitin submission created for a check blocked meanwhile; recorded for tca:retry', ['submission_id' => $submissionId] + $check->logContext());
            return;
        }

        if ($this->context->checks->find($check->id)?->state === SubmissionState::PURGED) {
            $this->deleteSubmission($check, $submissionId, 'Turnitin check purged during its creation');
            return;
        }

        // Resumed meanwhile (tca:retry --force): this billed submission is attached to no check
        $this->context->logger->critical('Turnitin submission created for a check that moved on meanwhile: attached to no check, delete it in the Turnitin console', ['submission_id' => $submissionId] + $check->logContext());
    }

    private function resumeUpload(SubmissionRecord $check): void
    {
        $file = $this->fetch($check);

        if ($file instanceof ManuscriptFile && $check->submissionId !== null) {
            $this->upload($check, $check->submissionId, $file);
        }
    }

    private function upload(SubmissionRecord $check, string $submissionId, ManuscriptFile $file): void
    {
        try {
            $this->context->client->uploadOriginal($submissionId, $file);
        } catch (FileAlreadyUploadedException) {
            // A previous attempt uploaded it: a submission accepts a single file
            $this->context->logger->info('Turnitin already holds the file of this submission', ['submission_id' => $submissionId]);
        }

        $this->context->checks->markUploaded($check->id);
    }

    /**
     * The manuscript, or null when the check ended in a final error (no analysable file, file too large).
     * A temporarily unavailable repository throws, for the message to be retried.
     */
    private function fetch(SubmissionRecord $check): ?ManuscriptFile
    {
        try {
            $file = $this->manuscripts->fetch($check->docId);
        } catch (ManuscriptTooLargeException) {
            $this->endWithoutManuscript($check, SubmissionErrorCode::MANUSCRIPT_TOO_LARGE);

            return null;
        }

        if (!$file instanceof ManuscriptFile) {
            $this->endWithoutManuscript($check, SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE);
        }

        return $file;
    }

    /** Final error; a submission already created for the check (resumed in CREATED) would stay empty: deleted. */
    private function endWithoutManuscript(SubmissionRecord $check, string $errorCode): void
    {
        if ($check->submissionId !== null) {
            $this->deleteSubmission($check, $check->submissionId, 'Turnitin submission without manuscript');
        }

        $this->endInError($check, $errorCode);
    }

    /** Best effort: a submission that cannot be deleted is logged for a manual cleanup in the Turnitin console. */
    private function deleteSubmission(SubmissionRecord $check, string $submissionId, string $reason): void
    {
        try {
            $this->context->client->deleteSubmission($submissionId);
            $this->context->logger->warning($reason . ': submission deleted', ['submission_id' => $submissionId] + $check->logContext());
        } catch (TcaApiException $e) {
            $this->context->logger->critical($reason . ': submission NOT deleted, delete it in the Turnitin console', [
                'submission_id' => $submissionId,
                'reason' => SubmissionRepository::reason($e),
            ] + $check->logContext());
        }
    }
}
