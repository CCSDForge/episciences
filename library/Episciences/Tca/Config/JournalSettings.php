<?php

declare(strict_types=1);

namespace Episciences\Tca\Config;

use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\Request\ViewSettings;

/**
 * Similarity check settings of a journal (spec §6.6), stored in REVIEW_SETTING like the other journal settings.
 *
 * A journal that never saved them gets the defaults: the check off, the recommended exclusions on (§4.5.1), the
 * submissions kept out of the Turnitin index.
 */
final readonly class JournalSettings
{
    public const string ENABLED = 'tcaEnabled';
    public const string EXCLUDE_BIBLIOGRAPHY = 'tcaExcludeBibliography';
    public const string EXCLUDE_QUOTES = 'tcaExcludeQuotes';
    public const string EXCLUDE_PREPRINTS = 'tcaExcludePreprints';
    public const string EXCLUDE_SMALL_MATCHES = 'tcaExcludeSmallMatches';
    public const string ADD_TO_INDEX = 'tcaAddToIndex';

    /** Upper bound of the small matches threshold accepted by the settings form, in words. */
    public const int MAX_SMALL_MATCHES = 1000;

    /** Setting names, in the order of the settings form. */
    public const array NAMES = [
        self::ENABLED,
        self::EXCLUDE_BIBLIOGRAPHY,
        self::EXCLUDE_QUOTES,
        self::EXCLUDE_PREPRINTS,
        self::EXCLUDE_SMALL_MATCHES,
        self::ADD_TO_INDEX,
    ];

    /** Exclusion settings and the features-enabled option each one needs. */
    public const array LICENSED_OPTIONS = [
        self::EXCLUDE_BIBLIOGRAPHY => 'exclude_bibliography',
        self::EXCLUDE_QUOTES => 'exclude_quotes',
        self::EXCLUDE_PREPRINTS => 'exclude_preprints',
        self::EXCLUDE_SMALL_MATCHES => 'exclude_small_matches',
    ];

    public function __construct(
        public bool $enabled = false,
        public ViewSettings $viewSettings = new ViewSettings(),
        public bool $addToIndex = false
    ) {
    }

    /**
     * Builds the settings from the stored values, as REVIEW_SETTING keeps them ("1", "0", "8"). A missing or
     * unreadable value falls back to its default.
     *
     * @param array<string, mixed> $values setting name => stored value
     */
    public static function fromStoredValues(array $values): self
    {
        $defaults = new self();
        $flag = static fn(string $name, bool $default): bool => isset($values[$name]) && is_scalar($values[$name]) && $values[$name] !== ''
            ? (string)$values[$name] === '1'
            : $default;

        return new self(
            $flag(self::ENABLED, $defaults->enabled),
            new ViewSettings(
                $flag(self::EXCLUDE_PREPRINTS, $defaults->viewSettings->excludePreprints),
                $flag(self::EXCLUDE_BIBLIOGRAPHY, $defaults->viewSettings->excludeBibliography),
                $flag(self::EXCLUDE_QUOTES, $defaults->viewSettings->excludeQuotes),
                self::smallMatches($values[self::EXCLUDE_SMALL_MATCHES] ?? null, $defaults->viewSettings->excludeSmallMatches)
            ),
            $flag(self::ADD_TO_INDEX, $defaults->addToIndex)
        );
    }

    /**
     * The values the settings form shows for a journal that never saved them.
     *
     * @return array<string, int>
     */
    public static function formDefaults(): array
    {
        $defaults = new self();

        return [
            self::ENABLED => (int)$defaults->enabled,
            self::EXCLUDE_BIBLIOGRAPHY => (int)$defaults->viewSettings->excludeBibliography,
            self::EXCLUDE_QUOTES => (int)$defaults->viewSettings->excludeQuotes,
            self::EXCLUDE_PREPRINTS => (int)$defaults->viewSettings->excludePreprints,
            self::EXCLUDE_SMALL_MATCHES => $defaults->viewSettings->excludeSmallMatches,
            self::ADD_TO_INDEX => (int)$defaults->addToIndex,
        ];
    }

    /**
     * The journal settings with the defaults of the similarity check settings never saved, or saved empty: the form
     * must show the value the checks use, not an unchecked box.
     *
     * @param array<string, mixed> $settings journal settings, as Episciences_Review::getSettings() gives them
     * @return array<string, mixed>
     */
    public static function withFormDefaults(array $settings): array
    {
        foreach (self::formDefaults() as $name => $default) {
            if (!isset($settings[$name]) || $settings[$name] === '' || $settings[$name] === false) {
                $settings[$name] = $default;
            }
        }

        return $settings;
    }

    /**
     * The settings to save, with the saved value of each exclusion the license does not cover: the form shows them
     * disabled, and a browser does not post a disabled field, which would otherwise switch them off at every save.
     *
     * @param array<string, mixed> $toSave values of the posted form
     * @param array<string, mixed> $saved settings saved so far, with the defaults (withFormDefaults())
     * @return array<string, mixed>
     */
    public static function keepUnlicensed(array $toSave, array $saved, ?FeaturesEnabled $features): array
    {
        $defaults = self::formDefaults();

        foreach (self::unlicensedSettings($features) as $name) {
            $toSave[$name] = $saved[$name] ?? $defaults[$name];
        }

        return $toSave;
    }

    /**
     * Exclusion settings the license of the platform does not cover, shown disabled in the settings form.
     * None when the license is unknown (cache empty): every option stays selectable, and Turnitin ignores the ones
     * it does not cover (FeatureDiscovery::adapt() logs them).
     *
     * @return list<string>
     */
    public static function unlicensedSettings(?FeaturesEnabled $features): array
    {
        if (!$features instanceof FeaturesEnabled) {
            return [];
        }

        return array_keys(array_filter(
            self::LICENSED_OPTIONS,
            static fn(string $option): bool => !$features->supportsViewSetting($option)
        ));
    }

    /**
     * The report request of a check of this journal.
     *
     * @param list<string> $submissionAutoExcludes Turnitin ids of the earlier versions of the paper
     */
    public function similarityRequest(array $submissionAutoExcludes = []): SimilarityRequest
    {
        return new SimilarityRequest(
            submissionAutoExcludes: $submissionAutoExcludes,
            addToIndex: $this->addToIndex,
            viewSettings: $this->viewSettings
        );
    }

    private static function smallMatches(mixed $value, int $default): int
    {
        if (is_int($value)) {
            $words = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $words = (int)$value;
        } else {
            return $default;
        }

        return $words <= self::MAX_SMALL_MATCHES ? $words : $default;
    }
}
