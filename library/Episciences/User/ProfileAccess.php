<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Auth;
use Zend_Registry;

/**
 * Profile access of the current visitor in the current journal: the entry point of the controller
 * actions (user/view, user/card, user/photo) and of the view helpers building the profile links.
 *
 * One instance per request (kept in the registry), so that the decisions taken for the links of a
 * page are not read again from the database.
 */
final class ProfileAccess
{
    private const string REGISTRY_KEY = 'Episciences\User\ProfileAccess';

    public function __construct(
        private readonly ProfileAccessRepository $repository,
        private readonly ProfileAccessPolicy $policy,
        private readonly ProfileViewer $viewer,
        private readonly int $rvid
    ) {
    }

    public static function current(): self
    {
        if (Zend_Registry::isRegistered(self::REGISTRY_KEY)) {
            $instance = Zend_Registry::get(self::REGISTRY_KEY);
            if ($instance instanceof self) {
                return $instance;
            }
        }

        $repository = new ProfileAccessRepository();
        $rvid = defined('RVID') ? RVID : 0;
        $viewer = Episciences_Auth::isLogged()
            ? ProfileViewer::fromRoles((int)Episciences_Auth::getUid(), Episciences_Auth::getRoles())
            : ProfileViewer::anonymous();
        $instance = new self($repository, new ProfileAccessPolicy($repository), $viewer, $rvid);
        Zend_Registry::set(self::REGISTRY_KEY, $instance);

        return $instance;
    }

    /**
     * UID of the profile addressed by $uuid when the visitor may see it, null otherwise.
     *
     * A malformed UUID, an unknown account and a refused profile give the same answer: the caller
     * must answer them the same way, so that nobody can tell an existing account from a missing one.
     */
    public function resolveViewableUid(mixed $uuid): ?int
    {
        $uid = $this->repository->findUidByUuid($uuid);

        return $uid !== null && $this->canView($uid) ? $uid : null;
    }

    public function canView(int $targetUid): bool
    {
        return $this->policy->canView($this->viewer, $targetUid, $this->rvid);
    }

    public function isPublicProfile(int $targetUid): bool
    {
        return $this->rvid > 0 && $this->repository->isPublicProfile($targetUid, $this->rvid);
    }
}
