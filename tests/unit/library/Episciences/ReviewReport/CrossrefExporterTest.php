<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Episciences\ReviewReport\CrossrefExporter;
use Episciences\ReviewReport\ReviewReport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;

require_once __DIR__ . '/../Crossref/CrossrefTestFixtures.php';
require_once __DIR__ . '/ReviewReportFixtures.php';

final class CrossrefExporterTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/../../../../fixtures/crossref/crossref5.3.1.xsd';

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('reports')]
    public function testTheExportFollowsTheCrossrefSchema(array $row): void
    {
        $document = $this->export($row)->document;
        self::assertInstanceOf(DOMDocument::class, $document);

        $previous = libxml_use_internal_errors(true);
        $document->schemaValidate(self::SCHEMA);
        $errors = array_map(static fn($error): string => trim($error->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        self::assertSame([], $errors);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function reports(): iterable
    {
        yield 'complete' => [[]];
        yield 'title only' => [['metadata' => '{"title":"Open Review of \"X\""}']];
        yield 'long names' => [['metadata' => json_encode(['title' => 'T', 'authors' => [
            ['given' => str_repeat('a', 90), 'family' => str_repeat('b', 90), 'role' => 'author'],
        ]])]];
    }

    public function testTheReportIsDeclaredAsAReviewOfThePaper(): void
    {
        $xpath = $this->export();

        self::assertSame('10.12345/jtest.42', $xpath->evaluate('string(//rel:inter_work_relation[@relationship-type="isReviewOf"][@identifier-type="doi"])'));
        self::assertSame('10.12345/jtest.999310.review', $xpath->evaluate('string(//c:peer_review/c:doi_data/c:doi)'));
        self::assertSame('https://jtest.' . DOMAIN . '/999310/review', $xpath->evaluate('string(//c:peer_review/c:doi_data/c:resource)'));
        self::assertSame('aggregate', $xpath->evaluate('string(//c:peer_review/@type)'));
        self::assertSame('pre-publication', $xpath->evaluate('string(//c:peer_review/@stage)'));
        self::assertSame('03/05/2026', $xpath->evaluate('concat(//c:review_date/c:month, "/", //c:review_date/c:day, "/", //c:review_date/c:year)'));
        self::assertSame('Open Review of "Notes on the <Analytical> Engine & more"', $xpath->evaluate('string(//c:peer_review/c:titles/c:title)'));
        self::assertSame('depositor@example.org', $xpath->evaluate('string(//c:email_address)'));
    }

    public function testAReviewerWithoutConsentIsNotNamed(): void
    {
        $xpath = $this->export();

        self::assertSame(3.0, $xpath->evaluate('count(//c:person_name)'));
        self::assertSame('Hopper', $xpath->evaluate('string(//c:person_name[@contributor_role="reviewer"]/c:surname)'));
        self::assertSame('Babbage', $xpath->evaluate('string(//c:person_name[@contributor_role="editor"]/c:surname)'));
        self::assertStringNotContainsString('Secret', (string)$xpath->document->saveXML());
    }

    public function testAReportNotOnlineIsNotExported(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->export(['hal_status' => 'submitted']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function export(array $row = []): DOMXPath
    {
        $exporter = new CrossrefExporter('depositor@example.org', static fn(): DateTimeImmutable => new DateTimeImmutable('2026-04-01 10:00:00'));
        $document = new DOMDocument();
        $document->loadXML($exporter->export(ReviewReport::fromRow(ReviewReportFixtures::row($row)), CrossrefTestFixtures::journal(), CrossrefTestFixtures::DOI));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('c', 'http://www.crossref.org/schema/5.3.1');
        $xpath->registerNamespace('rel', 'http://www.crossref.org/relations.xsd');

        return $xpath;
    }
}
