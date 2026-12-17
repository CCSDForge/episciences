<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;

/**
 * Who may see the profile (page, card, photo) of an account.
 *
 * - one's own profile: always;
 * - root: any account, on the portal too;
 * - on the portal (RVID 0), nobody else: there is no journal to scope the accounts;
 * - in a journal, a public profile (editorial staff, editors of sections and volumes): everybody,
 *   anonymous visitors included;
 * - any other account: only a logged-in participant of the journal, and only if the account takes
 *   part in the journal too. A plain "member" (any account, after its first login) is not enough;
 * - those who may list the users of the journal (ProfileViewer::USER_DIRECTORY_ROLES) also see every
 *   account having a role in the journal, "member" included, as on the user list.
 *
 * Profiles are addressed by UUID, never by the sequential UID: the policy decides what a visitor
 * holding a UUID may see, the UUID prevents walking through the accounts.
 */
final class ProfileAccessPolicy
{
    /**
     * Roles whose holders are shown on the public pages of the journal: the editorial staff page
     * (ReviewController::staffAction()) and the editors of sections and volumes, which are listed only
     * while they hold one of the editor roles (Episciences_Section / Episciences_Volume::loadEditors()).
     */
    public const array PUBLIC_ROLES = [
        Episciences_Acl::ROLE_CHIEF_EDITOR,
        Episciences_Acl::ROLE_EDITOR,
        Episciences_Acl::ROLE_GUEST_EDITOR,
        Episciences_Acl::ROLE_SECRETARY,
        Episciences_Acl::ROLE_WEBMASTER,
    ];

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /** @var array<string, bool> decisions already taken during the request */
    private array $decisions = [];

    public function __construct(private readonly ProfileAccessFacts $facts)
    {
    }

    /**
     * Whether $uuid is a well-formed UUID: anything else is refused before reaching the database.
     */
    public static function isWellFormedUuid(mixed $uuid): bool
    {
        return is_string($uuid) && preg_match(self::UUID_PATTERN, $uuid) === 1;
    }

    /**
     * @param ProfileViewer $viewer the visitor
     * @param int $targetUid UID of the profile to show
     * @param int $rvid current journal, 0 on the portal
     */
    public function canView(ProfileViewer $viewer, int $targetUid, int $rvid): bool
    {
        $key = $viewer->key() . '|' . $targetUid . '|' . $rvid;

        return $this->decisions[$key] ??= $this->decide($viewer, $targetUid, $rvid);
    }

    private function decide(ProfileViewer $viewer, int $targetUid, int $rvid): bool
    {
        if ($targetUid <= 0) {
            return false;
        }

        if (($viewer->uid > 0 && $viewer->uid === $targetUid) || $viewer->isRoot) {
            return true;
        }

        if ($rvid <= 0) {
            return false;
        }

        if ($this->facts->isPublicProfile($targetUid, $rvid)) {
            return true;
        }

        if ($viewer->uid <= 0) {
            return false;
        }

        if ($viewer->canListUsers && $this->facts->hasJournalRole($targetUid, $rvid)) {
            return true;
        }

        return $this->facts->isJournalParticipant($viewer->uid, $rvid)
            && $this->facts->isJournalParticipant($targetUid, $rvid);
    }
}
