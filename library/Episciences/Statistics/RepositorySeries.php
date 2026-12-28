<?php

declare(strict_types=1);

namespace Episciences\Statistics;

/**
 * Series of the chart of the submissions by repository: a palette only holds a limited number of colours that can be told apart,
 * so the main repositories get their own colour and the other ones are added up in a single neutral series.
 *
 * @phpstan-type Series array{id: int, label: string, data: list<int>}
 * @phpstan-type ChartDataset array{key: string, label: string, data: list<int>}
 */
final class RepositorySeries
{
    /** Number of repositories with their own colour */
    public const int MAX_COLOURED = 10;

    /** Key of the series which adds up the other repositories */
    public const string OTHERS_KEY = 'others';

    /** Repositories with the same colour in every journal: identifier (HAL, arXiv, Zenodo) => position in the palette */
    private const array RESERVED_POSITIONS = [1 => 1, 2 => 2, 4 => 3];

    /**
     * Sister repositories, with two shades of the same colour: identifier (bioRxiv, medRxiv) => position in the palette
     * Unlike the reserved ones, they are only shown when they are among the most used.
     */
    private const array RELATED_POSITIONS = [10 => 4, 11 => 5];

    /** Positions given to any other repository: the free ones, then the ones of absent repositories (never the shade of medRxiv) */
    private const array SHARED_POSITIONS = [6, 7, 8, 9, 10, 11, 1, 2, 3, 4];

    /**
     * @param list<Series> $series submissions of each repository, by year
     * @param string $othersLabel label of the other repositories, with a %s placeholder for their number
     * @return list<ChartDataset> in the order of the palette, the other repositories last
     */
    public static function fold(array $series, string $othersLabel): array
    {
        $series = array_values(array_filter($series, static fn(array $one): bool => array_sum($one['data']) > 0));
        $coloured = self::selectColoured($series);
        $others = array_values(array_filter($series, static fn(array $one): bool => !in_array($one, $coloured, true)));

        $datasets = [];

        foreach (self::assignPositions($coloured) as $position => $one) {
            $datasets[] = ['key' => 'repository' . $position, 'label' => $one['label'], 'data' => $one['data']];
        }

        if ($others !== []) {
            $datasets[] = [
                'key' => self::OTHERS_KEY,
                // a single repository keeps its name
                'label' => count($others) === 1 ? $others[0]['label'] : sprintf($othersLabel, count($others)),
                'data' => self::addUp($others),
            ];
        }

        return $datasets;
    }

    /**
     * The repositories with a reserved colour, then the most used ones
     *
     * @param list<Series> $series
     * @return list<Series>
     */
    private static function selectColoured(array $series): array
    {
        usort($series, static fn(array $a, array $b): int => [self::isReserved($b), array_sum($b['data']), $a['id'], $a['label']]
            <=> [self::isReserved($a), array_sum($a['data']), $b['id'], $b['label']]);

        return array_slice($series, 0, self::MAX_COLOURED);
    }

    /**
     * The colour of a repository is only lent to another one when its owner is not shown, and after the free ones
     *
     * @param list<Series> $coloured
     * @return array<int, Series> position in the palette => series, sorted by position
     */
    private static function assignPositions(array $coloured): array
    {
        $assigned = [];
        $remaining = [];

        foreach ($coloured as $one) {
            $position = self::RESERVED_POSITIONS[$one['id']] ?? self::RELATED_POSITIONS[$one['id']] ?? null;

            if ($position !== null) {
                $assigned[$position] = $one;
            } else {
                $remaining[] = $one;
            }
        }

        // by identifier rather than by number of submissions: the colours do not follow the ranking
        usort($remaining, static fn(array $a, array $b): int => [$a['id'], $a['label']] <=> [$b['id'], $b['label']]);

        $free = array_values(array_diff(self::SHARED_POSITIONS, array_keys($assigned)));

        foreach ($remaining as $i => $one) {
            $assigned[$free[$i]] = $one;
        }

        ksort($assigned);

        return $assigned;
    }

    /**
     * @param Series $one
     */
    private static function isReserved(array $one): bool
    {
        return isset(self::RESERVED_POSITIONS[$one['id']]);
    }

    /**
     * @param list<Series> $series
     * @return list<int> total of each year
     */
    private static function addUp(array $series): array
    {
        $totals = [];

        foreach ($series as $one) {
            foreach ($one['data'] as $i => $value) {
                $totals[$i] = ($totals[$i] ?? 0) + $value;
            }
        }

        return array_values($totals);
    }
}
