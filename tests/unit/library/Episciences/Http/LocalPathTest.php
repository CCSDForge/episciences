<?php

declare(strict_types=1);

namespace unit\library\Episciences\Http;

use Episciences\Http\LocalPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalPathTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function values(): iterable
    {
        yield 'path' => ['/administratepaper/view?id=12', '/administratepaper/view?id=12'];
        yield 'root' => ['/', '/'];
        yield 'another host' => ['//example.org/', null];
        yield 'another host with a backslash' => ['/\\example.org/', null];
        yield 'URL' => ['https://example.org/', null];
        yield 'scheme' => ['javascript:alert(1)', null];
        yield 'relative path' => ['administratepaper/list', null];
        yield 'header injection' => ["/list\r\nLocation: https://example.org/", null];
        yield 'tab' => ["/\t/example.org", null];
        yield 'empty string' => ['', null];
        yield 'array' => [['/list'], null];
        yield 'null' => [null, null];
    }

    #[DataProvider('values')]
    public function testFrom(mixed $raw, ?string $expected): void
    {
        self::assertSame($expected, LocalPath::from($raw));
    }
}
