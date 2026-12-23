<?php

declare(strict_types=1);

namespace Episciences\Mail\Template;

/**
 * A mail template as displayed in the lists, with its texts in the current language
 */
final readonly class TemplateListItem
{
    /**
     * @param string $key base key, without the prefix of the customised templates
     * @param list<TemplateAudience> $audiences
     * @param array<string, string> $tags descriptions by tag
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
    ) {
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
