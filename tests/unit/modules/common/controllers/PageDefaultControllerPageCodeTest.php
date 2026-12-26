<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Website_Navigation_Page_Custom;
use PageDefaultController;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;
use Zend_View;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';
require_once APPLICATION_PATH . '/modules/common/controllers/PageDefaultController.php';

/**
 * PageDefaultController validates the requested page code before reading or saving files.
 */
final class PageDefaultControllerPageCodeTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        self::loadController('common', 'PageDefaultController');
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('lang', 'en');
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        }
        StubbedCodePageDefaultController::$customPage = null;
        StubbedCodePageDefaultController::$throwIfPageRequested = false;
    }

    protected function tearDown(): void
    {
        StubbedCodePageDefaultController::$customPage = null;
        StubbedCodePageDefaultController::$throwIfPageRequested = false;
        parent::tearDown();
    }

    /**
     * @return array{response: Zend_Controller_Response_HttpTestCase, controller: PageDefaultController}
     */
    private function dispatchPage(string $pageCode, Zend_Controller_Request_HttpTestCase $request): array
    {
        $request->setActionName($pageCode);
        $response = new Zend_Controller_Response_HttpTestCase();
        Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);

        $controller = new StubbedCodePageDefaultController($request, $response);
        $controller->initView()->clearVars();
        $controller->renderAction();

        return ['response' => $response, 'controller' => $controller];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafePageCodeProvider(): array
    {
        return [
            'parent layout header' => ['../layout/header'],
            'other journal page' => ['../../other/pages/index'],
            'sub folder' => ['sub/page'],
            'back slash' => ['sub\\page'],
            'double dot' => ['..'],
            'single dot' => ['.'],
            'empty' => [''],
            'line feed' => ["index\n"],
            'tab' => ["about\t"],
            'escape' => ["about\x1b"],
        ];
    }

    #[DataProvider('unsafePageCodeProvider')]
    public function testRenderReturns404ForInvalidPageCodeOnGet(string $pageCode): void
    {
        StubbedCodePageDefaultController::$throwIfPageRequested = true;

        $dispatched = $this->dispatchPage($pageCode, $this->getRequest());

        self::assertSame(404, $dispatched['response']->getHttpResponseCode());
        self::assertInstanceOf(Zend_View::class, $dispatched['controller']->view);
        self::assertNull($dispatched['controller']->view->content ?? null);
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_code_invalid']], $this->loggedEvents());
    }

    #[DataProvider('unsafePageCodeProvider')]
    public function testRenderReturns404ForInvalidPageCodeOnPostWithoutWriting(string $pageCode): void
    {
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        StubbedCodePageDefaultController::$throwIfPageRequested = true;

        $dispatched = $this->dispatchPage(
            $pageCode,
            $this->postRequest(['content' => ['en' => '<p>Body</p>', 'fr' => '<p>Corps</p>']], true)
        );

        self::assertSame(404, $dispatched['response']->getHttpResponseCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_code_invalid']], $this->loggedEvents());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedPageCodeProvider(): array
    {
        return [
            'index' => ['index'],
            'slug' => ['about-us'],
            'legacy name' => ['Former_Page.v1'],
        ];
    }

    #[DataProvider('allowedPageCodeProvider')]
    public function testRenderDisplaysContentForValidAndLegacyPageCodes(string $pageCode): void
    {
        StubbedCodePageDefaultController::$customPage = new class extends Episciences_Website_Navigation_Page_Custom {
            public function __construct()
            {
                parent::__construct(['languages' => ['en', 'fr'], 'page' => 'stub']);
            }

            #[\Override]
            public function getContent($lang): string
            {
                return '<p>Page body</p>';
            }
        };

        $dispatched = $this->dispatchPage($pageCode, $this->getRequest());

        self::assertSame(200, $dispatched['response']->getHttpResponseCode());
        self::assertInstanceOf(Zend_View::class, $dispatched['controller']->view);
        self::assertSame('<p>Page body</p>', $dispatched['controller']->view->content);
        self::assertSame($pageCode, $dispatched['controller']->view->page);
        self::assertSame([], $this->loggedEvents());
    }
}

final class StubbedCodePageDefaultController extends PageDefaultController
{
    public static ?Episciences_Website_Navigation_Page_Custom $customPage = null;

    public static bool $throwIfPageRequested = false;

    #[\Override]
    protected function newCustomPage(): Episciences_Website_Navigation_Page_Custom
    {
        if (self::$throwIfPageRequested) {
            throw new RuntimeException('newCustomPage() should not run for an unsafe page code.');
        }

        if (self::$customPage === null) {
            return parent::newCustomPage();
        }

        return self::$customPage;
    }
}
