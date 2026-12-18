<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Dto\SubmissionStatus;
use Episciences\Tca\FeatureDiscovery;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;

/**
 * Turnitin processed the file (spec §4.1, steps 19 to 22): record the error code, or request the similarity report
 * with the exclusions and the indexing chosen by the journal (§6.6), the previous versions of the paper excluded, and
 * the options adapted to the license. The journal settings are read now: a change applies to the next reports.
 *
 * Accepted in CREATED as in UPLOADED: the webhook may arrive before the worker records the upload. Any later state
 * means the event was already handled (re-sent webhook, polling).
 */
final class SubmissionCompletedHandler extends AbstractTcaHandler
{
    public function __construct(
        HandlerContext $context,
        private readonly FeatureDiscovery $features,
        private readonly JournalSettingsRepository $journals
    )
    {
        parent::__construct($context);
    }

    public function __invoke(SubmissionCompletedMessage $message): void
    {
        if ($this->deferredForMaintenance($message)) {
            return;
        }

        $check = $this->checkOf($message->submissionId, $message->webhookEventId);

        if (!$check instanceof SubmissionRecord) {
            return;
        }

        if (in_array($check->state, [SubmissionState::CREATED, SubmissionState::UPLOADED], true)) {
            $this->run($check, fn() => $this->handle($check, $message));
        }

        $this->processed($message->webhookEventId);
    }

    private function handle(SubmissionRecord $check, SubmissionCompletedMessage $message): void
    {
        $submission = $message->toSubmission();

        if ($submission->status === SubmissionStatus::ERROR) {
            // Final: never retried, the translated message is shown on the paper page (spec §4.7)
            $this->endInError($check, $submission->errorCode ?? SubmissionErrorCode::PROCESSING_ERROR->value);
            return;
        }

        if ($submission->status !== SubmissionStatus::COMPLETE) {
            $this->context->logger->info('Turnitin submission not processed yet', ['submission_id' => $submission->id, 'status' => $message->status]);
            return;
        }

        if (!$submission->canGenerateReport()) {
            $this->context->logger->warning('Turnitin submission without the SIMILARITY capability', ['submission_id' => $submission->id]);
            $this->endInError($check, SubmissionErrorCode::PROCESSING_ERROR->value);
            return;
        }

        $request = $this->features->adapt(
            $this->features->get(),
            $this->journals->forJournal($check->rvId)->similarityRequest($this->context->checks->previousSubmissionIds($check))
        );

        $this->context->client->requestSimilarityReport($submission->id, $request);
        $this->context->checks->markReportRequested($check->id);
    }
}
