<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use DOMDocument;
use DOMXPath;

/**
 * Reads the parts of a Crossref deposit XML that the deposit rules check: the
 * journal articles, their DOI and their landing page. Elements are matched by
 * local name so that a change of Crossref schema version does not break the checks.
 */
final class CrossrefXmlInspector
{
    private const string ARTICLE_PATH = '/*[local-name()="doi_batch"]/*[local-name()="body"]'
        . '/*[local-name()="journal"]/*[local-name()="journal_article"]';

    public function inspect(string $xml): CrossrefXmlInspection
    {
        if (trim($xml) === '') {
            return new CrossrefXmlInspection('empty XML');
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch an external resource while parsing.
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $errors !== []) {
            $message = $errors !== [] ? trim($errors[0]->message) : 'unparsable XML';
            return new CrossrefXmlInspection('malformed XML: ' . $message);
        }

        $xpath = new DOMXPath($document);
        $articles = $xpath->query(self::ARTICLE_PATH);
        $dois = $xpath->query(self::ARTICLE_PATH . '/*[local-name()="doi_data"]/*[local-name()="doi"]');
        $resources = $xpath->query(self::ARTICLE_PATH . '/*[local-name()="doi_data"]/*[local-name()="resource"]');

        return new CrossrefXmlInspection(
            null,
            $articles === false ? 0 : $articles->length,
            $this->texts($dois),
            $this->texts($resources),
        );
    }

    /**
     * Hash of the deposit content, independent of the deposit date: <timestamp> and
     * <doi_batch_id> change on every generation and are left out.
     */
    public function depositHash(string $xml): string
    {
        $stable = preg_replace(
            ['~<timestamp>[^<]*</timestamp>~', '~<doi_batch_id>[^<]*</doi_batch_id>~'],
            '',
            $xml
        );

        return hash('sha256', $stable ?? $xml);
    }

    /**
     * @param \DOMNodeList<\DOMNode>|false $nodes
     * @return list<string>
     */
    private function texts(\DOMNodeList|false $nodes): array
    {
        if ($nodes === false) {
            return [];
        }

        $texts = [];
        foreach ($nodes as $node) {
            $texts[] = trim((string) $node->textContent);
        }

        return $texts;
    }
}
