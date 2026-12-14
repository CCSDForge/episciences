<?php

declare(strict_types=1);

namespace unit\library\Episciences\Website;

use Ccsd_News;
use Ccsd_View_Helper_Nav;
use Ccsd_View_Helper_Pagelink;
use Ccsd_View_Helper_Target;
use Episciences\Website\NavigationUrl;
use Episciences_Website_Navigation_Page_File;
use Episciences_Website_Navigation_Page_Link;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Navigation;
use Zend_Navigation_Page_Mvc;
use Zend_Registry;
use Zend_Translate;
use Zend_Translate_Adapter_Array;
use Zend_View;

/**
 * Behaviour checks for navigation links, window targets, news links and navigation views.
 */
final class NavigationPageLinkAndTargetTest extends TestCase
{
    private ?Zend_Db_Adapter_Abstract $previousDbAdapter = null;
    private mixed $previousTranslate = null;

    protected function setUp(): void
    {
        $this->previousDbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousDbAdapter);
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        }
        Zend_Controller_Action_HelperBroker::resetHelpers();
    }

    public function testPageLinkRejectsUnsafeHrefAndInvalidTarget(): void
    {
        $page = new Episciences_Website_Navigation_Page_Link(['languages' => ['en']]);
        $page->setLink('javascript:alert(1)');
        $page->setTarget("_blank' onclick='alert(1)");

        self::assertSame('', $page->getLink());
        self::assertSame('', $page->getTarget());

        $page->setLink('https://example.org/docs');
        $page->setTarget('_blank');
        self::assertSame('https://example.org/docs', $page->getLink());
        self::assertSame('_blank', $page->getTarget());

        $page->initForm();
        $form = $page->getForm('0');
        self::assertFalse($form->isValid([
            'pages_0' => [
                'labels' => ['en' => 'Docs'],
                'link' => 'javascript:alert(1)',
                'target' => '_blank',
            ],
        ]));

        $page->initForm();
        $form = $page->getForm('0');
        self::assertTrue($form->isValid([
            'pages_0' => [
                'labels' => ['en' => 'Docs'],
                'link' => 'https://example.org/docs',
                'target' => '_blank',
            ],
        ]));

        foreach (['mailto:contact@example.org', '/about'] as $allowedHref) {
            $page->initForm();
            self::assertTrue($page->getForm('0')->isValid([
                'pages_0' => [
                    'labels' => ['en' => 'Docs'],
                    'link' => $allowedHref,
                    'target' => '_self',
                ],
            ]));
        }
    }

    public function testPageFileSanitizesTarget(): void
    {
        $page = new Episciences_Website_Navigation_Page_File();
        $page->setTarget('_blank" onmouseover="alert(1)');
        self::assertSame('', $page->getTarget());

        $page->setTarget('_self');
        self::assertSame('_self', $page->getTarget());
    }

    public function testTargetHelperAcceptsStandardTargetsOnly(): void
    {
        $helper = new Ccsd_View_Helper_Target();

        self::assertSame("onclick=\"this.target='_blank'\"", $helper->target('_blank'));
        self::assertSame('', $helper->target("_blank' ; alert(1) //"));
        self::assertSame('', $helper->target(''));
        self::assertSame('', $helper->target(null));
    }

    public function testPagelinkFiltersUnsafeExternalActions(): void
    {
        $helper = new Ccsd_View_Helper_Pagelink();

        $unsafePage = new Zend_Navigation_Page_Mvc(['controller' => '', 'action' => 'javascript:alert(1)']);
        $unsafePage->setController('');
        self::assertSame('', $helper->pagelink($unsafePage));

        $safePage = new Zend_Navigation_Page_Mvc(['controller' => '', 'action' => 'https://example.org/guide']);
        $safePage->setController('');
        self::assertSame('https://example.org/guide', $helper->pagelink($safePage));
    }

    public function testNewsSaveDropsNonHttpLinksAndKeepsHttpsLinks(): void
    {
        $db = new RecordingDbAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        $tmpDir = dirname(__DIR__, 5) . '/build/test-news-links-' . bin2hex(random_bytes(4)) . '/';
        mkdir($tmpDir . 'en', 0755, true);

        try {
            $news = new class extends Ccsd_News {
                public function __construct()
                {
                }

                /**
                 * @param array<string, mixed> $bind
                 * @param mixed $news
                 */
                #[\Override]
                public function insertNewJournalNews(mixed $id, array $bind, $news, string $visibility): void
                {
                }
            };
            foreach ([
                '_db' => $db,
                '_sid' => 1,
                '_sidField' => 'RVID',
                '_table' => 'NEWS',
                '_primary' => 'NEWSID',
                '_dirLangFiles' => $tmpDir,
                '_languages' => ['en'],
            ] as $prop => $value) {
                $ref = new ReflectionProperty(Ccsd_News::class, $prop);
                $ref->setAccessible(true);
                $ref->setValue($news, $value);
            }

            $news->save([
                'online' => 1,
                'uid' => 10,
                'title' => ['en' => 'Title'],
                'content' => ['en' => 'Body'],
                'link' => 'javascript:alert(1)',
            ]);
            $news->save([
                'online' => 1,
                'uid' => 10,
                'title' => ['en' => 'Title ftp'],
                'content' => ['en' => 'Body ftp'],
                'link' => 'ftp://example.org/file',
            ]);
            $news->save([
                'online' => 1,
                'uid' => 10,
                'title' => ['en' => 'Title 2'],
                'content' => ['en' => 'Body 2'],
                'link' => 'https://example.org/post',
            ]);

            $inserts = $db->inserts();
            self::assertSame('', $inserts[0]['values']['LINK'] ?? null);
            self::assertSame('', $inserts[1]['values']['LINK'] ?? null);
            self::assertSame('https://example.org/post', $inserts[2]['values']['LINK'] ?? null);
        } finally {
            @unlink($tmpDir . 'en/news.php');
            @rmdir($tmpDir . 'en');
            @rmdir($tmpDir);
        }
    }

    public function testSubmenuAndNewsViewsEscapeLabelsAndFilterLinks(): void
    {
        $view = new Zend_View();
        $view->addHelperPath('Ccsd/View/Helper/', 'Ccsd_View_Helper_');
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');

        $translator = new Zend_Translate([
            'adapter' => Zend_Translate_Adapter_Array::class,
            'content' => ['dummy' => 'dummy'],
            'locale' => 'en',
        ]);
        Zend_Registry::set('Zend_Translate', $translator);

        $subSubPage = new Zend_Navigation_Page_Mvc(['controller' => 'about', 'action' => 'index', 'label' => '<img src=x onerror=alert(1)>']);
        $subSubUnsafeLink = new Zend_Navigation_Page_Mvc([
            'controller' => '',
            'action' => 'javascript:alert(1)',
            'label' => 'Unsafe <label>',
        ]);
        $subSubUnsafeLink->setController('');

        // null controller without leading slash must not yield //example.org/ext
        $subSubNullController = new Zend_Navigation_Page_Mvc([
            'action' => 'example.org/ext',
            'label' => 'Null ctrl',
        ]);
        $subSubRelativeLink = new Zend_Navigation_Page_Mvc([
            'controller' => '',
            'action' => '/about',
            'label' => 'About link',
        ]);
        $subSubRelativeLink->setController('');

        $subPage = new Zend_Navigation_Page_Mvc([
            'controller' => 'review',
            'action' => 'index',
            'label' => '<b>Sub</b>',
            'pages' => [$subSubPage, $subSubUnsafeLink, $subSubNullController, $subSubRelativeLink],
        ]);
        $subLinkPage = new Zend_Navigation_Page_Mvc([
            'action' => 'mailto:contact@example.org',
            'label' => 'Mail link',
        ]);
        $subHttpsPage = new Zend_Navigation_Page_Mvc([
            'action' => 'https://example.org/ext',
            'label' => 'Https link',
        ]);
        $rootPage = new Zend_Navigation_Page_Mvc([
            'controller' => 'administrate',
            'action' => 'index',
            'label' => 'Root',
            'active' => true,
            'pages' => [$subPage, $subLinkPage, $subHttpsPage],
        ]);

        $view->nav()->setContainer(new Zend_Navigation([$rootPage]));
        $submenuHtml = $view->render('index/submenu.phtml');
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $submenuHtml);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $submenuHtml);
        self::assertStringNotContainsString('javascript:alert(1)', $submenuHtml);
        self::assertStringNotContainsString('href="//example.org/ext"', $submenuHtml);
        self::assertStringContainsString('href="/about"', $submenuHtml);
        self::assertStringContainsString('href="mailto:contact@example.org"', $submenuHtml);
        self::assertStringContainsString('href="https://example.org/ext"', $submenuHtml);

        $newsView = new Zend_View();
        $newsView->addHelperPath('Ccsd/View/Helper/', 'Ccsd_View_Helper_');
        $newsView->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        $newsView->news = [
            [
                'NEWSID' => 1,
                'TITLE' => 'Announcement',
                'CONTENT' => 'Short body',
                'LINK' => 'javascript:alert(1)',
                'DATE_POST' => '2026-01-01',
                'SCREEN_NAME' => 'Ada Lovelace',
            ],
            [
                'NEWSID' => 2,
                'TITLE' => 'Release',
                'CONTENT' => 'Short body',
                'LINK' => 'https://example.org/release',
                'DATE_POST' => '2026-01-02',
                'SCREEN_NAME' => 'Ada Lovelace',
            ],
        ];
        $newsView->canEdit = false;

        // Prevent Zend_View from calling NavigationUrl while PHP-level tests validate it directly
        self::assertTrue(class_exists(NavigationUrl::class));
        $newsHtml = $newsView->render('news/index.phtml');
        self::assertStringNotContainsString('javascript:alert(1)', $newsHtml);
        self::assertStringContainsString('href="https://example.org/release"', $newsHtml);
    }

    public function testSidebarTemplatesEscapeHrefAndSanitizeTarget(): void
    {
        $view = new Zend_View();
        $view->addHelperPath('Ccsd/View/Helper/', 'Ccsd_View_Helper_');

        $translator = new Zend_Translate([
            'adapter' => Zend_Translate_Adapter_Array::class,
            'content' => ['dummy' => 'dummy'],
            'locale' => 'en',
        ]);
        Zend_Registry::set('Zend_Translate', $translator);

        $childPage = new Zend_Navigation_Page_Mvc([
            'controller' => '',
            'action' => 'https://example.org/q="onclick="alert(1)',
            'label' => 'Child',
        ]);
        $childPage->setController('');
        $childPage->set('target', '_blank" onclick="alert(1)');

        $leafPage = new Zend_Navigation_Page_Mvc([
            'controller' => '',
            'action' => 'https://example.org/a="onmouseover="alert(1)',
            'label' => 'Leaf',
        ]);
        $leafPage->setController('');
        $leafPage->set('target', '_self" onclick="alert(1)');

        $validTargetPage = new Zend_Navigation_Page_Mvc([
            'controller' => '',
            'action' => 'https://example.org/ok',
            'label' => 'Safe target',
        ]);
        $validTargetPage->setController('');
        $validTargetPage->set('target', '_blank');

        $folderPage = new Zend_Navigation_Page_Mvc([
            'controller' => 'about',
            'action' => 'index',
            'label' => 'Folder',
            'pages' => [$childPage, $validTargetPage],
        ]);

        $nav = new Ccsd_View_Helper_Nav();
        $nav->setView($view);
        $nav->setContainer(new Zend_Navigation([$folderPage, $leafPage]));

        $prefix = '/';
        $helperView = $view;
        $captureSidebar = static function (string $templateName) use ($nav, $prefix, $helperView): string {
            $renderer = new class ($helperView) {
                public Zend_View $view;

                public function __construct(Zend_View $view)
                {
                    $this->view = $view;
                }

                public function renderTemplate(string $path, mixed $nav, string $prefix): string
                {
                    ob_start();
                    try {
                        include $path;
                        return (string)ob_get_contents();
                    } finally {
                        ob_end_clean();
                    }
                }
            };

            return $renderer->renderTemplate(
                dirname(__DIR__, 5) . '/library/Ccsd/View/Helper/Sidebar/' . $templateName,
                $nav,
                $prefix
            );
        };

        $tabsHtml = $captureSidebar('tabs.phtml');
        self::assertStringNotContainsString('href="https://example.org/q="', $tabsHtml);
        self::assertStringContainsString('&quot;onclick=&quot;alert(1)', $tabsHtml);
        self::assertStringNotContainsString("this.target='_blank\" onclick=", $tabsHtml);
        self::assertStringContainsString("onclick=\"this.target='_blank'\"", $tabsHtml);

        $accordionHtml = $captureSidebar('accordion.phtml');
        self::assertStringNotContainsString('href="https://example.org/a="', $accordionHtml);
        self::assertStringNotContainsString('target="_self" onclick=', $accordionHtml);
        self::assertStringContainsString('target=""', $accordionHtml);
        self::assertStringContainsString('target="_blank"', $accordionHtml);

        $listHtml = $captureSidebar('list.phtml');
        self::assertStringNotContainsString('href="https://example.org/a="', $listHtml);
        self::assertStringNotContainsString('target="_self" onclick=', $listHtml);
        self::assertStringContainsString('target=""', $listHtml);
        self::assertStringContainsString('target="_blank"', $listHtml);

        $sliderHtml = $captureSidebar('slider.phtml');
        self::assertStringNotContainsString('href="https://example.org/a="', $sliderHtml);
    }
}
