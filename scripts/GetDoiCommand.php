<?php
declare(strict_types=1);

require_once __DIR__ . '/Crossref/BootstrapsCrossrefEnvironment.php';

use Episciences\Api\CrossrefDiagnosticParser;
use Episciences\Console\DoiCommandContext;
use Episciences\Console\ProgressAwareStreamHandler;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiDepositOperation;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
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
    use BootstrapsCrossrefEnvironment;

    private const MAX_WITHOUT_CONFIRM = 20;

    private const ACTION_ASSIGN_ACCEPTED  = 'assign-accepted';
    private const ACTION_ASSIGN_PUBLISHED = 'assign-published';
    private const ACTION_REQUEST          = 'request';
    private const ACTION_CHECK            = 'check';
    private const ACTION_UPDATE           = 'update';
    private const ACTION_RETRY_FAILED     = 'retry-failed';

    private const ACTIONS = [
        self::ACTION_ASSIGN_ACCEPTED,
        self::ACTION_ASSIGN_PUBLISHED,
        self::ACTION_REQUEST,
        self::ACTION_CHECK,
        self::ACTION_UPDATE,
        self::ACTION_RETRY_FAILED,
    ];

    /** Actions allowed with --all: the ones run by cron, which never assign DOIs nor re-send deposits. */
    private const ALL_JOURNALS_ACTIONS = [self::ACTION_REQUEST, self::ACTION_CHECK];

    /** Actions accepting --paperid. */
    private const SINGLE_PAPER_ACTIONS = [self::ACTION_UPDATE, self::ACTION_RETRY_FAILED];

    private const TARGETS = ['all', 'rvcode', 'rvid'];

    protected function configure(): void
    {
        $this
            ->addOption('all',              null, InputOption::VALUE_NONE,     'Process every active journal with pending DOIs; only with --request or --check')
            ->addOption('rvcode',           null, InputOption::VALUE_REQUIRED, 'Journal RV code')
            ->addOption('rvid',             null, InputOption::VALUE_REQUIRED, 'Journal RVID (integer)')
            ->addOption('paperid',          null, InputOption::VALUE_REQUIRED, 'Restrict --update or --retry-failed to a single paper ID; with --update, also re-sends a paper whose update is pending or failed')
            ->addOption('assign-accepted',  null, InputOption::VALUE_NONE,     'Assign DOIs to accepted papers')
            ->addOption('assign-published', null, InputOption::VALUE_NONE,     'Assign DOIs to published papers')
            ->addOption('request',          null, InputOption::VALUE_NONE,     'Submit assigned DOIs to Crossref deposit API')
            ->addOption('check',            null, InputOption::VALUE_NONE,     'Check Crossref submission status')
            ->addOption('update',           null, InputOption::VALUE_NONE,     'Re-send metadata to Crossref for already-registered DOIs (free update)')
            ->addOption('retry-failed',     null, InputOption::VALUE_NONE,     'Re-send the deposits rejected by Crossref (failed, update-failed). Manual use only: never schedule it, a rejected registration usually needs a metadata fix first')
            ->addOption('force',            null, InputOption::VALUE_NONE,     'Skip the confirmation prompt above ' . self::MAX_WITHOUT_CONFIRM . ' DOIs (--request, --update, --retry-failed)')
            ->addOption('fetch-journals',   null, InputOption::VALUE_NONE,     'Deprecated, use --all: fetch active journals list from the API')
            ->addOption('dry-run',          null, InputOption::VALUE_NONE,     'Simulate without writing: no DOI assigned/saved for --assign-*, Crossref test API used for --request/--check/--update');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Validated before bootstrap(): a wrong call fails at once, without any database connection.
        $validationError = $this->validateOptions($input);
        if ($validationError !== null) {
            $this->writeError($output, $validationError);
            return Command::FAILURE;
        }

        $this->bootstrap();
        $ctx = $this->createContext($input, new SymfonyStyle($input, $output));

        if ($input->getOption('fetch-journals')) {
            return $this->fetchJournals($ctx->io, $ctx->http, $ctx->logger);
        }

        $action   = $this->selectedActions($input)[0];
        $all      = (bool) $input->getOption('all');
        $journals = $this->resolveJournals($input, $action, $ctx->logger);

        if ($journals === null) {
            return Command::FAILURE;
        }
        if ($journals === []) {
            return Command::SUCCESS;
        }

        $ctx->io->title('DOI management');
        if ($ctx->dryRun) {
            $ctx->io->note('Dry-run mode - no DOI will be assigned/saved; Crossref calls (if any) use the test API.');
        }

        // A constant keeps its first value for the whole process: in --all mode RVCODE must stay empty,
        // otherwise every journal would silently read the paths of the RVCODE environment variable.
        if ($all && $this->hasJournalConstants()) {
            $ctx->logger->error('--all cannot run with the RVCODE environment variable set: unset it.');
            return Command::FAILURE;
        }
        if (!$all) {
            $this->defineJournalConstants($journals[0]->getCode());
        }

        $paperId = $input->getOption('paperid') !== null ? (int) $input->getOption('paperid') : null;

        return $this->processJournals($journals, $ctx, $action, $paperId);
    }

    /**
     * @return string|null the error message, or null when the options are consistent
     */
    private function validateOptions(InputInterface $input): ?string
    {
        if ($input->getOption('fetch-journals')) {
            $ignored = array_filter(
                [...self::TARGETS, ...self::ACTIONS, 'paperid'],
                static fn(string $option): bool => self::isOptionSet($input, $option)
            );
            return $ignored === [] ? null : '--fetch-journals cannot be combined with --' . implode(', --', $ignored) . '.';
        }

        $targets = array_filter(self::TARGETS, static fn(string $option): bool => self::isOptionSet($input, $option));
        if (count($targets) !== 1) {
            return 'Provide exactly one of --all, --rvcode or --rvid (or use --fetch-journals).';
        }

        $actions = $this->selectedActions($input);
        if (count($actions) !== 1) {
            return 'Provide exactly one action: --assign-accepted, --assign-published, --request, --check, --update or --retry-failed.';
        }

        if ($input->getOption('all') && !in_array($actions[0], self::ALL_JOURNALS_ACTIONS, true)) {
            return '--all can only be combined with --request or --check.';
        }

        if ($input->getOption('paperid') !== null && !in_array($actions[0], self::SINGLE_PAPER_ACTIONS, true)) {
            return '--paperid can only be combined with --update or --retry-failed.';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function selectedActions(InputInterface $input): array
    {
        return array_values(array_filter(self::ACTIONS, static fn(string $action): bool => (bool) $input->getOption($action)));
    }

    /**
     * True when bootstrap() defined the journal constants (defineJournalConstants() in public/const.php)
     * from the RVCODE environment variable.
     */
    protected function hasJournalConstants(): bool
    {
        $rvcode = getenv('RVCODE');
        return is_string($rvcode) && $rvcode !== '';
    }

    private static function isOptionSet(InputInterface $input, string $option): bool
    {
        $value = $input->getOption($option);
        return $value !== null && $value !== false;
    }

    /**
     * Writes to stderr even with --quiet: a misconfigured cron call must leave a trace in its redirected output.
     */
    private function writeError(OutputInterface $output, string $message): void
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errorOutput->writeln('<error>' . OutputFormatter::escape($message) . '</error>', OutputInterface::VERBOSITY_QUIET);
    }

    private function createContext(InputInterface $input, SymfonyStyle $io): DoiCommandContext
    {
        $logger = $this->createLogger();

        // Handed to each action so it can wire the active ProgressBar into the handler - see
        // ProgressAwareStreamHandler: a plain stdout handler otherwise lands log lines
        // mid-bar-redraw, since the bar overwrites its line with a bare carriage return,
        // not a fresh newline.
        $stdoutHandler = null;
        if (!$io->isQuiet() && !$io->isSilent()) {
            $stdoutHandler = new ProgressAwareStreamHandler('php://stdout', Level::Info);
            $logger->pushHandler($stdoutHandler);
        }

        $http           = new Client();
        $crossrefClient = CrossrefEnvironment::createSubmissionClient($http, $logger);

        return new DoiCommandContext(
            $io,
            $logger,
            $http,
            $crossrefClient,
            CrossrefEnvironment::createDoiUpdater($crossrefClient, $logger),
            new DoiCheckRecorder(new DbDoiDepositRepository(), $logger),
            (bool) $input->getOption('dry-run'),
            (bool) $input->getOption('force'),
            $stdoutHandler,
        );
    }

    protected function createLogger(): Logger
    {
        $logger = new Logger('getDoi');
        $logger->pushHandler(new StreamHandler(EPISCIENCES_LOG_PATH . 'getDoi_' . date('Y-m-d') . '.log', Level::Info));
        return $logger;
    }

    /**
     * @return list<Episciences_Review>|null null when the requested journal does not exist
     */
    private function resolveJournals(InputInterface $input, string $action, Logger $logger): ?array
    {
        if ($input->getOption('all')) {
            return $this->findActiveJournalsWithPendingDois($action, $logger);
        }

        $journalIdentifier = $input->getOption('rvcode') ?? $input->getOption('rvid');
        $review            = Episciences_ReviewsManager::find($journalIdentifier);

        if (!$review instanceof Episciences_Review) {
            $logger->error("No journal found for identifier '{$journalIdentifier}'.");
            return null;
        }

        return [$review];
    }

    /**
     * Active journals with DOIs waiting for $action, in random order: with a fixed order, a journal causing
     * a fatal error would prevent, at every run, the processing of all the journals placed after it.
     *
     * @return list<Episciences_Review>
     */
    private function findActiveJournalsWithPendingDois(string $action, Logger $logger): array
    {
        $journals = [];

        foreach ($this->findJournalRowsWithPendingDois(self::pendingDoiStatuses($action)) as $row) {
            $review = new Episciences_Review($row);

            if ($review->getRvid() === 0) {
                continue;
            }

            // Debug level: logged at Info, this line would come back at every cron run.
            // The DOIs of an inactive journal are handled manually with --rvcode.
            if ((int) $review->getStatus() !== Episciences_Review::STATUS_VALID) {
                $logger->debug(sprintf('%s: journal is not active but has DOIs pending for --%s, skipped.', $review->getCode(), $action));
                continue;
            }

            $journals[] = $review;
        }

        if ($journals === []) {
            $logger->info("No journal with pending DOIs for --{$action}");
        }

        shuffle($journals);
        return $journals;
    }

    /**
     * @param list<string> $doiStatuses
     * @return list<array<string, mixed>> REVIEW rows
     */
    protected function findJournalRowsWithPendingDois(array $doiStatuses): array
    {
        return Episciences_Paper_DoiQueueManager::findJournalsWithPendingDois($doiStatuses);
    }

    /**
     * doi_queue statuses an action works on, shared by the journal selection of --all and the actions.
     * --update depends on --paperid: see updateDois().
     *
     * @return list<string>
     */
    private static function pendingDoiStatuses(string $action): array
    {
        return match ($action) {
            self::ACTION_REQUEST      => [Episciences_Paper_DoiQueue::STATUS_ASSIGNED],
            self::ACTION_CHECK        => [Episciences_Paper_DoiQueue::STATUS_REQUESTED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING],
            self::ACTION_RETRY_FAILED => [Episciences_Paper_DoiQueue::STATUS_FAILED, Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED],
            default                   => [],
        };
    }

    /**
     * Published papers of the journal whose doi_queue status is one of $doiStatuses.
     *
     * @param list<string> $doiStatuses
     * @return array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}>
     */
    protected function findPendingDois(int $rvid, array $doiStatuses): array
    {
        return Episciences_Paper_DoiQueueManager::findDoisByStatuses($rvid, Episciences_Paper::STATUS_PUBLISHED, $doiStatuses);
    }

    /**
     * Processes each journal in turn; a failure on one journal never stops the next ones.
     *
     * @param list<Episciences_Review> $journals
     */
    private function processJournals(array $journals, DoiCommandContext $ctx, string $action, ?int $paperId): int
    {
        /** @var array<string, string> $failures rvcode => cause */
        $failures = [];

        foreach ($journals as $review) {
            $rvcode = $review->getCode();
            // Logged before processing: after a fatal error, the last line of the log names the journal.
            $ctx->logger->info("Processing journal {$rvcode}");
            // Every line logged while processing the journal carries its code, DoiUpdater's included.
            $ctx->logger->pushProcessor(static fn(LogRecord $record): LogRecord => $record->with(extra: $record->extra + ['rvcode' => $rvcode]));

            try {
                if ($this->processJournal($review, $ctx, $action, $paperId) !== Command::SUCCESS) {
                    $failures[$rvcode] = 'not completed, see the log above';
                }
            } catch (\Throwable $e) {
                $failures[$rvcode] = sprintf('%s: %s', $e::class, $e->getMessage());
                $ctx->logger->error(sprintf('%s: %s', $rvcode, $failures[$rvcode]), ['exception' => $e]);
            } finally {
                $ctx->logger->popProcessor();
                $ctx->stdoutHandler?->setProgressBar(null);
                Episciences_ReviewsManager::clearCache();
                gc_collect_cycles();
            }
        }

        if ($failures === []) {
            return Command::SUCCESS;
        }

        $summary = array_map(
            static fn(string $rvcode, string $cause): string => "{$rvcode} ({$cause})",
            array_keys($failures),
            $failures
        );
        $ctx->logger->error(sprintf('DOI processing failed for %d journal(s): %s', count($failures), implode('; ', $summary)));

        return Command::FAILURE;
    }

    protected function processJournal(Episciences_Review $review, DoiCommandContext $ctx, string $action, ?int $paperId): int
    {
        $rvcode = $review->getCode();
        $this->ensureCacheDirectory($rvcode, $ctx->logger);

        // A manual run (--rvcode ... --force) and the --all cron must never send the same DOIs twice.
        $lock = $this->acquireJournalLock($rvcode, $action, $ctx->logger);
        if ($lock === null) {
            return Command::FAILURE;
        }

        try {
            Episciences_Review::setCurrentReviewId($review->getRvid());
            $review->loadSettings();

            return $this->runAction($review, $ctx, $action, $paperId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Non-blocking lock on the journal and the action, shared by every doi:manage process.
     *
     * @return resource|null null when another process holds it or the lock file cannot be opened
     */
    private function acquireJournalLock(string $rvcode, string $action, Logger $logger)
    {
        $path = CACHE_PATH_METADATA . $rvcode . '/doi_manage_' . $action . '.lock';
        // Read-only fallback: the file may belong to the user of the cron, flock() does not need write access.
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');

        if ($lock === false) {
            $logger->error(sprintf('%s: cannot open the lock file %s.', $rvcode, $path));
            return null;
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $logger->warning(sprintf('%s: another doi:manage --%s run is processing this journal, skipped.', $rvcode, $action));
            return null;
        }

        return $lock;
    }

    private function runAction(Episciences_Review $review, DoiCommandContext $ctx, string $action, ?int $paperId): int
    {
        return match ($action) {
            self::ACTION_ASSIGN_ACCEPTED  => $this->assignDois($ctx, Episciences_Paper::STATUS_ACCEPTED, $review, $review->getDoiSettings()),
            self::ACTION_ASSIGN_PUBLISHED => $this->assignDois($ctx, Episciences_Paper::STATUS_PUBLISHED, $review, $review->getDoiSettings()),
            self::ACTION_REQUEST          => $this->requestDois($ctx, $review),
            self::ACTION_CHECK            => $this->checkDois($ctx, $review),
            self::ACTION_UPDATE           => $this->updateDois($ctx, $review, $paperId),
            self::ACTION_RETRY_FAILED     => $this->retryFailedDois($ctx, $review, $paperId),
            default                       => throw new \InvalidArgumentException("Unknown action '{$action}'."),
        };
    }

    private function fetchJournals(SymfonyStyle $io, Client $http, Logger $logger): int
    {
        $deprecation = '--fetch-journals is deprecated and will be removed: use --all with --request or --check.';
        $io->warning($deprecation);
        $logger->warning($deprecation);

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

    /**
     * Single-journal mode only: a constant keeps its first value for the whole process.
     */
    private function defineJournalConstants(string $rvcode): void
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
    }

    private function ensureCacheDirectory(string $rvcode, Logger $logger): void
    {
        $cachePath = CACHE_PATH_METADATA . $rvcode . '/';

        if (!is_dir($cachePath) && !mkdir($cachePath, 0755, true) && !is_dir($cachePath)) {
            $logger->warning(sprintf('%s: could not create cache directory %s', $rvcode, $cachePath));
        }
    }

    /**
     * Above MAX_WITHOUT_CONFIRM DOIs, asks for a confirmation unless --force is given. Without a terminal
     * (cron, --no-interaction) the answer is "no": the warning then comes back at every run until someone
     * sends the DOIs with --force.
     */
    private function isLargeSubmissionAllowed(DoiCommandContext $ctx, string $rvcode, int $total, string $action): bool
    {
        if ($total <= self::MAX_WITHOUT_CONFIRM) {
            return true;
        }

        if ($ctx->force) {
            $ctx->logger->info(sprintf('%s: sending %d DOIs with --force (--%s).', $rvcode, $total, $action));
            return true;
        }

        $apiLabel = $ctx->dryRun ? 'test' : 'production';
        if ($ctx->io->confirm(sprintf('%s: send %d DOIs to the %s API (--%s)?', $rvcode, $total, $apiLabel, $action), false)) {
            return true;
        }

        $ctx->logger->warning(sprintf(
            '%1$s: %2$d DOIs pending, above the limit of %3$d. Run doi:manage --rvcode %1$s --%4$s --force to send them.',
            $rvcode,
            $total,
            self::MAX_WITHOUT_CONFIRM,
            $action
        ));
        return false;
    }

    /**
     * @throws \Zend_Db_Select_Exception
     * @throws \Zend_Exception
     */
    private function assignDois(
        DoiCommandContext              $ctx,
        int                            $paperStatus,
        Episciences_Review             $review,
        Episciences_Review_DoiSettings $doiSettings
    ): int {
        $io            = $ctx->io;
        $logger        = $ctx->logger;
        $dryRun        = $ctx->dryRun;
        $stdoutHandler = $ctx->stdoutHandler;
        $rvid          = $review->getRvid();
        $rvcode        = $review->getCode();

        // Uppercase 'RVID': getList() reads it to load the journal's conflicts, falling back to the RVID constant.
        $papers = Episciences_PapersManager::getList(['is' => ['RVID' => $rvid, 'status' => $paperStatus]]);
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
    private function requestDois(DoiCommandContext $ctx, Episciences_Review $review): int
    {
        $io     = $ctx->io;
        $logger = $ctx->logger;
        $dryRun = $ctx->dryRun;
        $rvcode = $review->getCode();

        $res   = $this->findPendingDois($review->getRvid(), self::pendingDoiStatuses(self::ACTION_REQUEST));
        $total = count($res);

        if ($total === 0) {
            $logger->info("{$rvcode}: task list empty.");
            $io->info('No DOIs to submit.');
            return Command::SUCCESS;
        }

        $this->listDoisToSend($io, $res, $dryRun ? 'DOIs that would be registered (Crossref test API)' : 'DOIs to register at Crossref');

        if (!$this->isLargeSubmissionAllowed($ctx, $rvcode, $total, self::ACTION_REQUEST)) {
            return Command::FAILURE;
        }

        $logger->info(sprintf('%s: sending %d papers to Crossref', $rvcode, $total));
        $outcome = $this->submitAll($ctx, $review, $res, static fn(): DoiDepositOperation => DoiDepositOperation::Registration);

        return $this->reportSubmission($ctx, $rvcode, $total, $outcome, "Submission completed for journal {$rvcode}.");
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
    private function submitAll(DoiCommandContext $ctx, Episciences_Review $review, array $entries, Closure $operationFor): array
    {
        $notRecorded = 0;
        $failed = $this->forEachPaper($ctx, $review->getCode(), $entries, static function (array $entry) use ($ctx, $review, $operationFor, &$notRecorded): bool {
            $paper     = $entry['paper'];
            $operation = $operationFor($entry['doiq']);
            if ($operation === null) {
                return false;
            }

            $result = $ctx->doiUpdater->submit($review, $paper->getPaperId(), (string) $paper->getDoi(), $operation, $ctx->dryRun, 'cli');
            if ($result->isSentNotRecorded()) {
                $notRecorded++;
            }

            return $result->isSubmitted();
        });

        return ['notSent' => $failed - $notRecorded, 'notRecorded' => $notRecorded];
    }

    /**
     * Runs $step on each paper, with a progress bar. A paper that fails, even with an exception, is logged
     * and counted, and the next papers are processed.
     *
     * @param array<int, array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}> $entries
     * @param Closure(array{paper: Episciences_Paper, doiq: Episciences_Paper_DoiQueue}): bool $step false when the paper failed
     * @return int number of papers that failed
     */
    private function forEachPaper(DoiCommandContext $ctx, string $rvcode, array $entries, Closure $step): int
    {
        $progressBar = $ctx->io->createProgressBar(count($entries));
        $ctx->stdoutHandler?->setProgressBar($progressBar);
        $progressBar->start();
        $failed = 0;

        foreach ($entries as $entry) {
            try {
                $succeeded = $step($entry);
            } catch (\Throwable $e) {
                $succeeded = false;
                $ctx->logger->error(sprintf('%s: paper #%d: %s: %s', $rvcode, $entry['paper']->getPaperId(), $e::class, $e->getMessage()), ['exception' => $e]);
            }
            if (!$succeeded) {
                $failed++;
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $ctx->stdoutHandler?->setProgressBar(null);
        $ctx->io->newLine();

        return $failed;
    }

    /**
     * A paper not sent is a real problem (most often a DOI that must not be deposited): it is logged as an error,
     * so that it stays visible with --quiet; the other papers and journals are processed anyway.
     *
     * @param array{notSent: int, notRecorded: int} $outcome
     */
    private function reportSubmission(DoiCommandContext $ctx, string $rvcode, int $total, array $outcome, string $successMessage): int
    {
        if ($outcome['notRecorded'] > 0) {
            $message = sprintf(
                '%d of %d paper(s) were sent to Crossref but their DOI status could not be saved: reconcile them by hand '
                . 'before the next run (see docs/doi-management-workflow.md, Troubleshooting).',
                $outcome['notRecorded'],
                $total
            );
            $ctx->logger->error("{$rvcode}: {$message}");
            $ctx->io->error($message);
        }

        if ($outcome['notSent'] > 0) {
            $message = sprintf('%d of %d paper(s) were not sent to Crossref: see the log for the reason of each one.', $outcome['notSent'], $total);
            $ctx->logger->error("{$rvcode}: {$message}");
            $ctx->io->warning($message);
        }

        if ($outcome['notSent'] + $outcome['notRecorded'] > 0) {
            return Command::FAILURE;
        }

        $ctx->io->success($successMessage);
        return Command::SUCCESS;
    }

    private function checkDois(DoiCommandContext $ctx, Episciences_Review $review): int
    {
        $io     = $ctx->io;
        $rvcode = $review->getCode();

        $collection = $this->findPendingDois($review->getRvid(), self::pendingDoiStatuses(self::ACTION_CHECK));

        $parser = new CrossrefDiagnosticParser();
        $failed = $this->forEachPaper(
            $ctx,
            $rvcode,
            $collection,
            fn(array $entry): bool => $this->checkOne($ctx, $rvcode, $entry['paper'], $entry['doiq'], $parser)
        );

        if ($failed > 0) {
            $message = sprintf('%d of %d paper(s) could not be checked or were rejected by Crossref: see the log for the reason of each one.', $failed, count($collection));
            $ctx->logger->error("{$rvcode}: {$message}");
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
        DoiCommandContext          $ctx,
        string                     $rvcode,
        Episciences_Paper          $paper,
        Episciences_Paper_DoiQueue $doiQueue,
        CrossrefDiagnosticParser   $parser
    ): bool {
        $logger     = $ctx->logger;
        $dryRun     = $ctx->dryRun;
        $paperId    = $paper->getPaperId();
        $articleDoi = (string) $paper->getDoi();

        $xmlBody = $ctx->crossrefClient->fetchStatus(sprintf('%s-%d.xml', $rvcode, $paperId), $dryRun);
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

        $recordedStatus = $ctx->checkRecorder->record($paperId, $articleDoi, $doiQueue->getDoi_status(), $result, $dryRun);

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
    private function updateDois(DoiCommandContext $ctx, Episciences_Review $review, ?int $paperId): int
    {
        $io     = $ctx->io;
        $logger = $ctx->logger;
        $rvcode = $review->getCode();

        $statuses = $paperId === null
            ? [Episciences_Paper_DoiQueue::STATUS_PUBLIC]
            : DoiDepositOperation::Update->allowedQueueStatuses();

        $res = $this->restrictToPaper(
            $this->findPendingDois($review->getRvid(), $statuses),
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

        if (!$this->isLargeSubmissionAllowed($ctx, $rvcode, $total, self::ACTION_UPDATE)) {
            return Command::FAILURE;
        }

        $logger->info(sprintf('%s: updating %d DOI(s) on Crossref', $rvcode, $total));
        $outcome = $this->submitAll($ctx, $review, $res, static fn(): DoiDepositOperation => DoiDepositOperation::Update);

        return $this->reportSubmission(
            $ctx,
            $rvcode,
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
    private function retryFailedDois(DoiCommandContext $ctx, Episciences_Review $review, ?int $paperId): int
    {
        $io     = $ctx->io;
        $logger = $ctx->logger;
        $dryRun = $ctx->dryRun;
        $rvcode = $review->getCode();

        $res = $this->restrictToPaper(
            $this->findPendingDois($review->getRvid(), self::pendingDoiStatuses(self::ACTION_RETRY_FAILED)),
            $paperId
        );
        $total = count($res);

        if ($total === 0) {
            $logger->info("{$rvcode}: no rejected deposit to send again.");
            $io->info('No rejected deposit to send again.');
            return Command::SUCCESS;
        }

        $this->listDoisToSend($io, $res, $dryRun ? 'Rejected deposits that would be sent again (Crossref test API)' : 'Rejected deposits to send again to Crossref');

        if (!$this->isLargeSubmissionAllowed($ctx, $rvcode, $total, self::ACTION_RETRY_FAILED)) {
            return Command::FAILURE;
        }

        $logger->info(sprintf('%s: sending %d rejected deposit(s) again to Crossref', $rvcode, $total));
        $outcome = $this->submitAll(
            $ctx,
            $review,
            $res,
            static fn(Episciences_Paper_DoiQueue $doiQueue): ?DoiDepositOperation => DoiDepositOperation::retryOf($doiQueue->getDoi_status())
        );

        return $this->reportSubmission(
            $ctx,
            $rvcode,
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

    protected function bootstrap(): void
    {
        $this->bootstrapCrossrefEnvironment();
    }
}
