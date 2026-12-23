<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use DOMDocument;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;

/**
 * TEI of a metadata update: HAL refuses the references to files that are not sent with it
 */
final class MetadataOnlyTei
{
    private const string TEI_NAMESPACE = 'http://www.tei-c.org/ns/1.0';

    public static function fromTei(string $teiXml): string
    {
        $document = self::load($teiXml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tei', self::TEI_NAMESPACE);

        $nodes = $xpath->query(
            '//tei:biblFull/tei:editionStmt'
            . ' | //tei:biblFull/tei:publicationStmt/tei:availability/tei:licence/tei:ref'
        );

        /** @var list<DOMNode> $removed */
        $removed = $nodes === false ? [] : iterator_to_array($nodes, false);

        foreach ($removed as $node) {
            $node->parentNode?->removeChild($node);
        }

        return (string)$document->saveXML();
    }

    private static function load(string $teiXml): DOMDocument
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($teiXml) !== '' && $document->loadXML($teiXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new InvalidArgumentException('The TEI is not XML');
        }

        return $document;
    }
}
