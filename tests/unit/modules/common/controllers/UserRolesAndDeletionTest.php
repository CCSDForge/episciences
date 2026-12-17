<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_Acl;
use Episciences_Csrf_Helper;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use UserDefaultController;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Layout_Controller_Action_Helper_Layout;

/**
 * Journal account management: roles form, roles saving, role tags and account removal act on the
 * accounts of the current journal only.
 */
final class UserRolesAndDeletionTest extends ControllerTestCase
{
    private const int TARGET_UID = 1815;

    protected function setUp(): void
    {
        self::loadController('common', 'UserDefaultController');
    }

    /**
     * The account $uid holds $roles in journal $rvid (the current journal by default).
     *
     * @param list<string> $roles
     */
    private function givenAccount(int $uid, array $roles, int $rvid = RVID): void
    {
        $this->db->respondTo(
            '/FROM `USER_ROLES` WHERE .*\(UID = ' . $uid . '\)/',
            static function (string $sql) use ($rvid, $roles): array {
                // Queries of a journal answer the roles of $rvid only; the others answer all the roles
                if (str_contains($sql, '(RVID = ') && !str_contains($sql, '(RVID = ' . $rvid . ')')) {
                    return [];
                }

                return array_map(static fn(string $role): array => ['ROLEID' => $role, 'RVID' => $rvid], $roles);
            }
        );
    }

    /**
     * Run $action with the layout enabled, and tell whether the action left it enabled.
     *
     * @return array{DispatchResult, bool}
     */
    private function dispatchWithLayout(string $action, Zend_Controller_Request_HttpTestCase $request): array
    {
        $layout = Zend_Controller_Action_HelperBroker::getStaticHelper('layout');
        self::assertInstanceOf(Zend_Layout_Controller_Action_Helper_Layout::class, $layout);
        $wasEnabled = $layout->isEnabled();
        $layout->enableLayout();
        try {
            $result = $this->dispatch(UserDefaultController::class, $action, $request);
            $isEnabled = $layout->isEnabled();
        } finally {
            $wasEnabled ? $layout->enableLayout() : $layout->disableLayout();
        }

        return [$result, $isEnabled];
    }

    /**
     * The account $uid has local data (a name)
     */
    private function givenProfile(int $uid): void
    {
        $this->db->respondTo(
            '/FROM `USER` WHERE \(UID = ' . $uid . '\)/',
            [['UID' => $uid, 'LASTNAME' => 'Lovelace', 'FIRSTNAME' => 'Ada', 'SCREEN_NAME' => 'Ada Lovelace', 'LANGUEID' => 'en', 'uuid' => '00000000-0000-4000-8000-000000001815']]
        );
    }

    private function hasWrittenRoles(): bool
    {
        foreach ($this->db->queries() as $query) {
            if (preg_match('/^\s*INSERT/i', $query['sql'])) {
                return true;
            }
        }

        return $this->db->deletes() !== [];
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidUidProvider(): array
    {
        return [
            'not a positive integer' => ['0'],
            'non-numeric text' => ['ada'],
            'negative integer' => ['-4'],
            'array value' => [['4']],
        ];
    }

    // ------------------------------------------------------------------
    // Roles form
    // ------------------------------------------------------------------

    public function testRolesFormAnswersAjaxPostOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->getRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(403, $result->statusCode());
        self::assertStringNotContainsString('<form', $result->body());
    }

    public function testRolesFormOfAnAccountOfAnotherJournalIsNotFound(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR], RVID + 1);

        [$result, $layoutEnabled] = $this->dispatchWithLayout('rolesform', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(404, $result->statusCode());
        self::assertStringNotContainsString('<form', $result->body());
        self::assertFalse($layoutEnabled);
    }

    public function testRolesFormOffersTheManagementRolesToASecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);
        $this->givenProfile(self::TARGET_UID);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_REVIEWER . '"', $result->body());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_SECRETARY . '"', $result->body());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_ADMIN . '"', $result->body());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_CHIEF_EDITOR . '"', $result->body());
    }

    public function testRolesFormOffersTheAdministrationRolesToAnAdministrator(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);
        $this->givenProfile(self::TARGET_UID);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_ADMIN . '"', $result->body());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_CHIEF_EDITOR . '"', $result->body());
    }

    public function testRolesFormOfAChiefEditorIsOfferedToASecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_CHIEF_EDITOR]);
        $this->givenProfile(self::TARGET_UID);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(200, $result->statusCode());
        self::assertStringContainsString('value="' . Episciences_Acl::ROLE_CHIEF_EDITOR . '"', $result->body());
    }

    public function testRolesFormOfASecretaryIsForAnEditorForbidden(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(403, $result->statusCode());
        self::assertStringNotContainsString('<form', $result->body());
    }

    public function testRolesFormOfTheOwnAccountIsForbidden(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::UID, [Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => (string)self::UID]));

        self::assertSame(403, $result->statusCode());
        self::assertStringNotContainsString('<form', $result->body());
    }

    #[DataProvider('invalidUidProvider')]
    public function testRolesFormNeedsAValidAccountId(mixed $uid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(UserDefaultController::class, 'rolesform', $this->xhrPostRequest(['uid' => $uid]));

        self::assertSame(404, $result->statusCode());
        self::assertStringNotContainsString('<form', $result->body());
    }

    // ------------------------------------------------------------------
    // Roles saving
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $post
     */
    private function saveRoles(array $post): DispatchResult
    {
        return $this->dispatch(UserDefaultController::class, 'saveroles', $this->xhrPostRequest($post));
    }

    #[DataProvider('invalidUidProvider')]
    public function testRolesAreSavedForAValidAccountIdOnly(mixed $uid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $token = Episciences_Csrf_Helper::generateToken('user_saveroles_0');

        $result = $this->saveRoles([
            'uid' => $uid,
            'roles_0' => [Episciences_Acl::ROLE_REVIEWER],
            (string)$token['name'] => (string)$token['value'],
        ]);

        self::assertSame(404, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertFalse($this->hasWrittenRoles());
    }

    public function testRolesOfAnAccountOfAnotherJournalAreNotSaved(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR], RVID + 1);

        $result = $this->saveRoles([
            'uid' => (string)self::TARGET_UID,
            'roles_' . self::TARGET_UID => [Episciences_Acl::ROLE_REVIEWER],
        ] + $this->formToken('user_saveroles_' . self::TARGET_UID));

        self::assertSame(404, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertFalse($this->hasWrittenRoles());
    }

    public function testRolesOfAChiefEditorAreChangedByASecretary(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_CHIEF_EDITOR]);

        $result = $this->saveRoles([
            'uid' => (string)self::TARGET_UID,
            'roles_' . self::TARGET_UID => [Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITORIAL_BOARD],
        ] + $this->formToken('user_saveroles_' . self::TARGET_UID));

        self::assertSame('1', $result->body());
        self::assertSame(
            ['INSERT IGNORE INTO USER_ROLES (UID, RVID, ROLEID) VALUES ('
                . self::TARGET_UID . ',' . RVID . ",'" . Episciences_Acl::ROLE_CHIEF_EDITOR . "'),("
                . self::TARGET_UID . ',' . RVID . ",'" . Episciences_Acl::ROLE_EDITORIAL_BOARD . "')"],
            $this->roleInserts()
        );
    }

    public function testRolesOfAnAdministratorAreNotChangedByAnEditor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_ADMIN]);

        $result = $this->saveRoles([
            'uid' => (string)self::TARGET_UID,
            'roles_' . self::TARGET_UID => [Episciences_Acl::ROLE_REVIEWER],
        ] + $this->formToken('user_saveroles_' . self::TARGET_UID));

        self::assertSame(403, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertFalse($this->hasWrittenRoles());
    }

    public function testOwnRolesAreNotChangedFromTheRolesForm(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::UID, [Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->saveRoles([
            'uid' => (string)self::UID,
            'roles_' . self::UID => [Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_REVIEWER],
        ] + $this->formToken('user_saveroles_' . self::UID));

        self::assertSame(403, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertFalse($this->hasWrittenRoles());
    }

    public function testSecretaryGrantsTheManagementRoles(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->saveRoles([
            'uid' => (string)self::TARGET_UID,
            'roles_' . self::TARGET_UID => [Episciences_Acl::ROLE_ADMIN, Episciences_Acl::ROLE_CHIEF_EDITOR],
        ] + $this->formToken('user_saveroles_' . self::TARGET_UID));

        self::assertSame('1', $result->body());
        self::assertSame(
            ['INSERT IGNORE INTO USER_ROLES (UID, RVID, ROLEID) VALUES ('
                . self::TARGET_UID . ',' . RVID . ",'" . Episciences_Acl::ROLE_ADMIN . "'),("
                . self::TARGET_UID . ',' . RVID . ",'" . Episciences_Acl::ROLE_CHIEF_EDITOR . "')"],
            $this->roleInserts()
        );
    }

    /**
     * @return list<string>
     */
    private function roleInserts(): array
    {
        return array_values(array_filter(
            array_column($this->db->queries(), 'sql'),
            static fn(string $sql): bool => str_starts_with($sql, 'INSERT IGNORE INTO USER_ROLES')
        ));
    }

    public function testRolesOfAJournalAccountAreSaved(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_MEMBER]);

        $result = $this->saveRoles([
            'uid' => (string)self::TARGET_UID,
            'roles_' . self::TARGET_UID => [Episciences_Acl::ROLE_REVIEWER],
        ] + $this->formToken('user_saveroles_' . self::TARGET_UID));

        self::assertSame('1', $result->body());
        $inserts = array_values(array_filter(
            array_column($this->db->queries(), 'sql'),
            static fn(string $sql): bool => str_starts_with($sql, 'INSERT IGNORE INTO USER_ROLES')
        ));
        self::assertSame(
            ['INSERT IGNORE INTO USER_ROLES (UID, RVID, ROLEID) VALUES (' . self::TARGET_UID . ',' . RVID . ",'reviewer')"],
            $inserts
        );
    }

    // ------------------------------------------------------------------
    // Role tags
    // ------------------------------------------------------------------

    public function testRoleTagsAnswerAjaxPostOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->dispatch(UserDefaultController::class, 'displaytags', $this->getRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->body());
    }

    public function testRoleTagsOfAnAccountOfAnotherJournalAreNotFound(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR], RVID + 1);

        $result = $this->dispatch(UserDefaultController::class, 'displaytags', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
    }

    public function testRoleTagsOfAJournalAccountAreRendered(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_REVIEWER]);
        $this->givenProfile(self::TARGET_UID);

        $result = $this->dispatch(UserDefaultController::class, 'displaytags', $this->xhrPostRequest(['uid' => (string)self::TARGET_UID]));

        self::assertSame(200, $result->statusCode());
        self::assertSame([Episciences_Acl::ROLE_REVIEWER], array_values($result->view->roles));
    }

    #[DataProvider('invalidUidProvider')]
    public function testRoleTagsNeedAValidAccountId(mixed $uid): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $result = $this->dispatch(UserDefaultController::class, 'displaytags', $this->xhrPostRequest(['uid' => $uid]));

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
    }

    // ------------------------------------------------------------------
    // Account removal
    // ------------------------------------------------------------------

    private function removeAccount(int $uid): DispatchResult
    {
        return $this->dispatch(
            UserDefaultController::class,
            'delete',
            $this->xhrPostRequest(['userId' => (string)$uid, 'table' => 'localUsers'] + $this->formToken('user_delete_' . $uid))
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function managementRoleProvider(): array
    {
        return [
            'chief editor' => [Episciences_Acl::ROLE_CHIEF_EDITOR],
            'administrator' => [Episciences_Acl::ROLE_ADMIN],
            'secretary' => [Episciences_Acl::ROLE_SECRETARY],
        ];
    }

    #[DataProvider('managementRoleProvider')]
    public function testSecretaryRemovesAManagementAccount(string $role): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR, $role]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame('1', $result->body());
        self::assertCount(1, $this->db->deletes());
    }

    #[DataProvider('managementRoleProvider')]
    public function testEditorDoesNotRemoveAManagementAccount(string $role): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR, $role]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame(403, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertSame([], $this->db->deletes());
    }

    public function testSecretaryDoesNotRemoveARootAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_ROOT]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame(403, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertSame([], $this->db->deletes());
    }

    public function testAdministratorRemovesAnAdministrationAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_CHIEF_EDITOR]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame('1', $result->body());
        self::assertSame(
            [['table' => 'USER_ROLES', 'where' => ['RVID = ?' => RVID, 'UID = ?' => self::TARGET_UID]]],
            $this->db->deletes()
        );
    }

    public function testAdministratorDoesNotRemoveARootAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ADMIN]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_ROOT]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->deletes());
    }

    public function testRootRemovesARootAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_ROOT]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame('1', $result->body());
        self::assertCount(1, $this->db->deletes());
    }

    public function testSecretaryRemovesAReviewerAccount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER]);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame('1', $result->body());
        self::assertCount(1, $this->db->deletes());
    }

    public function testAccountOfAnotherJournalIsNotRemoved(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenAccount(self::TARGET_UID, [Episciences_Acl::ROLE_REVIEWER], RVID + 1);

        $result = $this->removeAccount(self::TARGET_UID);

        self::assertSame(404, $result->statusCode());
        self::assertSame('0', $result->body());
        self::assertSame([], $this->db->deletes());
    }
}
