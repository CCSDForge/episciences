<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Review;
use Episciences_Section;
use Episciences_Volume;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use Zend_Layout;
use Zend_View;
use Zend_View_Helper_Placeholder_Registry;

/**
 * The lists of volumes and of sections show their count in a badge of the <h1>: the <title> is plain text.
 */
final class ListHeadTitleTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        foreach (['Zend_View_Helper_HeadTitle', Zend_Layout::class] as $container) {
            Zend_View_Helper_Placeholder_Registry::getRegistry()->deleteContainer($container);
        }
    }

    /**
     * @return array<string, array{string, string, class-string, string}>
     */
    public static function listProvider(): array
    {
        return [
            'volumes' => ['volume/list.phtml', 'volumes', Episciences_Volume::class, 'Volumes'],
            'sections' => ['section/list.phtml', 'sections', Episciences_Section::class, 'Rubriques'],
        ];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('listProvider')]
    public function testTheCountIsShownWithoutMarkupInTheTitle(string $script, string $variable, string $class, string $label): void
    {
        defined('RVNAME') || define('RVNAME', 'Journal');
        foreach (['VENDOR_JQUERY_DATATABLES', 'VENDOR_DATATABLES_BOOTSTRAP', 'VENDOR_DATATABLES_CSS', 'VENDOR_SORTABLE_JS'] as $constant) {
            defined($constant) || define($constant, '');
        }
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        // the head titles are shared by the views
        Zend_View_Helper_Placeholder_Registry::getRegistry()->deleteContainer('Zend_View_Helper_HeadTitle');

        $item = $this->createStub($class);
        $item->method('getNameKey')->willReturn('Name');
        $layout = new Zend_Layout();
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->getHelper('layout')->setLayout($layout);
        $view->assign([$variable => [$item, $item], 'review' => $this->createStub(Episciences_Review::class)]);

        $view->render($script);

        self::assertSame('<title>' . htmlspecialchars(RVNAME) . ' - ' . $label . ' (2)</title>', $view->headTitle()->toString());
        self::assertStringContainsString($label . '<span class="badge', $layout->pageTitle);
    }
}
