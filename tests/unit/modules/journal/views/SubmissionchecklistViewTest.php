<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences\Submit\Checklist\ChecklistItem;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * Page Journal settings > Submission checklist, rendered with the variables set by
 * SubmissionchecklistController: default list + "Customise", or the journal editor.
 */
final class SubmissionchecklistViewTest extends TestCase
{
    private const TOKEN = ['name' => 'submission_checklist_save', 'value' => 'token-value'];
    private const DEFAULT_ROW = ['key' => 'c_00000a', 'labels' => ['en' => 'Default <b>EN</b>', 'fr' => 'Default FR']];

    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    public function testJournalWithoutOwnListSeesTheDefaultListAndAClosedCustomiseBlock(): void
    {
        $html = $this->render(['isCustomised' => false, 'rows' => [self::DEFAULT_ROW], 'editorOpen' => false]);

        self::assertStringContainsString('Default &lt;b&gt;EN&lt;/b&gt;', $html);
        self::assertMatchesRegularExpression('/<details class="submission-checklist-customise">\s*<summary[^>]*>Customise<\/summary>/', $html);
        // The editor inside starts from the default list, keys included
        self::assertStringContainsString('name="items[0][key]" value="c_00000a"', $html);
        self::assertStringContainsString('action="/submissionchecklist/save"', $html);
        self::assertStringNotContainsString('/submissionchecklist/reset', $html);
    }

    public function testListRefusedWithErrorsKeepsTheCustomiseBlockOpen(): void
    {
        $html = $this->render([
            'isCustomised' => false,
            'rows' => [['key' => 'c_00000a', 'labels' => ['en' => 'EN', 'fr' => '']]],
            'errors' => [['message' => 'The French text is required', 'item' => 1], ['message' => 'Too many statements', 'item' => null]],
            'editorOpen' => true,
        ]);

        self::assertStringContainsString('<details class="submission-checklist-customise" open>', $html);
        self::assertStringContainsString('role="alert"', $html);
        // Not saved: editor.js warns before leaving the page
        self::assertStringContainsString('data-unsaved="1"', $html);
        self::assertStringContainsString('Too many statements', $html);
        self::assertStringContainsString('id="submission-checklist-1-errors"', $html);
        self::assertMatchesRegularExpression('/<textarea[^>]*aria-describedby="submission-checklist-1-errors" aria-invalid="true"/', $html);
    }

    public function testCustomisedJournalSeesItsListAClosedEditorAndTheResetButton(): void
    {
        $html = $this->render([
            'isCustomised' => true,
            'editorOpen' => false,
            'listItems' => [new ChecklistItem('c_00000b', ['en' => 'Journal "EN"', 'fr' => '<script>x</script>'])],
            'rows' => [['key' => 'c_00000b', 'labels' => ['en' => 'Journal "EN"', 'fr' => '<script>x</script>']]],
        ]);

        // Same layout as the default list: intro, list read-only, "Edit" opening the editor
        self::assertStringContainsString('Your journal uses its own checklist.', $html);
        self::assertMatchesRegularExpression('/<ul class="submission-checklist-preview">\s*<li>\s*Journal &quot;EN&quot;\s*<\/li>/', $html);
        self::assertMatchesRegularExpression('/<details class="submission-checklist-customise">\s*<summary[^>]*>Edit<\/summary>/', $html);
        self::assertStringContainsString('action="/submissionchecklist/save"', $html);
        self::assertStringContainsString('action="/submissionchecklist/reset"', $html);
        self::assertStringContainsString('Journal &quot;EN&quot;</textarea>', $html);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;</textarea>', $html);
        self::assertStringNotContainsString('<script>x</script>', $html);
        self::assertStringContainsString('name="submission_checklist_save" value="token-value"', $html);
        // Only the saved row, no empty block: "+" adds them
        self::assertSame(1, self::countRows($html));
    }

    public function testEmptiedListShowsOneEmptyBlock(): void
    {
        // Every text emptied then saved: no row posted back
        $html = $this->render([
            'isCustomised' => true,
            'rows' => [],
            'errors' => [['message' => 'Add at least one statement', 'item' => null]],
            'editorOpen' => true,
        ]);

        self::assertSame(1, self::countRows($html));
        self::assertStringContainsString('name="items[0][key]" value=""', $html);
        self::assertMatchesRegularExpression('/<textarea[^>]*name="items\[0\]\[en\]"[^>]*><\/textarea>/', $html);
        self::assertStringContainsString('Add at least one statement', $html);
    }

    public function testCustomiseShowsOnlyTheDefaultCheckboxes(): void
    {
        $second = ['key' => 'c_00000c', 'labels' => ['en' => 'Second EN', 'fr' => 'Second FR']];

        $html = $this->render(['isCustomised' => false, 'rows' => [self::DEFAULT_ROW, $second], 'editorOpen' => false]);

        self::assertSame(2, self::countRows($html));
        self::assertStringContainsString('name="items[1][key]" value="c_00000c"', $html);
    }

    public function testEditorHasTheAddButtonTheRowTemplateAndCancel(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => [self::DEFAULT_ROW]]);

        // Every checkbox is required: no required / optional choice in the editor
        self::assertStringNotContainsString('[required]', $html);
        // Nothing to save yet; "Annuler" leaves without warning
        self::assertStringNotContainsString('data-unsaved', $html);
        self::assertStringContainsString('class="btn btn-default js-submission-checklist-cancel"', $html);
        // "+" is shown by editor.js only (hidden without JavaScript)
        self::assertMatchesRegularExpression('/<button type="button" class="btn btn-default js-submission-checklist-add" hidden>/', $html);
        self::assertMatchesRegularExpression('/<template class="submission-checklist-row-template">.*id="submission-checklist-__POSITION__-en".*name="items\[__INDEX__\]\[en\]".*<\/template>/s', $html);
        self::assertStringContainsString('data-max-items="10"', $html);
        self::assertStringContainsString('data-legend="Statement __POSITION__"', $html);
        self::assertStringContainsString('data-remove-label="Delete statement __POSITION__"', $html);
        // Page dialog for the confirmation (blue "Delete"), outside the editor form
        self::assertStringContainsString('data-confirm-dialog="submission-checklist-confirm"', $html);
        self::assertMatchesRegularExpression('/<\/form>\s*<!--[^>]*-->\s*<dialog id="submission-checklist-confirm"/', $html);
        self::assertStringContainsString('<button type="button" class="btn btn-primary js-submission-checklist-confirm-ok">Supprimer</button>', $html);
        self::assertStringContainsString('aria-labelledby="submission-checklist-confirm-title" aria-describedby="submission-checklist-confirm-message"', $html);
        self::assertMatchesRegularExpression('/<h2 id="submission-checklist-confirm-title"[^>]*>\s*<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"><\/i>\s*Attention\s*<\/h2>/', $html);
        self::assertStringContainsString('data-remove-confirm="Delete statement __POSITION__? Its texts will be lost. The checklist only changes when you click &quot;Save the checklist&quot;."', $html);
        // "Delete" on the saved block and in the template, hidden until editor.js shows it
        self::assertSame(2, preg_match_all('/<button type="button" class="btn btn-danger btn-sm js-submission-checklist-remove" hidden\s+aria-label="Delete statement (1|__POSITION__)">/', $html));
        self::assertStringContainsString('<a class="btn btn-default js-submission-checklist-cancel" href="/submissionchecklist">Annuler</a>', $html);
    }

    public function testEveryTextareaHasALabel(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => []]);

        preg_match_all('/<textarea[^>]*id="([^"]+)"/', $html, $ids);
        self::assertNotEmpty($ids[1]);
        foreach ($ids[1] as $id) {
            self::assertStringContainsString('<label for="' . $id . '">', $html);
        }
    }

    /**
     * Blocks of the editor, without the one of the <template>.
     */
    private static function countRows(string $html): int
    {
        $withoutTemplate = (string)preg_replace('/<template\b.*?<\/template>/s', '', $html);

        return substr_count($withoutTemplate, 'class="panel panel-default submission-checklist-row"');
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->assign($vars + [
            'listItems' => [new ChecklistItem('c_00000a', ['en' => 'Default <b>EN</b>', 'fr' => 'Default FR'])],
            'locale' => 'en',
            'maxItems' => 10,
            'maxLength' => 500,
            'rows' => [],
            'errors' => [],
            'tokens' => ['save' => self::TOKEN, 'reset' => self::TOKEN],
        ]);

        return $view->render('submissionchecklist/index.phtml');
    }
}
