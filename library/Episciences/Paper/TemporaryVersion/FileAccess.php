<?php

declare(strict_types=1);

namespace Episciences\Paper\TemporaryVersion;

use Closure;
use Episciences\AppRegistry;
use Episciences\Paper\Files\DocumentFilePolicy;
use Episciences\Paper\PaperConflictChecker;
use Episciences\User\EditorialScope;
use Episciences_Auth;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_ReviewsManager;
use Exception;

/**
 * Access of a user to the files of the temporary versions of a paper. The files are shared by all its versions: the
 * user must be allowed on one of them (see DocumentFilePolicy::isTemporaryVersionFileAllowed()).
 *
 * Shared by the delivery of the files and by the pages which link to them. One instance checks the versions of a
 * single paper.
 */
final class FileAccess
{
    /** Declared for the paper, not for a version: looked up once */
    private ?bool $hasConflict = null;

    /**
     * @param Closure(Episciences_Paper): bool $conflictDetector
     */
    public function __construct(
        private readonly int $uid,
        private readonly bool $isStaffOfEveryPaper,
        private readonly Closure $conflictDetector
    ) {
    }

    /**
     * @param bool $toWrite upload or removal (see DocumentFilePolicy::isTemporaryVersionFileWritable()), else reading
     */
    public function isGrantedBy(Episciences_Paper $version, bool $toWrite = false): bool
    {
        // Reading follows the paper pages: a deleted or removed version is closed to its author, co-authors and
        // reviewers
        $isClosed = !$toWrite && ($version->isDeleted() || $version->isRemoved());
        $isOwnerOrCoAuthor = !$isClosed && $version->isOwnerOrCoAuthor();
        // Not isAssignedEditorOrCopyEditor(), which loads the latest version again: it is one of the versions.
        // The authors never handle their own paper (findManagementRefusal()).
        $isEditorialStaff = !$version->isOwnerOrCoAuthorOfAnyVersion()
            && ($this->isStaffOfEveryPaper || $version->getEditor($this->uid) || $version->getCopyEditor($this->uid));

        // Only withdraws the access of the editorial staff: not looked up for the others
        if ($isEditorialStaff) {
            $this->hasConflict ??= ($this->conflictDetector)($version);
        }

        return $toWrite
            ? DocumentFilePolicy::isTemporaryVersionFileWritable($isOwnerOrCoAuthor, (bool) $this->hasConflict, $isEditorialStaff)
            : DocumentFilePolicy::isTemporaryVersionFileAllowed(
                $isOwnerOrCoAuthor,
                (bool) $this->hasConflict,
                $isEditorialStaff,
                !$isClosed && array_key_exists($this->uid, $version->getReviewers())
            );
    }

    /**
     * For the pages of the current journal: same answer as the delivery of the files (FileController::tmpAction()),
     * without logging a refusal, the user having asked for nothing yet.
     */
    public static function isReadableByLoggedUser(int $paperId): bool
    {
        if ($paperId <= 0 || !Episciences_Auth::isLogged()) {
            return false;
        }

        try {
            $review = Episciences_ReviewsManager::find(RVID);

            if (!$review instanceof Episciences_Review) {
                return false;
            }

            $review->loadSettings();
            $access = new self(
                (int) Episciences_Auth::getUid(),
                EditorialScope::rolesHandleEveryPaper(
                    Episciences_Auth::isSecretary(),
                    Episciences_Auth::isEditor(),
                    Episciences_Auth::isCopyEditor(),
                    (bool) $review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS),
                    (bool) $review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS)
                ),
                static fn(Episciences_Paper $version): bool => PaperConflictChecker::isDetected($version, $review)
            );

            // Loaded again, one at a time: the reviewers of the displayed version may have been loaded with others
            // than the active ones
            foreach (Episciences_PapersManager::getDocIdsByPaperIdInJournal($paperId, RVID) as $docId) {
                $version = Episciences_PapersManager::get($docId, false, RVID);

                if ($version instanceof Episciences_Paper && $access->isGrantedBy($version)) {
                    return true;
                }
            }
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Temporary version file access check failed', [
                'paperId' => $paperId,
                'exception' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
