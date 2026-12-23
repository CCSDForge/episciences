<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\AuthorRole;
use Episciences\ReviewReport\ReportAuthor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportAuthorTest extends TestCase
{
    public function testAnAuthorIsReadBackFromItsStoredForm(): void
    {
        $author = new ReportAuthor('Ada', 'Lovelace', AuthorRole::Editor, '0000-0002-1825-0097', 'ada-lovelace', [
            Affiliation::structure(12, 'Lab'),
            Affiliation::organization('Society', 'https://ror.org/02feahw73'),
        ]);

        self::assertEquals($author, ReportAuthor::tryFrom($author->toArray()));
    }

    public function testUntrustedIdentifiersAreDropped(): void
    {
        $author = ReportAuthor::tryFrom([
            'given' => " Ada\x01 ",
            'family' => "Love\n lace",
            'role' => 'author',
            'orcid' => '0000-0002',
            'idHal' => 'a b"',
            'affiliations' => [['name' => ''], 'text', ['name' => 'Society', 'ror' => 'javascript:x', 'structureId' => '-3']],
        ]);

        self::assertEquals(new ReportAuthor('Ada', 'Love lace', affiliations: [Affiliation::organization('Society')]), $author);
    }

    #[DataProvider('notPersons')]
    public function testAnythingElseIsNotAnAuthor(mixed $value): void
    {
        self::assertNull(ReportAuthor::tryFrom($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notPersons(): iterable
    {
        yield 'text' => ['Ada'];
        yield 'no family name' => [['given' => 'Ada', 'role' => 'author']];
        yield 'name as an array' => [['family' => ['x'], 'role' => 'author']];
        yield 'unknown role' => [['family' => 'Lovelace', 'role' => 'admin']];
        yield 'no role' => [['family' => 'Lovelace']];
        yield 'invalid encoding' => [['family' => "\xff", 'role' => 'author']];
    }
}
