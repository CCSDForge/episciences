<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

use Episciences\Mail\RefusalType;

/**
 * A mail template as displayed in the lists, with its texts in the current language
 */
final readonly class TemplateListItem
{
    /**
     * @param string $key base key, without the prefix of the customised templates
     * @param list<TemplateAudience> $audiences
     * @param array<string, string> $tags descriptions by tag
     * @param int|null $variantParentId default template a variant can be added to from this one, null when there is none
     */
    public function __construct(
        public int $id,
        public string $key,
        public string $name,
        public string $subject,
        public string $description,
        public string $recipient,
        public array $audiences,
        public array $tags,
        public bool $isCustom,
        public bool $isAutomatic,
        public bool $isVariant,
        public ?RefusalType $refusalType,
        public ?int $variantParentId,
        public bool $isVariantLimitReached,
    ) {
    }

    /**
     * Identifies the template in a page: a variant has the same key as its template
     */
    public function anchor(): string
    {
        return $this->isVariant ? $this->key . '_v' . $this->id : $this->key;
    }

    /**
     * Texts the search looks into, besides the category. Not the tags: nearly all templates have
     * the ones about the author or the recipient
     */
    public function searchText(): string
    {
        return implode(' ', [$this->name, $this->subject, $this->recipient, $this->description, $this->key]);
    }

    /**
     * Texts the search looks into when the tags are displayed
     */
    public function searchTextWithTags(): string
    {
        return implode(' ', [$this->searchText(), ...array_keys($this->tags), ...array_values($this->tags)]);
    }

    /**
     * Values of the audiences, separated by spaces
     */
    public function audienceValues(): string
    {
        return implode(' ', array_map(static fn(TemplateAudience $audience): string => $audience->value, $this->audiences));
    }
}
