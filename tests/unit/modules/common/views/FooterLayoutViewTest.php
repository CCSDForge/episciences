<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Controller_Router_Interface;
use Zend_Controller_Router_Rewrite;
use Zend_Controller_Router_Route_Regex;
use Zend_Registry;
use Zend_View;

/**
 * Rendering tests for layout/commons/footer.phtml: the layout is also rendered by pages dispatched by a
 * regular expression route without a reverse (file downloads, their "not found" page), where a link
 * assembled from the current route would end in a fatal error served with a 200 status.
 */
final class FooterLayoutViewTest extends TestCase
{
    private ?Zend_Controller_Router_Interface $previousRouter = null;

    /** @var array<mixed> */
    private array $previousRegistry = [];

    public static function setUpBeforeClass(): void
    {
        foreach (['DOMAIN' => 'episciences.org', 'EPISCIENCES_API_URL' => 'https://api.episciences.org/api/', 'RVCODE' => 'test'] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }

    protected function setUp(): void
    {
        $this->previousRouter = Zend_Controller_Front::getInstance()->getRouter();
        $this->previousRegistry = Zend_Registry::getInstance()->getArrayCopy();
        Zend_Registry::set('reviewSettings', []);
    }

    protected function tearDown(): void
    {
        if ($this->previousRouter !== null) {
            Zend_Controller_Front::getInstance()->setRouter($this->previousRouter);
        }
        Zend_Registry::getInstance()->exchangeArray($this->previousRegistry);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathProvider(): array
    {
        return [
            'page of the default route' => ['/paper/view/id/5'],
            'rating report attachment (regular expression route)' => ['/5/report/3/Report_file_item_1.pdf'],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testTheAccessibilityLinkLeadsToTheStatementWhateverTheCurrentRoute(string $path): void
    {
        $router = new Zend_Controller_Router_Rewrite();
        $router->addDefaultRoutes();
        // Same route as resources.router.routes.report_file in application.ini, which has no reverse
        $router->addRoute('report_file', new Zend_Controller_Router_Route_Regex(
            '(\d+)/report/(\d+)/([^/]+)\.([\w]+)$',
            ['controller' => 'file', 'action' => 'report'],
            [1 => 'docid', 2 => 'id', 3 => 'filename', 4 => 'extension']
        ));
        Zend_Controller_Front::getInstance()->setRouter($router);
        $router->route(new Zend_Controller_Request_Http('http://example.org' . $path));

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/layout');

        $html = $view->render('commons/footer.phtml');

        self::assertStringContainsString('href="/accessibility"', $html);
    }
}
