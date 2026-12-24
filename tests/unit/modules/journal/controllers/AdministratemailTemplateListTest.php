<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratemailController;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Layout;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Pages listing the mail templates and their tags, from the action to the HTML.
 */
final class AdministratemailTemplateListTest extends ControllerTestCase
{
    private const string NAME = '<b>Refusal</b> "journal"';

    /** @var list<string> SQL of the lists of templates */
    private array $queries = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratemailController');

        // Defined by the web entry point only
        foreach (['VENDOR_TINYMCE_JQUERY', 'VENDOR_TINYMCE', 'TINYMCE_DIR'] as $constant) {
            defined($constant) || define($constant, '/tinymce/');
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('reviewSettings', []);
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => Zend_Translate::AN_ARRAY,
            'content' => ['paper_accepted_tpl_name' => 'Acceptance', 'custom_paper_refused_tpl_name' => self::NAME],
            'locale' => 'en',
            'disableNotices' => true,
        ]));
        $this->db->respondTo('/FROM `MAIL_TEMPLATE`/', function (string $sql): array {
            $this->queries[] = $sql;

            return [
                ['ID' => 1, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => 'paper_accepted', 'TYPE' => 'paper_final_decision', 'POSITION' => 1],
                ['ID' => 2, 'PARENTID' => 44, 'RVID' => RVID, 'RVCODE' => 'unittests', 'KEY' => 'custom_paper_refused', 'TYPE' => 'paper_final_decision', 'POSITION' => null],
            ];
        });
    }

    public function testTheListOffersToEditAndToRevertTheCustomisedTemplatesOnly(): void
    {
        $this->logInAs(['webmaster']);
        $page = $this->render('templates');

        self::assertCount(2, $page->query('//li[@data-key]'));
        self::assertCount(2, $page->query('//button[contains(@data-edit-url, "/edittemplate?")]'));
        self::assertCount(1, $page->query('//form[contains(@class, "delete-template-form")]'));
        self::assertCount(1, $page->query('//li[@data-key="paper_refused"]//form/input[@name="csrf_token" and string-length(@value) > 0]'));
        self::assertCount(1, $page->query('//li[@data-key="paper_refused" and @data-custom="1"]//span[contains(@class, "badge")]'));
        self::assertCount(0, $page->query('//a//button'));
    }

    public function testTheNamesAreDisplayedAsText(): void
    {
        $this->logInAs(['webmaster']);
        $page = $this->render('templates');

        self::assertSame(self::NAME, trim((string)$page->evaluate('string(//li[@data-key="paper_refused"]//h3)')));
        self::assertCount(0, $page->query('//b'));
    }

    public function testEachActionHasItsOwnAccessibleNameStartingWithItsText(): void
    {
        $this->logInAs(['webmaster']);
        $names = [];

        foreach ($this->render('templates')->query('//li[@data-key]//*[self::a or self::button]') ?: [] as $action) {
            self::assertInstanceOf(DOMElement::class, $action);
            $names[] = $action->getAttribute('aria-label');
            self::assertStringStartsWith(trim($action->textContent), $action->getAttribute('aria-label'));
        }

        self::assertCount(6, $names);
        self::assertSame($names, array_unique($names));
    }

    public function testAnEditorWithoutTheRightReadsTheListOnly(): void
    {
        $this->logInAs(['editor']);
        $page = $this->render('templates');

        self::assertCount(2, $page->query('//li[@data-key]'));
        self::assertCount(2, $page->query('//li[@data-key]//a'));
        self::assertCount(0, $page->query('//li[@data-key]//button'));
        self::assertCount(0, $page->query('//li[@data-key]//form'));
        self::assertCount(0, $this->render('tagslist')->query('//li[@data-key]//button'));
    }

    public function testTheTagsPageHasTheAnchorsOfTheList(): void
    {
        $this->logInAs(['webmaster']);
        $page = $this->render('tagslist');

        self::assertCount(1, $page->query('//*[@id="paper_accepted"]//dt[text()="%%ARTICLE_ID%%"]'));
        self::assertCount(1, $page->query('//nav//a[@href="#category-decision"]'));
        self::assertCount(1, $page->query('//section[@id="category-decision"]'));
    }

    public function testBothPagesShowTheSameTemplatesAndLinkToEachOther(): void
    {
        $this->logInAs(['webmaster']);

        foreach (['templates' => 'tagslist', 'tagslist' => 'templates'] as $action => $other) {
            $page = $this->render($action);

            self::assertCount(1, $page->query('//a[@aria-current="page" and @href="/administratemail/' . $action . '"]'));
            self::assertCount(1, $page->query('//a[@data-keep-filters and @href="/administratemail/' . $other . '"]'));
            foreach (['paper_accepted', 'paper_refused'] as $key) {
                self::assertCount(1, $page->query('//li[@id="' . $key . '"]//button[contains(@data-edit-url, "/edittemplate?")]'));
            }
        }
        self::assertSame($this->queries[0], $this->queries[1]);
        self::assertCount(1, $this->render('templates')->query('//a[@href="/administratemail/tagslist#paper_accepted"]'));
    }

    public function testTheTagsAreSearchedOnTheirPageOnly(): void
    {
        $this->logInAs(['webmaster']);
        $query = '//li[contains(@data-search, "%%ARTICLE_ID%%")]';

        self::assertCount(0, $this->render('templates')->query($query));
        self::assertCount(2, $this->render('tagslist')->query($query));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function revisionSettings(): iterable
    {
        yield 'not set' => [[], true];
        yield 'off' => [[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '0'], true];
        yield 'on' => [[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION => '1'], false];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('revisionSettings')]
    public function testTheTemplatesOfADisabledOptionAreLeftOutWithTheirCustomisedVersions(array $settings, bool $isLeftOut): void
    {
        Zend_Registry::set('reviewSettings', $settings);
        $this->logInAs(['webmaster']);
        $this->dispatchList('templates');

        self::assertCount(1, $this->queries);
        foreach (['paper_accepted_ask_authors_final_version', 'paper_formatted_by_journal_waiting_author_validation'] as $key) {
            self::assertSame($isLeftOut, str_contains($this->queries[0], "'" . $key . "'"));
            self::assertSame($isLeftOut, str_contains($this->queries[0], "'custom_" . $key . "'"));
        }
    }

    private function dispatchList(string $action): DispatchResult
    {
        return $this->dispatch(AdministratemailController::class, $action, $this->getRequest());
    }

    private function render(string $action): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->getHelper('layout')->setLayout(new Zend_Layout());
        $view->assign($this->dispatchList($action)->view->getVars());

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $view->render('administratemail/' . $action . '.phtml'));

        return new DOMXPath($document);
    }
}
