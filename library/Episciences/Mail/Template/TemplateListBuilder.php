<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

use Episciences\Mail\TemplateVariantManager;
use Episciences_Mail_Tags;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager as TemplatesManager;
use Zend_Translate;

/**
 * Mail templates grouped by category, in display order. A customised template keeps the place of
 * the default one, its variants follow it.
 */
final readonly class TemplateListBuilder
{
    private TemplateLabels $labels;

    public function __construct(private Zend_Translate $translator)
    {
        $this->labels = new TemplateLabels($translator);
    }

    /**
     * @param array<array<string, int|string|null>> $rows rows of TemplatesManager::getList()
     * @return list<TemplateGroup> without the empty categories
     */
    public function build(array $rows): array
    {
        $variantCounts = array_count_values(array_map(
            static fn(array $row): int => (int)($row['PARENTID'] ?? 0),
            array_filter($rows, self::isVariant(...))
        ));
        $items = array_map(fn(array $row): TemplateListItem => $this->item($row, $variantCounts), array_values($rows));
        // The sort is stable: the variants stay after their template, as in the rows
        usort($items, static fn(TemplateListItem $a, TemplateListItem $b): int => [TemplateClassification::rankOf($a->key), $a->key]
            <=> [TemplateClassification::rankOf($b->key), $b->key]);

        $itemsByCategory = [];
        foreach ($items as $item) {
            $itemsByCategory[TemplateClassification::categoryOf($item->key)->value][] = $item;
        }

        $groups = [];
        foreach (TemplateCategory::cases() as $category) {
            if (isset($itemsByCategory[$category->value])) {
                $groups[] = new TemplateGroup($category, $itemsByCategory[$category->value]);
            }
        }

        return $groups;
    }

    /**
     * @param array<string, int|string|null> $row
     */
    private static function isVariant(array $row): bool
    {
        return (int)($row['IS_VARIANT'] ?? 0) === 1;
    }

    /**
     * @param array<string, int|string|null> $row
     * @param array<int, int> $variantCounts number of variants, by id of their default template
     */
    private function item(array $row, array $variantCounts): TemplateListItem
    {
        $template = Episciences_Mail_Template::fromRow($row);
        $key = (string)($row['KEY'] ?? '');
        $baseKey = TemplatesManager::baseKey($key);
        $texts = TemplatesManager::TEMPLATE_DESCRIPTION_AND_RECIPIENT[$baseKey] ?? [];
        $defaultId = (int)(($row['PARENTID'] ?? null) ?: ($row['ID'] ?? 0));
        $hasVariants = !$template->isVariant() && in_array($baseKey, TemplateVariantManager::VARIANT_ENABLED_KEYS, true);

        return new TemplateListItem(
            id: (int)($row['ID'] ?? 0),
            key: $baseKey,
            name: $this->labels->name($key) ?? $baseKey,
            subject: $this->labels->subject($key) ?? '',
            description: $this->translate($texts[TemplatesManager::DESCRIPTION] ?? ''),
            recipient: $this->translate($texts[TemplatesManager::RECIPIENT] ?? ''),
            audiences: TemplateClassification::audiencesOf($baseKey),
            tags: $this->tags($template),
            isCustom: $template->isCustom(),
            isAutomatic: in_array($baseKey, TemplatesManager::AUTOMATIC_TEMPLATES, true),
            isVariant: $template->isVariant(),
            refusalType: $template->getRefusalType(),
            variantParentId: $hasVariants ? $defaultId : null,
            isVariantLimitReached: ($variantCounts[$defaultId] ?? 0) >= TemplateVariantManager::MAX_VARIANTS,
        );
    }

    /**
     * @return array<string, string> descriptions by tag
     */
    private function tags(Episciences_Mail_Template $template): array
    {
        $descriptions = [];
        foreach (array_filter((array)$template->getTags(), is_string(...)) as $tag) {
            $descriptions[$tag] = $this->translate(Episciences_Mail_Tags::TAG_DESCRIPTION[$tag] ?? '');
        }

        return $descriptions;
    }

    private function translate(string $text): string
    {
        return $text === '' ? '' : $this->translator->getAdapter()->translate($text);
    }
}
