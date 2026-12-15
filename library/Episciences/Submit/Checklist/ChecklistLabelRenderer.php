<?php

declare(strict_types=1);

namespace Episciences\Submit\Checklist;

use Episciences_HTMLPurifier;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Exception\CommonMarkException;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\InlinesOnly\InlinesOnlyExtension;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * Texts of the checklist statements are a small Markdown subset: **bold**, *italic* (or _italic_)
 * and [links](https://...). They are stored as typed (JSON of REVIEW_SETTING); this class turns
 * them into HTML for the authors' form and the settings page.
 *
 * - Inline syntax only (InlinesOnlyExtension): no paragraph, heading, list or quote, so the HTML
 *   fits in a <label> and "1. I agree" stays text.
 * - Raw HTML typed by the manager is escaped (shown as typed), unsafe links lose their URL.
 * - Images and links whose URL is not an absolute http(s) URL ("javascript:", "/page", "mailto:")
 *   are replaced by their text.
 * - Then an allow-list keeps <strong>, <em> and <a href> with an http(s) URL only (code and
 *   anything else are dropped, their text kept); links open in a new tab
 *   (rel="noreferrer noopener"), so the author does not leave the submission form.
 */
final class ChecklistLabelRenderer
{
    public const ALLOWED_SCHEMES = ['http', 'https'];

    private const COMMONMARK_CONFIG = [
        'html_input' => 'escape',
        'allow_unsafe_links' => false,
        'max_nesting_level' => 5,
    ];

    private const PURIFIER_CONFIG = [
        'HTML.Allowed' => 'strong,em,a[href]',
        'URI.AllowedSchemes' => ['http' => true, 'https' => true],
        'HTML.TargetBlank' => true,
        'HTML.TargetNoopener' => true,
        'HTML.TargetNoreferrer' => true,
        'AutoFormat.RemoveEmpty' => true,
    ];

    private ?MarkdownParser $parser = null;
    private ?HtmlRenderer $renderer = null;
    private ?Episciences_HTMLPurifier $purifier = null;

    /**
     * Safe HTML of a statement, to be output without escaping.
     */
    public function toHtml(string $markdown): string
    {
        $document = $this->parse($markdown);
        if ($document === null) {
            return htmlspecialchars($markdown, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        self::unwrapUnsupported($document);
        $html = (string)$this->renderer()->renderDocument($document);

        return trim($this->purifier()->purify($html));
    }

    /**
     * Text of a statement without its marks ("**AI policy**" => "AI policy"), not escaped.
     */
    public function toText(string $markdown): string
    {
        return html_entity_decode(strip_tags($this->toHtml($markdown)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * URLs of the links that are not absolute http(s) URLs (e.g. "javascript:...", "/page",
     * "mailto:..."): they would not be rendered as links.
     *
     * @return list<string>
     */
    public function invalidLinks(string $markdown): array
    {
        $document = $this->parse($markdown);
        if ($document === null) {
            return [];
        }

        $invalid = [];
        foreach ($document->iterator() as $node) {
            if ($node instanceof Link && !self::isAllowedUrl($node->getUrl())) {
                $invalid[] = $node->getUrl();
            }
        }

        return $invalid;
    }

    public static function isAllowedUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($scheme)
            && in_array(strtolower($scheme), self::ALLOWED_SCHEMES, true)
            && is_string($host)
            && $host !== '';
    }

    /**
     * Images and links not rendered as such keep their text (alt text, link text) in place.
     */
    private static function unwrapUnsupported(Document $document): void
    {
        $unsupported = [];
        foreach ($document->iterator() as $node) {
            if ($node instanceof Image || ($node instanceof Link && !self::isAllowedUrl($node->getUrl()))) {
                $unsupported[] = $node;
            }
        }

        // Collected first: the tree is not changed while it is walked
        foreach ($unsupported as $node) {
            foreach ($node->children() as $child) {
                $node->insertBefore($child);
            }
            $node->detach();
        }
    }

    private function parse(string $markdown): ?Document
    {
        try {
            return $this->parser()->parse($markdown);
        } catch (CommonMarkException) {
            return null;
        }
    }

    private function parser(): MarkdownParser
    {
        if ($this->parser === null) {
            $environment = new Environment(self::COMMONMARK_CONFIG);
            $environment->addExtension(new InlinesOnlyExtension());
            $this->parser = new MarkdownParser($environment);
            $this->renderer = new HtmlRenderer($environment);
        }

        return $this->parser;
    }

    private function renderer(): HtmlRenderer
    {
        $this->parser();
        /** @var HtmlRenderer set by parser() */
        return $this->renderer;
    }

    private function purifier(): Episciences_HTMLPurifier
    {
        return $this->purifier ??= new Episciences_HTMLPurifier(self::PURIFIER_CONFIG);
    }
}
