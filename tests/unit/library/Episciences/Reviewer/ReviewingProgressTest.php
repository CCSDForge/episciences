<?php

declare(strict_types=1);

namespace unit\library\Episciences\Reviewer;

use Episciences\Reviewer\ReviewingProgress;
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
}
