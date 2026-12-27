<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\EditorialScope;
use Episciences_Acl;
use Episciences_Auth;
use Episciences_Review;
use Episciences_User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use unit\modules\support\EditorialScopeCases;
use Zend_Auth;

#[CoversClass(EditorialScope::class)]
final class EditorialScopeTest extends TestCase
{
    protected function tearDown(): void
    {
        Zend_Auth::getInstance()->clearIdentity();
    }

    /**
     * @param list<string> $roles
     */
    private function logInAs(array $roles, int $rvid = RVID): void
    {
        $user = new Episciences_User(['UID' => 4242]);
        $user->setRoles([$rvid => $roles]);
        Zend_Auth::getInstance()->getStorage()->write($user);
    }

    private function journal(mixed $encapsulateEditors): Episciences_Review
    {
        $journal = $this->createStub(Episciences_Review::class);
        $journal->method('getSetting')->willReturnMap([
            [Episciences_Review::SETTING_ENCAPSULATE_EDITORS, $encapsulateEditors],
        ]);

        return $journal;
    }

    /**
     * @param list<string> $roles
     */
    #[DataProviderExternal(EditorialScopeCases::class, 'roles')]
    public function testManagesEveryPaper(array $roles, string $encapsulateEditors, bool $expected): void
    {
        $this->logInAs($roles);

        self::assertSame($expected, EditorialScope::managesEveryPaper($this->journal($encapsulateEditors)));
    }

    /**
     * @param list<string> $roles
     */
    #[DataProviderExternal(EditorialScopeCases::class, 'rolesWithCopyEditing')]
    public function testRolesHandleEveryPaper(array $roles, string $encapsulateEditors, string $encapsulateCopyEditors, bool $expected): void
    {
        $this->logInAs($roles);

        self::assertSame($expected, EditorialScope::rolesHandleEveryPaper(
            Episciences_Auth::isSecretary(),
            Episciences_Auth::isEditor(),
            Episciences_Auth::isCopyEditor(),
            (bool)$encapsulateEditors,
            (bool)$encapsulateCopyEditors
        ));
    }

    public function testEditorsAreNotEncapsulatedWhenTheSettingWasNeverSaved(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);

        self::assertTrue(EditorialScope::managesEveryPaper($this->journal(false)));
    }

    public function testOnlyTheEditorsAreRestrictedInAnUnknownJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        self::assertFalse(EditorialScope::managesEveryPaper(null));

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        self::assertTrue(EditorialScope::managesEveryPaper(null));
    }

    public function testTheRolesInAnotherJournalDoNotCount(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_EDITOR], RVID + 1);

        self::assertFalse(EditorialScope::managesEveryPaper($this->journal('0')));
    }

    public function testNobodyLoggedInManagesNothing(): void
    {
        self::assertFalse(EditorialScope::managesEveryPaper($this->journal('0')));
    }
}
