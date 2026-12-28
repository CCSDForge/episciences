<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

/**
 * The mail templates of a category
 */
final readonly class TemplateGroup
{
    /**
     * @param non-empty-list<TemplateListItem> $items
     */
    public function __construct(public TemplateCategory $category, public array $items)
    {
    }
}
