<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\Crossref\DoiDepositRepository;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Hal\Sword\HalId;
use Episciences\Next\RevalidationService;
use Episciences_Paper_Dataset;
use Episciences_Paper_DatasetMetadata;
use Episciences_Paper_DatasetsManager;
use Episciences_Paper_DatasetsMetadataManager;
use Episciences_Paper_Logger;
use Episciences_PapersManager;
use Episciences_Review;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Links the published version of the paper to the DOI of its report (hasReview), on its page and at Crossref.
 * Each action may be done again after an interruption.
 */
final readonly class RelationStep implements ProcessingStep
{
    public const string RELATIONSHIP = 'hasReview';

    /**
     * @param Closure(int $docId): bool|null $updateDocument stores the JSON document of the paper again
     * @param Closure(string $rvcode, int $paperId): void|null $onManualUpdate told about the papers whose metadata
     *        have to be sent to Crossref by hand; null when they are sent automatically
     */
    public function __construct(
        private ReviewReportRepository $repository,
        private DoiDepositRepository $papers,
        private LoggerInterface $logger,
        private ?Closure $onManualUpdate = null,
        private ?Closure $updateDocument = null,
    ) {
    }

    #[\Override]
    public function pending(int $rvid): array
    {
        return $this->repository->findWithoutRelation($rvid);
    }

    #[\Override]
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
    {
        $docId = $this->papers->findPublishedVersion($report->paperId)?->getDocid();

        if (!is_numeric($docId)) {
            throw new RuntimeException('the paper has no published version');
        }

        $this->logger->info(sprintf('%sPaper #%d: %s %s', $dryRun ? '[dry-run] ' : '', $report->paperId, self::RELATIONSHIP, $report->doi));

        if ($dryRun) {
            return true;
        }

        $this->link($report, (int)$docId, $journal);
        $this->refresh($report, (int)$docId, $journal);
        $this->repository->markRelationDone($report->id);

        return true;
    }

    /**
     * The DOI replaces the relation to the same document in HAL, if there is one
     */
    private function link(ReviewReport $report, int $docId, Episciences_Review $journal): void
    {
        $isNew = Episciences_Paper_DatasetsManager::findByValue($docId, $report->doi) === null;

        if ($isNew) {
            $metadata = new Episciences_Paper_DatasetMetadata();
            $metadata->setMetatext(ReportCitation::toCslJson($report, $journal->getName()));

            Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail(
                $docId,
                Episciences_Paper_Dataset::DOI_CODE,
                $report->doi,
                Episciences_Paper_Dataset::PUBLICATION,
                Episciences_Paper_DatasetsMetadataManager::insertOrFail([$metadata]),
                ['relationship' => self::RELATIONSHIP]
            );
        }

        $replaced = $this->removeHalRelations($report, $docId);

        if ($isNew || $replaced !== []) {
            ReportLog::add($report, $replaced === [] ? Episciences_Paper_Logger::CODE_LD_ADDED : Episciences_Paper_Logger::CODE_LD_CHANGED, [
                'typeLd' => Episciences_Paper_Dataset::DOI_CODE,
                'valueLd' => $report->doi,
                'relationship' => self::RELATIONSHIP,
                'replaced' => $replaced,
                'docId' => $docId,
                'paperId' => $report->paperId,
                'username' => 'Episciences',
            ], $docId);
        }
    }

    /**
     * @return list<string> values of the relations removed
     */
    private function removeHalRelations(ReviewReport $report, int $docId): array
    {
        $removed = [];

        foreach (Episciences_Paper_DatasetsManager::getByDocId($docId) as $row) {
            $relation = new Episciences_Paper_Dataset($row);
            $value = (string)$relation->getValue();

            if ($report->halDocument === null || (HalId::tryParse($value) ?? HalId::findInUrl($value))?->identifier !== $report->halDocument->identifier) {
                continue;
            }

            $metadataId = $relation->getIdPaperDatasetsMeta();
            $isRemoved = $metadataId === null
                ? Episciences_Paper_DatasetsManager::deleteById((int)$relation->getId())
                : Episciences_Paper_DatasetsMetadataManager::deleteMetaDataAndDatasetsByIdMd((int)$metadataId);

            if (!$isRemoved) {
                throw new RuntimeException(sprintf('the relation to %s could not be replaced', $value));
            }

            $removed[] = $value;
        }

        return $removed;
    }

    /**
     * The page of the paper, its exports and its metadata at Crossref mention the report
     */
    private function refresh(ReviewReport $report, int $docId, Episciences_Review $journal): void
    {
        $updateDocument = $this->updateDocument ?? Episciences_PapersManager::updateJsonDocumentData(...);

        if (!$updateDocument($docId)) {
            throw new RuntimeException(sprintf('the document of version #%d could not be updated', $docId));
        }

        RevalidationService::enqueueTag($journal->getCode(), 'article-' . $docId);

        if ($this->onManualUpdate === null) {
            CrossrefDeposit::enqueueUpdate($report->paperId);
            return;
        }

        ($this->onManualUpdate)($journal->getCode(), $report->paperId);
    }
}
