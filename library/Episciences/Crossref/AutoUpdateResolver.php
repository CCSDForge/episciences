<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Closure;
use Episciences_Review;
use Episciences_ReviewsManager;

/**
 * Tells whether the Crossref metadata of a paper may be updated automatically
 * (crossref_deposit queue), from the database state read at call time.
 *
 * Only a metadata update of a DOI already registered at Crossref is ever automatic:
 * the doi_queue status must be public, update-pending or update-failed, and every
 * DoiDepositGuard rule that does not need the XML must pass. A registration (billed,
 * cannot be undone) is never sent from the queue.
 */
final class AutoUpdateResolver
{
    /** @var Closure(int): ?Episciences_Review */
    private readonly Closure $journalLoader;

    /**
     * @param (Closure(int): ?Episciences_Review)|null $journalLoader loads a journal with its
     *        settings from its RVID (default: from the database)
     */
    public function __construct(
        private readonly DoiDepositRepository $repository,
        private readonly DoiDepositGuard $guard,
        private readonly bool $hasCredentials,
        ?Closure $journalLoader = null,
    ) {
        $this->journalLoader = $journalLoader ?? self::loadJournal(...);
    }

    /**
     * @return AutoUpdateTarget|string the paper to update, or the reason why it is not updated
     */
    public function resolve(int $paperId): AutoUpdateTarget|string
    {
        $doiQueue = $this->repository->findDoiQueue($paperId);
        $allowed = DoiDepositOperation::Update->allowedQueueStatuses();
        // Checked first, with a single query: most papers have no DOI registered at Crossref
        if ($doiQueue === null || !in_array($doiQueue->getDoi_status(), $allowed, true)) {
            return sprintf(
                'the DOI status is "%s", not one of %s',
                $doiQueue?->getDoi_status() ?? 'none',
                implode(', ', $allowed)
            );
        }

        $publishedVersion = $this->repository->findPublishedVersion($paperId);
        if ($publishedVersion === null) {
            return 'the paper has no published version';
        }

        $journal = ($this->journalLoader)($publishedVersion->getRvid());
        if ($journal === null) {
            return sprintf('the journal #%d was not found', $publishedVersion->getRvid());
        }

        $doi = (string) $publishedVersion->getDoi();
        $refusal = $this->guard->checkBeforeXml(
            $journal,
            $paperId,
            $doi,
            DoiDepositOperation::Update,
            $doiQueue,
            $publishedVersion,
            $this->hasCredentials
        );

        return $refusal ?? new AutoUpdateTarget($journal, $paperId, $doi);
    }

    private static function loadJournal(int $rvid): ?Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find($rvid);
        if (!$journal instanceof Episciences_Review) {
            return null;
        }

        // The journal is cached for the whole process: read its settings again, a worker runs for long
        $journal->loadSettings(true);

        return $journal;
    }
}
