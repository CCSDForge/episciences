<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\EditorialScopeCases;
use Zend_Registry;

/**
 * List of all the papers of the journal: the users who do not manage them all are sent to their assigned papers.
 */
final class AdministratepaperListScopeTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    /** Roles stopped by the ACL before the action: guest editors, copy editors and members without another role */
    private const array ROLES_WITHOUT_ACCESS = [
        [Episciences_Acl::ROLE_GUEST_EDITOR],
        [Episciences_Acl::ROLE_COPY_EDITOR],
        [Episciences_Acl::ROLE_MEMBER],
    ];

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    /**
     * @return iterable<string, array{list<string>, string, bool}>
     */
    public static function rolesAllowedByTheAcl(): iterable
    {
        foreach (EditorialScopeCases::roles() as $name => $case) {
            if (!in_array($case[0], self::ROLES_WITHOUT_ACCESS, true)) {
                yield $name => $case;
            }
        }
    }

    /**
     * @param list<string> $roles
     */
    private function givenViewer(array $roles, string $encapsulateEditors): void
    {
        $settings = [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => $encapsulateEditors];
        $this->givenJournal($settings);
        Zend_Registry::set('reviewSettings', $settings);
        $this->logInAs($roles);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesAllowedByTheAcl')]
    public function testThePageIsForThoseWhoManageEveryPaper(array $roles, string $encapsulateEditors, bool $expected): void
    {
        $this->givenViewer($roles, $encapsulateEditors);

        $result = $this->dispatch(AdministratepaperController::class, 'list', $this->getRequest());

        if ($expected) {
            self::assertNull($result->redirectUrl());
            self::assertSame([], $this->loggedEvents());
            return;
        }

        self::assertStringEndsWith('/administratepaper/assigned', (string)$result->redirectUrl());
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'encapsulated_list_access']], $this->loggedEvents());
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesAllowedByTheAcl')]
    public function testTheTableDataIsForThoseWhoManageEveryPaper(array $roles, string $encapsulateEditors, bool $expected): void
    {
        $this->givenViewer($roles, $encapsulateEditors);

        // Malformed on purpose: the allowed users get as far as the check of the parameters (400), nothing is listed
        $result = $this->dispatch(AdministratepaperController::class, 'list', $this->xhrPostRequest(['length' => '0']));

        self::assertSame($expected ? 400 : 403, $result->statusCode());
        self::assertSame(
            $expected ? [] : [[AccessLog::HTTP_FORBIDDEN, 'encapsulated_list_access']],
            $this->loggedEvents()
        );
    }
}
