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

    /** Line break in a <pre> block, with the <br> that may already precede it */
    private const PRE_LINE_BREAK_PATTERN = '~(?:<br\s*/?>[ \t]*)?(?:\r\n|\r|\n)~i';

    /**
     * Escapes a tag value typed by a user (name, email…) so that it is displayed as typed in the sent mail:
     * Episciences_Mail_Sender::send() runs htmlspecialchars_decode() on the HTML body, so the value is escaped twice
     * and entity-encoded markup never turns into live HTML. Not for HTML attributes (quotes are kept).
     */
    public static function escapeForDecodedHtmlBody(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return htmlspecialchars($escaped, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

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
            return self::toOneLine(str_replace(array_keys($tags), $values, $template));
        }

        return Ccsd_Tools::clear_nl(nl2br(str_replace(array_keys($tags), array_map('strval', array_values($tags)), $template)));
    }

    /**
     * Puts an HTML body on one line; the line breaks of a <pre> block become <br> so that they are kept
     */
    public static function toOneLine(string $html): string
    {
        $html = preg_replace_callback(
            self::PRE_PATTERN,
            static fn(array $match): string => $match[1] . self::preformattedLineBreaksToBr($match[2]) . $match[3],
            $html
        ) ?? $html;

        return Ccsd_Tools::clear_nl($html);
    }

    /**
     * Each line break becomes one <br>, also when it already follows a <br> (a value converted by nl2br)
     */
    private static function preformattedLineBreaksToBr(string $text): string
    {
        return preg_replace(self::PRE_LINE_BREAK_PATTERN, '<br />', $text) ?? $text;
    }
}
