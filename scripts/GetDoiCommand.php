<?php
declare(strict_types=1);

use Episciences\Api\CrossrefDiagnosticParser;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Console\ProgressAwareStreamHandler;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Symfony Console command: manage DOI assignment, submission and status checking via Crossref.
 *
 * Replaces: scripts/getDoi.php (JournalScript)
 */
#[AsCommand(name: 'doi:manage', description: 'Manage DOI lifecycle: assign, submit to Crossref, check submission status, update metadata')]
class GetDoiCommand extends Command
{
    private const MAX_WITHOUT_CONFIRM = 20;

    protected function configure(): void
    {
        $this
            ->addOption('rvcode',           null, InputOption::VALUE_REQUIRED, 'Journal RV code')
            ->addOption('rvid',             null, InputOption::VALUE_REQUIRED, 'Journal RVID (integer)')
            ->addOption('paperid',          null, InputOption::VALUE_REQUIRED, 'Restrict --update to a single paper ID')
            ->addOption('assign-accepted',  null, InputOption::VALUE_NONE,     'Assign DOIs to accepted papers')
            ->addOption('assign-published', null, InputOption::VALUE_NONE,     'Assign DOIs to published papers')
            ->addOption('request',          null, InputOption::VALUE_NONE,     'Submit assigned DOIs to Crossref deposit API')
            ->addOption('check',            null, InputOption::VALUE_NONE,     'Check Crossref submission status')
            ->addOption('update',           null, InputOption::VALUE_NONE,     'Re-send metadata to Crossref for already-registered DOIs (free update)')
            ->addOption('fetch-journals',   null, InputOption::VALUE_NONE,     'Fetch active journals list from the API')
            ->addOption('dry-run',          null, InputOption::VALUE_NONE,     'Simulate without writing: no DOI assigned/saved for --assign-*, Crossref test API used for --request/--check/--update');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $io->title('DOI management');

        $this->bootstrap();

        $logger = new Logger('getDoi');
        $logger->pushHandler(new StreamHandler(EPISCIENCES_LOG_PATH . 'getDoi_' . date('Y-m-d') . '.log', Level::Info));

        // Handed to each action below so it can wire the active ProgressBar into the
        // handler — see ProgressAwareStreamHandler: a plain stdout handler otherwise lands
        // log lines mid-bar-redraw, since the bar overwrites its line with a bare carriage
        // return, not a fresh newline.
        $stdoutHandler = null;
        if (!$io->isQuiet() && !$io->isSilent()) {
            $stdoutHandler = new ProgressAwareStreamHandler('php://stdout', Level::Info);
            $logger->pushHandler($stdoutHandler);
        }

        if ($dryRun) {
            $io->note('Dry-run mode — no DOI will be assigned/saved; Crossref calls (if any) use the test API.');
        }

        $http = new Client();

        if ($input->getOption('fetch-journals')) {
            return $this->fetchJournals($io, $http, $logger);
        }

        $rvcode = $input->getOption('rvcode');
        $rvid   = $input->getOption('rvid');

        if ($rvcode === null && $rvid === null) {
            $io->error('Provide --rvcode or --rvid (or use --fetch-journals).');
            return Command::FAILURE;
        }

        $journalIdentifier = $rvcode ?? $rvid;
        $review            = Episciences_ReviewsManager::find($journalIdentifier);

        if (!$review instanceof Episciences_Review) {
            $io->error("No journal found for identifier '{$journalIdentifier}'.");
            return Command::FAILURE;
        }

        $review->loadSettings();
        $doiSettings = $review->getDoiSettings();

        // Episciences_PapersManager::getList() falls back to the global RVID constant
        // whenever its 'is' filter doesn't carry an (uppercase) 'RVID' key — which is
        // exactly the shape assignDois() below passes. Without this, that fallback hits
        // an undefined constant and fatals with no console-visible error message.
        if (!defined('RVID')) {
            define('RVID', $review->getRvid());
        }

        $this->setJournalConstants($review->getCode(), $io);

        $crossrefClient = new CrossrefSubmissionApiClient(
            $http,
            $logger,
            (string) DOI_API,
            (string) DOI_TESTAPI,
            (string) DOI_API_QUERY,
            (string) DOI_TESTAPI_QUERY,
            (string) DOI_LOGIN,
            (string) DOI_PASSWORD,
        );

        if ($input->getOption('assign-accepted')) {
            return $this->assignDois(Episciences_Paper::STATUS_ACCEPTED, $io, $review, $doiSettings, $logger, $dryRun, $stdoutHandler);
        }

        if ($input->getOption('assign-published')) {
            return $this->assignDois(Episciences_Paper::STATUS_PUBLISHED, $io, $review, $doiSettings, $logger, $dryRun, $stdoutHandler);
        }

        if ($input->getOption('request')) {
            return $this->requestDois($io, $review, $dryRun, $http, $crossrefClient, $logger, $stdoutHandler);
        }

        if ($input->getOption('check')) {
            return $this->checkDois($io, $review, $dryRun, $crossrefClient, $logger, $stdoutHandler);
        }

        if ($input->getOption('update')) {
            $paperId = $input->getOption('paperid') !== null ? (int) $input->getOption('paperid') : null;
            return $this->updateDois($io, $review, $dryRun, $http, $crossrefClient, $logger, $paperId, $stdoutHandler);
        }

        $io->warning('No action specified. Use --assign-accepted, --assign-published, --request, --check, --update, or --fetch-journals.');
        return Command::FAILURE;
    }

    private function fetchJournals(SymfonyStyle $io, Client $http, Logger $logger): int
    {
        $url = EPISCIENCES_API_URL . 'journals/?page=1&itemsPerPage=30&pagination=false';

        try {
            $body       = $http->request('GET', $url, ['headers' => ['accept' => 'application/ld+json']])->getBody()->getContents();
            $targetFile = CACHE_PATH_METADATA . 'journals.json';
            file_put_contents($targetFile, $body);
            $logger->info("Journals list saved to {$targetFile}");
            $io->success("Journals list saved to {$targetFile}");
            return Command::SUCCESS;
        } catch (GuzzleException $e) {
            $logger->error('API request failed: ' . $e->getMessage());
            $io->error('API request failed: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    private function setJournalConstants(string $rvcode, SymfonyStyle $io): void
    {
        if (!defined('RVCODE')) {
            define('RVCODE', $rvcode);
        }

        $dataPath = APPLICATION_PATH . '/../data/' . $rvcode;
        $realPath = realpath($dataPath);
        if (!defined('REVIEW_PATH')) {
            define('REVIEW_PATH', ($realPath !== false ? $realPath : $dataPath) . '/');
        }
        if (!defined('REVIEW_LANG_PATH')) {
            define('REVIEW_LANG_PATH', REVIEW_PATH . 'languages/');
        }
        if (!defined('CACHE_PATH')) {
            define('CACHE_PATH', CACHE_PATH_METADATA . $rvcode . '/');
        }

        if (!is_dir(CACHE_PATH) && !mkdir(CACHE_PATH, 0755, true) && !is_dir(CACHE_PATH)) {
            $io->warning(sprintf('Could not create cache directory: %s', CACHE_PATH));
        }
    }

    /**
     * @throws \Zend_Db_Select_Exception
     * @throws \Zend_Exception
     */
    private function assignDois(
        int                            $paperStatus,
        SymfonyStyle                   $io,
        Episciences_Review             $review,
        Episciences_Review_DoiSettings $doiSettings,
        Logger                         $logger,
        bool                           $dryRun = false,
        ?ProgressAwareStreamHandler    $stdoutHandler = null
    ): int {
        $rvid   = $review->getRvid();
        $rvcode = $review->getCode();

        $papers = Episciences_PapersManager::getList(['is' => ['rvid' => $rvid, 'status' => $paperStatus]]);
        $total  = count($papers);
        $logger->info(sprintf('%s: %d papers with status %s', $rvcode, $total, $paperStatus));

        $progressBar = $io->createProgressBar($total);
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();
        $assigned = 0;

        foreach ($papers as $paper) {
            /** @var Episciences_Paper $paper */
            if (!empty($paper->getDoi()) || $rvid !== $paper->getRvid()) {
                $progressBar->advance();
                continue;
            }

            $doi = $doiSettings->createDoiWithTemplate($paper, $rvcode);

            if ($dryRun) {
                $assigned++;
                $logger->info(sprintf('[dry-run] Would assign %s to paper #%d (%d/%d)', $doi, $paper->getPaperId(), $assigned, $total));
                $progressBar->advance();
                continue;
            }

            $paper->setDoi($doi);
            $paper->save();

            // The Crossref XML that --request sends is read from the Solr index:
            // re-index the paper so that export carries the DOI just assigned.
            SolrIndexing::enqueueIndex((int) $paper->getDocid());

            $doiQueue = new Episciences_Paper_DoiQueue([
                'paperid'    => $paper->getPaperId(),
                'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            ]);

            try {
                Episciences_Paper_DoiQueueManager::add($doiQueue);
                $assigned++;
                $logger->info(sprintf('Assigned %s to paper #%d (%d/%d)', $doi, $paper->getPaperId(), $assigned, $total));
            } catch (\Exception $e) {
                if ((int) $e->getCode() !== 23000) {
                    $logger->error($e->getMessage());
                }
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();
        $io->success(sprintf('%s %d DOI(s) for journal %s.', $dryRun ? 'Would assign' : 'Assigned', $assigned, $rvcode));
        return Command::SUCCESS;
    }

    private function requestDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        Client                      $http,
        CrossrefSubmissionApiClient $crossrefClient,
        Logger                      $logger,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvid   = $review->getRvid();
        $rvcode = $review->getCode();

        $res   = Episciences_Paper_DoiQueueManager::findDoisByStatus($rvid, Episciences_Paper::STATUS_PUBLISHED, Episciences_Paper_DoiQueue::STATUS_ASSIGNED);
        $total = count($res);

        if ($total === 0) {
            $logger->info("{$rvcode}: task list empty.");
            $io->info('No DOIs to submit.');
            return Command::SUCCESS;
        }

        if ($total > self::MAX_WITHOUT_CONFIRM) {
            $apiLabel = $dryRun ? 'test' : 'production';
            if (!$io->confirm(sprintf('Submit %d DOIs to %s API?', $total, $apiLabel), false)) {
                $io->note('Cancelled.');
                return Command::FAILURE;
            }
        }

        $logger->info(sprintf('%s: sending %d papers to Crossref', $rvcode, $total));
        $progressBar = $io->createProgressBar($total);
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();

        foreach ($res as $doiToProcess) {
            /** @var Episciences_Paper $paper */
            $paper = $doiToProcess['paper'];
            /** @var Episciences_Paper_DoiQueue $doiQueue */
            $doiQueue = $doiToProcess['doiq'];

            $paperId = $paper->getPaperId();
            $logger->info(sprintf('%s: processing paper #%d', $rvcode, $paperId));

            $docId = Episciences_PapersManager::getPublishedPaperId($paperId);
            if ($docId === 0) {
                $logger->info("Paper #{$paperId} is not published yet, skipping.");
                $progressBar->advance();
                continue;
            }

            $xmlFileName = sprintf('%s-%d.xml', $rvcode, $paperId);
            $body        = $this->fetchCrossrefXml($http, $logger, $paper, $docId, $rvcode, $dryRun);

            if ($body === null) {
                $progressBar->advance();
                continue;
            }

            try {
                $response = $crossrefClient->postMetadata($body, $xmlFileName, $dryRun);
                if (!$dryRun) {
                    $doiQueue->setDoi_status(Episciences_Paper_DoiQueue::STATUS_REQUESTED);
                    Episciences_Paper_DoiQueueManager::update($doiQueue);
                }
                $logger->info(sprintf('%s%s: Crossref answered: %s', $dryRun ? '[dry-run] ' : '', $rvcode, $response->getBody()));
            } catch (GuzzleException $e) {
                $logger->error("Crossref submission failed for paper #{$paperId}: " . $e->getMessage());
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();
        $io->success("Submission completed for journal {$rvcode}.");
        return Command::SUCCESS;
    }

    private function checkDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        CrossrefSubmissionApiClient $crossrefClient,
        Logger                      $logger,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvid   = $review->getRvid();
        $rvcode = $review->getCode();

        $collection = array_merge(
            Episciences_Paper_DoiQueueManager::findDoisByStatus($rvid, Episciences_Paper::STATUS_PUBLISHED, Episciences_Paper_DoiQueue::STATUS_REQUESTED),
            Episciences_Paper_DoiQueueManager::findDoisByStatus($rvid, Episciences_Paper::STATUS_PUBLISHED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING)
        );

        $parser = new CrossrefDiagnosticParser();
        $progressBar = $io->createProgressBar(count($collection));
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();

        foreach ($collection as $doiData) {
            /** @var Episciences_Paper $paper */
            $paper = $doiData['paper'];
            /** @var Episciences_Paper_DoiQueue $doiQueue */
            $doiQueue = $doiData['doiq'];

            $paperId     = $paper->getPaperId();
            $articleDoi  = $paper->getDoi();
            $xmlFileName = sprintf('%s-%d.xml', $rvcode, $paperId);

            $xmlBody = $crossrefClient->fetchStatus($xmlFileName, $dryRun);

            if ($xmlBody === null) {
                $logger->error("Failed to fetch DOI status for paper #{$paperId}.");
                $progressBar->advance();
                continue;
            }

            $result = $parser->parse($xmlBody, $articleDoi);

            if ($result === null) {
                $logger->error("Failed to parse Crossref XML for paper #{$paperId}.");
                $progressBar->advance();
                continue;
            }

            $logger->info(sprintf(
                'Paper #%d Crossref batch [%s]: %d success / %d failure / %d warning',
                $paperId, $result->batchStatus, $result->batchSuccess, $result->batchFailure, $result->batchWarning
            ));

            if (!$result->isCompleted()) {
                $logger->info("Paper #{$paperId}: batch not yet processed by Crossref, will retry on next --check.");
                $progressBar->advance();
                continue;
            }

            if (!$result->doiFound) {
                $logger->warning(sprintf('Paper #%d: DOI %s not found individually in Crossref response — falling back to batch count.', $paperId, $articleDoi));
            } else {
                $logger->info(sprintf('Paper #%d DOI %s: %s — %s', $paperId, $articleDoi, $result->doiStatus, $result->doiMsg));
            }

            if ($result->isSuccess() && $doiQueue->getDoi_status() !== Episciences_Paper_DoiQueue::STATUS_PUBLIC) {
                if ($dryRun) {
                    $logger->info("[dry-run] Paper #{$paperId}: DOI status would become public.");
                } else {
                    $doiQueue->setDoi_status(Episciences_Paper_DoiQueue::STATUS_PUBLIC);
                    Episciences_Paper_DoiQueueManager::update($doiQueue);
                    $logger->info("Paper #{$paperId}: DOI status is now public.");
                }
            } elseif ($result->doiFound && !$result->isSuccess()) {
                $logger->warning(sprintf('Paper #%d: DOI not confirmed as successful (status: %s).', $paperId, $result->doiStatus));
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();
        $io->success("DOI status check completed for journal {$rvcode}.");
        return Command::SUCCESS;
    }

    /**
     * Re-send metadata XML to Crossref for already-registered DOIs.
     *
     * Crossref treats a POST for an existing DOI as a free metadata update.
     * doi_status transitions from STATUS_PUBLIC to STATUS_UPDATE_PENDING so
     * --check can verify the update was received before marking it public again.
     */
    private function updateDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        Client                      $http,
        CrossrefSubmissionApiClient $crossrefClient,
        Logger                      $logger,
        ?int                        $paperId,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvid   = $review->getRvid();
        $rvcode = $review->getCode();

        $res = Episciences_Paper_DoiQueueManager::findDoisByStatus(
            $rvid,
            Episciences_Paper::STATUS_PUBLISHED,
            Episciences_Paper_DoiQueue::STATUS_PUBLIC
        );

        if ($paperId !== null) {
            $res = array_filter($res, static fn(array $entry): bool => $entry['paper']->getPaperId() === $paperId);
            $res = array_values($res);
        }

        $total = count($res);

        if ($total === 0) {
            $logger->info("{$rvcode}: no registered DOIs to update.");
            $io->info('No registered DOIs found to update.');
            return Command::SUCCESS;
        }

        if ($total > self::MAX_WITHOUT_CONFIRM) {
            $apiLabel = $dryRun ? 'test' : 'production';
            if (!$io->confirm(sprintf('Update %d DOIs on %s API?', $total, $apiLabel), false)) {
                $io->note('Cancelled.');
                return Command::FAILURE;
            }
        }

        $logger->info(sprintf('%s: updating %d DOI(s) on Crossref', $rvcode, $total));
        $progressBar = $io->createProgressBar($total);
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();
        $submitted = 0;
        $notSent   = 0;

        foreach ($res as $doiToProcess) {
            /** @var Episciences_Paper $paper */
            $paper = $doiToProcess['paper'];

            $currentPaperId = $paper->getPaperId();
            $logger->info(sprintf('%s: updating paper #%d', $rvcode, $currentPaperId));

            $docId = Episciences_PapersManager::getPublishedPaperId($currentPaperId);
            if ($docId === 0) {
                $logger->info("Paper #{$currentPaperId} has no published version, skipping.");
                $progressBar->advance();
                continue;
            }

            $xmlFileName = sprintf('%s-%d.xml', $rvcode, $currentPaperId);
            $body        = $this->fetchCrossrefXml($http, $logger, $paper, $docId, $rvcode, $dryRun);

            if ($body === null) {
                $notSent++;
                $progressBar->advance();
                continue;
            }

            try {
                $response = $crossrefClient->postMetadata($body, $xmlFileName, $dryRun);
                $submitted++;
                if (!$dryRun) {
                    /** @var Episciences_Paper_DoiQueue $doiQueue */
                    $doiQueue = $doiToProcess['doiq'];
                    $doiQueue->setDoi_status(Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING);
                    Episciences_Paper_DoiQueueManager::update($doiQueue);
                }
                $logger->info(sprintf('%s%s: Crossref answered: %s', $dryRun ? '[dry-run] ' : '', $rvcode, $response->getBody()));
            } catch (GuzzleException $e) {
                $logger->error("Crossref update failed for paper #{$currentPaperId}: " . $e->getMessage());
                $notSent++;
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();
        $this->reportUpdateOutcome($io, $rvcode, $submitted, $notSent);
        return Command::SUCCESS;
    }

    /**
     * Tells the operator what --update actually sent: a paper whose metadata was not sent
     * stays PUBLIC, so --check cannot confirm it and --update must be run again for it.
     */
    private function reportUpdateOutcome(SymfonyStyle $io, string $rvcode, int $submitted, int $notSent): void
    {
        if ($notSent > 0) {
            $io->warning(sprintf(
                '%d paper(s) of journal %s not sent to Crossref: see the log. Run --update again for them'
                . ' (once re-indexed if their exported DOI was stale).',
                $notSent,
                $rvcode
            ));
        }

        if ($submitted > 0) {
            $io->success(sprintf('DOI metadata update submitted for %d paper(s) of journal %s. Use --check to confirm.', $submitted, $rvcode));
        } elseif ($notSent === 0) {
            $io->note(sprintf('No DOI metadata update submitted for journal %s.', $rvcode));
        }
    }

    /**
     * Fetches the Crossref XML of a published paper from the API, or null if it cannot be sent.
     *
     * The API serves the export stored in the Solr index when the paper was last indexed.
     * A paper published before its DOI was assigned was indexed with a placeholder DOI
     * built by the export, so the stored XML may not carry the DOI now recorded for the
     * paper. Sending it would register that placeholder DOI at Crossref: such XML is
     * rejected and re-indexing of the paper is requested, to send it on a later run.
     */
    private function fetchCrossrefXml(
        Client             $http,
        Logger             $logger,
        Episciences_Paper  $paper,
        int                $docId,
        string             $rvcode,
        bool               $dryRun
    ): ?string {
        $paperId  = $paper->getPaperId();
        $paperUrl = sprintf('%spapers/export/%d/crossref?code=%s', EPISCIENCES_API_URL, $docId, $rvcode);

        $logger->info("Requesting metadata: {$paperUrl}");

        try {
            $body = $http->request('GET', $paperUrl)->getBody()->getContents();
        } catch (GuzzleException $e) {
            $logger->error("Metadata fetch failed for paper #{$paperId}: " . $e->getMessage());
            return null;
        }

        $expectedDoi = (string) $paper->getDoi();
        $exportedDoi = self::extractArticleDoi($body);

        if ($expectedDoi !== '' && $exportedDoi !== null && strcasecmp($exportedDoi, $expectedDoi) === 0) {
            return $body;
        }

        $logger->error(sprintf(
            'Paper #%d: the exported Crossref XML carries DOI "%s" instead of "%s"; not sent.%s',
            $paperId,
            $exportedDoi ?? '',
            $expectedDoi,
            $dryRun ? '' : ' Re-indexing requested: run this command again once the paper is re-indexed.'
        ));

        if (!$dryRun) {
            SolrIndexing::enqueueIndex($docId);
        }

        return null;
    }

    /**
     * DOI of the article (journal article or conference paper) in a Crossref deposit XML,
     * or null if the XML is not well-formed or has no article DOI.
     *
     * The journal's own DOI (journal_metadata/doi_data) and the cited DOIs are ignored.
     */
    public static function extractArticleDoi(string $xml): ?string
    {
        if (trim($xml) === '') {
            return null;
        }

        $dom             = new DOMDocument();
        $useInternalErrs = libxml_use_internal_errors(true);
        $loaded          = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($useInternalErrs);

        if (!$loaded) {
            return null;
        }

        $nodes = (new DOMXPath($dom))->query(
            "//*[local-name()='journal_article' or local-name()='conference_paper']"
            . "/*[local-name()='doi_data']/*[local-name()='doi']"
        );

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $doi = trim((string) $nodes->item(0)?->textContent);

        return $doi !== '' ? $doi : null;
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
        $application = new Zend_Application('production', APPLICATION_PATH . '/configs/application.ini');

        $autoloader = Zend_Loader_Autoloader::getInstance();
        $autoloader->setFallbackAutoloader(true);

        $db = Zend_Db::factory('PDO_MYSQL', $application->getOption('resources')['db']['params']);
        Zend_Db_Table::setDefaultAdapter($db);

        Zend_Registry::set('metadataSources', Episciences_Paper_MetaDataSourcesManager::all(false));
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
    }
}
