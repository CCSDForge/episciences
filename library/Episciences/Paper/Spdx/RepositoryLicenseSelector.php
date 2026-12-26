<?php

declare(strict_types=1);

namespace Episciences\Paper\Spdx;

/**
 * Chooses the license of a paper among the licenses found in the metadata of its repository
 * (e.g. the terms of use of a Dataverse dataset, several dc:rights):
 * - addresses that are not recognized as licenses (e.g. a link to a license file) are ignored when a recognized
 *   license is also found;
 * - a single license (several mentions of the same license count once): this license;
 * - several licenses: only those matching the type of the paper are kept (software licenses for a software,
 *   data and content licenses otherwise), and the remaining license is chosen if it is the only one;
 * - otherwise none: the journal chooses the license (the "Missing license" alert asks for it).
 */
final class RepositoryLicenseSelector
{
    /** Key prefix of the licenses that are not recognized as SPDX codes */
    private const string URL_KEY_PREFIX = 'url:';

    /** SPDX codes of the data and content licenses (Creative Commons, open data licenses, repository licenses) */
    private const string CONTENT_LICENSE_PATTERN = '/^(CC-|CC0-|ODbL-|ODC-|PDDL-|Etalab-|LicenseRef-)/i';

    public function __construct(private readonly LicenseSpdxResolver $resolver)
    {
    }

    /**
     * @param list<string> $candidates licenses as stored (URL or reference of an SPDX code), in the order of the repository
     * @return string|null the chosen candidate, null if none can be chosen
     */
    public function select(array $candidates, bool $isSoftware): ?string
    {
        $byKey = $this->groupByKey($candidates);
        $recognized = array_filter($byKey, $this->isSpdxCode(...), ARRAY_FILTER_USE_KEY);

        if ($recognized !== []) {
            $byKey = $recognized;
        }

        if (count($byKey) === 1) {
            return reset($byKey);
        }

        $matching = array_filter(
            $recognized,
            static fn(string $key): bool => self::isContentLicense($key) !== $isSoftware,
            ARRAY_FILTER_USE_KEY
        );

        return count($matching) === 1 ? reset($matching) : null;
    }

    public static function isContentLicense(string $spdxCode): bool
    {
        return preg_match(self::CONTENT_LICENSE_PATTERN, $spdxCode) === 1;
    }

    /**
     * @param list<string> $candidates
     * @return array<string, string> first candidate by license: SPDX code, or normalized URL when not recognized
     */
    private function groupByKey(array $candidates): array
    {
        $byKey = [];

        foreach ($candidates as $candidate) {
            $code = $this->resolver->resolve($candidate);
            $key = $code !== LicenseSpdxResolver::NO_ASSERTION ? $code : self::URL_KEY_PREFIX . self::urlKey($candidate);
            $byKey[$key] ??= $candidate;
        }

        return $byKey;
    }

    private function isSpdxCode(string $key): bool
    {
        return !str_starts_with($key, self::URL_KEY_PREFIX);
    }

    private static function urlKey(string $url): string
    {
        $key = (string)preg_replace('#^https?://(www\.)?#', '', strtolower(trim($url)));

        return rtrim($key, '/');
    }
}
