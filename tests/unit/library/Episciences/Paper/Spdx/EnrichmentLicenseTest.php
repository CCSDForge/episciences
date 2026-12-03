<?php

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\EnrichmentLicense;
use Episciences\Paper\Spdx\LicenseProviderInterface;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences_Paper;
use Episciences_Paper_Licence;
use Episciences_Repositories;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Episciences\Paper\Spdx\EnrichmentLicense
 */
class EnrichmentLicenseTest extends TestCase
{
    private const CC_BY = 'https://creativecommons.org/licenses/by/4.0/';

    private ?EnrichmentLicense $enrichmentLicense = null;

    protected function setUp(): void
    {
        $provider = $this->createMock(LicenseProviderInterface::class);
        $provider->method('loadSpdxCode')->willReturn([
            'cc-by-4.0' => 'CC-BY-4.0',
            'cc-by-nc-4.0' => 'CC-BY-NC-4.0',
        ]);

        $this->enrichmentLicense = new EnrichmentLicense(new LicenseSpdxResolver($provider));
    }

    /**
     * @covers ::normalize
     */
    public function testHttpUrlCleanedLikeARepositoryLicense(): void
    {
        self::assertSame('https://creativecommons.org/licenses/by/4.0', $this->enrichmentLicense->normalize(' ' . self::CC_BY . ' '));
        // CC license without version, as cleaned by Episciences_Paper_LicenceManager::cleanLicence()
        self::assertSame('https://creativecommons.org/licenses/by-nc-sa/4.0', $this->enrichmentLicense->normalize('http://creativecommons.org/licenses/by-nc-sa/'));
        self::assertSame('https://example.org/license', $this->enrichmentLicense->normalize('http://example.org/license/legalcode'));
    }

    /**
     * @covers ::normalize
     */
    public function testSpdxIdentifierStoredAsItsSpdxUrl(): void
    {
        self::assertSame('https://spdx.org/licenses/CC-BY-4.0.html', $this->enrichmentLicense->normalize('cc-by-4.0'));
    }

    /**
     * @covers ::normalize
     */
    public function testFirstOfSeveralLicenses(): void
    {
        self::assertSame('https://creativecommons.org/licenses/by/4.0', $this->enrichmentLicense->normalize([self::CC_BY, 'https://example.org/other']));
    }

    /**
     * @covers ::normalize
     */
    public function testFirstAcceptedOfSeveralValues(): void
    {
        self::assertSame(
            'https://creativecommons.org/licenses/by/4.0',
            $this->enrichmentLicense->normalize(['info:eu-repo/semantics/openAccess', ['nested'], self::CC_BY])
        );
        self::assertNull($this->enrichmentLicense->normalize(['info:eu-repo/semantics/openAccess', 'All rights reserved']));
    }

    /**
     * @covers ::normalize
     */
    public function testRefusedValues(): void
    {
        self::assertNull($this->enrichmentLicense->normalize(null));
        self::assertNull($this->enrichmentLicense->normalize(''));
        self::assertNull($this->enrichmentLicense->normalize(['key' => ['nested']]));
        self::assertNull($this->enrichmentLicense->normalize('javascript:alert(1)'));
        self::assertNull($this->enrichmentLicense->normalize('ftp://example.org/license'));
        self::assertNull($this->enrichmentLicense->normalize('https://example.org/a"b'));
        self::assertNull($this->enrichmentLicense->normalize('All rights reserved'));
        self::assertNull($this->enrichmentLicense->normalize('https://example.org/' . str_repeat('a', 255)));
    }

    /**
     * @covers ::shouldStore
     */
    public function testStoredWithoutLicenseOrOverALicenseFromTheRepository(): void
    {
        self::assertTrue(EnrichmentLicense::shouldStore(null, null));
        self::assertTrue(EnrichmentLicense::shouldStore(null, false));
        self::assertTrue(EnrichmentLicense::shouldStore(self::licence(self::CC_BY), 'CC-BY-4.0'));
    }

    /**
     * @covers ::shouldStore
     */
    public function testJournalChoiceNeverReplaced(): void
    {
        self::assertFalse(EnrichmentLicense::shouldStore(self::licence(self::CC_BY, 42), 'CC-BY-NC-4.0'));
        // SPDX code saved by the journal without any repository license
        self::assertFalse(EnrichmentLicense::shouldStore(null, 'MIT'));
    }

    /**
     * @covers ::store
     */
    public function testNothingStoredForARepositoryWithLicenseApi(): void
    {
        $paper = new Episciences_Paper(['docid' => 1, 'repoid' => (int)Episciences_Repositories::ZENODO_REPO_ID]);

        // Returns before any database access
        self::assertSame(0, $this->enrichmentLicense->store($paper, self::CC_BY));
    }

    private static function licence(string $licence, ?int $uid = null): Episciences_Paper_Licence
    {
        $options = ['licence' => $licence, 'docid' => 1, 'sourceId' => 1];

        if ($uid !== null) {
            $options['uid'] = $uid;
        }

        return new Episciences_Paper_Licence($options);
    }
}
