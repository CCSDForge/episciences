<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\CrossrefXmlInspector;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CrossrefTestFixtures.php';

final class CrossrefXmlInspectorTest extends TestCase
{
    public function testReadsTheArticleDoiAndLandingPageOnly(): void
    {
        $inspection = (new CrossrefXmlInspector())->inspect(CrossrefTestFixtures::depositXml());

        self::assertTrue($inspection->isWellFormed());
        self::assertSame(1, $inspection->articleCount);
        // The journal DOI, the cited DOI and the PDF resource are not article DOIs / landing pages.
        self::assertSame([CrossrefTestFixtures::DOI], $inspection->articleDois);
        self::assertSame([CrossrefTestFixtures::landingPage()], $inspection->articleResources);
    }

    public function testCountsEveryArticle(): void
    {
        $inspection = (new CrossrefXmlInspector())->inspect(
            CrossrefTestFixtures::depositXml(['10.12345/a', '10.12345/b'])
        );

        self::assertSame(2, $inspection->articleCount);
        self::assertSame(['10.12345/a', '10.12345/b'], $inspection->articleDois);
    }

    public function testReportsMalformedXml(): void
    {
        $inspection = (new CrossrefXmlInspector())->inspect('<doi_batch><body>');

        self::assertFalse($inspection->isWellFormed());
        self::assertStringStartsWith('malformed XML', (string) $inspection->error);
    }

    public function testReportsEmptyXml(): void
    {
        self::assertSame('empty XML', (new CrossrefXmlInspector())->inspect('  ')->error);
    }

    public function testDepositHashIgnoresTheDepositDate(): void
    {
        $inspector = new CrossrefXmlInspector();

        self::assertSame(
            $inspector->depositHash(CrossrefTestFixtures::depositXml(timestamp: '20260115100000000')),
            $inspector->depositHash(CrossrefTestFixtures::depositXml(timestamp: '20260116110000000'))
        );
    }

    public function testDepositHashChangesWithTheContent(): void
    {
        $inspector = new CrossrefXmlInspector();

        self::assertNotSame(
            $inspector->depositHash(CrossrefTestFixtures::depositXml()),
            $inspector->depositHash(CrossrefTestFixtures::depositXml(['10.12345/other']))
        );
    }
}
