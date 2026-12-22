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
        // Described by the formatting help and by its errors
        self::assertMatchesRegularExpression('/<textarea[^>]*aria-describedby="submission-checklist-format-help submission-checklist-1-en-counter submission-checklist-1-errors" aria-invalid="true"/', $html);
    }

    public function testCustomisedJournalSeesItsListAndAClosedEditor(): void
    {
        $html = $this->render([
            'isCustomised' => true,
            'editorOpen' => false,
            'listItems' => [new ChecklistItem('c_00000b', ['en' => 'Journal "EN"', 'fr' => '<script>x</script>'])],
            'rows' => [['key' => 'c_00000b', 'labels' => ['en' => 'Journal "EN"', 'fr' => '<script>x</script>']]],
        ]);

        // Same layout as the default list: intro, list read-only, "Edit" opening the editor
        self::assertStringContainsString('Your journal uses its own submission checklist.', $html);
        // The three recommended subjects, outside the intro replaced by editor.js
        self::assertMatchesRegularExpression('/<p class="journal-settings-intro submission-checklist-subjects">\s*We recommend including statements covering three topics: <strong>authorship<\/strong>, <strong>exclusive submission<\/strong>, and <strong>the use of artificial intelligence \(AI\)<\/strong>\.\s*<\/p>\s*<!--[^>]*-->\s*<p id="submission-checklist-intro"/', $html);
        self::assertMatchesRegularExpression('/<ul class="submission-checklist-preview" id="submission-checklist-preview"[^>]*>\s*<li>.*?<span class="submission-checklist-preview-text">Journal "EN"<\/span>\s*<\/li>/s', $html);
        // A drawn box before each statement, hidden from screen readers; no input to tick
        self::assertMatchesRegularExpression('/<li>\s*<!--[^>]*-->\s*<span class="submission-checklist-preview-box" aria-hidden="true"><\/span>/', $html);
        self::assertStringNotContainsString('type="checkbox"', $html);
        self::assertMatchesRegularExpression('/<details class="submission-checklist-customise">\s*<summary[^>]*>Edit<\/summary>/', $html);
        self::assertStringContainsString('action="/submissionchecklist/save"', $html);
        // No button to go back to the default list: an empty list is saved as the default list
        self::assertStringNotContainsString('/submissionchecklist/reset', $html);
        self::assertStringContainsString('<dialog id="submission-checklist-confirm"', $html);
        self::assertStringContainsString('Journal &quot;EN&quot;</textarea>', $html);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;</textarea>', $html);
        self::assertStringNotContainsString('<script>x</script>', $html);
        self::assertStringContainsString('name="submission_checklist_save" value="token-value"', $html);
        // Only the saved row, no empty block: "+" adds them
        self::assertSame(1, self::countRows($html));
    }

    public function testWithoutRowsTheEditorShowsOneEmptyBlock(): void
    {
        $html = $this->render(['isCustomised' => true, 'rows' => [], 'editorOpen' => true]);

        self::assertSame(1, self::countRows($html));
        self::assertStringContainsString('name="items[0][key]" value=""', $html);
        self::assertMatchesRegularExpression('/<textarea[^>]*name="items\[0\]\[en\]"[^>]*><\/textarea>/', $html);
    }

    public function testTheEditorExplainsHowToGoBackToTheDefaultList(): void
    {
        foreach ([false, true] as $isCustomised) {
            $html = $this->render(['isCustomised' => $isCustomised, 'rows' => [self::DEFAULT_ROW], 'editorOpen' => false]);

            self::assertMatchesRegularExpression('/<p class="help-block" id="submission-checklist-default-help">\s*To go back to the default checklist, delete every statement, then save\./', $html);
            // Read by screen readers on "Save the checklist"
            self::assertStringContainsString('<button type="submit" class="btn btn-primary" aria-describedby="submission-checklist-default-help">Save the checklist</button>', $html);
            self::assertStringNotContainsString('Revert to the default list', $html);
        }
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
        // Page dialog for the confirmation (blue "Delete"), outside the editor form and outside the
        // <details>: inside a closed <details>, it would open invisible and block the page
        self::assertStringContainsString('data-confirm-dialog="submission-checklist-confirm"', $html);
        self::assertMatchesRegularExpression('/<\/details>.*<dialog id="submission-checklist-confirm"/s', $html);
        self::assertDoesNotMatchRegularExpression('/<details.*<dialog.*<\/details>/s', $html);
        self::assertStringContainsString('<button type="button" class="btn btn-primary js-submission-checklist-confirm-ok">Supprimer</button>', $html);
        self::assertStringContainsString('aria-labelledby="submission-checklist-confirm-title" aria-describedby="submission-checklist-confirm-message"', $html);
        self::assertMatchesRegularExpression('/<h2 id="submission-checklist-confirm-title"[^>]*>\s*<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"><\/i>\s*Attention\s*<\/h2>/', $html);
        self::assertStringContainsString('data-remove-confirm="Delete statement __POSITION__, &quot;__TEXT__&quot;? Its texts will be lost. The checklist only changes when you click &quot;Save the checklist&quot;."', $html);
        // "Delete" on the saved block and in the template, hidden until editor.js shows it
        self::assertSame(2, preg_match_all('/<button type="button" class="btn btn-danger btn-sm js-submission-checklist-remove" hidden\s+aria-label="Delete statement (1|__POSITION__)">/', $html));
        self::assertStringContainsString('<a class="btn btn-default js-submission-checklist-cancel" href="/submissionchecklist">Annuler</a>', $html);
    }

    public function testThePreviewListAndTheEditorAreLinkedForTheOrder(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => false, 'rows' => [self::DEFAULT_ROW], 'locale' => 'fr']);

        // The list, its intro and the order help, found by editor.js through these ids
        self::assertMatchesRegularExpression('/<p id="submission-checklist-intro"\s+data-preview-text="Preview of your changes \(not saved yet\)\. Authors must agree to all these statements before submitting an article:">/', $html);
        self::assertStringContainsString('data-intro="submission-checklist-intro" data-order-help="submission-checklist-order-help"', $html);
        self::assertMatchesRegularExpression('/<p class="help-block" id="submission-checklist-order-help" hidden>\s*To change the order, drag a statement or use its arrows\.\s*<\/p>/', $html);
        // Texts of the controls built by editor.js, and the language of the preview
        self::assertStringContainsString('data-up-label="Move statement __POSITION__ up"', $html);
        self::assertStringContainsString('data-down-label="Move statement __POSITION__ down"', $html);
        self::assertStringContainsString('data-empty-label="Statement __POSITION__ (empty)"', $html);
        self::assertStringContainsString('data-moved-message="Statement moved to position __POSITION__ of __TOTAL__"', $html);
        self::assertStringContainsString('data-locale="fr"', $html);
        self::assertStringContainsString('data-preview="submission-checklist-preview"', $html);
        // One live region, outside the blocks (and the template): they move
        self::assertSame(1, substr_count($html, 'aria-live="polite"'));
        self::assertMatchesRegularExpression('/<\/div>\s*<!--[^>]*-->\s*<div class="sr-only" aria-live="polite" id="submission-checklist-announce"><\/div>\s*<template/', $html);
        // No handle in the blocks: the order is changed in the preview only
        self::assertStringNotContainsString('js-submission-checklist-drag', $html);
        self::assertMatchesRegularExpression('/<legend class="panel-heading">\s*<span class="submission-checklist-row-title">Statement 1<\/span>\s*<\/legend>/', $html);
    }

    public function testEachBlockHasAFoldingBarShownByTheScript(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => [self::DEFAULT_ROW]]);

        // The legend stays the first child and names the block; the bar is hidden without JavaScript
        self::assertMatchesRegularExpression('/<fieldset class="panel panel-default submission-checklist-row">\s*<!--.*?-->\s*<legend class="panel-heading">/s', $html);
        self::assertStringContainsString('<div class="panel-heading submission-checklist-row-bar" hidden>', $html);
        // Fold button: Bootstrap 3 collapse (data-toggle / data-target), open state, linked to the body of its block
        self::assertMatchesRegularExpression('/<button type="button" class="submission-checklist-toggle js-submission-checklist-toggle"\s+data-toggle="collapse" data-target="#submission-checklist-1-body"\s+aria-expanded="true" aria-controls="submission-checklist-1-body">\s*<i class="fa-solid fa-chevron-down" aria-hidden="true"><\/i>\s*<span class="submission-checklist-row-title">Statement 1<\/span>\s*<span class="submission-checklist-row-excerpt"><\/span>\s*<\/button>/', $html);
        // No "collapse" class in the HTML: every block stays open without JavaScript (editor.js adds it)
        self::assertStringContainsString('<div class="panel-body" id="submission-checklist-1-body">', $html);
        // Same in the template, with the placeholder
        self::assertStringContainsString('data-target="#submission-checklist-__POSITION__-body"', $html);
        self::assertStringContainsString('aria-controls="submission-checklist-__POSITION__-body"', $html);
        // "Delete" in the bar: visible when the block is folded
        self::assertMatchesRegularExpression('/<\/button>\s*<button type="button" class="btn btn-danger btn-sm js-submission-checklist-remove" hidden\s+aria-label="Delete statement 1">/', $html);
        // Name of the statements of the preview (button opening the block)
        self::assertStringContainsString('data-edit-label="Edit statement __POSITION__:"', $html);
    }

    public function testEachTextHasFormattingButtonsShownByTheScript(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => [self::DEFAULT_ROW]]);

        // On the line of the label; group hidden without JavaScript, named; icon-only buttons named by aria-label, linked to their text
        self::assertMatchesRegularExpression('/<div class="submission-checklist-text-head">\s*<label for="submission-checklist-1-en">English text<\/label>\s*<!--.*?-->\s*<div class="submission-checklist-format" role="group" hidden\s+aria-label="Text formatting">/s', $html);
        foreach (['bold' => 'Bold', 'italic' => 'Italic', 'link' => 'Insert a link'] as $format => $label) {
            self::assertMatchesRegularExpression(
                '/data-format="' . $format . '"\s+aria-controls="submission-checklist-1-fr"\s+aria-label="' . $label . '"/',
                $html
            );
        }
        // Same buttons in the template, renumbered by editor.js
        self::assertStringContainsString('aria-controls="submission-checklist-__POSITION__-en"', $html);
        // Formatting help, describing every text (also without JavaScript: the marks can be typed)
        self::assertMatchesRegularExpression('/<p class="help-block" id="submission-checklist-format-help">\s*To format a text, select it, then click B \(bold\), I \(italic\) or the link button\. The marks added, such as \*\*bold\*\*, \*italic\* or \[text\]\(https:\/\/…\), become formatting for authors: see the preview above\.\s*<\/p>/u', $html);
        self::assertMatchesRegularExpression('/<textarea[^>]*id="submission-checklist-1-en"[^>]*aria-describedby="submission-checklist-format-help submission-checklist-1-en-counter"/', $html);
        // Character counter under each text, filled by editor.js
        self::assertMatchesRegularExpression('/<\/textarea>\s*<!--.*?-->\s*<div class="submission-checklist-counter" id="submission-checklist-1-fr-counter"><\/div>/s', $html);
        self::assertStringContainsString('data-counter="__COUNT__ / __MAX__ characters"', $html);
    }

    public function testSavedListShowsBoldItalicAndLinks(): void
    {
        $html = $this->render([
            'isCustomised' => true,
            'editorOpen' => false,
            'listItems' => [new ChecklistItem('c_00000b', ['en' => 'The **AI** [policy](https://example.org) <b>x</b>', 'fr' => 'FR'])],
            'rows' => [['key' => 'c_00000b', 'labels' => ['en' => 'EN', 'fr' => 'FR']]],
        ]);

        self::assertStringContainsString(
            '<span class="submission-checklist-preview-text">The <strong>AI</strong> <a href="https://example.org" target="_blank" rel="noreferrer noopener">policy</a> &lt;b&gt;x&lt;/b&gt;</span>',
            $html
        );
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

    public function testThePageStartsWithTheJournalSettingsTabsOnTheChecklistTab(): void
    {
        $html = $this->render(['isCustomised' => false, 'rows' => [self::DEFAULT_ROW], 'editorOpen' => false]);

        preg_match('#<nav class="journal-settings-tabs".*?</nav>#s', $html, $nav);
        self::assertNotEmpty($nav, 'the tabs of the journal settings are shown');
        preg_match_all('#<a href="([^"]+)"#', $nav[0], $links);
        self::assertSame(['/review/settings', '/review/licenses', '/submissionchecklist'], $links[1]);
        self::assertMatchesRegularExpression('#<li class="active">\s*<a href="/submissionchecklist" aria-current="page">#', $nav[0]);
        self::assertLessThan(strpos($html, 'class="submission-checklist"'), strpos($html, 'journal-settings-tabs'), 'the tabs come first');
    }

    public function testTheDoiTabIsShownToThoseWhoCanEditTheDoiSettings(): void
    {
        $html = $this->render(['isCustomised' => false, 'rows' => [self::DEFAULT_ROW], 'editorOpen' => false, 'canEditDoiSettings' => true]);

        self::assertStringContainsString('<a href="/doi/settings"', $html);
    }

    /**
     * A journal in French only types the French texts: the editor, and the block template used by
     * "+ Add a statement", have no English field.
     */
    public function testAJournalInOneLanguageOnlyGetsTheFieldsOfThatLanguage(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => [self::DEFAULT_ROW], 'locale' => 'fr', 'locales' => ['fr']]);

        self::assertSame(2, substr_count($html, '<textarea'), 'one text in the block, one in the template');
        self::assertStringContainsString('name="items[0][fr]"', $html);
        self::assertStringContainsString('name="items[__INDEX__][fr]"', $html);
        self::assertStringNotContainsString('[en]"', $html);
        self::assertStringNotContainsString('English text', $html);
    }

    public function testWithoutTheLanguagesOfTheJournalBothTextsAreShown(): void
    {
        $html = $this->render(['isCustomised' => true, 'editorOpen' => true, 'rows' => [self::DEFAULT_ROW]]);

        self::assertStringContainsString('name="items[0][en]"', $html);
        self::assertStringContainsString('name="items[0][fr]"', $html);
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
            'tokens' => ['save' => self::TOKEN],
        ]);

        return $view->render('submissionchecklist/index.phtml');
    }
}
