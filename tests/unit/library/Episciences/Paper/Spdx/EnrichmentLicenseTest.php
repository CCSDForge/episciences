<?php

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\EnrichmentLicense;
use Episciences\Paper\Spdx\LicenseProviderInterface;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences_Paper;
use Episciences_Paper_Licence;
use Episciences_Repositories;
use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * @coversDefaultClass \Episciences\Paper\Spdx\EnrichmentLicense
 */
class EnrichmentLicenseTest extends TestCase
{
    private const CC_BY = 'https://creativecommons.org/licenses/by/4.0/';

    private ?EnrichmentLicense $enrichmentLicense = null;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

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

    /**
     * Several licenses, none chosen (two content licenses for a dataset): the license stored from the repository
     * for earlier metadata is removed with its SPDX code, so that the journal is asked to choose one
     *
     * @covers ::store
     */
    public function testAmbiguousLicensesRemoveTheLicenseFromTheRepository(): void
    {
        $db = $this->useRecordingAdapter(['licence' => self::CC_BY, 'docid' => 1, 'source_id' => 99], 'CC-BY-4.0');

        try {
            self::assertSame(2, $this->enrichmentLicense->store(self::dataset(), [self::CC_BY, 'https://creativecommons.org/licenses/by-nc/4.0/']));
        } finally {
            $this->restoreAdapter();
        }

        self::assertSame([T_PAPER_LICENCES, T_PAPER_LICENSE_CODE], array_column($db->deletes(), 'table'));
        self::assertSame(['begin', 'commit'], $db->transactions());
        self::assertSame([], $db->inserts());
    }

    /**
     * @covers ::store
     */
    public function testAmbiguousLicensesKeepTheJournalChoice(): void
    {
        $db = $this->useRecordingAdapter(['licence' => self::CC_BY, 'docid' => 1, 'source_id' => 99, 'uid' => 42], 'CC-BY-4.0');

        try {
            self::assertSame(0, $this->enrichmentLicense->store(self::dataset(), [self::CC_BY, 'https://creativecommons.org/licenses/by-nc/4.0/']));
        } finally {
            $this->restoreAdapter();
        }

        self::assertSame([], $db->deletes());
        self::assertSame([], $db->inserts());
    }

    /**
     * No accepted value (e.g. an access right only): nothing is read nor changed
     *
     * @covers ::store
     */
    public function testNoAcceptedValueChangesNothing(): void
    {
        $db = $this->useRecordingAdapter(['licence' => self::CC_BY, 'docid' => 1, 'source_id' => 99], 'CC-BY-4.0');

        try {
            self::assertSame(0, $this->enrichmentLicense->store(self::dataset(), ['info:eu-repo/semantics/openAccess']));
        } finally {
            $this->restoreAdapter();
        }

        self::assertSame([], $db->queries());
        self::assertSame([], $db->deletes());
    }

    /**
     * @param array<string, mixed> $storedLicence row of the raw license of the paper
     */
    private function useRecordingAdapter(array $storedLicence, string $storedCode): RecordingDbAdapter
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db = (new RecordingDbAdapter())
            ->respondTo('/FROM `' . T_PAPER_LICENCES . '`/', [$storedLicence])
            ->respondTo('/FROM `' . T_PAPER_LICENSE_CODE . '`/', [['code' => $storedCode]])
            ->setAffectedRows(1);
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        return $db;
    }

    private function restoreAdapter(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    /**
     * A dataset of a repository whose license comes from the enrichment
     */
    private static function dataset(): Episciences_Paper
    {
        return new Episciences_Paper(['docid' => 1, 'repoid' => 99, 'type' => json_encode([Episciences_Paper::TITLE_TYPE => Episciences_Paper::DATASET_TYPE_TITLE], JSON_THROW_ON_ERROR)]);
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
