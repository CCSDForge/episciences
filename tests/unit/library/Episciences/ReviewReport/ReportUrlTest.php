<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\ReportUrl;
use PHPUnit\Framework\TestCase;

final class ReportUrlTest extends TestCase
{
    public function testTheDeclaredAddressIsTheSecurePageOfTheJournal(): void
    {
        self::assertSame('/321/review', ReportUrl::path(321));
        self::assertSame('https://journal.' . DOMAIN . '/321/review', ReportUrl::absolute('journal', 321));
    }
}
