<?php
declare(strict_types=1);

use Episciences\Console\ProgressAwareStreamHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;

/**
 * Symfony Console command: enrich author data (ORCID) from OpenAIRE Research Graph + HAL TEI.
 *
 * Replaces: scripts/getCreatorData.php (JournalScript)
 */
#[AsCommand(name: 'enrichment:creators', description: 'Enrich author ORCID data from OpenAIRE Research Graph and HAL TEI')]
class GetCreatorDataCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('doi', null, InputOption::VALUE_OPTIONAL, 'Process a single paper by DOI')
            ->addOption('paperid', null, InputOption::VALUE_OPTIONAL, 'Process a single paper by paper ID')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run without writing to the database')
            ->addOption('no-cache', null, InputOption::VALUE_NONE, 'Bypass cache and fetch fresh data')
            ->addOption('rvcode', null, InputOption::VALUE_REQUIRED, 'Restrict processing to one journal (RV code); ignored when --doi or --paperid is used');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $dryRun  = (bool) $input->getOption('dry-run');
        $noCache = (bool) $input->getOption('no-cache');
        $rvcode  = $input->getOption('rvcode');

        $io->title('Author data enrichment');

        $this->bootstrap();

        $logger = new Logger('creatorEnrichment');
        $logger->pushHandler(new StreamHandler(EPISCIENCES_LOG_PATH . 'creatorEnrichment_' . date('Y-m-d') . '.log', Level::Info));
        $stdoutHandler = null;
        if (!$io->isQuiet() && !$io->isSilent()) {
            $stdoutHandler = new ProgressAwareStreamHandler('php://stdout', Level::Info);
            $logger->pushHandler($stdoutHandler);
        }

        if ($dryRun) {
            $io->note('Dry-run mode enabled — no data will be written.');
        }

        $rvid = null;
        if ($rvcode !== null) {
            $review = Episciences_ReviewsManager::findByRvcode((string) $rvcode);
            if (!$review instanceof Episciences_Review) {
                $io->error("No journal found for RV code '{$rvcode}'.");
                return Command::FAILURE;
            }
            $rvid = $review->getRvid();
            $logger->info("Filtering on journal: {$rvcode} (RVID {$rvid})");
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($input->getOption('doi')) {
            $doi = (string) $input->getOption('doi');
            $select = $db->select()
                ->from(T_PAPERS, ['DOI', 'PAPERID', 'DOCID', 'IDENTIFIER', 'REPOID', 'VERSION'])
                ->where('DOI = ?', trim($doi))
                ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);
            $rows = $db->fetchAll($select);
        } elseif ($input->getOption('paperid')) {
            $paperId = (int) $input->getOption('paperid');
            $select = $db->select()
                ->from(T_PAPERS, ['DOI', 'PAPERID', 'DOCID', 'IDENTIFIER', 'REPOID', 'VERSION'])
                ->where('PAPERID = ?', $paperId)
                ->where("DOI != ''")
                ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);
            $rows = $db->fetchAll($select);
        } else {
            $select = $db->select()
                ->distinct()
                ->from(T_PAPERS, ['DOI', 'PAPERID', 'DOCID', 'IDENTIFIER', 'REPOID', 'VERSION'])
                ->where("DOI != ''")
                ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED)
                ->order('DOCID DESC');
            if ($rvid !== null) {
                $select->where('RVID = ?', $rvid);
            }
            $rows = $db->fetchAll($select);
        }

        $logger->info('Starting author enrichment for ' . count($rows) . ' papers');
        $progressBar = $io->createProgressBar(count($rows));
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();

        $oaClient = \Episciences\Api\OpenAireApiClient::create();
        $logger->info($oaClient->isAuthenticated()
            ? 'OpenAIRE: authenticated mode (client credentials configured)'
            : 'OpenAIRE: anonymous fallback mode (no client credentials configured) — throttling at 60s/request'
        );

        // Author corrections from HAL TEI, listed at the end in verbose mode: [paper ID, message]
        $corrections = [];
        // Docids whose PAPERS.DOCUMENT could not be rebuilt after their authors were updated
        $documentFailures = [];

        foreach ($rows as $value) {
            $paperId = (int) $value['PAPERID'];
            $docId   = (int) $value['DOCID'];
            $doiTrim = trim($value['DOI']);
            Episciences_Paper_Authors_EnrichmentService::resetCorrections();
            $authorsBefore = $dryRun ? [] : $this->storedAuthors($paperId);

            if ($noCache && $doiTrim !== '') {
                $cacheDir = dirname(APPLICATION_PATH) . '/cache/';
                $cacheOARG = new FilesystemAdapter('openAireResearchGraph', 0, $cacheDir);
                $cacheOARG->deleteItem(md5($doiTrim) . '.json');
                $cacheAuth = new FilesystemAdapter('enrichmentAuthors', 0, $cacheDir);
                $cacheAuth->deleteItem(md5($doiTrim) . '_creator.json');
            }

            $paper = Episciences_PapersManager::get($docId, false);

            if (!$paper instanceof Episciences_Paper) {
                // Deleted since the list was read: the other papers are processed
                $logger->warning("Paper {$paperId} (docid {$docId}) not found, skipped");
                $progressBar->advance();
                continue;
            }

            // Authors of the repository (ORCID and affiliations already stored are kept); listed only in dry-run
            $previewAuthors = $dryRun ? Episciences_Paper_Authors_Repository::previewSync($paper) : null;
            if (!$dryRun) {
                Episciences_Paper_Authors_Repository::syncFromPaper($paper);
            }

            if ($doiTrim !== '' && !$dryRun) {
                $response = $oaClient->fetchPublication($doiTrim, $paperId);

                if ($response !== null) {
                    [, , $creatorItem] = $oaClient->getCreatorCacheItem($doiTrim);
                    if (!$creatorItem->isHit()) {
                        $oaClient->putCreatorInCache($response, $doiTrim);
                        [, , $creatorItem] = $oaClient->getCreatorCacheItem($doiTrim);
                    }
                    $oaClient->insertOrcidAuthorFromCache($creatorItem, $paperId);
                }
            }

            if ((int) $value['REPOID'] === (int) Episciences_Repositories::HAL_REPO_ID) {
                $this->enrichFromHalTei($paper, Episciences_Paper::stripRefusedSuffix(trim($value['IDENTIFIER'])), (int) $value['VERSION'], $dryRun, $previewAuthors);
            }

            foreach (Episciences_Paper_Authors_EnrichmentService::getCorrections() as $correction) {
                $corrections[] = [$paperId, $correction];
            }

            if (!$dryRun) {
                // PAPERS.DOCUMENT (API, CSL export) is built from the stored authors written above
                if (!$this->refreshJsonDocument($docId, $logger)) {
                    $documentFailures[] = $docId;
                }

                try {
                    SolrIndexing::enqueueIndex($docId);
                } catch (Exception $e) {
                    $logger->error("Solr enqueue error for paper {$docId}: " . $e->getMessage());
                }

                $this->enqueueCrossrefUpdateIfAuthorsChanged($paperId, $authorsBefore);
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();

        if ($io->isVerbose()) {
            $sectionTitle = $dryRun ? 'Corrections that would be applied (repository authors, HAL TEI)' : 'Corrections applied (repository authors, HAL TEI)';
            $io->section($sectionTitle . ' (' . count($corrections) . ')');
            if ($corrections === []) {
                $io->text('No correction.');
            } else {
                $io->table(['Paper ID', 'Correction'], $corrections);
            }
        }

        if ($documentFailures !== []) {
            // The authors are stored, but the API and the CSL export still serve the former ones
            $io->error('Authors updated, but PAPERS.DOCUMENT not rebuilt for docid(s): ' . implode(', ', $documentFailures)
                . '. Run papers:update-document for them.');
            $logger->error('Author enrichment completed with PAPERS.DOCUMENT failures');

            return Command::FAILURE;
        }

        $io->success('Author data enrichment completed.');
        $logger->info('Author enrichment completed');

        return Command::SUCCESS;
    }

    /**
     * The authors, their ORCID and affiliations are part of the Crossref metadata: queues a Crossref
     * update of the paper when the enrichment changed them. A no-op unless automatic updates are on
     * and the DOI of the paper is registered at Crossref.
     *
     * @param list<string> $authorsBefore the author rows read before the enrichment
     */
    private function enqueueCrossrefUpdateIfAuthorsChanged(int $paperId, array $authorsBefore): void
    {
        if ($this->storedAuthors($paperId) !== $authorsBefore) {
            CrossrefDeposit::enqueueUpdate($paperId);
        }
    }

    /**
     * The author rows of the paper as stored, read from the database rather than from the authors
     * cache, which some enrichment writes do not refresh.
     *
     * @return list<string>
     */
    private function storedAuthors(int $paperId): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($db === null) {
            return [];
        }

        $select = $db->select()
            ->from(T_PAPER_AUTHORS, ['authors'])
            ->where('paperid = ?', $paperId)
            ->order('idauthors ASC');

        return array_values(array_map(strval(...), $db->fetchCol($select)));
    }

    /**
     * @return bool false when PAPERS.DOCUMENT could not be rebuilt (logged)
     */
    private function refreshJsonDocument(int $docId, Logger $logger): bool
    {
        try {
            if (Episciences_PapersManager::updateJsonDocumentData($docId)) {
                return true;
            }
            $logger->error("DOCUMENT update failed for docid {$docId} after the authors update");
        } catch (\Throwable $e) {
            $logger->error("DOCUMENT update failed for docid {$docId}: " . $e::class . ': ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Merge HAL TEI data (names, ORCID, affiliations) into the paper authors.
     * In dry-run mode the corrections are computed (and listed with -v) but not written;
     * the paper is then evaluated on the authors the synchronization with the repository would store.
     *
     * @param list<array<string, mixed>>|null $previewAuthors dry-run: authors the synchronization would store
     * @throws JsonException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function enrichFromHalTei(Episciences_Paper $paper, string $identifier, int $version, bool $dryRun, ?array $previewAuthors = null): void
    {
        $paperId = $paper->getPaperid();
        $selectAuthor = Episciences_Paper_Authors_Repository::getAuthorByPaperId($paperId);
        $dbAuthors = $dryRun && $previewAuthors !== null
            ? $previewAuthors
            : Episciences_Paper_Authors_Repository::getDecodedAuthors($paperId);

        $teiAuthors = Episciences_Paper_Authors_EnrichmentService::getHalTeiAuthors($identifier, $version);

        if ($teiAuthors === []) {
            return;
        }

        $enrichedAuthors = Episciences_Paper_Authors_EnrichmentService::mergeInfoDbAndInfoTei($dbAuthors, $teiAuthors);

        if ($dryRun || $selectAuthor === []) {
            return;
        }

        $newAuthorInfos = new Episciences_Paper_Authors();
        $newAuthorInfos->setAuthors(json_encode($enrichedAuthors, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT));
        $newAuthorInfos->setPaperId($paperId);
        // Not restricted to a single idauthors: the reference row of the paper (DOCID NULL), the rows kept
        // for former versions are left as they are.
        Episciences_Paper_AuthorsManager::update($newAuthorInfos);
    }

    private function bootstrap(): void
    {
        if (!defined('APPLICATION_PATH')) {
            define('APPLICATION_PATH', realpath(__DIR__ . '/../application'));
        }
        require_once __DIR__ . '/../public/const.php';
        require_once __DIR__ . '/../public/bdd_const.php';

        defineProtocol();
        defineSimpleConstants();
        defineSQLTableConstants();
        defineApplicationConstants();
        defineJournalConstants();

        $libraries = [realpath(APPLICATION_PATH . '/../library')];
        set_include_path(implode(PATH_SEPARATOR, array_merge($libraries, [get_include_path()])));
        require_once 'Zend/Application.php';

        // Do NOT call $application->bootstrap() — APPLICATION_MODULE may be undefined
        // (no rvcode) which causes Bootstrap::_initModule() to fail silently.
        // Mirrors legacy JournalScript pattern: initApp() reads config, initDb() sets adapter.
        $application = new Zend_Application('production', APPLICATION_PATH . '/configs/application.ini');

        $autoloader = Zend_Loader_Autoloader::getInstance();
        $autoloader->setFallbackAutoloader(true);

        $db = Zend_Db::factory('PDO_MYSQL', $application->getOption('resources')['db']['params']);
        Zend_Db_Table::setDefaultAdapter($db);

        Zend_Registry::set('metadataSources', Episciences_Paper_MetaDataSourcesManager::all(false));
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
    }
}
