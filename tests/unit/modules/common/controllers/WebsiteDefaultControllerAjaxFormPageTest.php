<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_Website_Navigation_Page;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Website_Navigation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use WebsiteDefaultController;
use Zend_Registry;
use Zend_Session_Namespace;
use Zend_View;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';
require_once APPLICATION_PATH . '/modules/common/controllers/WebsiteDefaultController.php';

/**
 * Page type validation in WebsiteDefaultController::ajaxformpageAction().
 */
final class WebsiteDefaultControllerAjaxFormPageTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    /** @var MockObject&Episciences_Website_Navigation */
    private Episciences_Website_Navigation $navigation;

    protected function setUp(): void
    {
        parent::setUp();
        self::loadController('common', 'WebsiteDefaultController');
        $this->logInAs([Episciences_Acl::ROLE_WEBMASTER]);
        Zend_Registry::set('languages', ['en', 'fr']);

        $this->navigation = $this->createMock(Episciences_Website_Navigation::class);
        $this->navigation->method('getPages')->willReturn([]);
        $this->navigation->method('getOrder')->willReturn([]);
        $this->navigation->method('getPageTypes')->willReturn([]);

        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $session->website = $this->navigation;
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function disallowedAjaxTypeProvider(): iterable
    {
        yield 'unknown type' => ['unknown'];
        yield 'parent navigation' => ['../Navigation'];
        yield 'parent path' => ['../../other'];
        yield 'empty string' => [''];
        yield 'missing parameter' => [null];
        yield 'array' => [['custom']];
    }

    #[DataProvider('disallowedAjaxTypeProvider')]
    public function testAjaxFormPageRefusesUnknownOrInvalidTypeWith400(mixed $type): void
    {
        $this->navigation->expects(self::never())->method('addPage');
        $post = $type === null ? [] : ['type' => $type];

        $result = $this->dispatch(
            StubbedAjaxFormWebsiteDefaultController::class,
            'ajaxformpage',
            $this->xhrPostRequest($post, true)
        );

        self::assertSame(400, $result->response->getHttpResponseCode());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'navigation_page_type']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedAjaxTypeProvider(): iterable
    {
        yield 'custom' => ['custom'];
        yield 'folder' => ['folder'];
        yield 'link' => ['link'];
        yield 'predefined' => ['EditorialWorkflow'];
    }

    #[DataProvider('allowedAjaxTypeProvider')]
    public function testAjaxFormPageAcceptsDeclaredPageTypeAndFolder(string $type): void
    {
        $pageMock = $this->createMock(Ccsd_Website_Navigation_Page::class);
        $this->navigation->expects(self::once())->method('addPage')->with($type)->willReturn(3);
        $this->navigation->expects(self::once())->method('getPage')->with(3)->willReturn($pageMock);

        $result = $this->dispatch(
            StubbedAjaxFormWebsiteDefaultController::class,
            'ajaxformpage',
            $this->xhrPostRequest(['type' => $type], true)
        );

        self::assertSame(200, $result->response->getHttpResponseCode());
        self::assertInstanceOf(Zend_View::class, $result->view);
        self::assertSame(3, $result->view->i);
        self::assertSame($pageMock, $result->view->page);
        self::assertSame([], $this->loggedEvents());
    }
}

final class StubbedAjaxFormWebsiteDefaultController extends WebsiteDefaultController
{
    #[\Override]
    public function render($action = null, $name = null, $noController = false): void
    {
    }
}
