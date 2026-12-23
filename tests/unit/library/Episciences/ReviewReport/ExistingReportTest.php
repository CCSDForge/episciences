<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\Hal\Sword\AofrValidator;
use Episciences\Hal\Sword\MetadataOnlyTei;
use Episciences\ReviewReport\ExistingReportCheck;
use Episciences\ReviewReport\ExistingReportIssue;
use Episciences\ReviewReport\Hal\ReportRecord;
use Episciences\ReviewReport\Hal\TeiDoi;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\ReviewReport\Hal\ReportTei;

/**
 * Report already in HAL: what is read from its record, and whether it is the report of a paper
 */
final class ExistingReportTest extends TestCase
{
    public function testTheRecordGivesTheReport(): void
    {
        $record = $this->record(ReportTei::xml());
        $metadata = $record->toArray($record->authors());

        self::assertSame('hal-01234567v2', $record->document->toString());
        self::assertSame('Open Review of "Notes on the engine"', $metadata['title']);
        self::assertSame('https://creativecommons.org/licenses/by/4.0/', $metadata['licence']);
        self::assertTrue($metadata['hasFile']);
        self::assertSame(['math'], $metadata['domains']);
        self::assertSame(['Lovelace', 'Hopper'], array_column((array)$metadata['authors'], 'family'));
        self::assertSame(['author', 'author'], array_column((array)$metadata['authors'], 'role'));
    }

    #[DataProvider('dates')]
    public function testAnIncompleteDateIsReplacedByTheOneOfTheRelease(string $produced, string $expected): void
    {
        self::assertSame($expected, $this->record(ReportTei::xml(produced: $produced))->date);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dates(): iterable
    {
        yield 'day' => ['2026-02-15', '2026-02-15'];
        yield 'month' => ['2026-02', '2026-03-02'];
        yield 'year' => ['2026', '2026-03-02'];
    }

    public function testAnotherXmlIsNotARecord(): void
    {
        self::assertNull(ReportRecord::fromTei('<html/>'));
        self::assertNull(ReportRecord::fromTei(''));
    }

    /**
     * @param list<ExistingReportIssue> $issues
     */
    #[DataProvider('documents')]
    public function testADoubtfulDocumentIsReported(string $tei, array $issues): void
    {
        self::assertSame($issues, ExistingReportCheck::issues($this->record($tei), ['Notes sur la machine', 'Notes  on the “Engine”']));
    }

    /**
     * @return iterable<string, array{string, list<ExistingReportIssue>}>
     */
    public static function documents(): iterable
    {
        yield 'report' => [ReportTei::xml(), []];
        yield 'other wording' => [ReportTei::xml('Review of «Notes on the ENGINE»'), []];
        yield 'title in another language' => [ReportTei::xml('Open review of Notes sur la machine'), []];
        yield 'the paper itself' => [ReportTei::xml('Notes on the engine', 'ART'), [ExistingReportIssue::OtherTitle, ExistingReportIssue::OtherType]];
        yield 'report of another paper' => [ReportTei::xml('Open Review of "Another"'), [ExistingReportIssue::OtherTitle]];
        yield 'record without file' => [ReportTei::xml(hasFile: false), [ExistingReportIssue::NoFile]];
    }

    public function testTheDoiIsAddedToAValidRecordAndNothingElseChanges(): void
    {
        $tei = ReportTei::xml();
        $updated = TeiDoi::add($tei, '10.12345/a&b.review');

        self::assertSame('', TeiDoi::read($tei));
        self::assertSame('10.12345/a&b.review', TeiDoi::read($updated));
        self::assertXmlStringEqualsXmlString($tei, str_replace('<idno type="doi">10.12345/a&amp;b.review</idno>', '', $updated));
        self::assertSame([], (new AofrValidator())->validate(MetadataOnlyTei::fromTei($updated)));

        $this->expectException(InvalidArgumentException::class);
        TeiDoi::add($updated, '10.12345/other');
    }

    private function record(string $tei): ReportRecord
    {
        $record = ReportRecord::fromTei($tei);
        self::assertNotNull($record);

        return $record;
    }
}
