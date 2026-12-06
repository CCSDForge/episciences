<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Authors;

use Episciences\Paper\Authors\AuthorListMerger;
use PHPUnit\Framework\TestCase;

/**
 * The author list of the repository wins; the stored ORCID and affiliations are kept for the same authors.
 */
final class AuthorListMergerTest extends TestCase
{
    private const string ROR = 'https://ror.org/02feahw73';

    public function testRepositoryNamesReplaceStoredInitialsAndStoredDataIsKept(): void
    {
        $stored = [
            ['fullname' => 'J Doe', 'given' => 'H', 'family' => 'Doe', 'orcid' => '0000-0002-1825-0097',
                'affiliation' => [['name' => 'Lab A']]],
            ['fullname' => 'P Roe', 'given' => 'B', 'family' => 'Roe', 'orcid' => '0000-0001-5109-3700'],
        ];
        $repository = [
            ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe'],
            ['fullname' => 'Paul Roe', 'given' => 'Paul', 'family' => 'Roe'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository);

        self::assertSame([
            ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => '0000-0002-1825-0097',
                'affiliation' => [['name' => 'Lab A']]],
            ['fullname' => 'Paul Roe', 'given' => 'Paul', 'family' => 'Roe', 'orcid' => '0000-0001-5109-3700'],
        ], $merged);
    }

    public function testStoredOrcidWinsOverAnotherOneGivenByTheRepositoryAtTheSamePosition(): void
    {
        $stored = [['fullname' => 'A Smith', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0001',
            'affiliation' => [['name' => 'Lab A']]]];
        $repository = [['fullname' => 'Anna Smith', 'family' => 'Smith', 'orcid' => 'https://orcid.org/0000-0001-0000-0002']];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts);

        self::assertSame(
            [['fullname' => 'Anna Smith', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0001', 'affiliation' => [['name' => 'Lab A']]]],
            $merged
        );
        self::assertSame(['Anna Smith: stored ORCID 0000-0001-0000-0001 kept, the repository gives 0000-0001-0000-0002'], $conflicts);
    }

    public function testDifferentOrcidAtAnotherPositionAreTwoPersons(): void
    {
        $stored = [
            ['fullname' => 'Bob Durand', 'family' => 'Durand'],
            ['fullname' => 'A Smith', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0001'],
        ];
        $repository = [
            ['fullname' => 'Anna Smith', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0002'],
            ['fullname' => 'Bob Durand', 'family' => 'Durand'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts);

        self::assertSame('0000-0001-0000-0002', $merged[0]['orcid']);
        self::assertSame([], $conflicts);
    }

    public function testSameOrcidWrittenDifferentlyIsNoConflict(): void
    {
        $stored = [['fullname' => 'A Smith', 'family' => 'Smith', 'orcid' => '0000-0001-0000-000X']];
        $repository = [['fullname' => 'Anna Smith', 'family' => 'Smith', 'orcid' => 'https://orcid.org/0000-0001-0000-000x']];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts);

        self::assertSame('0000-0001-0000-000X', $merged[0]['orcid']);
        self::assertSame([], $conflicts);
    }

    public function testMovedAuthorKeepsItsOrcidAndRemovedAuthorIsDropped(): void
    {
        $stored = [
            ['fullname' => 'Ann Martin', 'family' => 'Martin', 'orcid' => '0000-0001-0000-0001'],
            ['fullname' => 'Bob Durand', 'family' => 'Durand', 'orcid' => '0000-0001-0000-0002'],
            ['fullname' => 'Carl Petit', 'family' => 'Petit', 'orcid' => '0000-0001-0000-0003'],
        ];
        $repository = [
            ['fullname' => 'Dora New', 'family' => 'New'],
            ['fullname' => 'Carl Petit', 'family' => 'Petit'],
            ['fullname' => 'Ann Martin', 'family' => 'Martin'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository);

        self::assertSame(
            [null, '0000-0001-0000-0003', '0000-0001-0000-0001'],
            array_map(static fn(array $author): ?string => $author['orcid'] ?? null, $merged)
        );
        self::assertSame('Dora New, Carl Petit, Ann Martin', AuthorListMerger::describe($merged));
    }

    public function testHomonymsAreTakenInOrderAndAStoredAuthorIsUsedOnce(): void
    {
        $stored = [
            ['fullname' => 'J Wang', 'family' => 'Wang', 'orcid' => '0000-0001-0000-0001'],
            ['fullname' => 'L Wang', 'family' => 'Wang', 'orcid' => '0000-0001-0000-0002'],
        ];
        $repository = [
            ['fullname' => 'Jun Wang', 'family' => 'Wang'],
            ['fullname' => 'Li Wang', 'family' => 'Wang'],
            ['fullname' => 'Mei Wang', 'family' => 'Wang'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository);

        self::assertSame(
            ['0000-0001-0000-0001', '0000-0001-0000-0002', null],
            array_map(static fn(array $author): ?string => $author['orcid'] ?? null, $merged)
        );
    }

    public function testAuthorFoundByOrcidEvenWhenItsNameChanged(): void
    {
        $stored = [['fullname' => 'M Dupont', 'family' => 'Dupont', 'orcid' => '0000-0001-0000-0001',
            'affiliation' => [['name' => 'Lab A']]]];
        $repository = [['fullname' => 'Marie Martin', 'family' => 'Martin', 'orcid' => '0000-0001-0000-0001']];

        $merged = AuthorListMerger::merge($stored, $repository);

        self::assertSame([['name' => 'Lab A']], $merged[0]['affiliation']);
    }

    public function testStoredAffiliationsAreAddedWithoutDuplicateAndTheirRorIsKept(): void
    {
        $withRor = ['name' => 'CNRS', 'id' => [['id' => self::ROR, 'id-type' => 'ROR']]];
        $stored = [['fullname' => 'A Smith', 'family' => 'Smith', 'affiliation' => [$withRor, ['name' => 'Manual Lab']]]];
        $repository = [['fullname' => 'Anna Smith', 'family' => 'Smith', 'affiliation' => [['name' => 'cnrs'], ['name' => 'Other Lab']]]];

        $merged = AuthorListMerger::merge($stored, $repository);

        self::assertSame([$withRor, ['name' => 'Other Lab'], ['name' => 'Manual Lab']], $merged[0]['affiliation']);
    }

    public function testFamilyNamesAreComparedWithoutCaseNorAccents(): void
    {
        $stored = [['family' => 'Lefèvre'], ['family' => 'Moreau']];

        self::assertTrue(AuthorListMerger::haveSameFamilyNames($stored, [['family' => 'lefevre'], ['family' => 'MOREAU']]));
        self::assertFalse(AuthorListMerger::haveSameFamilyNames($stored, [['family' => 'Moreau'], ['family' => 'Lefèvre']]));
        self::assertFalse(AuthorListMerger::haveSameFamilyNames($stored, [['family' => 'Lefèvre']]));
    }

    public function testFullNameIsUsedWhenTheFamilyNameIsUnknown(): void
    {
        $stored = [['fullname' => 'ATLAS Collaboration', 'orcid' => '0000-0001-0000-0001']];
        $repository = [['fullname' => 'Atlas collaboration']];

        self::assertSame('0000-0001-0000-0001', AuthorListMerger::merge($stored, $repository)[0]['orcid']);
    }
}
