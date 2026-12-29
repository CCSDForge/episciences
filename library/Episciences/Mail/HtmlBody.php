<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Ccsd_Tools;
use Episciences_Mail_Tags;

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
     * and entity-encoded markup never turns into live HTML. Quotes are escaped too: a custom template may put the
     * value in an HTML attribute.
     */
    public static function escapeForDecodedHtmlBody(string $value): string
    {
        return self::escapeForEditor(self::escapeForEditor($value));
    }

    /**
     * Escapes a tag value once, for the HTML given to the mail editor of a window: the editor shows it as text
     */
    public static function escapeForEditor(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The text tags (@see Episciences_Mail_Tags::TEXT_TAGS) escaped for the HTML body of a mail
     * (@see escapeForDecodedHtmlBody()); the other tags are left as is
     *
     * @param array<string, mixed> $tags value of each tag
     * @return array<string, mixed>
     */
    public static function escapeTextTagsForDecodedHtmlBody(array $tags): array
    {
        return self::escapeTags($tags, Episciences_Mail_Tags::TEXT_TAGS, self::escapeForDecodedHtmlBody(...));
    }

    /**
     * Escapes an HTML whose text is already escaped once: Episciences_Mail_Sender::send() decodes the HTML body once,
     * so each "&" is escaped again. The markup is kept, the text is never turned into live HTML.
     */
    public static function escapeHtmlForDecodedHtmlBody(string $html): string
    {
        return str_replace('&', '&amp;', $html);
    }

    /**
     * The HTML tags (@see Episciences_Mail_Tags::HTML_TAGS) escaped for the HTML body of a mail
     * (@see escapeHtmlForDecodedHtmlBody()); the other tags are left as is
     *
     * @param array<string, mixed> $tags value of each tag
     * @return array<string, mixed>
     */
    public static function escapeHtmlTagsForDecodedHtmlBody(array $tags): array
    {
        return self::escapeTags($tags, Episciences_Mail_Tags::HTML_TAGS, self::escapeHtmlForDecodedHtmlBody(...));
    }

    /**
     * The text tags (@see Episciences_Mail_Tags::TEXT_TAGS) escaped once, for the text prefilled in the mail editor
     * of a window (@see escapeForEditor()); the other tags are left as is
     *
     * @param array<string, mixed> $tags value of each tag
     * @return array<string, mixed>
     */
    public static function escapeTextTagsForEditor(array $tags): array
    {
        return self::escapeTags($tags, Episciences_Mail_Tags::TEXT_TAGS, self::escapeForEditor(...));
    }

    /**
     * HTML posted by the mail editor of a window, as the raw body of the mail. The editor escapes the text it shows
     * once (&lt;): it is escaped again (@see escapeHtmlForDecodedHtmlBody()) so that the sent mail shows the text as
     * written in the editor.
     */
    public static function fromEditor(string $html): string
    {
        return self::escapeHtmlForDecodedHtmlBody(self::toOneLine($html));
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
     * @param array<string, mixed> $tags
     * @param array<string> $names tags to escape
     * @param \Closure(string): string $escape
     * @return array<string, mixed>
     */
    private static function escapeTags(array $tags, array $names, \Closure $escape): array
    {
        foreach ($names as $name) {
            if (array_key_exists($name, $tags)) {
                $tags[$name] = $escape(self::toText($tags[$name]));
            }
        }

        return $tags;
    }

    private static function toText(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string)$value : '';
    }

    /**
     * Each line break becomes one <br>, also when it already follows a <br> (a value converted by nl2br)
     */
    private static function preformattedLineBreaksToBr(string $text): string
    {
        return preg_replace(self::PRE_LINE_BREAK_PATTERN, '<br />', $text) ?? $text;
    }
}
