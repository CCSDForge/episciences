<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Section;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Layout;
use Zend_Navigation;
use Zend_Registry;
use Zend_Translate;
use Zend_View;
use Zend_View_Helper_Placeholder_Registry;

/**
 * Pages out of the menu give their title to the layout (WCAG 2.4.2): "pageTitle" is displayed as the <h1> of
 * the page too, "documentTitle" is for the pages that have their own <h1>. Each page has a single <h1>.
 */
final class PageTitleTest extends TestCase
{
    private mixed $previousTranslate = null;

    private bool $defaultRouteAdded = false;

    #[\Override]
    protected function setUp(): void
    {
        // the layouts share their variables in this container
        Zend_View_Helper_Placeholder_Registry::getRegistry()->deleteContainer(Zend_Layout::class);

        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => ['Fichier introuvable' => 'File not found', 'Accès refusé' => 'Access denied'],
            'locale' => 'en',
        ]));

        $router = \Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
            $this->defaultRouteAdded = true;
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_View_Helper_Placeholder_Registry::getRegistry()->deleteContainer(Zend_Layout::class);
        if ($this->defaultRouteAdded) {
            \Zend_Controller_Front::getInstance()->getRouter()->removeRoute('default');
        }
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{layout: Zend_Layout, html: string}
     */
    private function render(string $script, array $variables = [], string $module = 'journal'): array
    {
        $layout = new Zend_Layout();
        $view = new Zend_View();
        $view->addScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addScriptPath(APPLICATION_PATH . '/modules/' . $module . '/views/scripts/');
        $view->getHelper('layout')->setLayout($layout);
        $view->assign($variables);

        return ['layout' => $layout, 'html' => $view->render($script)];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titleDisplayedByTheLayoutProvider(): array
    {
        return [
            'access denied' => ['error/deny.phtml', 'Access denied'],
            'error' => ['error/error.phtml', 'Erreur'],
            'login form' => ['user/login.phtml', 'Connexion'],
            'preview of a rating grid' => ['grid/view.phtml', 'Grille de relecture'],
        ];
    }

    #[DataProvider('titleDisplayedByTheLayoutProvider')]
    public function testTitleIsDisplayedByTheLayout(string $script, string $title): void
    {
        $page = $this->render($script, ['message' => 'Message']);

        self::assertSame($title, $page['layout']->pageTitle);
        self::assertStringNotContainsString('<h1', $page['html']);
    }

    public function testLoginFormSharedByTheModulesHasATitle(): void
    {
        $page = $this->render('user/login.phtml', [], 'common');

        self::assertSame('Connexion', $page['layout']->pageTitle);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ownHeadingProvider(): array
    {
        return [
            'file not found' => ['index/notfound.phtml', 'File not found'],
            'HTTP error' => ['error/http_error.phtml', 'Erreur'],
            'maintenance' => ['error/readonly.phtml', 'Maintenance en cours'],
        ];
    }

    #[DataProvider('ownHeadingProvider')]
    public function testPageWithItsOwnHeadingOnlyGivesTheDocumentTitle(string $script, string $title): void
    {
        $page = $this->render($script, ['message' => 'Message']);

        self::assertSame($title, $page['layout']->documentTitle);
        self::assertEmpty($page['layout']->pageTitle);
        self::assertMatchesRegularExpression('#<h1[^>]*>' . $title . '</h1>#', $page['html']);
    }

    public function testSectionPageIsNamedAfterTheSection(): void
    {
        $section = $this->createStub(Episciences_Section::class);
        $section->method('getNameKey')->willReturn('Concurrency theory');
        $section->method('getEditors')->willReturn([]);
        $section->method('getDescriptionKey')->willReturn('section_28_description');

        $page = $this->render('section/view.phtml', ['section' => $section]);

        self::assertSame('Concurrency theory', $page['layout']->documentTitle);
        self::assertSame(1, substr_count($page['html'], '<h1'));
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function layoutHeadingProvider(): array
    {
        return [
            'label of the active menu entry by default' => [[], ['Statistiques']],
            'title of the page rather than the menu entry' => [['pageTitle' => 'Accès refusé'], ['Access denied']],
            'page with its own heading' => [['documentTitle' => 'Maintenance en cours'], []],
            'both titles' => [['pageTitle' => 'Accès refusé', 'documentTitle' => 'Maintenance en cours'], ['Access denied']],
        ];
    }

    /**
     * @param array<string, string> $layoutVariables
     * @param list<string> $headings
     */
    #[DataProvider('layoutHeadingProvider')]
    public function testLayoutHeadingOfAPageOfTheMenu(array $layoutVariables, array $headings): void
    {
        $layout = new Zend_Layout();
        $layout->assign($layoutVariables);
        $view = new Zend_View();
        $view->addHelperPath('Ccsd/View/Helper', 'Ccsd_View_Helper');
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/layout');
        $view->getHelper('layout')->setLayout($layout);
        $view->getHelper('nav')->nav(new Zend_Navigation([
            ['type' => 'uri', 'label' => 'Statistiques', 'uri' => '/stats', 'active' => true],
        ]));

        $html = $view->render('commons/page-heading.phtml');

        preg_match_all('#<h1>(.*?)</h1>#', $html, $matches);
        self::assertSame($headings, $matches[1]);
    }
}
