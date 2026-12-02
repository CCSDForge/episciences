<?php

declare(strict_types=1);

namespace Episciences\Accessibility;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Accessibility statement of the journal websites, written in Markdown, one file per language
 * (application/content/accessibility/{lang}.md, same text as the new front end).
 */
final class AccessibilityStatement
{
    public const string DEFAULT_LANGUAGE = 'en';

    private const array LANGUAGES = ['fr', 'en'];

    /** Runs after ExternalLinkProcessor (-50), which sets the target of the external links */
    private const int NEW_TAB_NOTICE_PRIORITY = -100;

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
     * External links open in a new tab (noopener, noreferrer), announced to screen readers
     * with $newTabNotice. Empty string when the file cannot be read.
     */
    public function toHtml(string $language, string $newTabNotice = '(opens in a new tab)'): string
    {
        $file = $this->directory . '/' . $this->languageFor($language) . '.md';
        $markdown = is_readable($file) ? file_get_contents($file) : false;

        if ($markdown === false) {
            return '';
        }

        try {
            return $this->converter($newTabNotice)->convert($markdown)->getContent();
        } catch (CommonMarkException) {
            return '';
        }
    }

    private function converter(string $newTabNotice): MarkdownConverter
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'external_link' => [
                'open_in_new_window' => true,
                'noopener' => 'external',
                'noreferrer' => 'external',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new ExternalLinkExtension());
        $environment->addRenderer(NewTabNotice::class, new NewTabNoticeRenderer());
        $environment->addEventListener(
            DocumentParsedEvent::class,
            static function (DocumentParsedEvent $event) use ($newTabNotice): void {
                $newTabLinks = [];
                foreach ($event->getDocument()->iterator() as $node) {
                    if ($node instanceof Link && $node->data->get('attributes/target', null) === '_blank') {
                        $newTabLinks[] = $node;
                    }
                }
                foreach ($newTabLinks as $link) {
                    $link->appendChild(new NewTabNotice($newTabNotice));
                }
            },
            self::NEW_TAB_NOTICE_PRIORITY
        );

        return new MarkdownConverter($environment);
    }
}
