<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Facts about accounts that ProfileAccessPolicy needs, read from the database in production
 * (ProfileAccessRepository) and programmed in the tests.
 */
interface ProfileAccessFacts
{
    /**
     * Whether the account holds, in the journal, a role shown on the public pages (editorial staff,
     * editors of sections and volumes): see ProfileAccessPolicy::PUBLIC_ROLES.
     */
    public function isPublicProfile(int $uid, int $rvid): bool;

    /**
     * Whether the account takes part in the journal: a role other than "member" (given to anyone at
     * the first login), an assignment of a registered user, or a submitted paper.
     */
    public function isJournalParticipant(int $uid, int $rvid): bool;

    /**
     * Whether the account holds any role in the journal, "member" included: the accounts listed on
     * the user list of the journal.
     */
    public function hasJournalRole(int $uid, int $rvid): bool;
}
