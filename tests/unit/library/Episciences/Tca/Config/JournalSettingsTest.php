<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Config;

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Request\ViewSettings;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Tca\TcaTestTrait;

/**
 * @covers \Episciences\Tca\Config\JournalSettings
 */
final class JournalSettingsTest extends TestCase
{
    use TcaTestTrait;

    public function testAJournalThatNeverSavedItsSettingsGetsTheDefaults(): void
    {
        $settings = JournalSettings::fromStoredValues([]);

        self::assertFalse($settings->enabled);
        self::assertEquals(new ViewSettings(), $settings->viewSettings);
        self::assertFalse($settings->addToIndex);
        self::assertSame(
            [
                JournalSettings::ENABLED => 0,
                JournalSettings::EXCLUDE_BIBLIOGRAPHY => 1,
                JournalSettings::EXCLUDE_QUOTES => 1,
                JournalSettings::EXCLUDE_PREPRINTS => 1,
                JournalSettings::EXCLUDE_SMALL_MATCHES => 8,
                JournalSettings::ADD_TO_INDEX => 0,
            ],
            JournalSettings::formDefaults()
        );
    }

    public function testReadsTheStoredValues(): void
    {
        $settings = JournalSettings::fromStoredValues([
            JournalSettings::ENABLED => '1',
            JournalSettings::EXCLUDE_BIBLIOGRAPHY => '0',
            JournalSettings::EXCLUDE_QUOTES => '1',
            JournalSettings::EXCLUDE_PREPRINTS => '0',
            JournalSettings::EXCLUDE_SMALL_MATCHES => '0',
            JournalSettings::ADD_TO_INDEX => '1',
        ]);

        self::assertTrue($settings->enabled);
        self::assertEquals(new ViewSettings(false, false, true, 0), $settings->viewSettings);
        self::assertTrue($settings->addToIndex);
    }

    public function testAnUnreadableValueFallsBackToItsDefault(): void
    {
        $settings = JournalSettings::fromStoredValues([
            JournalSettings::ENABLED => '',
            JournalSettings::EXCLUDE_PREPRINTS => ['1'],
            JournalSettings::EXCLUDE_SMALL_MATCHES => '-3',
        ]);

        self::assertFalse($settings->enabled);
        self::assertTrue($settings->viewSettings->excludePreprints);
        self::assertSame(8, $settings->viewSettings->excludeSmallMatches);
        self::assertSame(8, JournalSettings::fromStoredValues([JournalSettings::EXCLUDE_SMALL_MATCHES => '1001'])->viewSettings->excludeSmallMatches);
        self::assertSame(1000, JournalSettings::fromStoredValues([JournalSettings::EXCLUDE_SMALL_MATCHES => '1000'])->viewSettings->excludeSmallMatches);
    }

    public function testTheReportRequestCarriesTheJournalChoices(): void
    {
        $settings = new JournalSettings(true, new ViewSettings(false, true, true, 20), true);

        $body = $settings->similarityRequest(['earlier-version'])->toArray();

        self::assertTrue($body['indexing_settings']['add_to_index']);
        self::assertSame(['earlier-version'], $body['generation_settings']['submission_auto_excludes']);
        self::assertSame(20, $body['view_settings']['exclude_small_matches']);
        self::assertFalse($body['view_settings']['exclude_preprints']);
    }

    public function testOnlyTheExclusionsTheLicenseDoesNotCoverAreUnlicensed(): void
    {
        $partial = FeaturesEnabled::fromPayload(new Payload((array)json_decode(
            self::licenseJson(['similarity' => ['view_settings' => ['exclude_quotes' => false, 'exclude_small_matches' => false]]]),
            true
        )));
        $full = FeaturesEnabled::fromPayload(new Payload((array)json_decode(self::licenseJson(), true)));

        self::assertSame([JournalSettings::EXCLUDE_QUOTES, JournalSettings::EXCLUDE_SMALL_MATCHES], JournalSettings::unlicensedSettings($partial));
        self::assertSame([], JournalSettings::unlicensedSettings($full));
        self::assertSame([], JournalSettings::unlicensedSettings(null), 'unknown license: everything stays selectable');
    }

    public function testTheFormShowsTheDefaultsOfTheSettingsNeverSavedOrSavedEmpty(): void
    {
        $settings = JournalSettings::withFormDefaults([
            'requiredReviewers' => '2',
            JournalSettings::ENABLED => '1',
            JournalSettings::EXCLUDE_PREPRINTS => '',
            JournalSettings::EXCLUDE_QUOTES => '0',
        ]);

        self::assertSame('2', $settings['requiredReviewers']);
        self::assertSame('1', $settings[JournalSettings::ENABLED]);
        self::assertSame(1, $settings[JournalSettings::EXCLUDE_PREPRINTS], 'saved empty by another page: the default');
        self::assertSame('0', $settings[JournalSettings::EXCLUDE_QUOTES], 'switched off by the journal: kept');
        self::assertSame(1, $settings[JournalSettings::EXCLUDE_BIBLIOGRAPHY]);
        self::assertSame(8, $settings[JournalSettings::EXCLUDE_SMALL_MATCHES]);
    }

    public function testASaveKeepsTheSavedValueOfTheExclusionsTheLicenseDoesNotCover(): void
    {
        $quotesUnlicensed = FeaturesEnabled::fromPayload(new Payload((array)json_decode(
            self::licenseJson(['similarity' => ['view_settings' => ['exclude_quotes' => false, 'exclude_small_matches' => false]]]),
            true
        )));
        // The disabled fields are not posted: the form gives 0 and no threshold
        $posted = [JournalSettings::EXCLUDE_QUOTES => 0, JournalSettings::EXCLUDE_SMALL_MATCHES => null, JournalSettings::EXCLUDE_PREPRINTS => 0];
        $saved = [JournalSettings::EXCLUDE_QUOTES => '1', JournalSettings::EXCLUDE_PREPRINTS => '1'];

        $toSave = JournalSettings::keepUnlicensed($posted, $saved, $quotesUnlicensed);

        self::assertSame('1', $toSave[JournalSettings::EXCLUDE_QUOTES]);
        self::assertSame(8, $toSave[JournalSettings::EXCLUDE_SMALL_MATCHES], 'never saved: the default');
        self::assertSame(0, $toSave[JournalSettings::EXCLUDE_PREPRINTS], 'licensed: the posted value');
        self::assertSame($posted, JournalSettings::keepUnlicensed($posted, $saved, null), 'unknown license: every field was editable');
    }
}
