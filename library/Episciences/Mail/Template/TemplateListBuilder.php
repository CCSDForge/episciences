<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

use Episciences_Mail_Tags;
use Episciences_Mail_Template;
use Episciences_Mail_TemplatesManager as TemplatesManager;
use Zend_Translate;

/**
 * Mail templates grouped by category, in display order. A customised template keeps the place of
 * the default one.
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
        $items = array_map($this->item(...), array_values($rows));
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
    private function item(array $row): TemplateListItem
    {
        $template = Episciences_Mail_Template::fromRow($row);
        $key = (string)($row['KEY'] ?? '');
        $baseKey = TemplatesManager::baseKey($key);
        $texts = TemplatesManager::TEMPLATE_DESCRIPTION_AND_RECIPIENT[$baseKey] ?? [];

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
