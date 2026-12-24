<?php

declare(strict_types=1);

namespace Episciences\Paper\Review;

/**
 * Which accounts found by a search of the reviewer invitation are offered: neither the contributor of the paper,
 * nor an address that is never invited, nor an account that may not review the paper or is already invited to.
 */
final readonly class ReviewerCandidateFilter
{
    /**
     * @param list<string> $ignoredEmails addresses never invited to review
     * @param list<int> $ineligibleUids accounts that may not review the paper
     * @param list<int> $invitedUids accounts with an accepted or pending invitation to review the paper
     */
    public function __construct(
        private int $ownerUid,
        private array $ignoredEmails,
        private array $ineligibleUids,
        private array $invitedUids,
    ) {
    }

    /**
     * @param array<int, string> $candidates e-mail addresses of the accounts found, by uid
     */
    public function apply(array $candidates): ReviewerCandidateSelection
    {
        $offered = [];
        foreach ($candidates as $uid => $email) {
            if ($this->isOffered($uid, $email)) {
                $offered[] = $uid;
            }
        }

        return new ReviewerCandidateSelection(
            $candidates !== [],
            $offered,
            $this->emptyReason($candidates, $offered)
        );
    }

    private function isOffered(int $uid, string $email): bool
    {
        return $uid !== $this->ownerUid
            && !in_array($email, $this->ignoredEmails, true)
            && !in_array($uid, $this->ineligibleUids, true)
            && !in_array($uid, $this->invitedUids, true);
    }

    /**
     * @param array<int, string> $candidates
     * @param list<int> $offered
     */
    private function emptyReason(array $candidates, array $offered): EmptyCandidateListReason
    {
        if ($candidates === [] || $offered !== []) {
            return EmptyCandidateListReason::None;
        }

        $uids = array_keys($candidates);
        if (in_array($this->ownerUid, $uids, true)) {
            return EmptyCandidateListReason::PaperOwner;
        }

        if (array_intersect($uids, $this->ineligibleUids) !== []) {
            return EmptyCandidateListReason::Ineligible;
        }

        return EmptyCandidateListReason::AlreadyInvited;
    }
}
