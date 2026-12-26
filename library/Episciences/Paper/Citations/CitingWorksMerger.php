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
 *     two published versions with distinct DOIs (conference paper and its extended journal
 *     version) are two works and both are kept;
 *  4. the cited paper itself (same DOI or same OpenAlex ID) is dropped.
 *
 * mergeByIdentifier() applies rules 1, 2 and 4, collapseByTitle() rule 3: the caller fetches the
 * metadata of the OpenCitations-only DOIs in between, otherwise their title is unknown.
 *
 * @phpstan-type MergedEntry array{doi: string, openalex: array<string, mixed>|null}
 */
final class CitingWorksMerger
{
    /** Shorter normalized titles ("Editorial", "Introduction"...) never merge distinct works. */
    public const int MIN_TITLE_LENGTH = 20;

    private const string ARXIV_DOI_PREFIX = '10.48550/';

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
        return $this->collapseByTitle($this->mergeByIdentifier($citedDoi, $citedWorkId, $openCitationsDois, $openAlexWorks));
    }

    /**
     * Rules 1, 2 and 4 only: one entry per DOI or OpenAlex ID, without the cited paper.
     *
     * @param list<string> $openCitationsDois citing DOIs from OpenCitations
     * @param list<array<string, mixed>> $openAlexWorks citing works from OpenAlex (cites: query)
     * @return list<MergedEntry> openalex = null means "metadata to fetch with fetchMetadata()"
     */
    public function mergeByIdentifier(string $citedDoi, ?string $citedWorkId, array $openCitationsDois, array $openAlexWorks): array
    {
        $citedKey = Episciences_DoiTools::toKey($citedDoi);

        $entries = $this->indexOpenAlexWorks($openAlexWorks, $citedKey, (string) $citedWorkId);
        $entries = $this->addOpenCitationsDois($entries, $openCitationsDois, $citedKey);

        return array_values($entries);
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
            $doi    = Episciences_DoiTools::normalize(self::stringField($work, 'doi'));
            $workId = OpenAlexApiClient::shortWorkId(self::stringField($work, 'id'));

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
     * Rule 3: keep one entry per normalized title, the best ranked one, at the place of the first one.
     * Entries without known title (metadata not fetched) are never collapsed, and a published
     * version never replaces nor absorbs another published version.
     *
     * @param list<MergedEntry> $entries
     * @return list<MergedEntry>
     */
    public function collapseByTitle(array $entries): array
    {
        $result = [];
        $slotByTitle = [];

        foreach ($entries as $entry) {
            $title = self::normalizeTitle(self::stringField($entry['openalex'] ?? [], 'title'));
            $slot  = $slotByTitle[$title] ?? null;

            if (mb_strlen($title) < self::MIN_TITLE_LENGTH || $slot === null || self::bothPublished($entry, $result[$slot])) {
                $slotByTitle[$title] ??= count($result);
                $result[] = $entry;
                continue;
            }

            if (self::rank($entry) < self::rank($result[$slot])) {
                $result[$slot] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param MergedEntry $entry
     * @param MergedEntry $other
     */
    private static function bothPublished(array $entry, array $other): bool
    {
        return self::rank($entry) === self::RANK_PUBLISHED && self::rank($other) === self::RANK_PUBLISHED;
    }

    /**
     * @param array<mixed> $data
     */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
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
        $isPreprint = $entry['openalex'] !== null
            && CitingWorkType::fromOpenAlex($entry['openalex']) === CitingWorkType::POSTED_CONTENT;

        return $isArxiv || $isPreprint ? self::RANK_PREPRINT : self::RANK_PUBLISHED;
    }
}
