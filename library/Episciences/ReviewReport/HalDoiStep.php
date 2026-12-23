<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\Hal\Sword\AofrValidator;
use Episciences\Hal\Sword\DepositOptions;
use Episciences\Hal\Sword\HalId;
use Episciences\Hal\Sword\MetadataOnlyTei;
use Episciences\Hal\Sword\OnBehalfOf;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordException;
use Episciences\Hal\Sword\SwordUnavailableException;
use Episciences\ReviewReport\Hal\HalRecords;
use Episciences\ReviewReport\Hal\TeiDoi;
use Episciences_Review;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Adds the registered DOI to the HAL record of the report. A DOI that HAL already holds is never replaced.
 */
final readonly class HalDoiStep implements ProcessingStep
{
    private const int HTTP_UNAUTHORIZED = 401;

    /** @var Closure(HalId): ?string */
    private Closure $readTei;

    /**
     * @param Closure(): SwordClient $client created only when a request is sent
     * @param (Closure(HalId): ?string)|null $readTei record of a document as HAL holds it now
     */
    public function __construct(
        private ReviewReportRepository $repository,
        private Closure $client,
        private LoggerInterface $logger,
        ?Closure $readTei = null,
        private AofrValidator $validator = new AofrValidator(),
    ) {
        $this->readTei = $readTei ?? HalRecords::read(...);
    }

    #[\Override]
    public function pending(int $rvid): array
    {
        return $this->repository->findWithoutHalDoi($rvid);
    }

    #[\Override]
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
    {
        $document = $report->halDocument;
        $tei = $document === null ? null : ($this->readTei)($document);

        if ($document === null || $tei === null) {
            $this->logger->warning(sprintf('Review report of paper #%d: its HAL record cannot be read, next try at the next run.', $report->paperId));

            return false;
        }

        try {
            $current = TeiDoi::read($tei);

            if ($current !== '') {
                return strcasecmp($current, $report->doi) === 0
                    ? $this->end($report, $dryRun)
                    : $this->refuse($report, sprintf('HAL already holds another DOI: %s', $current), $dryRun);
            }

            // The account of the platform must not change any document a user names
            if ($report->origin === ReportOrigin::Existing && ($report->metadata[ExistingReportImporter::RECOGNIZED_KEY] ?? null) !== true) {
                return $this->refuse($report, 'this document was linked in spite of its title or type: add the DOI in HAL', $dryRun);
            }

            return $this->send($report, $document, TeiDoi::add($tei, $report->doi), $dryRun);
        } catch (InvalidArgumentException $e) {
            return $this->refuse($report, $e->getMessage(), $dryRun);
        }
    }

    private function send(ReviewReport $report, HalId $document, string $tei, bool $dryRun): bool
    {
        $errors = $this->validator->validate(MetadataOnlyTei::fromTei($tei));

        if ($errors !== []) {
            return $this->refuse($report, 'the HAL record is not valid: ' . implode(' ', $errors), $dryRun);
        }

        if (!$dryRun) {
            try {
                $owner = $report->uid === null ? null : OnBehalfOf::uid($report->uid);
                ($this->client)()->updateMetadata($document->withVersion($document->version ?? 1), $tei, new DepositOptions($owner));
            } catch (SwordException $e) {
                // Neither depends on the report: the step stops until the next run
                if ($e instanceof SwordUnavailableException || $e->statusCode === self::HTTP_UNAUTHORIZED) {
                    throw $e;
                }

                return $this->refuse($report, $e->getMessage(), false);
            }
        }

        $this->logger->info(sprintf('%sReview report of paper #%d: DOI %s added to %s.', $dryRun ? '[dry-run] ' : '', $report->paperId, $report->doi, $document->toString()));

        return $this->end($report, $dryRun);
    }

    private function end(ReviewReport $report, bool $dryRun): bool
    {
        if (!$dryRun) {
            $this->repository->markHalDoiPresent($report->id);
        }

        return true;
    }

    private function refuse(ReviewReport $report, string $reason, bool $dryRun): bool
    {
        $this->logger->error(sprintf('Review report of paper #%d: DOI %s not added to its HAL record: %s', $report->paperId, $report->doi, $reason));

        if (!$dryRun) {
            $this->repository->markHalDoiFailed($report->id, $reason);
        }

        return false;
    }
}
