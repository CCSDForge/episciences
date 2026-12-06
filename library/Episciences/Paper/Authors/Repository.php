<?php
declare(strict_types=1);

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Episciences\AppRegistry;
use Episciences\Paper\Authors\AuthorListMerger;
use Episciences\Paper\WriteFailure;

class Episciences_Paper_Authors_Repository
{
    private const JSON_DECODE_FLAGS = JSON_THROW_ON_ERROR;
    private const JSON_ENCODE_FLAGS = JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const JSON_MAX_DEPTH = 512;

    private static ?CacheItemPoolInterface $_cachePool = null;

    /**
     * Set the cache pool (useful for dependency injection in tests)
     */
    public static function setCachePool(CacheItemPoolInterface $cachePool): void
    {
        self::$_cachePool = $cachePool;
    }

    /**
     * Get the cache pool (ArrayAdapter by default)
     */
    public static function getCachePool(): CacheItemPoolInterface
    {
        if (self::$_cachePool === null) {
            self::$_cachePool = new ArrayAdapter();
        }
        return self::$_cachePool;
    }

    /**
     * Rows of the paper: its reference row (DOCID NULL, the authors of the latest version) and the rows
     * kept for former versions whose authors differ (DOCID set)
     *
     * @return array<int|string, array<string, mixed>> raw rows, indexed by idauthors
     */
    private static function getAllRowsByPaperId(int $paperId): array
    {
        $cachePool = self::getCachePool();
        $cacheKey = self::cacheKey($paperId);
        $cacheItem = $cachePool->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $select = $db->select()->from(T_PAPER_AUTHORS)->where('PAPERID = ?', $paperId);
            $data = $db->fetchAssoc($select);
            $cacheItem->set($data);
            $cachePool->save($cacheItem);
        }

        return $cacheItem->get();
    }

    /**
     * Reference row of the paper: the authors of its latest version
     *
     * @return array<int|string, array<string, mixed>> raw rows from the paper_authors table
     */
    public static function getAuthorByPaperId(int $paperId): array
    {
        return array_filter(
            self::getAllRowsByPaperId($paperId),
            static fn(array $row): bool => ($row['docid'] ?? null) === null
        );
    }

    /**
     * Row of a version of the paper: the one kept for this version if its authors differ from the latest
     * version, otherwise the reference row
     *
     * @return array<string, mixed>|null raw row, null when no author is stored for the paper
     */
    public static function getRowForVersion(int $paperId, ?int $docId = null): ?array
    {
        $rows = self::getAllRowsByPaperId($paperId);

        if ($docId !== null) {
            foreach ($rows as $row) {
                if (isset($row['docid']) && (int)$row['docid'] === $docId) {
                    return $row;
                }
            }
        }

        foreach ($rows as $row) {
            if (($row['docid'] ?? null) === null) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether the authors of this version were kept apart, because they differ from the latest version
     */
    public static function hasOwnRowForVersion(int $paperId, int $docId): bool
    {
        $row = self::getRowForVersion($paperId, $docId);

        return $row !== null && isset($row['docid']);
    }

    /**
     * Decode the authors JSON for a given paper
     *
     * @param int|null $docId version of the paper; null for the latest version
     * @return array<int, array<string, mixed>> decoded authors data
     * @throws JsonException
     */
    public static function getDecodedAuthors(int $paperId, ?int $docId = null): array
    {
        $row = self::getRowForVersion($paperId, $docId);

        if ($row === null) {
            return [];
        }

        $decodedAuthors = json_decode((string) $row['authors'], true, self::JSON_MAX_DEPTH, self::JSON_DECODE_FLAGS);

        return is_array($decodedAuthors) ? $decodedAuthors : [];
    }

    private static function cacheKey(int $paperId): string
    {
        return 'authors_paper_' . $paperId;
    }

    /**
     * Find the affiliations of a specific author within a paper
     *
     * @param int $authorIndex 0-based index of the author in the JSON array
     * @return array<int, mixed>|string affiliations array, or empty string if not found
     * @throws JsonException
     */
    public static function findAffiliationsOneAuthorByPaperId(int $paperId, int $authorIndex): array|string
    {
        $decodedAuthors = self::getDecodedAuthors($paperId);

        return $decodedAuthors[$authorIndex]['affiliation'] ?? '';
    }

    /**
     * Insert one or more author records
     *
     * @param array<int, array<string, mixed>|Episciences_Paper_Authors> $authors array of Episciences_Paper_Authors instances or associative arrays
     * @return int number of affected rows
     */
    public static function insert(array $authors): int
    {
        return WriteFailure::reportAsWarning(__METHOD__, static fn(): int => self::insertOrFail($authors));
    }

    /**
     * Same as insert(), but a database failure is thrown: the processing that follows the save of a paper
     * reports it (Episciences_Submit::processSavedPaper())
     *
     * @param array<int, array<string, mixed>|Episciences_Paper_Authors> $authors array of Episciences_Paper_Authors instances or associative arrays
     * @return int number of affected rows
     * @throws Zend_Db_Exception
     */
    public static function insertOrFail(array $authors): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $quotedValues = [];
        $affectedRows = 0;

        foreach ($authors as $authorData) {
            if (!($authorData instanceof Episciences_Paper_Authors)) {
                $authorData = new Episciences_Paper_Authors($authorData);
            }
            $quotedValues[] = '(' . $db->quote($authorData->getAuthors()) . ',' . $db->quote($authorData->getPaperId()) . ')';
        }

        $sql = 'INSERT INTO ' . $db->quoteIdentifier(T_PAPER_AUTHORS) . ' (`authors`,`paperId`) VALUES ';

        if ($quotedValues !== []) {
            /** @var Zend_Db_Statement_Interface $result */
            $result = $db->query($sql . implode(', ', $quotedValues));
            $affectedRows = $result->rowCount();
            // Invalidate cache for inserted papers
            $cachePool = self::getCachePool();
            foreach ($authors as $authorData) {
                if ($authorData instanceof Episciences_Paper_Authors) {
                    $pId = $authorData->getPaperId();
                } else {
                    $pId = $authorData['paperId'] ?? $authorData['paperid'] ?? null;
                }
                if ($pId !== null) {
                    $cachePool->deleteItem(self::cacheKey((int)$pId));
                }
            }
        }

        return $affectedRows;
    }

    /**
     * Update an existing author record: the row given by its id, otherwise the reference row of the paper
     * (the rows kept for former versions are left as they are)
     *
     * A database failure is thrown, not returned as 0: an interactive caller would read 0 as "nothing changed".
     * The callers that run after the save of a paper catch it (Episciences_Submit).
     *
     * @return int number of affected rows
     * @throws Zend_Db_Exception
     */
    public static function update(Episciences_Paper_Authors $authorEntity): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $where = [];

        $authorId = $authorEntity->getAuthorId();
        if ($authorId !== null) {
            $where['idauthors = ?'] = $authorId;
        } else {
            $where[] = 'docid IS NULL';
        }
        $where['paperid = ?'] = $authorEntity->getPaperId();

        $values = [
            'authors' => $authorEntity->getAuthors()
        ];

        $affectedRows = $db->update(T_PAPER_AUTHORS, $values, $where);
        $pId = $authorEntity->getPaperId();
        if ($pId !== null) {
            self::getCachePool()->deleteItem(self::cacheKey($pId));
        }

        return $affectedRows;
    }

    /**
     * Delete all author records for a given paper
     *
     * @return bool true if at least one row was deleted
     */
    public static function deleteAuthorsByPaperId(int $paperId): bool
    {
        if ($paperId < 1) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $deleted = $db->delete(T_PAPER_AUTHORS, ['paperid = ?' => $paperId]) > 0;
        if ($deleted) {
            self::getCachePool()->deleteItem(self::cacheKey($paperId));
        }
        return $deleted;
    }

    /**
     * Copy authors from paper metadata into the authors table
     *
     * For HAL papers, authors are built from the HAL TEI (middle names, ORCID, affiliations with ROR)
     * when it lists the same authors as the OAI-DC metadata.
     *
     * @return int number of inserted rows
     */
    public static function insertFromPaper(Episciences_Paper $paper): int
    {
        return WriteFailure::reportAsWarning(
            __METHOD__,
            static fn(): int => self::insertFromPaperOrFail($paper),
            0,
            Zend_Db_Exception::class
        );
    }

    /**
     * Same as insertFromPaper(), but a database failure is thrown: the processing that follows the save of a paper
     * reports it (Episciences_Submit::processSavedPaper())
     *
     * @return int number of inserted rows
     * @throws Zend_Db_Exception
     */
    public static function insertFromPaperOrFail(Episciences_Paper $paper): int
    {
        $paperId = $paper->getPaperid();

        if (self::getAuthorByPaperId($paperId) !== []) {
            return 0;
        }

        return self::insertOrFail([
            [
                'authors' => json_encode(self::buildFromPaper($paper), self::JSON_ENCODE_FLAGS),
                'paperId' => $paperId
            ]
        ]);
    }

    /**
     * Update the authors of a paper from its repository, when its latest version is saved or its metadata are
     * updated. The repository list wins (authors, order, names); the ORCID and affiliations already stored are
     * kept for the same authors (AuthorListMerger). When the list of authors changes, the former versions keep
     * a row of their own with the former list.
     * Nothing is written for a version that is not the latest one, nor when the repository gives no author.
     *
     * @param array<int|string, array<string, mixed>>|null $repositoryAuthors authors given by the repository
     *        (contributors enrichment); null to build them from the paper metadata (OAI-DC, HAL TEI)
     * @return int number of affected rows
     */
    public static function syncFromPaper(Episciences_Paper $paper, ?array $repositoryAuthors = null): int
    {
        return WriteFailure::reportAsWarning(
            __METHOD__,
            static fn(): int => self::syncFromPaperOrFail($paper, $repositoryAuthors),
            0,
            Zend_Db_Exception::class
        );
    }

    /**
     * Same as syncFromPaper(), but a database failure is thrown: the processing that follows the save of a paper,
     * and the update of its record, report it
     *
     * @param array<int|string, array<string, mixed>>|null $repositoryAuthors see syncFromPaper()
     * @return int number of affected rows
     * @throws Zend_Db_Exception
     * @throws JsonException
     */
    public static function syncFromPaperOrFail(Episciences_Paper $paper, ?array $repositoryAuthors = null): int
    {
        $sync = self::prepareSync($paper, $repositoryAuthors);

        if ($sync === null) {
            return 0;
        }

        $paperId = $paper->getPaperid();
        $json = json_encode($sync['authors'], self::JSON_ENCODE_FLAGS | JSON_THROW_ON_ERROR);

        if ($sync['row'] === null) {
            return self::insertOrFail([['authors' => $json, 'paperId' => $paperId]]);
        }

        if ($sync['authors'] == $sync['stored']) {
            return 0;
        }

        $affectedRows = 0;

        if (!AuthorListMerger::haveSameFamilyNames($sync['stored'], $sync['authors'])) {
            $affectedRows += self::keepRowForFormerVersions($paperId, (int)$paper->getDocid(), (string)$sync['row']['authors']);
        }

        $reference = new Episciences_Paper_Authors(['authors' => $json, 'paperId' => $paperId]);
        $reference->setAuthorsId((int)$sync['row']['idauthors']);
        $affectedRows += self::update($reference);

        self::recordSync($paperId, $sync['stored'], $sync['authors']);

        return $affectedRows;
    }

    /**
     * Authors the synchronization would store, without writing them (dry run)
     *
     * @return list<array<string, mixed>>|null null when nothing would be synchronized
     * @throws JsonException
     */
    public static function previewSync(Episciences_Paper $paper): ?array
    {
        $sync = self::prepareSync($paper, null);

        if ($sync === null) {
            return null;
        }

        if ($sync['stored'] !== null && $sync['authors'] != $sync['stored']) {
            self::recordSync($paper->getPaperid(), $sync['stored'], $sync['authors']);
        }

        return $sync['authors'];
    }

    /**
     * @param array<int|string, array<string, mixed>>|null $repositoryAuthors
     * @return array{authors: list<array<string, mixed>>, stored: array<int|string, array<string, mixed>>|null, row: array<string, mixed>|null}|null
     * @throws JsonException
     */
    private static function prepareSync(Episciences_Paper $paper, ?array $repositoryAuthors): ?array
    {
        $paperId = $paper->getPaperid();

        if ($paperId <= 0 || (int)$paper->getDocid() <= 0 || !$paper->isLatestVersion()) {
            return null;
        }

        $repositoryAuthors ??= self::buildFromPaper($paper);

        if ($repositoryAuthors === []) {
            return null;
        }

        $row = self::getRowForVersion($paperId);

        if ($row === null) {
            return ['authors' => array_values($repositoryAuthors), 'stored' => null, 'row' => null];
        }

        $stored = self::getDecodedAuthors($paperId);

        $authors = AuthorListMerger::merge($stored, $repositoryAuthors, $orcidConflicts);

        // Reported even when nothing changes: the stored ORCID is kept, the journal may check it
        foreach ($orcidConflicts as $conflict) {
            Episciences_Paper_Authors_EnrichmentService::recordCorrection('ORCID conflict: ' . $conflict);
            AppRegistry::getMonoLogger()?->warning(sprintf('Paper %d: ORCID conflict: %s', $paperId, $conflict));
        }

        return ['authors' => $authors, 'stored' => $stored, 'row' => $row];
    }

    /**
     * The author list changes: the former versions that have no row of their own keep the current list
     *
     * @return int number of inserted rows
     * @throws Zend_Db_Exception
     */
    private static function keepRowForFormerVersions(int $paperId, int $latestDocId, string $authorsJson): int
    {
        $keptDocIds = [];

        foreach (self::getAllRowsByPaperId($paperId) as $row) {
            if (isset($row['docid'])) {
                $keptDocIds[(int)$row['docid']] = true;
            }
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $values = [];

        foreach (Episciences_PapersManager::getDocIdsFromPaperId($paperId) as $version) {
            $docId = (int)$version['DOCID'];

            if ($docId !== $latestDocId && !isset($keptDocIds[$docId])) {
                $values[] = '(' . $db->quote($authorsJson) . ',' . $db->quote($paperId) . ',' . $db->quote($docId) . ')';
            }
        }

        if ($values === []) {
            return 0;
        }

        /** @var Zend_Db_Statement_Interface $result */
        $result = $db->query(
            'INSERT INTO ' . $db->quoteIdentifier(T_PAPER_AUTHORS) . ' (`authors`,`paperid`,`docid`) VALUES ' . implode(', ', $values)
        );
        self::getCachePool()->deleteItem(self::cacheKey($paperId));

        AppRegistry::getMonoLogger()?->info(sprintf(
            'Paper %d: authors of %d former version(s) kept apart, the author list changes',
            $paperId,
            count($values)
        ));

        return $result->rowCount();
    }

    /**
     * @param array<int|string, array<string, mixed>> $stored
     * @param list<array<string, mixed>> $authors
     */
    private static function recordSync(int $paperId, array $stored, array $authors): void
    {
        $before = AuthorListMerger::describe($stored);
        $after = AuthorListMerger::describe($authors);
        $message = $before === $after
            ? 'Authors synchronized with the repository (ORCID, affiliations): ' . $after
            : 'Authors synchronized with the repository: ' . $before . ' -> ' . $after;

        Episciences_Paper_Authors_EnrichmentService::recordCorrection($message);
        AppRegistry::getMonoLogger()?->info(sprintf('Paper %d: %s', $paperId, $message));
    }

    /**
     * Build the author records of a paper from its metadata, without writing them
     *
     * @return array<int, array<string, mixed>> authors ready for DB storage
     */
    public static function buildFromPaper(Episciences_Paper $paper): array
    {
        $metadataAuthors = $paper->getMetadata('authors');
        $formattedAuthors = [];

        foreach ($metadataAuthors as $rawAuthor) {
            $fullname = Episciences_Tools::reformatOaiDcAuthor($rawAuthor);
            $nameParts = explode(', ', $rawAuthor);

            $formattedAuthors[] = [
                'fullname' => $fullname,
                'given' => $nameParts[1] ?? null,
                'family' => $nameParts[0]
            ];
        }

        if (Episciences_Repositories::isFromHalRepository((int)$paper->getRepoid())) {
            $formattedAuthors = self::buildFromHalTei($paper, $formattedAuthors);
        }

        return $formattedAuthors;
    }

    /**
     * Replace OAI-DC authors with HAL TEI authors; keep the DC authors if the TEI cannot be used
     *
     * @param array<int, array<string, mixed>> $dcAuthors authors built from OAI-DC metadata
     * @return array<int, array<string, mixed>>
     */
    private static function buildFromHalTei(Episciences_Paper $paper, array $dcAuthors): array
    {
        try {
            $teiAuthors = Episciences_Paper_Authors_EnrichmentService::getHalTeiAuthors(
                (string)$paper->getIdentifier(),
                (int)$paper->getVersion()
            );
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            AppRegistry::getMonoLogger()?->warning('HAL TEI unavailable for paper ' . $paper->getPaperid() . ': ' . $e->getMessage());
            return $dcAuthors;
        }

        return Episciences_Paper_Authors_EnrichmentService::buildAuthorsFromHalTei($dcAuthors, $teiAuthors);
    }

    /**
     * Ensure an author record exists for a paper; insert from metadata if missing
     *
     * @throws Zend_Db_Statement_Exception
     */
    public static function verifyExistOrInsert(int $docId, int $paperId): void
    {
        WriteFailure::reportAsWarning(
            __METHOD__,
            static fn(): int => self::verifyExistOrInsertOrFail($docId, $paperId),
            0,
            Zend_Db_Exception::class
        );
    }

    /**
     * Same as verifyExistOrInsert(), but a database failure is thrown: the update of the record of a paper
     * reports it (Episciences_PapersManager::updateRecordData())
     *
     * @return int number of inserted rows
     * @throws Zend_Db_Exception
     */
    public static function verifyExistOrInsertOrFail(int $docId, int $paperId): int
    {
        if (self::getAuthorByPaperId($paperId) !== []) {
            return 0;
        }

        $paper = Episciences_PapersManager::get($docId, false);

        return $paper instanceof Episciences_Paper ? self::insertFromPaperOrFail($paper) : 0;
    }
}
