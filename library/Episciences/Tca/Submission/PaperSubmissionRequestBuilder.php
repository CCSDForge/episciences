<?php

declare(strict_types=1);

namespace Episciences\Tca\Submission;

use DateTimeImmutable;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Request\SubmissionRequest;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_ReviewsManager;
use Episciences_Volume;
use Episciences_VolumesManager;
use Exception;

/**
 * Reads the paper, journal, volume and chief editors from the application database.
 *
 * The worker serves every journal: nothing here relies on the "current journal" of a web request (see
 * ChiefEditorDirectory). Thin glue over the legacy managers, exercised by the end-to-end run on the test tenant.
 */
final readonly class PaperSubmissionRequestBuilder implements SubmissionRequestBuilder
{
    /** Language of the volume name. */
    private const string VOLUME_NAME_LANGUAGE = 'en';

    public function __construct(private ChiefEditorDirectory $chiefEditors = new ChiefEditorDirectory())
    {
    }

    #[\Override]
    public function build(SubmissionRecord $check): ?SubmissionRequest
    {
        $paper = Episciences_PapersManager::get($check->docId, false);
        $journal = Episciences_ReviewsManager::find($check->rvId);

        if ($check->ownerUid === null || !$paper instanceof Episciences_Paper || !$journal instanceof Episciences_Review) {
            return null;
        }

        $volume = $paper->getVid() > 0 ? Episciences_VolumesManager::find($paper->getVid(), $check->rvId) : false;

        return new SubmissionRequest(
            $check->ownerUid,
            $check->submitterUid,
            PaperTitle::choose($paper->getMetadata('title'), $paper->getMetadata('language')),
            $check->paperId,
            $check->docId,
            $journal->getCode(),
            $journal->getName(),
            $this->chiefEditors->forJournal($check->rvId),
            $this->submittedAt($paper),
            $volume instanceof Episciences_Volume ? (int)$volume->getVid() : null,
            $volume instanceof Episciences_Volume ? $volume->getName(self::VOLUME_NAME_LANGUAGE) : null
        );
    }

    /** Submission date of the paper version (PAPERS.WHEN), now when unreadable. */
    private function submittedAt(Episciences_Paper $paper): DateTimeImmutable
    {
        $when = $paper->getWhen();

        try {
            return is_string($when) && $when !== '' ? new DateTimeImmutable($when) : new DateTimeImmutable();
        } catch (Exception) {
            return new DateTimeImmutable();
        }
    }
}
