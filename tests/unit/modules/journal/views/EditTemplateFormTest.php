<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\Mail\RefusalType;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager;
use unit\modules\ControllerTestCase;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Form of a mail template, shown in the modal of the templates page.
 */
final class EditTemplateFormTest extends ControllerTestCase
{
    /**
     * @param array<string, string> $languages names by code
     */
    private static function page(array $languages, string $interfaceLanguage = 'en', string $key = 'custom_paper_refused_v42'): DOMXPath
    {
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => $interfaceLanguage, 'disableNotices' => true]));
        $template = new Episciences_Mail_Template(['id' => 42, 'key' => $key, 'tags' => []]);
        $template->setIsVariant($key !== 'paper_accepted')->setTags(['%%ARTICLE_ID%%', '%%<b>%%']);
        if ($template->isVariant()) {
            $template->setRefusalType(RefusalType::DeskReject);
        }

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->langs = $languages;
        $view->form = Episciences_Mail_TemplatesManager::getTemplateForm($template, $languages);

        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8"><body>' . $view->render('administratemail/edittemplate.phtml') . '</body>', LIBXML_NOERROR));

        return new DOMXPath($document);
    }

    /**
     * @return list<DOMElement>
     */
    private static function elements(DOMXPath $page, string $query): array
    {
        $nodes = $page->query($query);
        self::assertNotFalse($nodes);

        return array_values(array_filter(iterator_to_array($nodes), static fn(object $node): bool => $node instanceof DOMElement));
    }

    public function testOneLanguageHasNoTab(): void
    {
        $page = self::page(['en' => 'English'], 'fr');

        self::assertSame([], self::elements($page, '//*[@role="tab" or @role="tablist" or @role="tabpanel"]'));
        self::assertCount(1, self::elements($page, '//form//div[@id="en_form" and @class="tab-pane active"]'), 'its fields are shown');
    }

    public function testLanguagesAreNamedInTheirTabs(): void
    {
        $page = self::page(['en' => 'anglais', 'fr' => 'français'], 'fr');

        $tabs = self::elements($page, '//form//*[@role="tablist"]//a[@role="tab"]');
        self::assertSame(['Anglais', 'Français'], array_map(static fn(DOMElement $tab): string => trim($tab->textContent), $tabs));
        self::assertSame(['false', 'true'], array_map(static fn(DOMElement $tab): string => $tab->getAttribute('aria-selected'), $tabs));
        self::assertSame(['-1', '0'], array_map(static fn(DOMElement $tab): string => $tab->getAttribute('tabindex'), $tabs));
        self::assertSame([], self::elements($page, '//img'), 'a flag is not a language');
        foreach ($tabs as $tab) {
            $panels = self::elements($page, sprintf('//*[@id="%s" and @role="tabpanel"]', $tab->getAttribute('aria-controls')));
            self::assertCount(1, $panels);
            self::assertSame($tab->getAttribute('id'), $panels[0]->getAttribute('aria-labelledby'));
            self::assertSame($tab->getAttribute('aria-selected') === 'true', str_contains($panels[0]->getAttribute('class'), 'active'));
        }
    }

    public function testFirstLanguageIsShownWhenTheJournalDoesNotHaveThatOfTheInterface(): void
    {
        $page = self::page(['en' => 'English', 'es' => 'Spanish'], 'fr');

        self::assertSame(['en_form'], array_map(
            static fn(DOMElement $pane): string => $pane->getAttribute('id'),
            self::elements($page, '//div[contains(@class, "tab-pane") and contains(@class, "active")]')
        ));
    }

    public function testEveryFieldHasItsLabelAndTheUsualStyle(): void
    {
        $page = self::page(['en' => 'English', 'fr' => 'French']);

        $fields = self::elements($page, '//form//*[(self::input and @type="text") or self::select or self::textarea]');
        self::assertCount(7, $fields, 'the type, then three texts by language');
        self::assertSame('refusal_type', $fields[0]->getAttribute('name'));
        foreach ($fields as $field) {
            self::assertStringContainsString('form-control', $field->getAttribute('class'));
            self::assertCount(1, self::elements($page, sprintf('//label[@for="%s"]', $field->getAttribute('id'))));
        }
        self::assertSame('fr', $fields[4]->getAttribute('lang'));
        self::assertSame(['%%<b>%%', '%%ARTICLE_ID%%'], array_map(
            static fn(DOMElement $button): string => $button->getAttribute('data-copy-value'),
            self::elements($page, '//div[@id="en_form"]//ul/li/button[@type="button" and starts-with(@aria-label, "Copier %%")]')
        ));
    }

    public function testFormIsSentWithItsTokenOnce(): void
    {
        $page = self::page(['en' => 'English', 'fr' => 'French'], 'en', 'paper_accepted');

        self::assertCount(1, self::elements($page, '//form[@method="post" and @action="/administratemail/savetemplate?id=42"]'));
        self::assertCount(1, self::elements($page, '//form//input[@name="csrf_token"]'));
        self::assertSame([], self::elements($page, '//*[@name="refusal_type"]'), 'only for a refusal');
        self::assertCount(1, self::elements($page, '//form//textarea[@name="fr[body]"]'));
    }
}
