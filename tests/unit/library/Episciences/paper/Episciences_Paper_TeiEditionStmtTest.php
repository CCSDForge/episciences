<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Paper;
use Episciences_Paper_Tei;
use Episciences_Review;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Edition statement in TEI export omits the contributor personal email address.
 */
final class Episciences_Paper_TeiEditionStmtTest extends TestCase
{
    private function buildTei(Episciences_User $submitter): StubbedEditionStmtTei
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getSubmission_date')->willReturn('2026-01-10 09:00:00');
        $paper->method('getPublication_date')->willReturn('2026-02-15 12:00:00');
        $paper->method('getPaperid')->willReturn(123);

        $review = $this->createMock(Episciences_Review::class);
        $review->method('getUrl')->willReturn('https://journal.example.org');

        $tei = new StubbedEditionStmtTei($submitter);

        $paperProp = new ReflectionProperty(Episciences_Paper_Tei::class, '_paper');
        $paperProp->setValue($tei, $paper);
        $reviewProp = new ReflectionProperty(Episciences_Paper_Tei::class, '_review');
        $reviewProp->setValue($tei, $review);

        return $tei;
    }

    private function fixtureSubmitter(): Episciences_User
    {
        return new Episciences_User([
            'UID' => 42,
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
            'EMAIL' => 'ada.lovelace@example.org',
        ]);
    }

    public function testEditionStmtOmitsSubmitterEmail(): void
    {
        $xml = new DOMDocument('1.0', 'utf-8');
        $editionStmt = $this->buildTei($this->fixtureSubmitter())->editionStmt($xml);
        $xml->appendChild($editionStmt);

        self::assertSame(0, $editionStmt->getElementsByTagName('email')->length);
        self::assertStringNotContainsString('ada.lovelace@example.org', (string)$xml->saveXML());
    }

    public function testEditionStmtIncludesDatesFileLinkAndContributorName(): void
    {
        $xml = new DOMDocument('1.0', 'utf-8');
        $editionStmt = $this->buildTei($this->fixtureSubmitter())->editionStmt($xml);
        $xml->appendChild($editionStmt);

        $xpath = new DOMXPath($xml);
        self::assertSame('2026-01-10 09:00:00', $xpath->evaluate('string(/editionStmt/edition/date[@type="whenSubmitted"])'));
        self::assertSame('2026-02-15 12:00:00', $xpath->evaluate('string(/editionStmt/edition/date[@type="whenProduced"])'));
        self::assertSame('https://journal.example.org/123/pdf', $xpath->evaluate('string(/editionStmt/edition/ref[@type="file"]/@target)'));
        self::assertSame('contributor', $xpath->evaluate('string(/editionStmt/respStmt/resp)'));
        self::assertSame('42', $xpath->evaluate('string(/editionStmt/respStmt/name/@key)'));
        self::assertSame('Ada', $xpath->evaluate('string(/editionStmt/respStmt/name/persName/forename)'));
        self::assertSame('Lovelace', $xpath->evaluate('string(/editionStmt/respStmt/name/persName/surname)'));
    }

    public function testEditionStmtHasNoContributorWithoutName(): void
    {
        $xml = new DOMDocument('1.0', 'utf-8');
        $editionStmt = $this->buildTei(new Episciences_User())->editionStmt($xml);

        self::assertSame(1, $editionStmt->getElementsByTagName('edition')->length);
        self::assertSame(0, $editionStmt->getElementsByTagName('respStmt')->length);
    }
}

final class StubbedEditionStmtTei extends Episciences_Paper_Tei
{
    public function __construct(private readonly Episciences_User $stubSubmitter)
    {
    }

    #[\Override]
    public function getSubmitter(): Episciences_User
    {
        return $this->stubSubmitter;
    }

    public function editionStmt(DOMDocument $xml): DOMElement
    {
        return $this->generateXmlTextEditionStmt($xml);
    }
}
