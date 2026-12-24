<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail;

use Episciences\Mail\RefusalType;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

require_once dirname(__DIR__, 3) . '/modules/ControllerTestCase.php';

/**
 * Variants in the keys, the list and the form of the mail templates.
 */
final class TemplatesManagerVariantsTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'en', 'disableNotices' => true]));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function keys(): array
    {
        return [
            'default template' => ['paper_refused', 'paper_refused'],
            'customised template' => ['custom_paper_refused', 'paper_refused'],
            'variant' => ['custom_paper_refused_v42', 'paper_refused'],
            'other template of the same family' => ['custom_paper_refused_editors_copy', 'paper_refused_editors_copy'],
            'key without variants ending as one' => ['custom_paper_accepted_v1', 'paper_accepted_v1'],
            'suffix without number' => ['custom_paper_refused_v', 'paper_refused_v'],
            'suffix without prefix' => ['paper_refused_v1', 'paper_refused_v1'],
        ];
    }

    #[DataProvider('keys')]
    public function testBaseKey(string $key, string $baseKey): void
    {
        self::assertSame($baseKey, Episciences_Mail_TemplatesManager::baseKey($key));
    }

    public function testVariantHasTheTagsOfTheRefusalTemplate(): void
    {
        self::assertSame(
            Episciences_Mail_TemplatesManager::getAvailableTagsByKey('paper_refused'),
            Episciences_Mail_TemplatesManager::getAvailableTagsByKey('custom_paper_refused_v42')
        );
    }

    /**
     * @return array<string, array{list<int>, list<int>}> ids answered by the database, listed ids
     */
    public static function lists(): array
    {
        return [
            'no custom template' => [[60, 61], [60, 61]],
            'customised version' => [[70, 60, 61], [70, 61]],
            'variants' => [[82, 81, 60, 61], [60, 81, 82, 61]],
            'customised version and variants' => [[82, 81, 70, 60, 61], [70, 81, 82, 61]],
        ];
    }

    /**
     * @param list<int> $storedIds
     * @param list<int> $listedIds
     */
    #[DataProvider('lists')]
    public function testVariantsFollowTheirTemplate(array $storedIds, array $listedIds): void
    {
        $rows = [
            60 => ['ID' => 60, 'PARENTID' => null, 'IS_VARIANT' => 0, 'KEY' => 'paper_refused'],
            61 => ['ID' => 61, 'PARENTID' => null, 'IS_VARIANT' => 0, 'KEY' => 'paper_accepted'],
            70 => ['ID' => 70, 'PARENTID' => 60, 'IS_VARIANT' => 0, 'KEY' => 'custom_paper_refused'],
            81 => ['ID' => 81, 'PARENTID' => 60, 'IS_VARIANT' => 1, 'KEY' => 'custom_paper_refused_v81'],
            82 => ['ID' => 82, 'PARENTID' => 60, 'IS_VARIANT' => 1, 'KEY' => 'custom_paper_refused_v82'],
        ];
        $this->db->respondTo('/MAIL_TEMPLATE/', array_map(static fn(int $id): array => $rows[$id], $storedIds));

        self::assertSame($listedIds, array_keys(Episciences_Mail_TemplatesManager::getList([], RVID)));
    }

    private static function template(string $key, bool $isVariant = false): Episciences_Mail_Template
    {
        $template = new Episciences_Mail_Template(['id' => 60, 'key' => $key, 'tags' => []]);

        return $template->setIsVariant($isVariant);
    }

    public function testRefusalTypeIsOptionalOnTheRefusalTemplate(): void
    {
        $form = Episciences_Mail_TemplatesManager::getTemplateForm(self::template('paper_refused'), ['en' => 'English']);

        $element = $form->getElement('refusal_type');
        self::assertInstanceOf(\Zend_Form_Element_Select::class, $element);
        self::assertFalse($element->isRequired());
        self::assertSame(['', 'after_review', 'desk_reject', 'other'], array_map(strval(...), array_keys($element->getMultiOptions())));
        self::assertSame('', $element->getValue());
        self::assertSame('/administratemail/savetemplate?id=60', $form->getAction());
    }

    public function testRefusalTypeAndTextsAreRequiredOnAVariant(): void
    {
        $template = self::template('custom_paper_refused_v60', true)->setRefusalType(RefusalType::DeskReject);

        $form = Episciences_Mail_TemplatesManager::getTemplateForm($template, ['en' => 'English'], '/administratemail/savevariant?parent=1');

        self::assertSame('/administratemail/savevariant?parent=1', $form->getAction());
        $element = $form->getElement('refusal_type');
        self::assertSame('desk_reject', $element?->getValue());
        self::assertTrue($element->isRequired());
        $html = $element->render(new Zend_View());
        self::assertStringContainsString('name="refusal_type"', $html);
        self::assertStringContainsString('aria-required="true"', $html);
        self::assertMatchesRegularExpression('/aria-describedby="refusal_type-help"/', $html);
        self::assertStringContainsString('id="refusal_type-help"', $html);
        self::assertStringContainsString('<label for="refusal_type"', $html);
        foreach (['name', 'subject', 'body'] as $field) {
            self::assertSame('true', $form->getSubForm('en')?->getElement($field)?->getAttrib('aria-required'));
        }
    }

    public function testOtherTemplatesHaveNoRefusalType(): void
    {
        $form = Episciences_Mail_TemplatesManager::getTemplateForm(self::template('paper_accepted'), ['en' => 'English']);

        self::assertNull($form->getElement('refusal_type'));
        self::assertSame('true', $form->getSubForm('en')?->getElement('name')?->getAttrib('aria-required'), 'its texts are required too');
    }
}
