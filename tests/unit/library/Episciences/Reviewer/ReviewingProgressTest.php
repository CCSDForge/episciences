<?php

declare(strict_types=1);

namespace unit\library\Episciences\Reviewer;

use DateTimeImmutable;
use Episciences\Reviewer\ReviewingProgress;
use Episciences_Reviewer_Reviewing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Reviewer\ReviewingProgress
 */
final class ReviewingProgressTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, list<int>}>
     */
    public static function filters(): iterable
    {
        yield 'none' => [null, []];
        yield 'single value, dashboard links' => ['0', [0]];
        yield 'several values, any order' => [['3', '0', '1', '0'], [0, 1, 3]];
        yield 'invalid values' => [['', '9', '-1', "1\n", ['2'], 'x'], []];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('filters')]
    public function testStatusesFromRequest(mixed $filter, array $expected): void
    {
        self::assertSame($expected, ReviewingProgress::statusesFromRequest($filter));
    }

    /**
     * @return iterable<string, array{int, string, int|null}>
     */
    public static function deadlines(): iterable
    {
        $wip = Episciences_Reviewer_Reviewing::STATUS_WIP;
        yield 'due today, stored at midnight' => [$wip, 'today', null];
        yield 'due tomorrow' => [$wip, 'tomorrow', null];
        yield 'due yesterday' => [$wip, 'yesterday', 1];
        yield 'due yesterday evening' => [$wip, 'yesterday 23:59:59', 1];
        yield 'due ten days ago' => [$wip, 'today -10 days', 10];
        yield 'completed' => [Episciences_Reviewer_Reviewing::STATUS_COMPLETE, 'yesterday', null];
    }

    #[DataProvider('deadlines')]
    public function testTheDayOfTheDeadlineIsNotLate(int $status, string $deadline, ?int $expected): void
    {
        self::assertSame($expected, ReviewingProgress::overdueDays($status, (new DateTimeImmutable($deadline))->format('Y-m-d H:i:s')));
    }

    public function testNoDeadlineIsNeverOverdue(): void
    {
        self::assertNull(ReviewingProgress::overdueDays(Episciences_Reviewer_Reviewing::STATUS_WIP, null));
    }
}
