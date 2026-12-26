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
     * User acting as another one (su) whose own conflicts of interest apply too, null when there is none:
     * the root and the users who are only administrators do not declare conflicts.
     */
    public static function switchedFromUid(): ?int
    {
        $original = Episciences_Auth::getOriginalIdentity();

        return $original instanceof Episciences_User
            && (int)$original->getUid() !== (int)Episciences_Auth::getUid()
            && !$original->isRoot()
            && !$original->hasOnlyAdministratorRole()
                ? (int)$original->getUid()
                : null;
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

        $switchedFromUid = self::switchedFromUid();

        $suAnswer = $switchedFromUid !== null
            ? $paper->checkConflictResponse($switchedFromUid)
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
