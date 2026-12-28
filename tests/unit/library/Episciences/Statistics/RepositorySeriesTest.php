<?php

declare(strict_types=1);

namespace unit\library\Episciences\Statistics;

use Episciences\Statistics\RepositorySeries;
use PHPUnit\Framework\TestCase;

final class RepositorySeriesTest extends TestCase
{
    private const string OTHERS = 'Others (%s repositories)';

    /**
     * @param array<int, list<int>> $dataById
     * @return list<array{id: int, label: string, data: list<int>}>
     */
    private static function series(array $dataById): array
    {
        $series = [];

        foreach ($dataById as $id => $data) {
            $series[] = ['id' => $id, 'label' => 'repo' . $id, 'data' => $data];
        }

        return $series;
    }

    /**
     * @param list<array{id: int, label: string, data: list<int>}> $series
     * @return array<string, string> label => key
     */
    private static function keys(array $series): array
    {
        return array_column(RepositorySeries::fold($series, self::OTHERS), 'key', 'label');
    }

    public function testReservedRepositoriesKeepTheirColourInEveryJournal(): void
    {
        self::assertSame(
            ['repo1' => 'repository1', 'repo2' => 'repository2', 'repo4' => 'repository3'],
            self::keys(self::series([1 => [1], 2 => [50], 4 => [9]]))
        );
        // without HAL nor arXiv, Zenodo does not take their colour
        self::assertSame(['repo4' => 'repository3', 'repo9' => 'repository6'], self::keys(self::series([4 => [9], 9 => [80]])));
    }

    public function testManyRepositories_TheSmallestOnesAreAddedUp(): void
    {
        $series = self::series([
            1 => [1, 0], 2 => [2, 2], 4 => [3, 3], 9 => [1, 1], 20 => [90, 1], 12 => [80, 1],
            13 => [70, 1], 14 => [60, 1], 15 => [2, 5], 16 => [0, 4], 17 => [50, 1], 18 => [40, 1], 19 => [30, 1],
        ]);
        $datasets = RepositorySeries::fold($series, self::OTHERS);

        // HAL is kept although it is the smallest one
        self::assertSame(
            ['repo1', 'repo2', 'repo4', 'repo20', 'repo12', 'repo13', 'repo14', 'repo17', 'repo18', 'repo19', 'Others (3 repositories)'],
            array_column($datasets, 'label')
        );
        self::assertSame(['key' => 'others', 'label' => 'Others (3 repositories)', 'data' => [3, 10]], $datasets[10]);

        // nothing is lost: the bars keep the total of each year
        foreach ([0, 1] as $year) {
            self::assertSame(
                array_sum(array_column(array_column($series, 'data'), $year)),
                array_sum(array_column(array_column($datasets, 'data'), $year))
            );
        }
    }

    public function testBioRxivAndMedRxivAreSideBySideWithTheirOwnShades(): void
    {
        $keys = self::keys(self::series([3 => [50], 10 => [1], 11 => [9], 12 => [40]]));

        self::assertSame(
            ['repo10' => 'repository4', 'repo11' => 'repository5', 'repo3' => 'repository6', 'repo12' => 'repository7'],
            $keys
        );
    }

    public function testTheShadeOfMedRxivIsNeverLent(): void
    {
        // whatever the repositories with their own colour, the ten positions are enough for the other ones
        foreach ([[], [1], [10], [11], [1, 2, 4], [1, 2, 4, 10], [1, 2, 4, 11], [1, 2, 4, 10, 11]] as $owners) {
            $dataById = array_fill_keys($owners, [99]) + array_fill_keys(range(20, 40), [5]);
            $keys = self::keys(self::series($dataById));

            self::assertCount(11, array_unique($keys));
            self::assertSame(in_array(11, $owners, true) ? 'repo11' : false, array_search('repository5', $keys, true));
        }
    }

    public function testEveryColourIsUsedOnlyOnce(): void
    {
        // no reserved repository: their colours are lent, after the free ones
        $keys = self::keys(self::series(array_fill_keys(range(20, 40), [5])));

        self::assertCount(11, $keys);
        self::assertCount(11, array_unique($keys));
        self::assertSame('repository6', $keys['repo20']);
        self::assertSame('others', $keys['Others (11 repositories)']);
    }

    public function testColoursDoNotFollowTheRanking(): void
    {
        self::assertSame(
            self::keys(self::series([12 => [1], 13 => [9]])),
            self::keys(self::series([12 => [9], 13 => [1]]))
        );
    }

    public function testSingleOtherRepositoryKeepsItsName(): void
    {
        $keys = self::keys(self::series([1 => [9], 2 => [9], 4 => [9]] + array_fill_keys(range(12, 18), [9]) + [19 => [1]]));

        self::assertSame('others', $keys['repo19']);
    }

    public function testRepositoriesWithoutSubmissionAreLeftOut(): void
    {
        self::assertSame(['repo2' => 'repository2'], self::keys(self::series([1 => [0, 0], 2 => [0, 3]])));
        self::assertSame([], RepositorySeries::fold([], self::OTHERS));
    }
}
