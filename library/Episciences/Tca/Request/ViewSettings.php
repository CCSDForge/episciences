<?php

declare(strict_types=1);

namespace Episciences\Tca\Request;

use InvalidArgumentException;

/**
 * Exclusions applied to a similarity report (view_settings of PUT /submissions/{id}/similarity, spec §4.5.1).
 *
 * The defaults are those of the spec; Lot 2 lets each journal change them.
 * Only the options below are sent: Turnitin applies its own default (false) to the others.
 */
final readonly class ViewSettings
{
    public const int DEFAULT_SMALL_MATCHES = 8;

    /**
     * @param bool $excludePreprints essential for overlay journals: the manuscript is usually already public on
     *                               arXiv, HAL or bioRxiv and would otherwise score close to 100 %
     * @param int $excludeSmallMatches minimum number of words for a match to count
     */
    public function __construct(
        public bool $excludePreprints = true,
        public bool $excludeBibliography = true,
        public bool $excludeQuotes = true,
        public int $excludeSmallMatches = self::DEFAULT_SMALL_MATCHES
    ) {
        if ($excludeSmallMatches < 0) {
            throw new InvalidArgumentException('The small matches threshold must not be negative.');
        }
    }

    /** @return array{exclude_preprints: bool, exclude_bibliography: bool, exclude_quotes: bool, exclude_small_matches: int} */
    public function toArray(): array
    {
        return [
            'exclude_preprints' => $this->excludePreprints,
            'exclude_bibliography' => $this->excludeBibliography,
            'exclude_quotes' => $this->excludeQuotes,
            'exclude_small_matches' => $this->excludeSmallMatches,
        ];
    }

    /**
     * Boolean exclusions switched on, which the license must cover to take effect.
     * exclude_small_matches is a threshold, not an exclusion flag: features-enabled reports it too,
     * so it is checked whenever it is set.
     *
     * @return list<string>
     */
    public function requestedOptions(): array
    {
        $options = array_keys(array_filter([
            'exclude_preprints' => $this->excludePreprints,
            'exclude_bibliography' => $this->excludeBibliography,
            'exclude_quotes' => $this->excludeQuotes,
        ]));

        if ($this->excludeSmallMatches > 0) {
            $options[] = 'exclude_small_matches';
        }

        return $options;
    }
}
