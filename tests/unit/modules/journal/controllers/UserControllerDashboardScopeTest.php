<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use unit\modules\ControllerTestCase;
use unit\modules\support\EditorialScopeCases;
use UserController;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_View;

/**
 * Dashboard: only the users who manage every paper of the journal get the list of its papers.
 */
final class UserControllerDashboardScopeTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        self::loadController('journal', 'UserController');
        self::clearSharedView();
    }

    protected function tearDown(): void
    {
        self::clearSharedView();
    }

    /**
     * The controllers share the view of the view renderer: forget the variables of the previous test
     */
    private static function clearSharedView(): void
    {
        $renderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $renderer);
        if ($renderer->view instanceof Zend_View) {
            $renderer->view->clearVars();
        }
    }

    /**
     * @param list<string> $roles
     */
    private function dashboard(array $roles, string $encapsulateEditors): Zend_View
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => $encapsulateEditors]);
        $this->logInAs($roles);
        $view = $this->dispatch(UserController::class, 'dashboard', $this->getRequest())->view;
        self::assertInstanceOf(Zend_View::class, $view);

        return $view;
    }

    /**
     * @param list<string> $roles
     */
    #[DataProviderExternal(EditorialScopeCases::class, 'roles')]
    public function testThePapersOfTheJournalAreLoadedForThoseWhoManageThemAll(array $roles, string $encapsulateEditors, bool $expected): void
    {
        self::assertSame($expected, isset($this->dashboard($roles, $encapsulateEditors)->allPapers));
    }
}
