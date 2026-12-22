<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\HalDomain;
use Episciences\ReviewReport\ReportDoi;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportDoiTest extends TestCase
{
    public function testDoiOfAReport(): void
    {
        self::assertSame('10.12345/jtcam.15198.review', ReportDoi::forPaper('10.12345/jtcam.15198', '10.12345'));
    }

    public function testTheCurrentPrefixReplacesAFormerOne(): void
    {
        self::assertSame('10.12345/dmtcs-1/2.review', ReportDoi::forPaper('10.54321/dmtcs-1/2', '10.12345'));
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValues(string $doi, string $prefix): void
    {
        $this->expectException(InvalidArgumentException::class);
        ReportDoi::forPaper($doi, $prefix);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'no DOI' => ['', '10.12345'];
        yield 'no prefix' => ['10.12345/a', ''];
        yield 'space' => ['10.12345/a b', '10.12345'];
        yield 'too long' => ['10.12345/' . str_repeat('a', 240), '10.12345'];
    }

    public function testHalDomains(): void
    {
        self::assertTrue(HalDomain::isValid('math'));
        self::assertTrue(HalDomain::isValid('info.info-cc'));
        self::assertFalse(HalDomain::isValid(''));
        self::assertFalse(HalDomain::isValid('math"/>'));
        self::assertFalse(HalDomain::isValid('math.'));
    }
}
