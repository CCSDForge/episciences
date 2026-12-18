<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use Episciences\Tca\Dto\PdfStatus;
use Episciences\Tca\Exception\NotFoundException;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Report\ReportStorageException;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;

/**
 * The rendering of a report PDF changed (spec §4.1, steps 35 to 38): download the PDF and archive it locally, so that
 * it outlives the 14 days Turnitin keeps it.
 *
 * Only the PDF recorded by the last PDF request of the check is archived (pdfOf()): an event about an older request
 * is ignored.
 *
 * The PDF is downloaded to a temporary file, checked, then renamed: a worker stopped in the middle of a download
 * never leaves a truncated report under the final name, and two workers handling the same event (webhook and polling)
 * never delete the report the other one recorded.
 */
final class PdfStatusHandler extends AbstractTcaHandler
{
    private const string PDF_MAGIC = '%PDF-';

    public function __construct(HandlerContext $context, private readonly JournalFilesReportStorage $reports)
    {
        parent::__construct($context);
    }

    public function __invoke(PdfStatusMessage $message): void
    {
        if ($this->deferredForMaintenance($message)) {
            return;
        }

        $check = $this->checkOf($message->submissionId, $message->webhookEventId);

        if (!$check instanceof SubmissionRecord) {
            return;
        }

        $pdfId = $this->pdfOf($check, $message);

        if ($pdfId !== null) {
            $this->run($check, fn() => $this->handle($check, $pdfId, $message->status));
        }

        $this->processed($message->webhookEventId);
    }

    /**
     * The PDF the message is about: the one recorded by the PDF request, null when the message is not about it.
     *
     * Only PDF_REQUESTED is accepted. In REPORT_REQUESTED, the PDF of the previous report of a regenerated report has
     * been forgotten (saveReport() clears pdf_id): a late status about it must not be archived as the report of the
     * new scores. A status overtaking the recording of the request (Turnitin renders a PDF in about 20 seconds) is
     * caught up by the polling backstop. A payload without PDF id is about the recorded PDF: one is requested at a time.
     */
    private function pdfOf(SubmissionRecord $check, PdfStatusMessage $message): ?string
    {
        if ($check->state !== SubmissionState::PDF_REQUESTED || $check->pdfId === null) {
            return null;
        }

        return $message->pdfId === null || $message->pdfId === $check->pdfId ? $check->pdfId : null;
    }

    private function handle(SubmissionRecord $check, string $pdfId, string $status): void
    {
        match (PdfStatus::fromApi($status)) {
            PdfStatus::SUCCESS => $this->archive($check, $pdfId),
            PdfStatus::FAILED => $this->renderingFailed($check, $pdfId),
            default => $this->context->logger->info('Turnitin report PDF not ready yet', ['submission_id' => $check->submissionId, 'status' => $status]),
        };
    }

    private function archive(SubmissionRecord $check, string $pdfId): void
    {
        $path = $this->reports->reportPath($check, $pdfId);
        $downloaded = false;

        // Already archived under its final name by an attempt stopped before recording it
        if (!$this->isPdf($path['absolute'])) {
            try {
                $this->download($check, $pdfId, $path['absolute']);
            } catch (NotFoundException) {
                // Turnitin keeps a PDF 14 days: a new one is requested, as after a failed rendering
                $this->renderingFailed($check, $pdfId);
                return;
            }

            $downloaded = true;
        }

        if ($this->context->checks->markComplete($check->id, $pdfId, $path['relative'])) {
            // The PDF of a previous report of the check
            if ($check->pdfPath !== null && $check->pdfPath !== $path['relative']) {
                $this->reports->delete($check, $check->pdfPath);
            }

            return;
        }

        // Not recorded: only remove the file if this attempt wrote it and nothing points to it
        if ($downloaded && $this->context->checks->find($check->id)?->pdfPath !== $path['relative']) {
            $this->reports->delete($check, $path['relative']);
        }
    }

    private function download(SubmissionRecord $check, string $pdfId, string $target): void
    {
        $temporary = $target . '.part-' . bin2hex(random_bytes(6));
        $this->context->client->downloadPdf((string)$check->submissionId, $pdfId, $temporary);

        // Atomic on the same filesystem: the final name only ever holds a complete PDF
        if (!@rename($temporary, $target)) {
            @unlink($temporary);
            throw new ReportStorageException(sprintf('The report of check %d cannot be moved into place.', $check->id));
        }
    }

    private function renderingFailed(SubmissionRecord $check, string $pdfId): void
    {
        $this->context->checks->markPdfFailed($check->id);
        $this->context->logger->warning('Turnitin report PDF rendering failed; check blocked until tca:retry requests a new one', $check->logContext() + ['pdf_id' => $pdfId]);
    }

    private function isPdf(string $path): bool
    {
        return is_file($path) && filesize($path) > 0 && file_get_contents($path, false, null, 0, strlen(self::PDF_MAGIC)) === self::PDF_MAGIC;
    }
}
