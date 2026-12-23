<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/**
 * DOI of a document in its HAL record (TEI)
 */
final class TeiDoi
{
    private const string TEI_NAMESPACE = 'http://www.tei-c.org/ns/1.0';
    private const string BIBLIOGRAPHY = '//tei:TEI/tei:text/tei:body/tei:listBibl/tei:biblFull[1]/tei:sourceDesc/tei:biblStruct';

    /**
     * @return string empty when the record has no DOI
     */
    public static function read(string $tei): string
    {
        $node = self::first(self::load($tei), self::BIBLIOGRAPHY . '/tei:idno[@type="doi"]');

        return trim($node->textContent ?? '');
    }

    /**
     * The same record with a DOI, everything else being kept
     *
     * @throws InvalidArgumentException when the record cannot hold a DOI, or has one already
     */
    public static function add(string $tei, string $doi): string
    {
        $xpath = self::load($tei);
        $publication = self::first($xpath, self::BIBLIOGRAPHY . '/tei:monogr[last()]');

        if ($publication === null || self::read($tei) !== '') {
            throw new InvalidArgumentException('The DOI cannot be added to this HAL record');
        }

        $element = $xpath->document->createElementNS(self::TEI_NAMESPACE, 'idno');
        $element->setAttribute('type', 'doi');
        $element->appendChild($xpath->document->createTextNode($doi));
        $publication->after($element);

        return (string)$xpath->document->saveXML();
    }

    private static function load(string $tei): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $isLoaded = trim($tei) !== '' && $document->loadXML($tei, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$isLoaded) {
            throw new InvalidArgumentException('The HAL record is not XML');
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tei', self::TEI_NAMESPACE);

        return $xpath;
    }

    private static function first(DOMXPath $xpath, string $expression): ?DOMElement
    {
        $nodes = $xpath->query($expression);
        $node = $nodes === false ? null : $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }
}
