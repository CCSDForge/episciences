<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_CopyEditor;
use Episciences_Editor;
use Episciences_Paper;
use Episciences_Review;
use Episciences_Section;
use Episciences_User_Assignment;
use Episciences_Volume;
use Episciences_Volume_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use Zend_Controller_Request_Abstract;
use Zend_Controller_Request_HttpTestCase;
use Zend_Layout;
use Zend_Translate;
use Zend_View;
use Zend_View_Helper_Abstract;
use Zend_View_Helper_Layout;
use Zend_View_Helper_Placeholder_Registry;
use Zend_View_Helper_Translate;

/**
 * Names of the volumes and sections on the management pages (page of a paper, lists of papers, of volumes and of
 * sections): shown as typed
 */
final class VolumeSectionNamesEscapingTest extends TestCase
{
    private const int DOCID = 12;
    private const int VID = 3;
    private const int OTHER_VID = 5;
    private const int SID = 4;

    private ?Zend_Controller_Request_Abstract $previousRequest = null;

    #[\Override]
    protected function setUp(): void
    {
        $front = Zend_Controller_Front::getInstance();
        $this->previousRequest = $front->getRequest();
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setControllerName('administratepaper')->setActionName('view');
        $front->setRequest($request);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (['Zend_View_Helper_HeadTitle', Zend_Layout::class] as $container) {
            Zend_View_Helper_Placeholder_Registry::getRegistry()->deleteContainer($container);
        }
        if ($this->previousRequest !== null) {
            Zend_Controller_Front::getInstance()->setRequest($this->previousRequest);
            return;
        }
        // setRequest() refuses null
        (new \ReflectionProperty(Zend_Controller_Front::class, '_request'))->setValue(Zend_Controller_Front::getInstance(), null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function names(): array
    {
        return [
            'tag' => ['<b>1</b>'],
            'entities' => ['&lt;b&gt;1&lt;/b&gt;'],
            'quotes and ampersand' => ['"O\'Brien" & Co'],
            'accents' => ['Numéro spécial été'],
        ];
    }

    #[DataProvider('names')]
    public function testTheMainVolumeIsShownAsTyped(string $name): void
    {
        foreach ([true, false] as $isPartial) {
            $view = $this->view();
            $view->article = $this->paper();
            $view->volumes = [self::VID => $this->volume(self::VID, $name)];
            $view->isPartial = $isPartial;

            $this->assertShown($name, $view->render('partials/paper_volumes.phtml'), '//*[@id="master_volume_name_12"]');
        }
    }

    #[DataProvider('names')]
    public function testTheSecondaryVolumesAreShownAsTyped(string $name): void
    {
        $view = $this->view();
        $view->article = $this->paper();
        $view->volumes = [self::OTHER_VID => $this->volume(self::OTHER_VID, $name)];

        $this->assertShown($name, $view->render('partials/paper_other_volumes.phtml'), '//span[@class="sv-5"]');
    }

    #[DataProvider('names')]
    public function testTheSectionIsShownAsTyped(string $name): void
    {
        foreach ([true, false] as $isPartial) {
            $view = $this->view();
            $view->article = $this->paper();
            $view->sections = [self::SID => $this->section($name)];
            $view->isAllowed = true;
            $view->isPartial = $isPartial;

            $this->assertShown($name, $view->render('partials/paper_section.phtml'), '//*[@id="section_block_12"]');
        }
    }

    public function testTheNameOfTheSectionIsNotTranslated(): void
    {
        $view = $this->view();
        $view->registerHelper($this->englishTranslateHelper(), 'translate');
        $view->article = $this->paper();
        $view->sections = [self::SID => $this->section('Rubrique')];
        $view->isAllowed = true;
        $view->isPartial = true;

        $block = $this->element($view->render('partials/paper_section.phtml'), '//*[@id="section_block_12"]');

        self::assertSame('Rubrique', trim($block->textContent));
    }

    #[DataProvider('names')]
    public function testTheSectionsOfTheEditorsAreShownAsTyped(string $name): void
    {
        $editor = $this->createMock(Episciences_Editor::class);
        $editor->method('getScreenName')->willReturn('Jane Doe');
        $editor->method('getAssignedSections')->willReturn([$this->section($name)]);

        $view = $this->view();
        $view->article = $this->paper();
        $view->editors = [7 => $editor];

        $this->assertShown('"' . $name . '"', $view->render('partials/paper_editors.phtml'), '//span[contains(@class, "text-info")]');
    }

    #[DataProvider('names')]
    public function testTheSectionsOfTheCopyEditorsAreShownAsTyped(string $name): void
    {
        $copyEditor = $this->createMock(Episciences_CopyEditor::class);
        $copyEditor->method('getScreenName')->willReturn('Jane Doe');
        $copyEditor->method('getAssignedSections')->willReturn([$this->section($name)]);

        $view = $this->view();
        $view->article = $this->paper();
        $view->copyEditors = [7 => $copyEditor];
        $view->editors = [];

        $this->assertShown('"' . $name . '"', $view->render('partials/paper_copy_editors.phtml'), '//span[@class="lightgrey"]');
    }

    /**
     * List of papers: the tooltip displays the value of the attribute as HTML
     */
    #[DataProvider('names')]
    public function testTheSectionsInTheTooltipOfAnEditorAreShownAsTyped(string $name): void
    {
        $editor = $this->createMock(Episciences_Editor::class);
        $editor->method('getScreenName')->willReturn('Jane Doe');
        $editor->method('getAssignedSections')->willReturn([$this->section($name)]);

        $view = $this->view();
        $view->paper = $this->paper();
        $view->users = [$editor];
        $view->userRole = Episciences_User_Assignment::ROLE_EDITOR;

        $link = $this->element($view->render('partials/paper_assigned_editors_copyeditors.phtml'), '//a[@data-toggle="tooltip"]');

        $this->assertShown('"' . $name . '"', '<div>' . $link->getAttribute('title') . '</div>', '//div');
    }

    #[DataProvider('names')]
    public function testTheListOfVolumesShowsTheNamesAsTyped(string $name): void
    {
        $html = $this->renderList('volume/list.phtml', 'volumes', $this->volume(self::VID, $name));

        self::assertSame($name, trim($this->element($html, '//tr[@id="volume_3"]/td[3]/a')->textContent));
        $this->assertNamedControls($name, $html, '//tr[@id="volume_3"]');
    }

    #[DataProvider('names')]
    public function testTheListOfSectionsShowsTheNamesAsTyped(string $name): void
    {
        $html = $this->renderList('section/list.phtml', 'sections', $this->section($name));

        self::assertSame($name, trim($this->element($html, '//tr[@id="section_4"]/td[3]')->textContent));
        $this->assertNamedControls($name, $html, '//tr[@id="section_4"]');
    }

    #[DataProvider('names')]
    public function testThePageOfASectionShowsTheNameAsTyped(string $name): void
    {
        [$html, $documentTitle] = $this->renderSectionPage($name, $this->view());

        $heading = $this->element($html, '//h1');
        self::assertSame($name, $heading->textContent);
        self::assertSame(0, $heading->getElementsByTagName('b')->length, 'no element injected by the name');
        // raw: escaped by the layout
        self::assertSame($name, $documentTitle);
    }

    public function testThePageOfASectionDoesNotTranslateTheName(): void
    {
        $view = $this->view();
        $view->registerHelper($this->englishTranslateHelper(), 'translate');

        [$html, $documentTitle] = $this->renderSectionPage('Rubrique', $view);

        self::assertSame('Rubrique', $this->element($html, '//h1')->textContent);
        self::assertSame('Rubrique', $documentTitle);
    }

    /**
     * @return array{string, mixed} HTML and title of the document
     */
    private function renderSectionPage(string $name, Zend_View $view): array
    {
        $layout = new Zend_Layout();
        $helper = new Zend_View_Helper_Layout();
        $helper->setLayout($layout);
        $view->registerHelper($helper, 'layout');
        $view->section = $this->section($name);

        return [$view->render('section/view.phtml'), $layout->documentTitle];
    }

    /**
     * "Rubrique" is also a key of the catalogue of the application
     */
    private function englishTranslateHelper(): Zend_View_Helper_Translate
    {
        return new Zend_View_Helper_Translate(new Zend_Translate([
            'adapter' => 'array',
            'content' => ['Rubrique' => 'Section'],
            'locale' => 'en',
            'disableNotices' => true,
        ]));
    }

    /**
     * The names given to the screen readers: position field, button of the editors, edit and delete links
     */
    private function assertNamedControls(string $name, string $html, string $row): void
    {
        self::assertStringEndsWith(' — ' . $name, $this->element($html, $row . '//input')->getAttribute('aria-label'));
        self::assertStringEndsWith(' ' . $name, $this->element($html, $row . '//button')->getAttribute('aria-label'));
        foreach (['edit', 'delete'] as $action) {
            $link = $this->element($html, $row . '/td[last()]//a[contains(@href, "/' . $action . '")]');
            self::assertStringEndsWith(' ' . $name, trim($link->textContent));
        }
        self::assertSame(0, $this->element($html, $row)->getElementsByTagName('b')->length, 'no element injected by the name');
    }

    private function renderList(string $script, string $variable, Episciences_Volume|Episciences_Section $item): string
    {
        defined('RVNAME') || define('RVNAME', 'Journal');
        // script URLs of the page, defined by public/const.php outside of the tests
        foreach (['VENDOR_JQUERY_DATATABLES', 'VENDOR_DATATABLES_BOOTSTRAP', 'VENDOR_DATATABLES_CSS', 'VENDOR_SORTABLE_JS'] as $constant) {
            defined($constant) || define($constant, '');
        }

        $layout = new Zend_View_Helper_Layout();
        $layout->setLayout(new Zend_Layout());
        $view = $this->view();
        $view->registerHelper($layout, 'layout');
        $view->registerHelper(new class extends Zend_View_Helper_Abstract {
            /**
             * @param array<string, mixed> $params
             */
            public function url(array $params = []): string
            {
                return '/' . implode('/', array_map('strval', $params));
            }
        }, 'url');
        $view->assign([$variable => [$item], 'review' => $this->createStub(Episciences_Review::class)]);

        return $view->render($script);
    }

    /**
     * $text is in the text of the element, which holds no injected <b>
     */
    private function assertShown(string $text, string $html, string $xpath): void
    {
        $element = $this->element($html, $xpath);

        self::assertStringContainsString($text, $element->textContent);
        self::assertSame(0, $element->getElementsByTagName('b')->length, 'no element injected by the name');
    }

    private function element(string $html, string $xpath): DOMElement
    {
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
        $nodes = (new DOMXPath($dom))->query($xpath);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $xpath);
        $element = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $element);

        return $element;
    }

    private function paper(): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getPaperid')->willReturn(self::DOCID);
        $paper->method('getVid')->willReturn(self::VID);
        $paper->method('getSid')->willReturn(self::SID);
        $paper->method('getPosition')->willReturn(0);
        $paper->method('getOtherVolumes')->willReturn([
            new Episciences_Volume_Paper(['vid' => self::OTHER_VID, 'docid' => self::DOCID]),
        ]);

        return $paper;
    }

    private function volume(int $vid, string $name): Episciences_Volume
    {
        $volume = $this->createMock(Episciences_Volume::class);
        $volume->method('getVid')->willReturn($vid);
        $volume->method('getNameKey')->willReturn($name);
        $volume->method('getAssignedPositionByPaperId')->willReturn(0);

        return $volume;
    }

    private function section(string $name): Episciences_Section
    {
        $section = $this->createMock(Episciences_Section::class);
        $section->method('getSid')->willReturn(self::SID);
        $section->method('getNameKey')->willReturn($name);

        return $section;
    }

    /**
     * The nested partials (position in the volume, assignment buttons) and the script loader are not rendered
     */
    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->registerHelper(new class extends Zend_View_Helper_Abstract {
            public function partial(): string
            {
                return '';
            }
        }, 'partial');
        $view->registerHelper(new class extends Zend_View_Helper_Abstract {
            public function jQuery(): self
            {
                return $this;
            }

            public function addJavascriptFile(): self
            {
                return $this;
            }

            public function addStylesheet(): self
            {
                return $this;
            }
        }, 'jQuery');

        return $view;
    }
}
