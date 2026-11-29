<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;

/**
 * The visitor asking for a profile, as seen by ProfileAccessPolicy.
 */
final readonly class ProfileViewer
{
    /**
     * Roles allowed to list the users of the journal (resource user-list in journal.navigation.json):
     * they already see every account having a role in the journal, "member" included.
     */
    public const array USER_DIRECTORY_ROLES = [
        Episciences_Acl::ROLE_CHIEF_EDITOR,
        Episciences_Acl::ROLE_ADMIN,
        Episciences_Acl::ROLE_EDITOR,
        Episciences_Acl::ROLE_SECRETARY,
    ];

    /**
     * @param int $uid 0 when anonymous
     * @param bool $isRoot
     * @param bool $canListUsers whether the visitor may list the users of the current journal
     */
    public function __construct(
        public int $uid,
        public bool $isRoot = false,
        public bool $canListUsers = false
    ) {
    }

    public static function anonymous(): self
    {
        return new self(0);
    }

    /**
     * @param list<string> $roles roles of the visitor in the current journal
     */
    public static function fromRoles(int $uid, array $roles): self
    {
        if ($uid <= 0) {
            return self::anonymous();
        }

        return new self(
            $uid,
            in_array(Episciences_Acl::ROLE_ROOT, $roles, true),
            array_intersect($roles, self::USER_DIRECTORY_ROLES) !== []
        );
    }

    public function key(): string
    {
        return implode(':', [$this->uid, (int)$this->isRoot, (int)$this->canListUsers]);
    }
}
