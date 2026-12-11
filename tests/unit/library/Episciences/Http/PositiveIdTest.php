<?php

declare(strict_types=1);

namespace unit\library\Episciences\Http;

use Episciences\Http\PositiveId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PositiveIdTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function values(): iterable
    {
        yield 'positive int' => [12, 12];
        yield 'string of digits' => ['12', 12];
        yield 'leading zeros' => ['007', 7];
        yield 'zero int' => [0, null];
        yield 'zero string' => ['0', null];
        yield 'negative int' => [-1, null];
        yield 'negative string' => ['-1', null];
        yield 'plus sign' => ['+1', null];
        yield 'exponent' => ['1e3', null];
        yield 'decimal' => ['1.5', null];
        yield 'float' => [1.0, null];
        yield 'trailing letters' => ['12abc', null];
        yield 'surrounding spaces' => [' 12 ', null];
        yield 'trailing newline' => ["12\n", null];
        yield 'empty string' => ['', null];
        yield 'too long' => ['1234567890123456789012', null];
        yield 'array' => [['12'], null];
        yield 'null' => [null, null];
        yield 'bool' => [true, null];
    }

    #[DataProvider('values')]
    public function testFrom(mixed $raw, ?int $expected): void
    {
        self::assertSame($expected, PositiveId::from($raw));
    }
}
