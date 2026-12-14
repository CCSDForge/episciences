<?php

declare(strict_types=1);

namespace unit\library\Episciences\Website;

use Episciences\Website\NavigationUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NavigationUrlTest extends TestCase
{
    #[DataProvider('validHttpUrlsProvider')]
    public function testIsHttpUrlAcceptsHttpAndHttps(string $url): void
    {
        self::assertTrue(NavigationUrl::isHttpUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validHttpUrlsProvider(): iterable
    {
        yield 'https' => ['https://example.org/news/1'];
        yield 'http' => ['http://example.org/page'];
        yield 'trimmed https' => ['  https://example.org/  '];
    }

    #[DataProvider('invalidHttpUrlsProvider')]
    public function testIsHttpUrlRejectsOtherValues(mixed $url): void
    {
        self::assertFalse(NavigationUrl::isHttpUrl($url));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidHttpUrlsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'relative path' => ['/news/1'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'data scheme' => ['data:text/html,test'];
        yield 'ftp scheme' => ['ftp://example.org/file'];
        yield 'control char' => ["https://example.org/\npath"];
        yield 'array' => [['https://example.org']];
        yield 'null' => [null];
    }

    #[DataProvider('validNavigationHrefProvider')]
    public function testIsSafeNavigationHrefAcceptsSafeTargets(string $href, string $expected): void
    {
        self::assertTrue(NavigationUrl::isSafeNavigationHref($href));
        self::assertSame($expected, NavigationUrl::safeNavigationHref($href));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validNavigationHrefProvider(): iterable
    {
        yield 'https' => ['https://example.org/docs', 'https://example.org/docs'];
        yield 'http' => ['http://example.org', 'http://example.org'];
        yield 'mailto' => ['mailto:contact@example.org', 'mailto:contact@example.org'];
        yield 'relative path' => ['/page/about', '/page/about'];
        yield 'trimmed relative path' => [' /about ', '/about'];
        yield 'bare relative path' => ['page/about', 'page/about'];
        yield 'legacy html page' => ['about.html', 'about.html'];
        yield 'legacy host without scheme' => ['www.partner.org', 'www.partner.org'];
        yield 'anchor' => ['#contact', '#contact'];
    }

    #[DataProvider('unsafeNavigationHrefProvider')]
    public function testIsSafeNavigationHrefRejectsUnsafeTargets(mixed $href): void
    {
        self::assertFalse(NavigationUrl::isSafeNavigationHref($href));
        self::assertSame('', NavigationUrl::safeNavigationHref($href));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsafeNavigationHrefProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'protocol relative' => ['//example.org/path'];
        yield 'backslash relative' => ['/\\example.org/path'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'mixed case javascript' => ['JaVaScRiPt:alert(1)'];
        yield 'data' => ['data:text/html,abc'];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'leading backslash' => ['\\example.org/path'];
        yield 'double backslash' => ['\\\\example.org/path'];
        yield 'control char newline' => ["javascript\n:alert(1)"];
        yield 'https without host slashes' => ['https:example.org'];
        yield 'array' => [['https://example.org']];
    }

    public function testSanitizeTargetAllowsOnlyConfiguredWindowTargets(): void
    {
        self::assertSame('_self', NavigationUrl::sanitizeTarget('_self'));
        self::assertSame('_blank', NavigationUrl::sanitizeTarget('_blank'));
        self::assertSame('_self', NavigationUrl::sanitizeTarget('_parent'));
        self::assertSame('', NavigationUrl::sanitizeTarget('_blank" onclick="alert(1)', ''));
        self::assertSame('', NavigationUrl::sanitizeTarget(['_blank'], ''));
    }

    public function testSanitizeHelperTargetAllowsStandardTargetsOnly(): void
    {
        foreach (['_blank', '_self', '_parent', '_top'] as $allowed) {
            self::assertSame($allowed, NavigationUrl::sanitizeHelperTarget($allowed));
        }
        self::assertSame('', NavigationUrl::sanitizeHelperTarget(''));
        self::assertSame('', NavigationUrl::sanitizeHelperTarget("'_blank'"));
        self::assertSame('', NavigationUrl::sanitizeHelperTarget('_self" onmouseover="alert(1)'));
        self::assertSame('', NavigationUrl::sanitizeHelperTarget(['_blank']));
    }
}
