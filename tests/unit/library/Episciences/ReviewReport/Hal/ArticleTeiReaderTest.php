<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport\Hal;

use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\AuthorRole;
use Episciences\ReviewReport\Hal\ArticleTeiReader;
use Episciences\ReviewReport\ReportMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArticleTeiReaderTest extends TestCase
{
    public function testTheAuthorsKeepTheirIdentifiersAndStructures(): void
    {
        [$ada, $charles] = $this->read()->authors;

        self::assertSame('Ada K Lovelace', $ada->fullName());
        self::assertSame(AuthorRole::Author, $ada->role);
        self::assertSame('0000-0002-1825-0097', $ada->orcid);
        self::assertSame('ada-lovelace', $ada->idHal);
        self::assertEquals(
            [Affiliation::structure(1001, 'Analytical Society'), Affiliation::structure(1002, '')],
            $ada->affiliations
        );
        self::assertSame('Charles Babbage', $charles->fullName());
        self::assertSame([], $charles->affiliations);
    }

    public function testTheTextsAreReadInTheLanguageOfThePaper(): void
    {
        $metadata = $this->read();

        self::assertSame('Open Review of "Notes on the Analytical Engine"', $metadata->title());
        self::assertSame('en', $metadata->language);
        self::assertSame(['spi.meca', 'math'], $metadata->domains);
        self::assertSame(['engine', 'machine'], array_column($metadata->keywords, 'text'));
        self::assertSame([['language' => 'en', 'text' => 'The engine weaves algebraic patterns.']], $metadata->abstracts);
    }

    #[DataProvider('unusableRecords')]
    public function testAnUnusableRecordGivesNothing(string $tei): void
    {
        self::assertNull(ArticleTeiReader::read($tei));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableRecords(): iterable
    {
        yield 'empty' => [''];
        yield 'not XML' => ['<TEI'];
        yield 'no record' => ['<TEI xmlns="http://www.tei-c.org/ns/1.0"/>'];
    }

    private function read(): ReportMetadata
    {
        $metadata = ArticleTeiReader::read(ArticleTei::xml());
        self::assertInstanceOf(ReportMetadata::class, $metadata);

        return $metadata;
    }
}
