<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\AppRegistry;
use Episciences\Hal\Sword\AofrValidator;
use Episciences\Hal\Sword\DepositOptions;
use Episciences\Hal\Sword\DepositPackage;
use Episciences\Hal\Sword\DocumentStatus;
use Episciences\Hal\Sword\HalId;
use Episciences\Hal\Sword\OnBehalfOf;
use Episciences\Hal\Sword\SwordAuthenticationException;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordDuplicateException;
use Episciences\Hal\Sword\SwordException;
use Episciences\Hal\Sword\SwordUnavailableException;
use Episciences\Hal\Sword\SwordUnknownResultException;
use Episciences\ReviewReport\Hal\TeiBuilder;
use Episciences_Paper;
use Episciences_Paper_Logger;
use Throwable;

/**
 * Deposits the review report of a paper in HAL, in the name of the user. The eligibility is checked by the caller
 * (see EligibilityPolicy).
 */
final readonly class DepositService
{
    /** Key of review_reports.metadata: document HAL reported as a duplicate */
    public const string DUPLICATE_KEY = 'halDuplicate';

    /**
     * @param Closure(): SwordClient $client created only when a request is sent
     */
    public function __construct(
        private ReviewReportRepository $repository,
        private Closure $client,
        private AofrValidator $validator = new AofrValidator(),
    ) {
    }

    /**
     * @param ReviewReport|null $report report of the paper, if it already has one
     * @param string $doi DOI to reserve for a new report; an existing report keeps its own
     * @param ReportDraft $draft its metadata are those of $metadata
     * @param string $filePath PDF of the report
     */
    public function deposit(
        Episciences_Paper $paper,
        ?ReviewReport $report,
        string $doi,
        ReportMetadata $metadata,
        ReportDraft $draft,
        string $filePath,
    ): DepositResult {
        $paperDoi = $paper->getDoi();
        $fileName = sprintf('review-%d.pdf', $paper->getPaperid());
        $tei = TeiBuilder::build($metadata, is_string($paperDoi) ? $paperDoi : '', $draft->reportDate, $fileName);
        $errors = $this->validator->validate($tei);

        if ($errors !== []) {
            AppRegistry::getMonoLogger()?->error('Review report: invalid TEI', ['paperid' => $paper->getPaperid(), 'errors' => $errors]);

            return new DepositResult(DepositOutcome::InvalidReport);
        }

        $claimed = $report === null
            ? $this->repository->reserve((int)$paper->getPaperid(), (int)$paper->getRvid(), $doi, $draft)
            : $this->repository->claim($report, $draft);

        if ($claimed === null) {
            return new DepositResult(DepositOutcome::AlreadyInProgress);
        }

        $result = $this->send($claimed, $tei, $fileName, $filePath, $draft->uid);

        if ($result->outcome === DepositOutcome::Submitted) {
            $this->logDeposit($paper, $draft);
        }

        return $result;
    }

    /**
     * Tie the report to the document HAL reported as a duplicate, once a user confirmed that it is this report
     *
     * @return HalStatus|null null when there is nothing to attach
     * @throws SwordException when HAL does not give the status of the document
     */
    public function attachDuplicate(ReviewReport $report): ?HalStatus
    {
        $document = self::duplicateOf($report);

        if ($report->halStatus !== HalStatus::Failed || $document === null) {
            return null;
        }

        $document = $document->version === null ? $document->withVersion(1) : $document;
        $found = ($this->client)()->status($document);

        $status = match ($found->status) {
            DocumentStatus::Accept, DocumentStatus::Replace => HalStatus::Online,
            DocumentStatus::Verify => HalStatus::Submitted,
            DocumentStatus::Update => HalStatus::ChangesRequested,
            DocumentStatus::Delete => null,
        };

        return $status !== null && $this->repository->attach($report->id, $document, $status, $found->comment) ? $status : null;
    }

    public static function duplicateOf(ReviewReport $report): ?HalId
    {
        $duplicate = $report->metadata[self::DUPLICATE_KEY] ?? null;

        return is_string($duplicate) ? HalId::tryParse($duplicate) : null;
    }

    private function send(ReviewReport $report, string $tei, string $fileName, string $filePath, int $uid): DepositResult
    {
        try {
            $package = DepositPackage::create($tei, [$fileName => $filePath]);
            $owner = OnBehalfOf::uid($uid);
            $client = ($this->client)();

            // A document sent again has its own title in HAL: this is not a duplicate
            $receipt = $report->halDocument === null
                ? $client->deposit($package, new DepositOptions($owner))
                : $client->replace($report->halDocument, $package, new DepositOptions($owner, allowDuplicateTitle: true));
        } catch (Throwable $e) {
            return $this->endFailedDeposit($report, $e);
        }

        $document = $receipt->document;

        if ($document === null) {
            return $this->endFailedDeposit($report, new SwordUnknownResultException('HAL gave no identifier'));
        }

        $this->repository->markSubmitted($report->id, $document->withVersion($document->version ?? $report->halDocument->version ?? 1));

        return new DepositResult(DepositOutcome::Submitted);
    }

    private function endFailedDeposit(ReviewReport $report, Throwable $e): DepositResult
    {
        $outcome = match (true) {
            $e instanceof SwordDuplicateException => DepositOutcome::Duplicate,
            $e instanceof SwordUnknownResultException => DepositOutcome::UnknownResult,
            $e instanceof SwordAuthenticationException => DepositOutcome::NotAuthorized,
            $e instanceof SwordUnavailableException => DepositOutcome::HalUnavailable,
            $e instanceof SwordException => DepositOutcome::RefusedByHal,
            default => DepositOutcome::InvalidReport,
        };

        AppRegistry::getMonoLogger()?->error('Review report: deposit in HAL failed', [
            'paperid' => $report->paperId,
            'outcome' => $outcome->name,
            'exception' => $e,
        ]);

        $this->repository->markNotDeposited(
            $report->id,
            self::statusAfterFailure($report, $outcome),
            $e instanceof SwordException ? $e->getMessage() : $outcome->name,
            $e instanceof SwordDuplicateException ? $e->document : null
        );

        return new DepositResult($outcome, $outcome === DepositOutcome::RefusedByHal ? $e->getMessage() : '');
    }

    /**
     * The document of a report sent again is known: when the answer of HAL is lost, its status in HAL tells whether
     * HAL received it, so the report is followed as if it did.
     */
    private static function statusAfterFailure(ReviewReport $report, DepositOutcome $outcome): HalStatus
    {
        return match (true) {
            $report->halDocument === null => HalStatus::Failed,
            $outcome === DepositOutcome::UnknownResult => HalStatus::Submitted,
            default => HalStatus::ChangesRequested,
        };
    }

    private function logDeposit(Episciences_Paper $paper, ReportDraft $draft): void
    {
        $report = $this->repository->findByPaperId((int)$paper->getPaperid());

        $paper->log(Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED, $draft->uid, [
            'halId' => $report?->halDocument?->toString(),
            'doi' => $report?->doi,
            'consents' => $draft->consents,
        ]);
    }
}
