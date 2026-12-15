<?php
declare(strict_types=1);

use Episciences\Paper\Citations\CitingWorksMerger;
use Episciences\Paper\Citations\CitingWorkType;

/**
 * Orchestrates the citation data enrichment pipeline.
 *
 * Flow: OpenCitations citing DOIs + OpenAlex citing works → merge without duplicates
 *       → OpenAlex metadata → Crossref location → DB upsert
 * All logging and CLI output is delegated to Episciences_Paper_Citations_Logger.
 */
class Episciences_Paper_Citations_EnrichmentService
{
    private const JSON_ENCODE_FLAGS = JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

    /**
     * Merge the citing works of OpenCitations and OpenAlex into one list without duplicates.
     * The OpenAlex metadata of the DOIs found by OpenCitations only is fetched before the title
     * comparison (cached: formatAndStore() makes no new request for them).
     *
     * @param string $citedDoi DOI of the cited paper
     * @param array<int, array<string, string>> $openCitationsRows rows from the OpenCitations API
     * @param list<array<string, mixed>> $openAlexWorks works from OpenAlexApiClient::fetchCitingWorks()
     * @param string|null $workId OpenAlex ID of the cited paper
     * @return list<array{doi: string, openalex: array<string, mixed>|null}>
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public static function mergeCitingWorks(string $citedDoi, array $openCitationsRows, array $openAlexWorks, ?string $workId): array
    {
        $openCitationsDois = array_values(array_filter(
            Episciences_OpencitationsTools::cleanDoisCitingFound($openCitationsRows),
            static fn (string $doi): bool => $doi !== ''
        ));

        $merger  = new CitingWorksMerger();
        $entries = $merger->mergeByIdentifier($citedDoi, $workId, $openCitationsDois, $openAlexWorks);

        return $merger->collapseByTitle(array_map(self::withMetadata(...), $entries));
    }

    /**
     * Fill the OpenAlex metadata of an entry found by OpenCitations only; left null when OpenAlex
     * has none (formatAndStore() tries again and skips it).
     *
     * @param array{doi: string, openalex: array<string, mixed>|null} $entry
     * @return array{doi: string, openalex: array<string, mixed>|null}
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private static function withMetadata(array $entry): array
    {
        if ($entry['openalex'] !== null) {
            return $entry;
        }

        $metadata = Episciences_OpenalexTools::getMetadataOpenAlexByDoi($entry['doi']);
        if ($metadata !== null && $metadata !== [] && reset($metadata) !== '') {
            $entry['openalex'] = $metadata;
        }

        return $entry;
    }

    /**
     * Format the merged citing works (OpenAlex metadata fetched when missing) and upsert them.
     *
     * With $partial (one of the two sources failed), the list is stored only when it is at least
     * as long as the stored one: a source outage never shortens "Cited by", the next complete run
     * fills the gap.
     *
     * @param list<array{doi: string, openalex: array<string, mixed>|null}> $merged from mergeCitingWorks()
     * @param int $docId paper document identifier
     * @param bool $partial true when the list comes from one source only
     * @return bool false when a partial list was not stored because it is shorter than the stored one
     * @throws JsonException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public static function formatAndStore(array $merged, int $docId, bool $partial = false): bool
    {
        $entries = [];

        foreach ($merged as $citingWork) {
            $entry = $citingWork['openalex'] === null
                ? self::fetchAndFormat($citingWork['doi'])
                : self::formatEntry($citingWork['openalex'], $citingWork['doi']);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        if ($partial && count($entries) < self::storedEntryCount($docId)) {
            Episciences_Paper_Citations_Logger::log('Partial citation list for doc ' . $docId . ' shorter than the stored one, not saved');
            return false;
        }

        self::persist($entries, $docId);

        return true;
    }

    /**
     * Number of "Cited by" entries stored for a paper (source OpenCitations, which holds the merged list).
     */
    public static function storedEntryCount(int $docId): int
    {
        foreach (Episciences_Paper_Citations_Repository::findByDocId($docId) as $row) {
            if ((int) ($row['source_id'] ?? 0) !== (int) Episciences_Repositories::OPENCITATIONS_ID) {
                continue;
            }
            try {
                $decoded = json_decode((string) ($row['citation'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return 0;
            }
            return is_array($decoded) ? count($decoded) : 0;
        }

        return 0;
    }

    /**
     * Fetch the OpenAlex metadata of a citing DOI and format it as one citation entry.
     *
     * @return array<string, mixed>|null null when OpenAlex has no data for this DOI
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public static function fetchAndFormat(string $doiWhoCite): ?array
    {
        $metadataInfoCitation = Episciences_OpenalexTools::getMetadataOpenAlexByDoi($doiWhoCite);

        if ($metadataInfoCitation === null) {
            Episciences_Paper_Citations_Logger::log('OpenAlex returned no data for citing DOI ' . $doiWhoCite . ', skipping');
            return null;
        }

        Episciences_Paper_Citations_Logger::log('OpenAlex metadata retrieved for DOI ' . $doiWhoCite);

        if (reset($metadataInfoCitation) === '') {
            return null;
        }

        return self::formatEntry($metadataInfoCitation, $doiWhoCite);
    }

    /**
     * Format OpenAlex (+ Crossref) metadata of a citing work into one citation entry.
     * Key order is stable (type, author, year, title, event_place, source_title, volume,
     * issue, page, doi, oa_link): the view renders the keys in this order.
     *
     * @param array<string, mixed> $openAlex decoded OpenAlex metadata of the citing work
     * @param string $doiWhoCite DOI of the citing work, '' when it has none (no Crossref call then)
     * @return array<string, mixed>
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public static function formatEntry(array $openAlex, string $doiWhoCite): array
    {
        $typeCrossref = CitingWorkType::fromOpenAlex($openAlex);

        /** @var array{source_title: string, oa_link: string}|string $bestOaInfo */
        $bestOaInfo = Episciences_OpenalexTools::getBestOaInfo(
            $openAlex['primary_location'] ?? null,
            $openAlex['locations'] ?? [],
            $openAlex['best_oa_location'] ?? null
        );

        $crossrefLocation = '';
        $eventPlace       = '';
        if ($doiWhoCite !== '') {
            $crossrefLocation = Episciences_CrossrefTools::getLocationFromCrossref($bestOaInfo, $doiWhoCite);
            $eventPlace       = Episciences_CrossrefTools::getEventPlace($typeCrossref, $doiWhoCite);
        }

        // getLocationFromCrossref() only answers when OpenAlex has no location ($bestOaInfo === '').
        $openAlexLocation = is_array($bestOaInfo) ? $bestOaInfo : ['source_title' => '', 'oa_link' => ''];
        $sourceTitle      = $crossrefLocation !== '' ? $crossrefLocation : $openAlexLocation['source_title'];
        $oaLink           = $crossrefLocation === '' ? $openAlexLocation['oa_link'] : '';

        // OpenAlex may return null for biblio when no bibliographic data is available
        $biblio = $openAlex['biblio'] ?? [];

        return [
            'type'         => $typeCrossref,
            'author'       => Episciences_OpenalexTools::getAuthors($openAlex['authorships'] ?? []),
            'year'         => $openAlex['publication_year'] ?? null,
            'title'        => $openAlex['title'] ?? '',
            'event_place'  => $eventPlace,
            'source_title' => Episciences_OpenalexTools::removeHalStringFromLocation($sourceTitle),
            'volume'       => $biblio['volume'] ?? '',
            'issue'        => $biblio['issue'] ?? '',
            'page'         => Episciences_OpenalexTools::getPages($biblio['first_page'] ?? null, $biblio['last_page'] ?? null),
            'doi'          => $doiWhoCite,
            'oa_link'      => $oaLink,
        ];
    }

    /**
     * JSON-encode the metadata accumulator and upsert it into the database for the given document.
     *
     * @param list<array<string, mixed>> $globalInfoMetadata citation entries to persist
     * @param int $docId paper document identifier
     * @throws JsonException
     */
    public static function persist(array $globalInfoMetadata, int $docId): void
    {
        if ($docId <= 0 || $globalInfoMetadata === []) {
            Episciences_Paper_Citations_Logger::log('No enriched metadata for doc ' . $docId . ', skipping save (OpenAlex returned no data for all citing DOIs)');
            return;
        }

        $globalInfoMetaAsJson = json_encode($globalInfoMetadata, self::JSON_ENCODE_FLAGS);

        Episciences_Paper_Citations_Logger::log($globalInfoMetaAsJson);

        $citationObject = (new Episciences_Paper_Citations())
            ->setCitation($globalInfoMetaAsJson)
            ->setDocId($docId)
            ->setSourceId((int) Episciences_Repositories::OPENCITATIONS_ID);

        if (Episciences_Paper_Citations_Repository::insert([$citationObject]) >= 1) {
            Episciences_Paper_Citations_Logger::log('Citations saved for doc ' . $docId);
        } else {
            Episciences_Paper_Citations_Logger::log('Citations unchanged for doc ' . $docId);
        }
    }
}
