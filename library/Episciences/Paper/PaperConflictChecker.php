<?php

declare(strict_types=1);

namespace Episciences\Paper;

use Episciences_Auth;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Episciences_ReviewsManager;
use Episciences_User;

/**
 * Evaluates whether the logged-in user (or an active switch-user identity) has an unresolved
 * conflict of interest on a paper when the journal has COI checking enabled.
 */
final class PaperConflictChecker
{
    private function __construct()
    {
    }

    public static function evaluate(
        bool $isCoiEnabled,
        bool $isAllowedToDeclareConflict,
        bool $hasOnlyAdministratorRole,
        bool $isSignedInAs,
        string $authAnswer,
        string $suAnswer,
    ): bool {
        if (!$isCoiEnabled) {
            return false;
        }

        $conflictResponses = [Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        if (!$hasOnlyAdministratorRole) {
            $conflictResponses[] = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
        }

        $isAuthHasConflict = in_array($authAnswer, $conflictResponses, true);
        $isSuHasConflict = $isSignedInAs && in_array($suAnswer, $conflictResponses, true);

        return ($isAllowedToDeclareConflict && ($isSuHasConflict || $isAuthHasConflict))
            || ($hasOnlyAdministratorRole && $isAuthHasConflict);
    }

    /**
     * The same rules as evaluate(), for SQL filters over many papers: per uid, the answers that put a paper in
     * conflict for the logged-in user. A paper without an answer of that uid counts as answered "later", as in
     * Episciences_Paper::checkConflictResponse(). A paper is in conflict when one of the uids has one of its answers.
     *
     * @param int|null $suUid the original identity of a switch-user session, unless it is root or administrator only
     *                        (its answer then never counts, see isDetected())
     * @return array<int, list<string>> uid => answers
     */
    public static function conflictingAnswers(
        bool $isCoiEnabled,
        bool $isAllowedToDeclareConflict,
        bool $hasOnlyAdministratorRole,
        int $loggedUid,
        ?int $suUid,
    ): array {
        if (!$isCoiEnabled) {
            return [];
        }

        $answers = [Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        if (!$hasOnlyAdministratorRole) {
            $answers[] = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
        }

        $byUid = [];
        if ($isAllowedToDeclareConflict || $hasOnlyAdministratorRole) {
            $byUid[$loggedUid] = $answers;
        }
        if ($suUid !== null && $suUid !== $loggedUid && $isAllowedToDeclareConflict) {
            $byUid[$suUid] = $answers;
        }

        return $byUid;
    }

    /**
     * conflictingAnswers() for the logged-in user and the journal.
     *
     * @return array<int, list<string>> uid => answers; empty for root, or when the journal has no COI checking
     */
    public static function conflictingAnswersForLoggedUser(?Episciences_Review $journal = null): array
    {
        if (!Episciences_Auth::isLogged() || Episciences_Auth::isRoot()) {
            return [];
        }

        $review = $journal;
        if (!$review instanceof Episciences_Review) {
            $found = Episciences_ReviewsManager::find(RVID);
            if ($found instanceof Episciences_Review) {
                $found->loadSettings();
                $review = $found;
            }
        }

        $loggedUid = (int)Episciences_Auth::getUid();
        $suUser = Episciences_Auth::getOriginalIdentity();
        $suUid = $suUser instanceof Episciences_User && (int)$suUser->getUid() !== $loggedUid
            && !$suUser->isRoot() && !$suUser->hasOnlyAdministratorRole()
            ? (int)$suUser->getUid()
            : null;

        return self::conflictingAnswers(
            isCoiEnabled: $review instanceof Episciences_Review
                && (bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED),
            isAllowedToDeclareConflict: Episciences_Auth::isAllowedToDeclareConflict(),
            hasOnlyAdministratorRole: Episciences_Auth::hasOnlyAdministratorRole(),
            loggedUid: $loggedUid,
            suUid: $suUid,
        );
    }

    public static function isDetected(Episciences_Paper $paper, ?Episciences_Review $journal = null): bool
    {
        if (!Episciences_Auth::isLogged()) {
            return true;
        }

        if (Episciences_Auth::isRoot()) {
            return false;
        }

        $review = $journal;
        if ($review === null) {
            $found = Episciences_ReviewsManager::find(RVID);
            if ($found instanceof Episciences_Review) {
                $found->loadSettings();
                $review = $found;
            }
        }

        if (
            !$review instanceof Episciences_Review
            || !(bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED)
        ) {
            return false;
        }

        $loggedUid = (int)Episciences_Auth::getUid();
        $suUser = Episciences_Auth::getOriginalIdentity();
        $isSignedInAs = $suUser instanceof Episciences_User && (int)$suUser->getUid() !== $loggedUid;

        $suAnswer = ($isSignedInAs && !$suUser->isRoot() && !$suUser->hasOnlyAdministratorRole())
            ? $paper->checkConflictResponse((int)$suUser->getUid())
            : Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];

        $authAnswer = $paper->checkConflictResponse($loggedUid);

        return self::evaluate(
            isCoiEnabled: true,
            isAllowedToDeclareConflict: Episciences_Auth::isAllowedToDeclareConflict(),
            hasOnlyAdministratorRole: Episciences_Auth::hasOnlyAdministratorRole(),
            isSignedInAs: $isSignedInAs,
            authAnswer: $authAnswer,
            suAnswer: $suAnswer,
        );
    }
}
