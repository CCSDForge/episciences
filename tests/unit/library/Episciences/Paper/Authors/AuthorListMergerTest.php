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
            ['fullname' => 'J Doe', 'given' => 'J', 'family' => 'Doe', 'orcid' => '0000-0002-1825-0097',
                'affiliation' => [['name' => 'Lab A']]],
            ['fullname' => 'P Roe', 'given' => 'P', 'family' => 'Roe', 'orcid' => '0000-0001-5109-3700'],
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

    public function testIdentitiesAreComparedWithoutCaseNorAccents(): void
    {
        $stored = [['family' => 'Lefèvre'], ['family' => 'Moreau']];

        self::assertTrue(AuthorListMerger::haveSameIdentities($stored, [['family' => 'lefevre'], ['family' => 'MOREAU']]));
        self::assertFalse(AuthorListMerger::haveSameIdentities($stored, [['family' => 'Moreau'], ['family' => 'Lefèvre']]));
        self::assertFalse(AuthorListMerger::haveSameIdentities($stored, [['family' => 'Lefèvre']]));
    }

    public function testInitialsReplacedByFullGivenNamesAreTheSameIdentities(): void
    {
        $stored = [['fullname' => 'J.-P. Doe', 'given' => 'J.-P.', 'family' => 'Doe'], ['fullname' => 'Roe', 'family' => 'Roe']];
        $repository = [['fullname' => 'Jean-Pierre Doe', 'given' => 'Jean-Pierre', 'family' => 'Doe'], ['fullname' => 'Paul Roe', 'given' => 'Paul', 'family' => 'Roe']];

        self::assertTrue(AuthorListMerger::haveSameIdentities($stored, $repository));
    }

    public function testSwappedHomonymsAreNotTheSameIdentities(): void
    {
        $stored = [['fullname' => 'Wei Wang', 'given' => 'Wei', 'family' => 'Wang'], ['fullname' => 'Li Wang', 'given' => 'Li', 'family' => 'Wang']];
        $repository = [$stored[1], $stored[0]];

        self::assertFalse(AuthorListMerger::haveSameIdentities($stored, $repository));
    }

    public function testExactOrcidIsNotTakenByAPositionalMatch(): void
    {
        $stored = [
            ['fullname' => 'Anna Smith', 'given' => 'Anna', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0001'],
            ['fullname' => 'Alan Smith', 'given' => 'Alan', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0002'],
        ];
        $repository = [
            ['fullname' => 'A. Smith', 'given' => 'A.', 'family' => 'Smith'],
            ['fullname' => 'A. Smith', 'given' => 'A.', 'family' => 'Smith', 'orcid' => '0000-0001-0000-0001'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts);

        self::assertSame(
            ['0000-0001-0000-0002', '0000-0001-0000-0001'],
            array_map(static fn(array $author): ?string => $author['orcid'] ?? null, $merged)
        );
        self::assertSame([], $conflicts);
    }

    public function testSwappedHomonymsWithoutOrcidInTheRepositoryKeepTheirOwnData(): void
    {
        $stored = [
            ['fullname' => 'Wei Wang', 'given' => 'Wei', 'family' => 'Wang', 'orcid' => '0000-0001-0000-0001',
                'affiliation' => [['name' => 'Lab W']]],
            ['fullname' => 'Li Wang', 'given' => 'Li', 'family' => 'Wang', 'affiliation' => [['name' => 'Lab L']]],
        ];
        $repository = [
            ['fullname' => 'Li Wang', 'given' => 'Li', 'family' => 'Wang'],
            ['fullname' => 'Wei Wang', 'given' => 'Wei', 'family' => 'Wang'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts, $dropped);

        self::assertArrayNotHasKey('orcid', $merged[0]);
        self::assertSame([['name' => 'Lab L']], $merged[0]['affiliation']);
        self::assertSame('0000-0001-0000-0001', $merged[1]['orcid']);
        self::assertSame([['name' => 'Lab W']], $merged[1]['affiliation']);
        self::assertSame([], $dropped);
    }

    public function testHyphenatedAndUnsplitNamesAreRecognised(): void
    {
        $stored = [
            ['fullname' => 'Marie Martin-Durand', 'given' => 'Marie', 'family' => 'Martin-Durand', 'orcid' => '0000-0001-0000-0001'],
            ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => '0000-0001-0000-0002'],
        ];
        $repository = [
            ['fullname' => 'Marie Martin Durand', 'given' => 'Marie', 'family' => 'Martin Durand'],
            ['fullname' => 'Jane Doe', 'given' => null, 'family' => 'Jane Doe'],
        ];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts, $dropped);

        self::assertSame('0000-0001-0000-0001', $merged[0]['orcid']);
        self::assertSame('0000-0001-0000-0002', $merged[1]['orcid']);
        self::assertSame([], $dropped);
        self::assertTrue(AuthorListMerger::haveSameIdentities($stored, $repository));
    }

    public function testStoredDataOfAnAuthorNotFoundIsReported(): void
    {
        $stored = [
            ['fullname' => 'Jan van der Berg', 'given' => 'Jan', 'family' => 'van der Berg', 'orcid' => '0000-0001-0000-0001',
                'affiliation' => [['name' => 'Lab A'], ['name' => 'Lab B']]],
            ['fullname' => 'Bob Durand', 'family' => 'Durand'],
        ];
        $repository = [['fullname' => 'Jan Berg', 'given' => 'Jan', 'family' => 'Berg']];

        $merged = AuthorListMerger::merge($stored, $repository, $conflicts, $dropped);

        self::assertArrayNotHasKey('orcid', $merged[0]);
        self::assertSame(['Jan van der Berg: ORCID 0000-0001-0000-0001, affiliations Lab A; Lab B'], $dropped);
    }

    public function testDifferentSecondGivenNamesAreTwoPersons(): void
    {
        $stored = [['fullname' => 'Marie Claire Martin', 'given' => 'Marie Claire', 'family' => 'Martin', 'orcid' => '0000-0001-0000-0001']];

        $merged = AuthorListMerger::merge($stored, [['fullname' => 'Marie Anne Martin', 'given' => 'Marie Anne', 'family' => 'Martin']], $conflicts, $dropped);
        self::assertArrayNotHasKey('orcid', $merged[0]);
        self::assertSame(['Marie Claire Martin: ORCID 0000-0001-0000-0001'], $dropped);

        $merged = AuthorListMerger::merge($stored, [['fullname' => 'Marie C. Martin', 'given' => 'Marie C.', 'family' => 'Martin']]);
        self::assertSame('0000-0001-0000-0001', $merged[0]['orcid'], 'an initial still matches');
    }

    public function testSwappedNamesakesWithDifferentOrcidAreNotTheSameIdentities(): void
    {
        $first = ['fullname' => 'Alex Lee', 'given' => 'Alex', 'family' => 'Lee', 'orcid' => '0000-0001-0000-0001'];
        $second = ['fullname' => 'Alex Lee', 'given' => 'Alex', 'family' => 'Lee', 'orcid' => '0000-0001-0000-0002'];

        self::assertFalse(AuthorListMerger::haveSameIdentities([$first, $second], [$second, $first]));
        self::assertTrue(AuthorListMerger::haveSameIdentities([$first, $second], [$first, $second]));
    }

    public function testAffiliationWithTheSameRorIsPreferredToAnEarlierOneOfTheSameName(): void
    {
        $stored = ['name' => 'Lab A', 'id' => [['id' => self::ROR, 'id-type' => 'ROR']]];
        $repository = [['fullname' => 'Anna Smith', 'family' => 'Smith', 'affiliation' => [
            ['name' => 'Lab A'],
            ['name' => 'Laboratory A', 'id' => [['id' => self::ROR, 'id-type' => 'ROR']]],
        ]]];

        $merged = AuthorListMerger::merge([['fullname' => 'A Smith', 'family' => 'Smith', 'affiliation' => [$stored]]], $repository);

        self::assertSame($repository[0]['affiliation'], $merged[0]['affiliation'], 'the ROR is not added twice');
    }

    public function testAffiliationsOfTheSameNameWithDifferentRorAreKeptApart(): void
    {
        $first = ['name' => 'Institut X', 'id' => [['id' => self::ROR, 'id-type' => 'ROR']]];
        $second = ['name' => 'Institut X', 'id' => [['id' => 'https://ror.org/00000000', 'id-type' => 'ROR']]];
        $stored = [['fullname' => 'A Smith', 'family' => 'Smith', 'affiliation' => [$first]]];
        $repository = [['fullname' => 'Anna Smith', 'family' => 'Smith', 'affiliation' => [$second]]];

        self::assertSame([$second, $first], AuthorListMerger::merge($stored, $repository)[0]['affiliation']);
    }

    public function testFullNameIsUsedWhenTheFamilyNameIsUnknown(): void
    {
        $stored = [['fullname' => 'ATLAS Collaboration', 'orcid' => '0000-0001-0000-0001']];
        $repository = [['fullname' => 'Atlas collaboration']];

        self::assertSame('0000-0001-0000-0001', AuthorListMerger::merge($stored, $repository)[0]['orcid']);
    }
}
