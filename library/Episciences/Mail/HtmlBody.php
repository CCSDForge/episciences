<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Ccsd_Tools;

/**
 * HTML body of a mail built from a template.
 *
 * A default template is plain text: its line breaks become <br>. A template customised by a journal, or a message
 * written in the editor, is already HTML (with a line break between its blocks): converting its line breaks would
 * add empty lines and split its lists.
 */
final class HtmlBody
{
    /** Block tags written by the editor; the default templates only hold inline tags (links, emphasis, spans) */
    private const HTML_BLOCK_PATTERN = '~<(?:p|div|br|ul|ol|li|table|h[1-6]|blockquote|pre|hr)[\s/>]~i';

    /** Preformatted block: its line breaks are part of the rendering */
    private const PRE_PATTERN = '~(<pre(?:\s[^>]*)?>)(.*?)(</pre>)~is';

    public static function isHtml(string $text): bool
    {
        return preg_match(self::HTML_BLOCK_PATTERN, $text) === 1;
    }

    /**
     * Line breaks of a plain text become <br>; an HTML text is left as is
     */
    public static function toHtml(string $text): string
    {
        return self::isHtml($text) ? $text : nl2br($text);
    }

    /**
     * Replaces the tags of a template and returns its HTML body, on one line
     * @param array<string, mixed> $tags value of each tag
     */
    public static function render(string $template, array $tags): string
    {
        if (self::isHtml($template)) {
            // only the plain text values (a message, a comment…) get their line breaks
            $values = array_map(static fn($value): string => self::toHtml((string)$value), array_values($tags));
            $html = self::keepPreformattedLineBreaks(str_replace(array_keys($tags), $values, $template));
        } else {
            $html = nl2br(str_replace(array_keys($tags), array_map('strval', array_values($tags)), $template));
        }

        return Ccsd_Tools::clear_nl($html);
    }

    /**
     * The body is put on one line: the line breaks of a <pre> block become <br> so that they are kept
     */
    private static function keepPreformattedLineBreaks(string $html): string
    {
        return preg_replace_callback(
            self::PRE_PATTERN,
            static fn(array $match): string => $match[1] . nl2br($match[2]) . $match[3],
            $html
        ) ?? $html;
    }
}
