<?php

declare(strict_types=1);

namespace Episciences\Accessibility;

use Episciences_Tools;

/**
 * Accessibility statement of the journal websites, written in Markdown, one file per language
 * (application/content/accessibility/{lang}.md, same text as the new front end).
 */
final class AccessibilityStatement
{
    public const string DEFAULT_LANGUAGE = 'en';

    private const array LANGUAGES = ['fr', 'en'];

    public function __construct(
        private readonly string $directory = APPLICATION_PATH . '/content/accessibility'
    ) {
    }

    /**
     * Language of the statement shown for $locale: its own when available, English otherwise.
     */
    public function languageFor(?string $locale): string
    {
        $language = strtolower(substr((string)$locale, 0, 2));

        return in_array($language, self::LANGUAGES, true) ? $language : self::DEFAULT_LANGUAGE;
    }

    /**
     * HTML of the statement in $language; raw HTML and unsafe links of the Markdown are removed.
     * Empty string when the file cannot be read.
     */
    public function toHtml(string $language): string
    {
        $file = $this->directory . '/' . $this->languageFor($language) . '.md';
        $markdown = is_readable($file) ? file_get_contents($file) : false;

        if ($markdown === false) {
            return '';
        }

        return (string)Episciences_Tools::convertMarkdownToHtml($markdown);
    }
}
