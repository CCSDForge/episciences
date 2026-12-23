<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use Episciences\Tca\Exception\TransientApiException;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;

/**
 * The similarity report is ready (spec §4.1, steps 26 to 31): read the scores with GET /similarity, store them, then
 * request the report PDF.
 *
 * - The same report received twice (webhook and polling) is stored once and its PDF requested once: saveReport()
 *   only accepts a newer report.
 * - The PDF is requested while the check is in UPLOADED or REPORT_REQUESTED once the scores are stored. A newer
 *   report (regenerated, spec §4.5.1) moves a PDF_REQUESTED or COMPLETE check back to REPORT_REQUESTED, so its PDF is
 *   requested too, and a retried message (PDF request failed) still finds it to request.
 */
final class SimilarityCompletedHandler extends AbstractTcaHandler
{
    /** Language of the report PDF. */
    public const string PDF_LOCALE = 'en';

    private const array ACCEPTED_STATES = [
        SubmissionState::UPLOADED,
        SubmissionState::REPORT_REQUESTED,
        SubmissionState::PDF_REQUESTED,
        SubmissionState::COMPLETE,
    ];

    public function __invoke(SimilarityCompletedMessage $message): void
    {
        if ($this->deferredForMaintenance($message)) {
            return;
        }

        $check = $this->checkOf($message->submissionId, $message->webhookEventId);

        if (!$check instanceof SubmissionRecord) {
            return;
        }

        if (in_array($check->state, self::ACCEPTED_STATES, true)) {
            $this->run($check, fn() => $this->handle($check));
        }

        $this->processed($message->webhookEventId);
    }

    private function handle(SubmissionRecord $check): void
    {
        $submissionId = (string)$check->submissionId;
        $report = $this->context->client->getSimilarityReport($submissionId);

        if (!$report->isComplete()) {
            throw new TransientApiException('GET /submissions/{id}/similarity: report not complete yet', 'GET /submissions/{id}/similarity', 200, $submissionId);
        }

        $this->context->checks->saveReport($check->id, $report);
        $state = $this->context->checks->find($check->id)?->state;

        if (!in_array($state, [SubmissionState::UPLOADED, SubmissionState::REPORT_REQUESTED], true)) {
            return;
        }

        $pdfId = $this->context->client->requestPdf($submissionId, self::PDF_LOCALE);
        $this->context->checks->markPdfRequested($check->id, $pdfId);
    }
}
