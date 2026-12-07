<?php
declare(strict_types=1);

namespace Episciences\Paper\Citations;

use Episciences\Api\OpenAlexApiClient;
use Episciences_DoiTools;

/**
 * Merges the citing works found by OpenCitations (DOIs) and by OpenAlex ("cites:" query)
 * into one list without duplicates. No I/O.
 *
 * Rules:
 *  1. same DOI (case and spelling insensitive): one entry, the OpenAlex metadata is kept;
 *  2. a work without DOI is identified by its OpenAlex ID;
 *  3. same normalized title (at least MIN_TITLE_LENGTH characters): one entry, the published
 *     version (DOI that is neither arXiv nor a preprint) is preferred, then any DOI;
 *  4. the cited paper itself (same DOI or same OpenAlex ID) is dropped.
 *
 * @phpstan-type MergedEntry array{doi: string, openalex: array<string, mixed>|null}
 */
final class CitingWorksMerger
{
    /** Shorter normalized titles ("Editorial", "Introduction"...) never merge distinct works. */
    public const int MIN_TITLE_LENGTH = 20;

    private const string ARXIV_DOI_PREFIX = '10.48550/';
    private const string PREPRINT_TYPE_CROSSREF = 'posted-content';
    private const string PREPRINT_TYPE = 'preprint';

    private const int RANK_PUBLISHED = 0;
    private const int RANK_PREPRINT = 1;
    private const int RANK_NO_DOI = 2;

    /**
     * @param list<string> $openCitationsDois citing DOIs from OpenCitations
     * @param list<array<string, mixed>> $openAlexWorks citing works from OpenAlex (cites: query)
     * @return list<MergedEntry> openalex = null means "metadata to fetch with fetchMetadata()"
     */
    public function merge(string $citedDoi, ?string $citedWorkId, array $openCitationsDois, array $openAlexWorks): array
    {
        $citedKey = Episciences_DoiTools::toKey($citedDoi);

        $entries = $this->indexOpenAlexWorks($openAlexWorks, $citedKey, (string) $citedWorkId);
        $entries = $this->addOpenCitationsDois($entries, $openCitationsDois, $citedKey);

        return $this->collapseByTitle(array_values($entries));
    }

    /**
     * Lowercase letters and digits only.
     */
    public static function normalizeTitle(string $title): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title));
    }

    /**
     * @param list<array<string, mixed>> $works
     * @return array<string, MergedEntry> keyed by "doi:<key>" or "openalex:<ID>"
     */
    private function indexOpenAlexWorks(array $works, string $citedKey, string $citedWorkId): array
    {
        $entries = [];
        foreach ($works as $work) {
            $doi    = Episciences_DoiTools::normalize((string) ($work['doi'] ?? ''));
            $workId = OpenAlexApiClient::shortWorkId((string) ($work['id'] ?? ''));

            $key = $doi !== '' ? 'doi:' . strtolower($doi) : 'openalex:' . $workId;
            $isCitedPaper = ($doi !== '' && strtolower($doi) === $citedKey)
                || ($workId !== '' && $workId === $citedWorkId);

            if ($isCitedPaper || $key === 'openalex:' || isset($entries[$key])) {
                continue;
            }
            $entries[$key] = ['doi' => $doi, 'openalex' => $work];
        }

        return $entries;
    }

    /**
     * @param array<string, MergedEntry> $entries
     * @param list<string> $dois
     * @return array<string, MergedEntry>
     */
    private function addOpenCitationsDois(array $entries, array $dois, string $citedKey): array
    {
        foreach ($dois as $doi) {
            $doi = Episciences_DoiTools::normalize($doi);
            $key = 'doi:' . strtolower($doi);
            if ($doi === '' || strtolower($doi) === $citedKey || isset($entries[$key])) {
                continue;
            }
            $entries[$key] = ['doi' => $doi, 'openalex' => null];
        }

        return $entries;
    }

    /**
     * Keep one entry per normalized title: the best ranked one, at the place of the first one.
     * Entries without known title (OpenCitations only) are never collapsed.
     *
     * @param list<MergedEntry> $entries
     * @return list<MergedEntry>
     */
    private function collapseByTitle(array $entries): array
    {
        $result = [];
        $slotByTitle = [];

        foreach ($entries as $entry) {
            $title = self::normalizeTitle((string) ($entry['openalex']['title'] ?? ''));
            if (mb_strlen($title) < self::MIN_TITLE_LENGTH) {
                $result[] = $entry;
                continue;
            }

            if (!isset($slotByTitle[$title])) {
                $slotByTitle[$title] = count($result);
                $result[] = $entry;
                continue;
            }

            $slot = $slotByTitle[$title];
            if (self::rank($entry) < self::rank($result[$slot])) {
                $result[$slot] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param MergedEntry $entry
     */
    private static function rank(array $entry): int
    {
        if ($entry['doi'] === '') {
            return self::RANK_NO_DOI;
        }

        $isArxiv    = str_starts_with(strtolower($entry['doi']), self::ARXIV_DOI_PREFIX);
        $isPreprint = ($entry['openalex']['type'] ?? '') === self::PREPRINT_TYPE
            || ($entry['openalex']['type_crossref'] ?? '') === self::PREPRINT_TYPE_CROSSREF;

        return $isArxiv || $isPreprint ? self::RANK_PREPRINT : self::RANK_PUBLISHED;
    }
}
