<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

use DOMDocument;
use DOMElement;
use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportMetadata;

/**
 * TEI (AOfr) of a review report for HAL: another publication, tied to the reviewed paper by a "Reviews" relation.
 * It never mentions the DOI reserved for the report: HAL checks the DOIs, and this one does not exist yet.
 */
final class TeiBuilder
{
    private const string TEI_NAMESPACE = 'http://www.tei-c.org/ns/1.0';
    private const string FILE_ID = 'file-1';

    private DOMDocument $document;

    /** @var array<string, array{id: string, affiliation: Affiliation}> organizations unknown to AuréHAL */
    private array $localStructures = [];

    private function __construct()
    {
        $this->document = new DOMDocument('1.0', 'UTF-8');
        $this->document->formatOutput = true;
    }

    /**
     * @param string $paperDoi DOI of the reviewed paper
     * @param string $reportDate Y-m-d
     * @param string $fileName name of the PDF in the archive sent to HAL
     */
    public static function build(ReportMetadata $metadata, string $paperDoi, string $reportDate, string $fileName): string
    {
        return (new self())->buildDocument($metadata, $paperDoi, $reportDate, $fileName);
    }

    private function buildDocument(ReportMetadata $metadata, string $paperDoi, string $reportDate, string $fileName): string
    {
        $tei = $this->document->createElementNS(self::TEI_NAMESPACE, 'TEI');
        $this->document->appendChild($tei);
        $text = $this->add($tei, 'text');
        $record = $this->add($this->add($this->add($text, 'body'), 'listBibl'), 'biblFull');

        $titles = $this->add($record, 'titleStmt');
        $this->addTitleAndAuthors($titles, $metadata);

        $edition = $this->add($this->add($record, 'editionStmt'), 'edition');
        $this->add($edition, 'ref', '', [
            'type' => 'file', 'subtype' => 'author', 'n' => '1', 'target' => $fileName, 'id' => self::FILE_ID,
        ]);

        $availability = $this->add($this->add($record, 'publicationStmt'), 'availability');
        $licence = $this->add($availability, 'licence', '', ['target' => $metadata->licence->value]);
        $this->add($licence, 'ref', '', ['corresp' => '#' . self::FILE_ID]);

        $notes = $this->add($record, 'notesStmt');
        $this->add($notes, 'note', $metadata->title(), ['type' => 'description']);
        $this->add($notes, 'note', 'No', ['type' => 'popular', 'n' => '0']);

        $source = $this->add($this->add($record, 'sourceDesc'), 'biblStruct');
        $this->addTitleAndAuthors($this->add($source, 'analytic'), $metadata);
        $imprint = $this->add($this->add($source, 'monogr'), 'imprint');
        $this->add($imprint, 'date', $reportDate, ['type' => 'datePub']);
        $this->add($source, 'relatedItem', '', ['type' => 'Reviews', 'target' => 'https://doi.org/' . $paperDoi]);

        $this->addProfile($record, $metadata);
        $this->addLocalStructures($text);

        return (string)$this->document->saveXML();
    }

    private function addTitleAndAuthors(DOMElement $parent, ReportMetadata $metadata): void
    {
        $this->add($parent, 'title', $metadata->title(), ['xml:lang' => $metadata->paperTitleLanguage]);

        foreach ($metadata->authors as $index => $author) {
            $this->addAuthor($parent, $author, $index === 0);
        }
    }

    /**
     * @param bool $isCorresponding HAL needs a corresponding author, otherwise it reports a missing contributor
     */
    private function addAuthor(DOMElement $parent, ReportAuthor $author, bool $isCorresponding): void
    {
        $element = $this->add($parent, 'author', '', ['role' => $isCorresponding ? 'crp' : 'aut']);
        $name = $this->add($element, 'persName');
        $this->add($name, 'forename', $author->given, ['type' => 'first']);
        $this->add($name, 'surname', $author->family);

        if ($author->idHal !== null) {
            $this->add($element, 'idno', $author->idHal, [
                'type' => 'idhal',
                'notation' => ctype_digit($author->idHal) ? 'numeric' : 'string',
            ]);
        }

        if ($author->orcid !== null) {
            // HAL refuses the lowercase type
            $this->add($element, 'idno', 'https://orcid.org/' . $author->orcid, ['type' => 'ORCID']);
        }

        foreach ($author->affiliations as $affiliation) {
            $this->add($element, 'affiliation', '', ['ref' => '#' . $this->structureId($affiliation)]);
        }
    }

    private function structureId(Affiliation $affiliation): string
    {
        if ($affiliation->structureId !== null) {
            return 'struct-' . $affiliation->structureId;
        }

        $key = $affiliation->ror ?? mb_strtolower($affiliation->name);
        $this->localStructures[$key] ??= [
            'id' => 'localStruct-' . (count($this->localStructures) + 1),
            'affiliation' => $affiliation,
        ];

        return $this->localStructures[$key]['id'];
    }

    private function addProfile(DOMElement $record, ReportMetadata $metadata): void
    {
        $profile = $this->add($record, 'profileDesc');
        $this->add($this->add($profile, 'langUsage'), 'language', '', ['ident' => $metadata->language]);
        $classification = $this->add($profile, 'textClass');

        if ($metadata->keywords !== []) {
            $keywords = $this->add($classification, 'keywords', '', ['scheme' => 'author']);

            foreach ($metadata->keywords as $keyword) {
                $this->add($keywords, 'term', $keyword['text'], ['xml:lang' => $keyword['language']]);
            }
        }

        foreach ($metadata->domains as $domain) {
            $this->add($classification, 'classCode', '', ['scheme' => 'halDomain', 'n' => $domain]);
        }

        $this->add($classification, 'classCode', '', ['scheme' => 'halTypology', 'n' => 'OTHER']);

        foreach ($metadata->abstracts as $abstract) {
            $this->add($this->add($profile, 'abstract', '', ['xml:lang' => $abstract['language']]), 'p', $abstract['text']);
        }
    }

    private function addLocalStructures(DOMElement $text): void
    {
        if ($this->localStructures === []) {
            return;
        }

        $list = $this->add($this->add($text, 'back'), 'listOrg', '', ['type' => 'structures']);

        foreach ($this->localStructures as $structure) {
            $organization = $this->add($list, 'org', '', ['type' => 'institution', 'xml:id' => $structure['id']]);

            if ($structure['affiliation']->ror !== null) {
                $this->add($organization, 'idno', $structure['affiliation']->ror, ['type' => 'ROR']);
            }

            $this->add($organization, 'orgName', $structure['affiliation']->name);
        }
    }

    /**
     * @param array<string, string> $attributes
     */
    private function add(DOMElement $parent, string $name, string $text = '', array $attributes = []): DOMElement
    {
        $element = $this->document->createElementNS(self::TEI_NAMESPACE, $name);
        $parent->appendChild($element);

        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }

        if ($text !== '') {
            $element->appendChild($this->document->createTextNode($text));
        }

        return $element;
    }
}
