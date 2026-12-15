<?php

declare(strict_types=1);

namespace Episciences\Submit\Checklist;

/**
 * One checkbox of a journal submission checklist. Every checkbox is required: the author must
 * tick it to submit.
 *
 * The key is null for a checkbox not saved yet; the repository assigns it on save.
 */
final readonly class ChecklistItem
{
    public const DEFAULT_LOCALE = 'en';

    /**
     * @param array{en: string, fr: string} $labels
     */
    public function __construct(
        public ?string $key,
        public array $labels,
    ) {
    }

    /**
     * Label in the given locale; when it is empty or unknown, the English one, then the first text
     * that is not empty. A journal with one language only fills the texts of that language
     * (ChecklistValidator): if it adds a language later, the authors see the existing text instead
     * of an empty checkbox until the new texts are typed.
     */
    public function getLabel(string $locale): string
    {
        foreach ([$this->labels[$locale] ?? '', $this->labels[self::DEFAULT_LOCALE], ...array_values($this->labels)] as $label) {
            if ($label !== '') {
                return $label;
            }
        }

        return '';
    }

    public function withKey(string $key): self
    {
        return new self($key, $this->labels);
    }

    /**
     * @return array{key: ?string, labels: array{en: string, fr: string}}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'labels' => $this->labels,
        ];
    }
}
