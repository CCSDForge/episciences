<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Paper\Export;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Single entry point for sending the Crossref deposit of one paper (registration
 * or metadata update). Every caller (console command, queue worker) goes through
 * submit(), which reads the paper state again from the database and applies all
 * the DoiDepositGuard rules right before the POST: a rule that is not met means
 * no request is sent to Crossref and the DOI status is left unchanged.
 *
 * The paper is locked from the read to the recording of the new status, so that two
 * processes (overlapping cron runs, an operator and the cron) never send it together.
 */
final class DoiUpdater
{
    /** @var Closure(Episciences_Paper, DateTimeInterface): string */
    private readonly Closure $xmlBuilder;

    /**
     * @param Closure(Episciences_Paper, DateTimeInterface): string|null $xmlBuilder builds the deposit XML
     *        (default: Export::getCrossref(), generated locally at sending time)
     */
    public function __construct(
        private readonly CrossrefSubmissionApiClient $crossrefClient,
        private readonly DoiDepositRepository $repository,
        private readonly LoggerInterface $logger,
        private readonly bool $hasCredentials,
        ?Closure $xmlBuilder = null,
        private readonly DoiDepositGuard $guard = new DoiDepositGuard(),
        private readonly CrossrefXmlInspector $inspector = new CrossrefXmlInspector(),
    ) {
        $this->xmlBuilder = $xmlBuilder
            ?? static fn(Episciences_Paper $paper, DateTimeInterface $at): string => Export::getCrossref($paper, false, $at);
    }

    /**
     * @param string $expectedDoi DOI the caller intends to deposit (shown to the operator);
     *                            the deposit is refused if the database holds another one
     * @param string $origin      who asked for the deposit, kept in the paper log (e.g. "cli")
     * @param bool $skipIfUnchanged send nothing when the deposit is identical to the last one sent
     *                              (doi_queue.last_deposit_hash); the console command always sends
     */
    public function submit(
        Episciences_Review $journal,
        int $paperId,
        string $expectedDoi,
        DoiDepositOperation $operation,
        bool $dryRun,
        string $origin,
        bool $skipIfUnchanged = false
    ): DoiSubmitResult {
        if (!$this->repository->acquireDepositLock($paperId)) {
            $reason = 'another process is sending a deposit for this paper';
            $this->logger->warning(sprintf('Paper #%d: nothing sent to Crossref: %s', $paperId, $reason));

            return DoiSubmitResult::busy($reason);
        }

        try {
            return $this->submitLocked($journal, $paperId, $expectedDoi, $operation, $dryRun, $origin, $skipIfUnchanged);
        } finally {
            $this->repository->releaseDepositLock($paperId);
        }
    }

    private function submitLocked(
        Episciences_Review $journal,
        int $paperId,
        string $expectedDoi,
        DoiDepositOperation $operation,
        bool $dryRun,
        string $origin,
        bool $skipIfUnchanged
    ): DoiSubmitResult {
        $doiQueue = $this->repository->findDoiQueue($paperId);
        $publishedVersion = $this->repository->findPublishedVersion($paperId);

        $refusal = $this->guard->checkBeforeXml(
            $journal,
            $paperId,
            $expectedDoi,
            $operation,
            $doiQueue,
            $publishedVersion,
            $this->hasCredentials
        );

        if ($refusal !== null || $doiQueue === null || $publishedVersion === null) {
            return $this->refuse($paperId, $refusal ?? 'paper state not found');
        }

        $xml = $this->buildXml($publishedVersion);
        $xmlRefusal = $xml === null
            ? 'the Crossref XML could not be generated'
            : $this->guard->checkXml($this->inspector->inspect($xml), $expectedDoi, $journal->getUrl() . '/' . $paperId);

        if ($xml === null || $xmlRefusal !== null) {
            $this->logger->error(sprintf('Paper #%d: deposit refused, nothing sent to Crossref: %s', $paperId, $xmlRefusal));
            return DoiSubmitResult::invalidXml((string) $xmlRefusal);
        }

        // A first registration has no reference to lose: it is sent without them
        if ($operation === DoiDepositOperation::Update && $publishedVersion->isBibRefUnavailable()) {
            $reason = 'the bibliographic reference API did not answer';
            $this->logger->error(sprintf('Paper #%d: update held back, nothing sent to Crossref: %s', $paperId, $reason));
            return DoiSubmitResult::referencesUnavailable($reason);
        }

        $hash = $this->inspector->depositHash($xml);
        if ($skipIfUnchanged && $hash === $doiQueue->getLast_deposit_hash()) {
            $this->logger->info(sprintf('Paper #%d: deposit identical to the last one sent, nothing sent to Crossref', $paperId));
            return DoiSubmitResult::unchanged($hash);
        }

        return $this->post($journal, $publishedVersion, $doiQueue, $xml, $operation, $dryRun, $origin);
    }

    private function refuse(int $paperId, string $reason): DoiSubmitResult
    {
        $this->logger->error(sprintf('Paper #%d: deposit refused, nothing sent to Crossref: %s', $paperId, $reason));

        return DoiSubmitResult::refused($reason);
    }

    private function buildXml(Episciences_Paper $publishedVersion): ?string
    {
        try {
            return ($this->xmlBuilder)($publishedVersion, new DateTimeImmutable('now'));
        } catch (Throwable $e) {
            $this->logger->error(sprintf(
                'Paper #%d: Crossref XML generation failed: %s',
                $publishedVersion->getPaperid(),
                $e->getMessage()
            ));
            return null;
        }
    }

    private function post(
        Episciences_Review $journal,
        Episciences_Paper $publishedVersion,
        Episciences_Paper_DoiQueue $doiQueue,
        string $xml,
        DoiDepositOperation $operation,
        bool $dryRun,
        string $origin
    ): DoiSubmitResult {
        $paperId = $publishedVersion->getPaperid();
        $doi = (string) $publishedVersion->getDoi();
        $hash = $this->inspector->depositHash($xml);
        $fileName = sprintf('%s-%d.xml', $journal->getCode(), $paperId);

        try {
            $response = $this->crossrefClient->postMetadata($xml, $fileName, $dryRun);
        } catch (GuzzleException $e) {
            $message = sprintf('Paper #%d: Crossref %s of %s failed: %s', $paperId, $operation->value, $doi, $e->getMessage());
            $this->logger->error($message);
            return DoiSubmitResult::httpError($message, $hash);
        }

        $answer = (string) $response->getBody();
        $this->logger->info(sprintf(
            '%sPaper #%d: Crossref %s of %s sent, Crossref answered: %s',
            $dryRun ? '[dry-run] ' : '',
            $paperId,
            $operation->value,
            $doi,
            $answer
        ));

        if (!$dryRun && !$this->recordSubmission($publishedVersion, $doiQueue, $operation, $hash, $origin)) {
            return DoiSubmitResult::sentNotRecorded($answer, $hash);
        }

        return DoiSubmitResult::submitted($answer, $hash);
    }

    /**
     * Moves the DOI status and writes the deposit to the paper history.
     *
     * @return bool false when the status could not be saved: the deposit is at Crossref, but
     *              the paper keeps its former status and must be reconciled by hand
     */
    private function recordSubmission(
        Episciences_Paper $publishedVersion,
        Episciences_Paper_DoiQueue $doiQueue,
        DoiDepositOperation $operation,
        string $hash,
        string $origin
    ): bool {
        $paperId = $publishedVersion->getPaperid();
        $fromStatus = $doiQueue->getDoi_status();
        $toStatus = $operation->submittedQueueStatus();

        // The hash of every deposit sent is kept, so the queue worker can skip an identical deposit
        $recorded = $this->repository->transitionStatus($paperId, $fromStatus, $toStatus, ['last_deposit_hash' => $hash]);
        if (!$recorded) {
            // The deposit is at Crossref but its status was not saved (database error, or status
            // changed by another process since it was read): it must be checked by hand.
            $this->logger->critical(sprintf(
                'Paper #%d: deposit sent to Crossref but the DOI status "%s" -> "%s" was not saved',
                $paperId,
                $fromStatus,
                $toStatus
            ));
        }

        try {
            $this->repository->logDeposit($publishedVersion, [
                'operation' => $operation->value,
                'doi' => (string) $publishedVersion->getDoi(),
                'docid' => (string) $publishedVersion->getDocid(),
                'origin' => $origin,
                'hash' => $hash,
            ]);
        } catch (Throwable $e) {
            $this->logger->error(sprintf('Paper #%d: the deposit could not be written to the paper log: %s', $paperId, $e->getMessage()));
        }

        return $recorded;
    }
}
