<?php
declare(strict_types=1);

use Episciences\Api\CrossrefDiagnosticParser;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Console\ProgressAwareStreamHandler;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiDepositOperation;
use Episciences\Crossref\DoiUpdater;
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
            ->addOption('paperid',          null, InputOption::VALUE_REQUIRED, 'Restrict --update or --retry-failed to a single paper ID; with --update, also re-sends a paper whose update is pending or failed')
            ->addOption('assign-accepted',  null, InputOption::VALUE_NONE,     'Assign DOIs to accepted papers')
            ->addOption('assign-published', null, InputOption::VALUE_NONE,     'Assign DOIs to published papers')
            ->addOption('request',          null, InputOption::VALUE_NONE,     'Submit assigned DOIs to Crossref deposit API')
            ->addOption('check',            null, InputOption::VALUE_NONE,     'Check Crossref submission status')
            ->addOption('update',           null, InputOption::VALUE_NONE,     'Re-send metadata to Crossref for already-registered DOIs (free update)')
            ->addOption('retry-failed',     null, InputOption::VALUE_NONE,     'Re-send the deposits rejected by Crossref (failed, update-failed). Manual use only: never schedule it, a rejected registration usually needs a metadata fix first')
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

        $crossrefClient = CrossrefEnvironment::createSubmissionClient($http, $logger);
        $doiUpdater     = CrossrefEnvironment::createDoiUpdater($crossrefClient, $logger);

        if ($input->getOption('assign-accepted')) {
            return $this->assignDois(Episciences_Paper::STATUS_ACCEPTED, $io, $review, $doiSettings, $logger, $dryRun, $stdoutHandler);
        }

        if ($input->getOption('assign-published')) {
            return $this->assignDois(Episciences_Paper::STATUS_PUBLISHED, $io, $review, $doiSettings, $logger, $dryRun, $stdoutHandler);
        }

        if ($input->getOption('request')) {
            return $this->requestDois($io, $review, $dryRun, $doiUpdater, $logger, $stdoutHandler);
        }

        if ($input->getOption('check')) {
            $checkRecorder = new DoiCheckRecorder(new DbDoiDepositRepository(), $logger);
            return $this->checkDois($io, $review, $dryRun, $crossrefClient, $checkRecorder, $logger, $stdoutHandler);
        }

        $paperId = $input->getOption('paperid') !== null ? (int) $input->getOption('paperid') : null;

        if ($input->getOption('update')) {
            return $this->updateDois($io, $review, $dryRun, $doiUpdater, $logger, $paperId, $stdoutHandler);
        }

        if ($input->getOption('retry-failed')) {
            return $this->retryFailedDois($io, $review, $dryRun, $doiUpdater, $logger, $paperId, $stdoutHandler);
        }

        $io->warning('No action specified. Use --assign-accepted, --assign-published, --request, --check, --update, --retry-failed, or --fetch-journals.');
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

    /**
     * First registration of the assigned DOIs of published papers. A registration creates
     * the DOI at Crossref (billed, cannot be undone): the list is shown before sending, and
     * DoiUpdater refuses any paper that does not meet the deposit rules.
     */
    private function requestDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        DoiUpdater                  $doiUpdater,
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

        $this->listDoisToSend($io, $res, $dryRun ? 'DOIs that would be registered (Crossref test API)' : 'DOIs to register at Crossref');

        if ($total > self::MAX_WITHOUT_CONFIRM) {
            $apiLabel = $dryRun ? 'test' : 'production';
            if (!$io->confirm(sprintf('Submit %d DOIs to %s API?', $total, $apiLabel), false)) {
                $io->note('Cancelled.');
                return Command::FAILURE;
            }
        }

        $logger->info(sprintf('%s: sending %d papers to Crossref', $rvcode, $total));
        $outcome = $this->submitAll($io, $review, $res, static fn(): DoiDepositOperation => DoiDepositOperation::Registration, $dryRun, $doiUpdater, $stdoutHandler);

        return $this->reportSubmission($io, $total, $outcome, "Submission completed for journal {$rvcode}.");
    }

    /**
     * @param array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}> $entries
     */
    private function listDoisToSend(SymfonyStyle $io, array $entries, string $title): void
    {
        $rows = [];
        foreach ($entries as $entry) {
            $paper  = $entry['paper'];
            $rows[] = [$paper->getPaperId(), (string) $paper->getDoi(), (string) $paper->getPublication_date()];
        }

        $io->section($title);
        $io->table(['Paper', 'DOI', 'Publication date'], $rows);
    }

    /**
     * Sends each paper through DoiUpdater.
     *
     * @param array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}> $entries
     * @param Closure(Episciences_Paper_DoiQueue): ?DoiDepositOperation $operationFor deposit to send
     *        for the doi_queue entry read with the list (DoiUpdater checks the status again)
     * @return array{notSent: int, notRecorded: int} papers not sent to Crossref, and papers
     *         sent whose DOI status could not be saved
     */
    private function submitAll(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        array                       $entries,
        Closure                     $operationFor,
        bool                        $dryRun,
        DoiUpdater                  $doiUpdater,
        ?ProgressAwareStreamHandler $stdoutHandler
    ): array {
        $progressBar = $io->createProgressBar(count($entries));
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();
        $outcome = ['notSent' => 0, 'notRecorded' => 0];

        foreach ($entries as $entry) {
            $paper     = $entry['paper'];
            $operation = $operationFor($entry['doiq']);
            $result    = $operation === null
                ? null
                : $doiUpdater->submit($review, $paper->getPaperId(), (string) $paper->getDoi(), $operation, $dryRun, 'cli');
            if ($result?->isSentNotRecorded()) {
                $outcome['notRecorded']++;
            } elseif ($result === null || !$result->isSubmitted()) {
                $outcome['notSent']++;
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();

        return $outcome;
    }

    /**
     * @param array{notSent: int, notRecorded: int} $outcome
     */
    private function reportSubmission(SymfonyStyle $io, int $total, array $outcome, string $successMessage): int
    {
        if ($outcome['notRecorded'] > 0) {
            $io->error(sprintf(
                '%d of %d paper(s) were sent to Crossref but their DOI status could not be saved: reconcile them by hand '
                . 'before the next run (see docs/doi-management-workflow.md, Troubleshooting).',
                $outcome['notRecorded'],
                $total
            ));
        }

        if ($outcome['notSent'] > 0) {
            $io->warning(sprintf('%d of %d paper(s) were not sent to Crossref: see the log for the reason of each one.', $outcome['notSent'], $total));
        }

        if ($outcome['notSent'] + $outcome['notRecorded'] > 0) {
            return Command::FAILURE;
        }

        $io->success($successMessage);
        return Command::SUCCESS;
    }

    private function checkDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        CrossrefSubmissionApiClient $crossrefClient,
        DoiCheckRecorder            $checkRecorder,
        Logger                      $logger,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvcode = $review->getCode();

        $collection = Episciences_Paper_DoiQueueManager::findDoisByStatuses(
            $review->getRvid(),
            Episciences_Paper::STATUS_PUBLISHED,
            [Episciences_Paper_DoiQueue::STATUS_REQUESTED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING]
        );

        $parser = new CrossrefDiagnosticParser();
        $progressBar = $io->createProgressBar(count($collection));
        $stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();
        $failed = 0;

        foreach ($collection as $doiData) {
            if (!$this->checkOne($rvcode, $doiData['paper'], $doiData['doiq'], $dryRun, $crossrefClient, $parser, $checkRecorder, $logger)) {
                $failed++;
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $stdoutHandler?->setProgressBar(null);
        $io->newLine();

        if ($failed > 0) {
            $message = sprintf('%d of %d paper(s) could not be checked or were rejected by Crossref: see the log for the reason of each one.', $failed, count($collection));
            $logger->error("{$rvcode}: {$message}");
            $io->warning($message);
            return Command::FAILURE;
        }

        $io->success("DOI status check completed for journal {$rvcode}.");
        return Command::SUCCESS;
    }

    /**
     * @return bool false when the Crossref status could not be read or saved, or when Crossref rejected the deposit
     */
    private function checkOne(
        string                      $rvcode,
        Episciences_Paper           $paper,
        Episciences_Paper_DoiQueue  $doiQueue,
        bool                        $dryRun,
        CrossrefSubmissionApiClient $crossrefClient,
        CrossrefDiagnosticParser    $parser,
        DoiCheckRecorder            $checkRecorder,
        Logger                      $logger
    ): bool {
        $paperId    = $paper->getPaperId();
        $articleDoi = (string) $paper->getDoi();

        $xmlBody = $crossrefClient->fetchStatus(sprintf('%s-%d.xml', $rvcode, $paperId), $dryRun);
        if ($xmlBody === null) {
            $logger->error("Failed to fetch DOI status for paper #{$paperId}.");
            return false;
        }

        $result = $parser->parse($xmlBody, $articleDoi);
        if ($result === null) {
            $logger->error("Failed to parse Crossref XML for paper #{$paperId}.");
            return false;
        }

        $logger->info(sprintf(
            'Paper #%d Crossref batch [%s]: %d success / %d failure / %d warning',
            $paperId, $result->batchStatus, $result->batchSuccess, $result->batchFailure, $result->batchWarning
        ));

        $recordedStatus = $checkRecorder->record($paperId, $articleDoi, $doiQueue->getDoi_status(), $result, $dryRun);

        // A Crossref answer that could not be saved needs a manual check, like a rejection
        return $recordedStatus !== false && !DoiCheckRecorder::isRejection($recordedStatus);
    }

    /**
     * Re-send metadata XML to Crossref for already-registered DOIs.
     *
     * Crossref treats a POST for an existing DOI as a free metadata update.
     * doi_status transitions from STATUS_PUBLIC to STATUS_UPDATE_PENDING so
     * --check can verify the update was received before marking it public again.
     *
     * With $paperId, a paper whose update is pending or was rejected is sent again too
     * (never a paper whose registration is not confirmed: see --retry-failed).
     */
    private function updateDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        DoiUpdater                  $doiUpdater,
        Logger                      $logger,
        ?int                        $paperId,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvid   = $review->getRvid();
        $rvcode = $review->getCode();

        $statuses = $paperId === null
            ? [Episciences_Paper_DoiQueue::STATUS_PUBLIC]
            : DoiDepositOperation::Update->allowedQueueStatuses();

        $res = $this->restrictToPaper(
            Episciences_Paper_DoiQueueManager::findDoisByStatuses($rvid, Episciences_Paper::STATUS_PUBLISHED, $statuses),
            $paperId
        );

        $total = count($res);

        if ($total === 0 && $paperId !== null) {
            $message = sprintf('Paper #%d has no published DOI with the status %s: nothing sent.', $paperId, implode(', ', $statuses));
            $logger->warning("{$rvcode}: {$message}");
            $io->warning($message);
            return Command::FAILURE;
        }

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
        $outcome = $this->submitAll($io, $review, $res, static fn(): DoiDepositOperation => DoiDepositOperation::Update, $dryRun, $doiUpdater, $stdoutHandler);

        return $this->reportSubmission(
            $io,
            $total,
            $outcome,
            sprintf('DOI metadata update submitted for journal %s. Use --check to confirm.', $rvcode)
        );
    }

    /**
     * Sends again the deposits Crossref rejected: a rejected registration ("failed") is
     * registered again (back to "requested"), a rejected update ("update-failed") is sent
     * again as an update (back to "update-pending"). Manual use only: a rejected deposit
     * usually comes from the metadata and fails again until they are fixed.
     */
    private function retryFailedDois(
        SymfonyStyle                $io,
        Episciences_Review          $review,
        bool                        $dryRun,
        DoiUpdater                  $doiUpdater,
        Logger                      $logger,
        ?int                        $paperId,
        ?ProgressAwareStreamHandler $stdoutHandler = null
    ): int {
        $rvcode = $review->getCode();

        $res = $this->restrictToPaper(
            Episciences_Paper_DoiQueueManager::findDoisByStatuses(
                $review->getRvid(),
                Episciences_Paper::STATUS_PUBLISHED,
                [Episciences_Paper_DoiQueue::STATUS_FAILED, Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED]
            ),
            $paperId
        );
        $total = count($res);

        if ($total === 0) {
            $logger->info("{$rvcode}: no rejected deposit to send again.");
            $io->info('No rejected deposit to send again.');
            return Command::SUCCESS;
        }

        $this->listDoisToSend($io, $res, $dryRun ? 'Rejected deposits that would be sent again (Crossref test API)' : 'Rejected deposits to send again to Crossref');

        if ($total > self::MAX_WITHOUT_CONFIRM) {
            $apiLabel = $dryRun ? 'test' : 'production';
            if (!$io->confirm(sprintf('Send %d rejected deposits again to %s API?', $total, $apiLabel), false)) {
                $io->note('Cancelled.');
                return Command::FAILURE;
            }
        }

        $logger->info(sprintf('%s: sending %d rejected deposit(s) again to Crossref', $rvcode, $total));
        $outcome = $this->submitAll(
            $io,
            $review,
            $res,
            static fn(Episciences_Paper_DoiQueue $doiQueue): ?DoiDepositOperation => DoiDepositOperation::retryOf($doiQueue->getDoi_status()),
            $dryRun,
            $doiUpdater,
            $stdoutHandler
        );

        return $this->reportSubmission(
            $io,
            $total,
            $outcome,
            sprintf('Rejected deposits sent again for journal %s. Use --check to confirm.', $rvcode)
        );
    }

    /**
     * @param array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}> $entries
     * @return array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}>
     */
    private function restrictToPaper(array $entries, ?int $paperId): array
    {
        if ($paperId === null) {
            return $entries;
        }

        return array_values(array_filter(
            $entries,
            static fn(array $entry): bool => $entry['paper']->getPaperId() === $paperId
        ));
    }

    private function bootstrap(): void
    {
        if (!defined('APPLICATION_PATH')) {
            define('APPLICATION_PATH', realpath(__DIR__ . '/../application'));
        }
        require_once __DIR__ . '/../public/const.php';
        require_once __DIR__ . '/../public/bdd_const.php';

        // public/const.php does not define APPLICATION_ENV from the CLI, and
        // defineJournalConstants() only defines APPLICATION_MODULE with an rvcode:
        // the Crossref export (Export::getCrossref()) needs both, always in journal context.
        if (!defined('APPLICATION_ENV')) {
            define('APPLICATION_ENV', getenv('APPLICATION_ENV') ?: 'production');
        }
        if (!defined('APPLICATION_MODULE')) {
            define('APPLICATION_MODULE', 'journal');
        }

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
        CrossrefEnvironment::initExportRendering('en');
    }
}
