<?php

declare(strict_types=1);

namespace Episciences\Paper;

use Episciences_Acl;
use Episciences_EditorsManager;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Paper_ConflictsManager;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use Zend_Db_Statement_Exception;

/**
 * Reads what AssignmentEligibilityPolicy needs to know of the users about to be assigned to a paper
 * (co-authors, declared conflicts of interest, declined papers), and the reviewers already invited to it.
 */
final class AssignmentEligibilityService
{
    private function __construct()
    {
    }

    /**
     * Users of $uids who may not be assigned to the paper with $role
     * @param list<int> $uids
     * @param list<int> $roleHolders users holding a role offered for the assignment
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    public static function ineligibleUids(
        Episciences_Paper $paper,
        array $uids,
        array $roleHolders,
        string $role,
        bool $conflictsEnabled
    ): array {
        if ($uids === []) {
            return [];
        }

        $coAuthors = [];
        $coAuthorAssignments = Episciences_User_AssignmentsManager::findAll(['ITEMID' => $paper->getDocid(), 'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR]);
        foreach (is_array($coAuthorAssignments) ? $coAuthorAssignments : [] as $assignment) {
            $coAuthors[] = (int)$assignment->getUid();
        }
        $declaredConflicts = $conflictsEnabled
            ? array_map('intval', Episciences_Paper_ConflictsManager::fetchSelectedCol('by', ['answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'], 'paper_id' => $paper->getPaperid()]))
            : [];
        // Only editors decline to handle a paper
        $declined = $role === Episciences_User_Assignment::ROLE_EDITOR
            ? array_map(static fn(array $comment): int => (int)$comment['UID'], Episciences_EditorsManager::getRejectionComments((int)$paper->getDocid()))
            : [];

        $ineligible = [];
        foreach ($uids as $uid) {
            $candidate = new AssignmentCandidate(
                in_array($uid, $roleHolders, true),
                $uid === (int)$paper->getUid(),
                in_array($uid, $coAuthors, true),
                in_array($uid, $declaredConflicts, true),
                in_array($uid, $declined, true)
            );
            if (AssignmentEligibilityPolicy::check($candidate, $conflictsEnabled) !== null) {
                $ineligible[] = $uid;
            }
        }

        return $ineligible;
    }

    /**
     * Accounts with an accepted or pending invitation to review the paper (temporary accounts left out)
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    public static function ongoingReviewerInvitationUids(Episciences_Paper $paper): array
    {
        return self::ongoingInvitationUids($paper->getInvitations([
            Episciences_User_Assignment::STATUS_ACTIVE,
            Episciences_User_Assignment::STATUS_PENDING,
        ], true));
    }

    /**
     * Accounts with an accepted or pending invitation among invitations sorted by status
     * (Episciences_Paper::getInvitations() with $sorted), temporary accounts left out
     * @param array<array-key, mixed> $invitations
     * @return list<int>
     */
    public static function ongoingInvitationUids(array $invitations): array
    {
        $uids = [];

        foreach ([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_PENDING] as $status) {
            $byStatus = $invitations[$status] ?? [];
            foreach (is_array($byStatus) ? $byStatus : [] as $invitation) {
                if (is_array($invitation) && !$invitation['TMP_USER']) {
                    $uids[(int)$invitation['UID']] = (int)$invitation['UID'];
                }
            }
        }

        return array_values($uids);
    }
}
