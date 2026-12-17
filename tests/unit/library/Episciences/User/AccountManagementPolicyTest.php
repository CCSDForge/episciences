<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\AccountManagementPolicy;
use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountManagementPolicyTest extends TestCase
{
    /**
     * @return array<string, array{list<string>}>
     */
    public static function managementRolesProvider(): array
    {
        return [
            'chief editor' => [[Episciences_Acl::ROLE_CHIEF_EDITOR]],
            'administrator' => [[Episciences_Acl::ROLE_ADMIN]],
            'secretary' => [[Episciences_Acl::ROLE_SECRETARY]],
            'administrator among other roles' => [[Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_ADMIN]],
        ];
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function otherRolesProvider(): array
    {
        return [
            'member' => [[Episciences_Acl::ROLE_MEMBER]],
            'editor and reviewer' => [[Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_REVIEWER]],
            'no role' => [[]],
        ];
    }

    /**
     * @param list<string> $targetRoles
     */
    #[DataProvider('managementRolesProvider')]
    public function testManagementAccountIsManagedByAJournalManagerOnly(array $targetRoles): void
    {
        self::assertFalse(AccountManagementPolicy::canManage($targetRoles, false, false));
        self::assertTrue(AccountManagementPolicy::canManage($targetRoles, true, false));
        self::assertTrue(AccountManagementPolicy::canManage($targetRoles, true, true));
    }

    public function testRootAccountIsManagedByRootOnly(): void
    {
        $targetRoles = [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_ROOT];

        self::assertFalse(AccountManagementPolicy::canManage($targetRoles, false, false));
        self::assertFalse(AccountManagementPolicy::canManage($targetRoles, true, false));
        self::assertTrue(AccountManagementPolicy::canManage($targetRoles, true, true));
    }

    /**
     * @param list<string> $targetRoles
     */
    #[DataProvider('otherRolesProvider')]
    public function testOtherAccountIsManagedByAnyoneAllowedOnThePage(array $targetRoles): void
    {
        self::assertTrue(AccountManagementPolicy::canManage($targetRoles, false, false));
        self::assertTrue(AccountManagementPolicy::canManage($targetRoles, true, false));
    }

    public function testManagementRolesAreGrantedByAJournalManagerOnly(): void
    {
        $roles = [
            Episciences_Acl::ROLE_REVIEWER,
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_SECRETARY,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
        ];

        self::assertSame(
            [Episciences_Acl::ROLE_REVIEWER],
            AccountManagementPolicy::grantableRoles($roles, false)
        );
        self::assertSame($roles, AccountManagementPolicy::grantableRoles($roles, true));
    }
}
