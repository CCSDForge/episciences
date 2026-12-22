<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\HalDomain;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportMetadata;
use Episciences\ReviewReport\Text;

/**
 * Metadata of a paper read from its HAL record (TEI), as a starting point for those of its review report.
 * Only what the report shares with the paper is read: its DOI, journal, volume, pages and links are left out,
 * as well as the hashed e-mail addresses and the internal author identifiers of HAL.
 */
final class ArticleTeiReader
{
    private const string TEI_NAMESPACE = 'http://www.tei-c.org/ns/1.0';
    private const string RECORD = '//tei:TEI/tei:text/tei:body/tei:listBibl/tei:biblFull[1]';
    private const int MAX_TEXT_LENGTH = 20000;

    private function __construct(private readonly DOMXPath $xpath)
    {
    }

    /**
     * @return ReportMetadata|null null when the TEI has no title or no author
     */
    public static function read(string $tei): ?ReportMetadata
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($tei) !== '' && $document->loadXML($tei, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tei', self::TEI_NAMESPACE);

        return (new self($xpath))->metadata();
    }

    private function metadata(): ?ReportMetadata
    {
        $language = Language::normalize($this->text(self::RECORD . '/tei:profileDesc/tei:langUsage/tei:language/@ident'));
        $titles = $this->translations(self::RECORD . '/tei:titleStmt/tei:title[not(@type)]', $language);
        $authors = $this->authors();

        if ($titles === [] || $authors === []) {
            return null;
        }

        $inLanguage = array_filter($titles, static fn(array $title): bool => $title['language'] === $language);
        $title = $inLanguage === [] ? $titles[0] : reset($inLanguage);

        return new ReportMetadata(
            $title['text'],
            $title['language'],
            $language,
            $authors,
            $this->domains(),
            keywords: $this->translations(self::RECORD . '//tei:keywords[@scheme="author"]/tei:term', $language),
            abstracts: $this->translations(self::RECORD . '/tei:profileDesc/tei:abstract', $language)
        );
    }

    /**
     * @return list<ReportAuthor>
     */
    private function authors(): array
    {
        $authors = [];

        foreach ($this->elements(self::RECORD . '/tei:titleStmt/tei:author[tei:persName]') as $element) {
            $author = ReportAuthor::tryFrom([
                'given' => implode(' ', $this->texts('tei:persName/tei:forename', $element)),
                'family' => $this->text('tei:persName/tei:surname', $element),
                'role' => 'author',
                'orcid' => $this->text('tei:idno[@type="ORCID"]', $element),
                // Both forms may be given: the text one is the public identifier
                'idHal' => $this->text('tei:idno[@type="idhal"][@notation="string"]', $element)
                    ?: $this->text('tei:idno[@type="idhal"]', $element),
                'affiliations' => array_map($this->affiliation(...), $this->texts('tei:affiliation/@ref', $element)),
            ]);

            if ($author !== null) {
                $authors[] = $author;
            }
        }

        return $authors;
    }

    /**
     * @return array{name: string, structureId: string}|null
     */
    private function affiliation(string $reference): ?array
    {
        if (preg_match('/^#struct-(\d+)$/D', $reference, $matches) !== 1) {
            return null;
        }

        return [
            'name' => $this->text(sprintf('//tei:TEI/tei:text/tei:back//tei:org[@xml:id="struct-%s"]/tei:orgName', $matches[1])),
            'structureId' => $matches[1],
        ];
    }

    /**
     * @return list<string>
     */
    private function domains(): array
    {
        $domains = $this->texts(self::RECORD . '//tei:classCode[@scheme="halDomain"]/@n');

        return array_values(array_unique(array_filter($domains, HalDomain::isValid(...))));
    }

    /**
     * @return list<array{language: string, text: string}>
     */
    private function translations(string $expression, string $defaultLanguage): array
    {
        $translations = [];

        foreach ($this->elements($expression) as $element) {
            // Abstracts typed in HAL may hold HTML
            $text = Text::clean(strip_tags(str_replace('<', ' <', $element->textContent)), self::MAX_TEXT_LENGTH);

            if ($text !== '') {
                $translations[] = [
                    'language' => Language::normalize($element->getAttribute('xml:lang'), $defaultLanguage),
                    'text' => $text,
                ];
            }
        }

        return $translations;
    }

    private function text(string $expression, ?DOMElement $context = null): string
    {
        return $this->texts($expression, $context)[0] ?? '';
    }

    /**
     * @return list<string>
     */
    private function texts(string $expression, ?DOMElement $context = null): array
    {
        $nodes = $this->xpath->query($expression, $context);
        $texts = [];

        foreach ($nodes === false ? [] : $nodes as $node) {
            $texts[] = trim((string)$node->nodeValue);
        }

        return $texts;
    }

    /**
     * @return list<DOMElement>
     */
    private function elements(string $expression): array
    {
        $nodes = $this->xpath->query($expression);

        return array_values(array_filter(
            $nodes === false ? [] : iterator_to_array($nodes, false),
            static fn(mixed $node): bool => $node instanceof DOMElement
        ));
    }
}
