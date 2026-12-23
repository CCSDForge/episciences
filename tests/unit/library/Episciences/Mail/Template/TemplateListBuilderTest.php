<?php

declare(strict_types=1);

namespace unit\library\Episciences\Mail\Template;

use Episciences\Mail\Template\TemplateAudience;
use Episciences\Mail\Template\TemplateCategory;
use Episciences\Mail\Template\TemplateClassification;
use Episciences\Mail\Template\TemplateGroup;
use Episciences\Mail\Template\TemplateListBuilder;
use Episciences\Mail\Template\TemplateListItem;
use Episciences\Translation\TranslatorFactory;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager as TemplatesManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;

/**
 * Categories, order and texts of the lists of mail templates.
 */
final class TemplateListBuilderTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        // The template constructor sets a locale, which reads the registry
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        }
        if (!Zend_Registry::isRegistered('languages')) {
            Zend_Registry::set('languages', ['en', 'fr']);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function templateTypes(): iterable
    {
        foreach ((new ReflectionClass(TemplatesManager::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'TYPE_') && is_string($value)) {
                yield $name => [$value];
            }
        }
    }

    #[DataProvider('templateTypes')]
    public function testEachTemplateTypeHasACategoryAndRecipients(string $key): void
    {
        self::assertNotSame(TemplateCategory::Other, TemplateClassification::categoryOf($key));
        self::assertNotSame([], TemplateClassification::audiencesOf($key));
        self::assertArrayHasKey($key, TemplatesManager::TEMPLATE_DESCRIPTION_AND_RECIPIENT);
    }

    public function testTheTextsOfTheListsAreTranslated(): void
    {
        $english = TranslatorFactory::create(APPLICATION_PATH . '/languages', null, 'en')->getAdapter();
        $texts = array_merge(
            array_map(static fn(TemplateCategory $category): string => $category->label(), TemplateCategory::cases()),
            array_map(static fn(TemplateAudience $audience): string => $audience->label(), TemplateAudience::cases()),
            ...array_map(array_values(...), array_values(TemplatesManager::TEMPLATE_DESCRIPTION_AND_RECIPIENT))
        );

        self::assertSame([], array_values(array_filter(
            array_unique($texts),
            static fn(string $text): bool => !$english->isTranslated($text, false, 'en')
        )));
    }

    public function testCategoriesFollowTheStepsOfAnArticle(): void
    {
        $groups = $this->build([
            $this->row(1, 'user_registration'),
            $this->row(2, 'template_of_another_branch'),
            $this->row(3, 'paper_accepted'),
            $this->row(4, 'paper_submission_author_copy'),
        ]);

        self::assertSame(
            [TemplateCategory::Submission, TemplateCategory::Decision, TemplateCategory::Accounts, TemplateCategory::Other],
            array_map(static fn(TemplateGroup $group): TemplateCategory => $group->category, $groups)
        );
    }

    public function testACustomisedTemplateKeepsItsPlace(): void
    {
        $groups = $this->build([
            $this->row(30, 'custom_paper_refused', 3),
            $this->row(2, 'paper_accepted_editors_copy'),
            $this->row(1, 'paper_accepted'),
        ]);

        self::assertCount(1, $groups);
        self::assertSame(
            ['paper_accepted', 'paper_accepted_editors_copy', 'paper_refused'],
            array_map(static fn(TemplateListItem $item): string => $item->key, $groups[0]->items)
        );
        self::assertSame([false, false, true], array_map(static fn(TemplateListItem $item): bool => $item->isCustom, $groups[0]->items));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function names(): iterable
    {
        $default = ['paper_accepted_tpl_name' => 'Default'];

        yield 'customised name' => [$default + ['custom_paper_accepted_tpl_name' => 'Customised'], 'Customised'];
        yield 'no customised name' => [$default, 'Default'];
        yield 'empty customised name' => [$default + ['custom_paper_accepted_tpl_name' => ' '], 'Default'];
        yield 'no name' => [['other' => 'Other'], 'paper_accepted'];
    }

    /**
     * @param array<string, string> $translations
     */
    #[DataProvider('names')]
    public function testName(array $translations, string $expected): void
    {
        $groups = $this->build([$this->row(9, 'custom_paper_accepted', 1)], $translations);

        self::assertSame($expected, $groups[0]->items[0]->name);
    }

    public function testATemplateUnknownToTheCodeIsListedWithItsKey(): void
    {
        $item = $this->build([$this->row(5, 'template_of_another_branch')])[0]->items[0];

        self::assertSame('template_of_another_branch', $item->name);
        self::assertSame('', $item->description);
        self::assertSame('', $item->recipient);
        self::assertSame([], $item->audiences);
    }

    public function testTheSearchLooksIntoTheTextsAndIntoTheTagsOnDemand(): void
    {
        $item = $this->build([$this->row(1, 'paper_accepted')], [
            'paper_accepted_tpl_name' => 'Accepted article',
            'paper_accepted_mail_subject' => 'Good news',
            TemplatesManager::AUTHOR_RECEP_EXP => 'the author',
            Episciences_Mail_Tags::TAG_DESCRIPTION[Episciences_Mail_Tags::TAG_ARTICLE_ID] => 'number of the article',
        ])[0]->items[0];

        foreach (['Accepted article', 'Good news', 'the author', 'paper_accepted'] as $expected) {
            self::assertStringContainsString($expected, $item->searchText());
            self::assertStringContainsString($expected, $item->searchTextWithTags());
        }
        foreach (['%%ARTICLE_ID%%', 'number of the article'] as $expected) {
            self::assertStringNotContainsString($expected, $item->searchText());
            self::assertStringContainsString($expected, $item->searchTextWithTags());
        }
    }

    public function testACustomisedAutomaticTemplateHasTheTagsOfTheDefaultOne(): void
    {
        $default = $this->build([$this->row(1, 'paper_submission_author_copy')])[0]->items[0];
        $custom = $this->build([$this->row(2, 'custom_paper_submission_author_copy')])[0]->items[0];

        self::assertTrue($custom->isAutomatic);
        self::assertSame($default->tags, $custom->tags);
        self::assertArrayNotHasKey(Episciences_Mail_Tags::TAG_SENDER_EMAIL, $custom->tags);
    }

    public function testAudienceValues(): void
    {
        $item = $this->build([$this->row(1, 'paper_accepted_editors_copy')])[0]->items[0];

        self::assertSame(TemplateAudience::EditorialTeam->value . ' ' . TemplateAudience::CopyEditor->value, $item->audienceValues());
    }

    /**
     * @param list<array<string, int|string|null>> $rows
     * @param array<string, string> $translations
     * @return list<TemplateGroup>
     */
    private function build(array $rows, array $translations = ['other' => 'Other']): array
    {
        $translator = new Zend_Translate(['adapter' => Zend_Translate::AN_ARRAY, 'content' => $translations, 'locale' => 'en', 'disableNotices' => true]);

        return (new TemplateListBuilder($translator))->build($rows);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function row(int $id, string $key, ?int $parentId = null): array
    {
        return ['ID' => $id, 'PARENTID' => $parentId, 'RVID' => null, 'RVCODE' => null, 'KEY' => $key, 'TYPE' => 'paper', 'POSITION' => null];
    }
}
