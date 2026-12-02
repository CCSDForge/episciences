<?php

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\NewVersionLicense;
use Episciences_Paper_Licence;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Episciences\Paper\Spdx\NewVersionLicense
 */
class NewVersionLicenseTest extends TestCase
{
    private const CC_BY = 'https://creativecommons.org/licenses/by/4.0';
    private const CC_BY_NC = 'https://creativecommons.org/licenses/by-nc/4.0';

    private static function licence(string $licence, ?int $uid = null): Episciences_Paper_Licence
    {
        $options = ['licence' => $licence, 'docid' => 1, 'sourceId' => 1];

        if ($uid !== null) {
            $options['uid'] = $uid;
        }

        return new Episciences_Paper_Licence($options);
    }

    /**
     * @covers ::plan
     */
    public function testNothingToCopyWithoutPreviousLicense(): void
    {
        self::assertSame(['licence' => false, 'code' => false], NewVersionLicense::plan(null, null, null));
    }

    /**
     * @covers ::plan
     */
    public function testPreviousLicenseCopiedWhenTheRepositoryReturnsNothing(): void
    {
        self::assertSame(['licence' => true, 'code' => true], NewVersionLicense::plan(self::licence(self::CC_BY), 'CC-BY-4.0', null));
        self::assertSame(['licence' => true, 'code' => false], NewVersionLicense::plan(self::licence('https://example.org/license'), null, ''));
    }

    /**
     * @covers ::plan
     */
    public function testRepositoryLicensePrevailsOverALicenseFromTheRepository(): void
    {
        self::assertSame(['licence' => false, 'code' => false], NewVersionLicense::plan(self::licence(self::CC_BY), 'CC-BY-4.0', self::CC_BY_NC));
    }

    /**
     * @covers ::plan
     */
    public function testJournalChoiceKeptWhateverTheRepositoryLicense(): void
    {
        // The journal chose CC-BY-NC-4.0: kept, even if the repository returns another license
        self::assertSame(['licence' => true, 'code' => true], NewVersionLicense::plan(self::licence(self::CC_BY, 42), 'CC-BY-NC-4.0', self::CC_BY));
        self::assertSame(['licence' => true, 'code' => true], NewVersionLicense::plan(self::licence(self::CC_BY, 42), 'CC-BY-NC-4.0', null));
    }

    /**
     * @covers ::plan
     */
    public function testJournalCodeWithoutRepositoryLicenseKept(): void
    {
        self::assertSame(['licence' => false, 'code' => true], NewVersionLicense::plan(null, 'MIT', self::CC_BY));
    }
}
