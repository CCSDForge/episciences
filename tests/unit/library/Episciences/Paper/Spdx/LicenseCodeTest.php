<?php

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\LicenseCode;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Episciences\Paper\Spdx\LicenseCode
 */
class LicenseCodeTest extends TestCase
{
    /**
     * @covers ::getReference
     */
    public function testReferenceOfAnSpdxCodeIsTheSpdxListPage(): void
    {
        $this->assertSame(
            'https://spdx.org/licenses/CC-BY-4.0.html',
            (new LicenseCode(['code' => 'CC-BY-4.0']))->getReference()
        );
    }

    /**
     * The repository licenses outside the SPDX list keep the URL stored for the papers
     * (no SPDX list page exists for them, and the URL is the key of their translation)
     *
     * @covers ::getReference
     * @dataProvider repositoryLicenseProvider
     */
    public function testReferenceOfARepositoryLicenseIsItsUrl(string $code, string $expected): void
    {
        $this->assertSame($expected, (new LicenseCode(['code' => $code]))->getReference());
    }

    /**
     * @return array<int, array{string, string}>
     */
    public static function repositoryLicenseProvider(): array
    {
        return [
            [LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE, 'https://arxiv.org/licenses/nonexclusive-distrib/1.0'],
            [LicenseSpdxResolver::ARXIV_ASSUMED_CODE, 'https://arxiv.org/licenses/assumed-1991-2003'],
            [LicenseSpdxResolver::HAL_AUTHORISATION_CODE, 'https://about.hal.science/hal-authorisation-v1'],
        ];
    }

    /**
     * @covers ::getReference
     */
    public function testReferenceWithoutCodeIsNoAssertion(): void
    {
        $this->assertSame(LicenseSpdxResolver::NO_ASSERTION, (new LicenseCode(['code' => '']))->getReference());
    }

    /**
     * The references are the keys of the license translations: the label of the license stays the same
     * whether the page shows the stored URL or the reference of the resolved code
     */
    public function testReferencesAreTranslationKeys(): void
    {
        foreach (['fr', 'en'] as $lang) {
            $translations = require dirname(__DIR__, 6) . "/application/languages/$lang/license.php";

            foreach (LicenseSpdxResolver::CUSTOM_REFERENCES as $code => $reference) {
                $this->assertArrayHasKey($reference, $translations, "$lang: $code");
            }
        }
    }
}
