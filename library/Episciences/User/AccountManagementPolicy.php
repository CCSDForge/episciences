<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;

/**
 * Who may change the roles of an account of the current journal, or remove it from the journal.
 *
 * The journal management roles (chief editor, administrator, secretary) are at the same level:
 * - root accounts are managed by root only;
 * - the accounts holding a journal management role by a journal manager (or root);
 * - the other accounts by anyone allowed on the page (the ACL and Episciences_Acl::getEditableRoles()
 *   limit the roles an editor may grant).
 * The journal management roles are granted and withdrawn by a journal manager (or root) only.
 */
final class AccountManagementPolicy
{
    /** @var list<string> */
    private const array MANAGEMENT_ROLES = [
        Episciences_Acl::ROLE_CHIEF_EDITOR,
        Episciences_Acl::ROLE_ADMIN,
        Episciences_Acl::ROLE_SECRETARY,
    ];

    private function __construct()
    {
    }

    /**
     * @param list<string> $targetRoles roles of the account, in the current journal
     * @param bool $callerIsJournalManager the caller is a secretary, an administrator, a chief editor or root in the current journal
     * @param bool $callerIsRoot the caller is root in the current journal
     */
    public static function canManage(array $targetRoles, bool $callerIsJournalManager, bool $callerIsRoot): bool
    {
        if (in_array(Episciences_Acl::ROLE_ROOT, $targetRoles, true)) {
            return $callerIsRoot;
        }

        if (array_intersect($targetRoles, self::MANAGEMENT_ROLES) !== []) {
            return $callerIsJournalManager;
        }

        return true;
    }

    /**
     * Roles among $roles that the caller may grant or withdraw
     *
     * @param list<string> $roles
     * @return list<string>
     */
    public static function grantableRoles(array $roles, bool $callerIsJournalManager): array
    {
        if ($callerIsJournalManager) {
            return $roles;
        }

        return array_values(array_diff($roles, self::MANAGEMENT_ROLES));
    }
}
