<?php

declare(strict_types=1);

namespace Episciences\User;

use Episciences_Acl;

/**
 * Who may change the roles of an account of the current journal, or remove it from the journal.
 *
 * - root accounts are managed by root only;
 * - the accounts holding a journal administration role (chief editor, administrator) by an administrator or above;
 * - the other accounts by a secretary or above.
 * The journal administration roles are granted and withdrawn by an administrator or above only.
 */
final class AccountManagementPolicy
{
    /** @var list<string> */
    private const array ADMINISTRATION_ROLES = [
        Episciences_Acl::ROLE_CHIEF_EDITOR,
        Episciences_Acl::ROLE_ADMIN,
    ];

    private function __construct()
    {
    }

    /**
     * @param list<string> $targetRoles roles of the account, in the current journal
     * @param bool $callerIsAdministrator the caller is an administrator, a chief editor or root in the current journal
     * @param bool $callerIsRoot the caller is root in the current journal
     */
    public static function canManage(array $targetRoles, bool $callerIsAdministrator, bool $callerIsRoot): bool
    {
        if (in_array(Episciences_Acl::ROLE_ROOT, $targetRoles, true)) {
            return $callerIsRoot;
        }

        if (array_intersect($targetRoles, self::ADMINISTRATION_ROLES) !== []) {
            return $callerIsAdministrator;
        }

        return true;
    }

    /**
     * Roles among $roles that the caller may grant or withdraw
     *
     * @param list<string> $roles
     * @return list<string>
     */
    public static function grantableRoles(array $roles, bool $callerIsAdministrator): array
    {
        if ($callerIsAdministrator) {
            return $roles;
        }

        return array_values(array_diff($roles, self::ADMINISTRATION_ROLES));
    }
}
