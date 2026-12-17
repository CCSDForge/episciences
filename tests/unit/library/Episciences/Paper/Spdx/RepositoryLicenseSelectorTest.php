<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\LicenseProviderInterface;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences\Paper\Spdx\RepositoryLicenseSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepositoryLicenseSelectorTest extends TestCase
{
    private const string CC_BY = 'https://creativecommons.org/licenses/by/4.0';
    private const string CC_BY_NC = 'https://creativecommons.org/licenses/by-nc/4.0';
    private const string MIT = 'https://opensource.org/license/mit';
    private const string LGPL = 'https://www.gnu.org/licenses/lgpl-3.0';
    private const string GPL = 'https://www.gnu.org/licenses/gpl-3.0-standalone.html';
    private const string BSD = 'https://opensource.org/license/BSD-3-Clause';
    private const string LICENSE_FILE = 'https://darus.uni-stuttgart.de/file.xhtml?fileId=361159';

    private ?RepositoryLicenseSelector $selector = null;

    protected function setUp(): void
    {
        $provider = $this->createMock(LicenseProviderInterface::class);
        $provider->method('loadSpdxCode')->willReturn([
            'cc-by-4.0' => 'CC-BY-4.0',
            'cc-by-nc-4.0' => 'CC-BY-NC-4.0',
            'mit' => 'MIT',
            'lgpl-3.0' => 'LGPL-3.0',
            'gpl-3.0' => 'GPL-3.0',
            'bsd-3-clause' => 'BSD-3-Clause',
        ]);

        $this->selector = new RepositoryLicenseSelector(new LicenseSpdxResolver($provider));
    }

    /**
     * @return array<string, array{list<string>, bool, string|null}>
     */
    public static function selectionProvider(): array
    {
        return [
            'no license' => [[], false, null],
            'a single license' => [[self::GPL], false, self::GPL],
            'a single license, software' => [[self::CC_BY], true, self::CC_BY],
            'the same license several times' => [[self::CC_BY, self::CC_BY . '/', 'http://creativecommons.org/licenses/by/4.0'], false, self::CC_BY],
            'a single unrecognized license' => [['https://example.org/license'], false, 'https://example.org/license'],
            // DaRUS doi:10.18419/DARUS-4729: third-party software (MIT, BSD), software (LGPL), scripts and data (CC BY)
            'dataset: the only content license' => [[self::MIT, self::LICENSE_FILE, self::LGPL, self::BSD, self::MIT, self::CC_BY, self::CC_BY], false, self::CC_BY],
            // DaRUS doi:10.18419/DARUS-5392: software (LGPL, GPL), meshes and setup files (CC BY)
            'dataset: content license after software licenses' => [[self::LGPL, self::GPL, self::CC_BY], false, self::CC_BY],
            'software: the only software license' => [[self::CC_BY, self::MIT], true, self::MIT],
            'dataset: two content licenses' => [[self::CC_BY, self::CC_BY_NC, self::MIT], false, null],
            'software: two software licenses' => [[self::LGPL, self::GPL, self::CC_BY], true, null],
            'dataset: software licenses only' => [[self::MIT, self::LGPL], false, null],
            'several unrecognized licenses' => [['https://example.org/license', self::LICENSE_FILE], false, null],
            'a link to a license file is ignored next to a license' => [[self::LICENSE_FILE, self::MIT], false, self::MIT],
        ];
    }

    /**
     * @param list<string> $candidates
     */
    #[DataProvider('selectionProvider')]
    public function testSelect(array $candidates, bool $isSoftware, ?string $expected): void
    {
        self::assertSame($expected, $this->selector?->select($candidates, $isSoftware));
    }

    public function testContentLicenses(): void
    {
        foreach (['CC-BY-4.0', 'CC0-1.0', 'CC-PDDC', 'ODbL-1.0', 'Etalab-2.0', 'LicenseRef-arXiv-nonexclusive-distrib-1.0'] as $code) {
            self::assertTrue(RepositoryLicenseSelector::isContentLicense($code), $code);
        }

        foreach (['MIT', 'GPL-3.0', 'GPL-3.0-only', 'LGPL-3.0-or-later', 'BSD-3-Clause', 'Apache-2.0'] as $code) {
            self::assertFalse(RepositoryLicenseSelector::isContentLicense($code), $code);
        }
    }
}
