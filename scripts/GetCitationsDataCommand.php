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
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;

/**
 * Symfony Console command: build the "Cited by" list of published papers.
 *
 * Citing works come from OpenCitations (citations of the paper DOI) and OpenAlex (also the
 * citations of the arXiv preprint), merged without duplicates; their metadata come from
 * OpenAlex and Crossref. When one of the two sources fails, the list of the other one is stored
 * if it does not shorten the stored list; the next complete run adds the missing works.
 *
 * Replaces: scripts/getCitationsData.php (JournalScript)
 */
#[AsCommand(name: 'enrichment:citations', description: 'Build the "Cited by" list of published papers from OpenCitations and OpenAlex (metadata: OpenAlex, Crossref)')]
class GetCitationsDataCommand extends Command
{
    /** @var array{papers: int, skipped: int, partial: int, opencitations: int, openalex: int, merged: int, duplicates: int} */
    private array $totals = ['papers' => 0, 'skipped' => 0, 'partial' => 0, 'opencitations' => 0, 'openalex' => 0, 'merged' => 0, 'duplicates' => 0];

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run without writing to the database')
            ->addOption('rvcode', null, InputOption::VALUE_REQUIRED, 'Restrict processing to one journal (RV code)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $rvcode = $input->getOption('rvcode');

        $io->title('Citation data enrichment');

        // Bootstrap Episciences environment
        $this->bootstrap();

        $logger = new Logger('citationsEnrichment');
        $logger->pushHandler(new StreamHandler(EPISCIENCES_LOG_PATH . 'citationsEnrichment_' . date('Y-m-d') . '.log', Level::Info));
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
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            $io->error('No database adapter available.');
            return Command::FAILURE;
        }

        $select = $db->select()
            ->from(T_PAPERS, ['DOI', 'DOCID'])
            ->where('DOI != ""')
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED)
            ->order('DOCID DESC');
        if ($rvid !== null) {
            $select->where('RVID = ?', $rvid);
        }

        $rows  = $db->fetchAll($select);
        $total = count($rows);
        $progressBar = $io->createProgressBar($total);
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();

        foreach ($rows as $value) {
            try {
                $this->processPaper((string) $value['DOI'], (int) $value['DOCID'], $dryRun, $logger);
            } catch (\Throwable $e) {
                $this->totals['skipped']++;
                $logger->error('Citation enrichment error for doc ' . $value['DOCID'] . ': ' . get_class($e) . ': ' . $e->getMessage());
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();
        $io->definitionList(
            ['Papers with citing works' => $this->totals['papers']],
            ['Papers skipped (both sources failed)' => $this->totals['skipped']],
            ['Papers with one source only (other one failed)' => $this->totals['partial']],
            ['Citing works from OpenCitations' => $this->totals['opencitations']],
            ['Citing works from OpenAlex' => $this->totals['openalex']],
            ['Citing works after merge' => $this->totals['merged']],
            ['Dropped (duplicates, self-citations, rows without DOI)' => $this->totals['duplicates']],
        );
        $io->success('Citation data enrichment completed.');

        return Command::SUCCESS;
    }

    /**
     * Fetch both sources for one paper, merge them and store the list (unless dry-run).
     * When one source fails, the other one is used alone and its list is stored only if it does
     * not shorten the stored one: a temporary outage never removes citing works.
     *
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws JsonException
     */
    private function processPaper(string $doi, int $docId, bool $dryRun, Logger $logger): void
    {
        $openCitationsRows = Episciences_OpencitationsTools::getOpenCitationCitedByDoi($doi);

        $openAlex = Episciences_OpenalexTools::getClient();
        $workId   = $openAlex->resolveWorkId($doi);
        // '' : the paper is not in OpenAlex, so nothing cites it there
        $openAlexWorks = match ($workId) {
            null    => null,
            ''      => [],
            default => $openAlex->fetchCitingWorks($workId),
        };

        if ($openCitationsRows === null && $openAlexWorks === null) {
            $this->totals['skipped']++;
            $logger->error("OpenCitations and OpenAlex API errors for DOI {$doi} (doc {$docId}): stored citations left unchanged");
            return;
        }

        $partial = $openCitationsRows === null || $openAlexWorks === null;
        if ($partial) {
            $this->totals['partial']++;
            $failed = $openCitationsRows === null ? 'OpenCitations' : 'OpenAlex';
            $logger->warning("{$failed} API error for DOI {$doi} (doc {$docId}): the other source is used alone, the stored list is never shortened");
        }

        $openCitationsRows ??= [];
        $openAlexWorks ??= [];

        $merged = Episciences_Paper_Citations_EnrichmentService::mergeCitingWorks($doi, $openCitationsRows, $openAlexWorks, $workId ?: null);
        if ($merged === []) {
            $logger->info('No citations found for doc ' . $docId);
            return;
        }

        $this->countPaper($docId, count($openCitationsRows), count($openAlexWorks), count($merged), $logger);

        if ($dryRun) {
            $logger->info('Citations processed for doc ' . $docId . ' (dry-run)');
            return;
        }

        if (Episciences_Paper_Citations_EnrichmentService::formatAndStore($merged, $docId, $partial)) {
            SolrIndexing::enqueueIndex($docId);
            $logger->info('Citations processed for doc ' . $docId);
            return;
        }

        $logger->warning("Partial citation list for doc {$docId} is shorter than the stored one: not saved, the next complete run will update it");
    }

    private function countPaper(int $docId, int $openCitations, int $openAlex, int $merged, Logger $logger): void
    {
        $duplicates = $openCitations + $openAlex - $merged;

        $this->totals['papers']++;
        $this->totals['opencitations'] += $openCitations;
        $this->totals['openalex'] += $openAlex;
        $this->totals['merged'] += $merged;
        $this->totals['duplicates'] += $duplicates;

        $logger->info("Citing works for doc {$docId}: OpenCitations {$openCitations}, OpenAlex {$openAlex}, merged {$merged}, dropped {$duplicates}");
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
