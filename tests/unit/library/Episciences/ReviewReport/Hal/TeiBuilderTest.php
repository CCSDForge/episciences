<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport\Hal;

use DOMDocument;
use DOMXPath;
use Episciences\Hal\Sword\AofrValidator;
use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\AuthorRole;
use Episciences\ReviewReport\Hal\ArticleTeiReader;
use Episciences\ReviewReport\Hal\TeiBuilder;
use Episciences\ReviewReport\Licence;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TeiBuilderTest extends TestCase
{
    #[DataProvider('reports')]
    public function testTheTeiFollowsTheSchemaOfHal(ReportMetadata $metadata): void
    {
        self::assertSame([], (new AofrValidator())->validate($this->build($metadata)));
    }

    /**
     * @return iterable<string, array{ReportMetadata}>
     */
    public static function reports(): iterable
    {
        yield 'HAL article' => [self::halMetadata()];
        yield 'arXiv article, organizations with a ROR' => [self::otherMetadata()];
        yield 'Zenodo article, names only' => [
            new ReportMetadata('A title', 'en', 'en', [new ReportAuthor('', 'Lovelace')], ['math'], Licence::ByNc),
        ];
    }

    public function testTheReportIsAnotherPublicationTiedToTheArticle(): void
    {
        $xpath = $this->xpath(self::halMetadata());
        $record = '//tei:biblFull';

        self::assertSame('OTHER', $xpath->evaluate("string($record//tei:classCode[@scheme='halTypology']/@n)"));
        self::assertSame(
            'Open Review of "Notes on the Analytical Engine"',
            $xpath->evaluate("string($record/tei:titleStmt/tei:title)")
        );
        self::assertSame(
            'https://doi.org/' . ArticleTei::PAPER_DOI,
            $xpath->evaluate("string($record//tei:relatedItem[@type='Reviews']/@target)")
        );
        self::assertSame('2026-03-04', $xpath->evaluate("string($record//tei:imprint/tei:date[@type='datePub'])"));
        self::assertSame(Licence::By->value, $xpath->evaluate("string($record//tei:licence/@target)"));
        self::assertSame('review-1.pdf', $xpath->evaluate("string($record//tei:edition/tei:ref[@type='file']/@target)"));
    }

    public function testNothingOfTheArticlePublicationIsCopied(): void
    {
        $tei = $this->build(self::halMetadata());

        foreach (['Journal of Tests', 'halJournalId', 'Volume 9', '100-120', 'publisher.example.org', 'md5', 'halauthorid', 'type="doi"', '.review'] as $text) {
            self::assertStringNotContainsString($text, $tei);
        }
    }

    public function testTheFirstAuthorIsTheCorrespondingOneInBothLists(): void
    {
        $xpath = $this->xpath(self::halMetadata());

        foreach (['titleStmt', 'sourceDesc//tei:analytic'] as $list) {
            self::assertSame('Lovelace', $xpath->evaluate("string(//tei:$list/tei:author[@role='crp']/tei:persName/tei:surname)"));
            self::assertSame(1.0, $xpath->evaluate("count(//tei:$list/tei:author[@role='aut'])"));
        }
    }

    public function testAnOrganizationIsDescribedOnceWithItsRor(): void
    {
        $xpath = $this->xpath(self::otherMetadata());

        self::assertSame(2.0, $xpath->evaluate('count(//tei:listOrg/tei:org)'));
        self::assertSame('https://ror.org/02feahw73', $xpath->evaluate("string(//tei:org[@xml:id='localStruct-1']/tei:idno[@type='ROR'])"));
        self::assertSame(2.0, $xpath->evaluate("count(//tei:titleStmt//tei:affiliation[@ref='#localStruct-1'])"));
        self::assertSame(1.0, $xpath->evaluate("count(//tei:titleStmt//tei:affiliation[@ref='#struct-1001'])"));
    }

    private static function halMetadata(): ReportMetadata
    {
        $metadata = ArticleTeiReader::read(ArticleTei::xml());
        self::assertInstanceOf(ReportMetadata::class, $metadata);

        return $metadata;
    }

    private static function otherMetadata(): ReportMetadata
    {
        $ror = Affiliation::organization('National Centre & Co', 'https://ror.org/02feahw73');

        return new ReportMetadata(
            'On <computable> numbers & "engines"',
            'en',
            'fr',
            [
                new ReportAuthor('Ada', 'Lovelace', orcid: '0000-0002-1825-0097', affiliations: [$ror, Affiliation::organization('Analytical Society')]),
                new ReportAuthor('Grace', 'Hopper', AuthorRole::Reviewer, idHal: '1234', affiliations: [$ror, Affiliation::structure(1001, 'Lab')]),
            ],
            ['math.math-co'],
            abstracts: [['language' => 'en', 'text' => 'An abstract']]
        );
    }

    private function build(ReportMetadata $metadata): string
    {
        return TeiBuilder::build($metadata, ArticleTei::PAPER_DOI, '2026-03-04', 'review-1.pdf');
    }

    private function xpath(ReportMetadata $metadata): DOMXPath
    {
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($this->build($metadata)));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('tei', 'http://www.tei-c.org/ns/1.0');

        return $xpath;
    }
}
