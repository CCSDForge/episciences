<?php

declare(strict_types=1);

require_once __DIR__ . '/Crossref/BootstrapsCrossrefEnvironment.php';

use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\ReviewReport\ActionRequiredMailer;
use Episciences\ReviewReport\CrossrefExporter;
use Episciences\ReviewReport\DoiConfirmationStep;
use Episciences\ReviewReport\DoiRegistrationStep;
use Episciences\ReviewReport\HalDoiStep;
use Episciences\ReviewReport\ModerationStep;
use Episciences\ReviewReport\RelationStep;
use Episciences\ReviewReport\ReportProcessor;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences\ReviewReport\SwordClientFactory;
use GuzzleHttp\Client;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Follows the review reports deposited in HAL until their DOI is registered, linked to the paper and added to HAL. Also ends the
 * reports of the journals that disabled the deposits: a DOI declared once must stay valid.
 *
 * Meant for a cron, every 30 minutes.
 */
#[AsCommand(name: 'review-reports:process', description: 'Follow the review reports deposited in HAL: moderation, DOI registration at Crossref, relation to the paper, DOI in HAL')]
class ProcessReviewReportsCommand extends Command
{
    use BootstrapsCrossrefEnvironment;

    /** @var list<string> commands to run by hand, see RelationStep */
    private array $manualUpdates = [];

    protected function configure(): void
    {
        $this
            ->addOption('all', null, InputOption::VALUE_NONE, 'Process every active journal with reports in progress')
            ->addOption('rvcode', null, InputOption::VALUE_REQUIRED, 'Journal RV code')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Write nothing and send no mail; the Crossref test API is used');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $all = (bool)$input->getOption('all');
        $rvcode = $input->getOption('rvcode');
        $rvcode = is_string($rvcode) ? trim($rvcode) : '';

        if ($all === ($rvcode !== '')) {
            $io->error('Provide either --all or --rvcode.');

            return Command::FAILURE;
        }

        $this->bootstrap();

        // A constant keeps its first value: every journal would read the paths of the RVCODE environment variable
        if ($all && $this->hasJournalConstants()) {
            $io->error('--all cannot run with the RVCODE environment variable set: unset it.');

            return Command::FAILURE;
        }

        $journals = $all ? $this->journalsInProgress() : array_filter([$this->findJournal($rvcode)]);

        if (!$all && $journals === []) {
            $io->error(sprintf('No journal "%s".', $rvcode));

            return Command::FAILURE;
        }

        $dryRun = (bool)$input->getOption('dry-run');
        $logger = $this->createLogger($io);
        $this->manualUpdates = [];
        $failures = 0;

        foreach ($journals as $journal) {
            $failures += $this->processJournal($journal, $dryRun, $logger);
        }

        $this->reportManualUpdates($io);

        if ($failures > 0) {
            $io->error(sprintf('%d failure(s), see the log.', $failures));

            return Command::FAILURE;
        }

        $io->success(sprintf('%d journal(s) processed.', count($journals)));

        return Command::SUCCESS;
    }

    private function reportManualUpdates(SymfonyStyle $io): void
    {
        if ($this->manualUpdates !== []) {
            $io->warning(array_merge(
                ['Automatic Crossref updates are disabled (DOI.AUTO_UPDATE_ENABLED). To declare the review reports with the DOI of the papers, run:'],
                $this->manualUpdates
            ));
        }
    }

    protected function bootstrap(): void
    {
        $this->bootstrapCrossrefEnvironment();
    }

    protected function hasJournalConstants(): bool
    {
        $rvcode = getenv('RVCODE');

        return is_string($rvcode) && $rvcode !== '';
    }

    protected function findJournal(int|string $identifier): ?Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find($identifier);

        return $journal instanceof Episciences_Review && $journal->getRvid() > 0 ? $journal : null;
    }

    protected function createProcessor(LoggerInterface $logger): ReportProcessor
    {
        $repository = new ReviewReportRepository();
        $papers = new DbDoiDepositRepository();
        $crossref = CrossrefEnvironment::createSubmissionClient(new Client(), $logger);

        // The answers of Crossref are read before new DOIs are sent: a DOI sent again has the same file name, and
        // Crossref would still answer with the previous result
        return new ReportProcessor([
            new ModerationStep($repository, SwordClientFactory::create(...), (new ActionRequiredMailer())->notify(...), $logger),
            new DoiConfirmationStep($repository, $crossref, $logger),
            new DoiRegistrationStep(
                $repository,
                $papers,
                new CrossrefExporter((string)DOI_EMAIL_CONTACT),
                $crossref,
                new DoiDepositGuard(),
                CrossrefEnvironment::hasCredentials(),
                $logger
            ),
            new RelationStep($repository, $papers, $logger, CrossrefEnvironment::autoUpdateEnabled() ? null : $this->addManualUpdate($logger)),
            new HalDoiStep($repository, SwordClientFactory::create(...), $logger),
        ], $logger);
    }

    protected function createLogger(SymfonyStyle $io): Logger
    {
        $logger = new Logger('reviewReports', [new StreamHandler(EPISCIENCES_LOG_PATH . 'reviewReports_' . date('Y-m-d') . '.log', Level::Info)]);

        if (!$io->isQuiet()) {
            $logger->pushHandler(new StreamHandler('php://stdout', Level::Info));
        }

        return $logger;
    }

    /**
     * @return Closure(string, int): void
     */
    protected function addManualUpdate(LoggerInterface $logger): Closure
    {
        return function (string $rvcode, int $paperId) use ($logger): void {
            $command = sprintf('doi:manage --rvcode=%s --update --paperid=%d', $rvcode, $paperId);
            $this->manualUpdates[] = $command;
            $logger->warning(sprintf('Paper #%d: its review report is not declared with its DOI at Crossref, run %s', $paperId, $command));
        };
    }

    /**
     * In random order, so that a journal causing a fatal error does not always prevent the same other ones
     *
     * @return list<Episciences_Review>
     */
    protected function journalsInProgress(): array
    {
        $journals = array_map($this->findJournal(...), (new ReviewReportRepository())->findJournalIdsInProgress());
        $journals = array_values(array_filter(
            $journals,
            static fn(?Episciences_Review $journal): bool => $journal !== null && (int)$journal->getStatus() === Episciences_Review::STATUS_VALID
        ));
        shuffle($journals);

        return $journals;
    }

    /**
     * @return int number of failures
     */
    private function processJournal(Episciences_Review $journal, bool $dryRun, Logger $logger): int
    {
        $rvcode = $journal->getCode();
        $lock = $this->acquireLock($rvcode);

        if ($lock === null) {
            $logger->warning(sprintf('%s: already being processed, or its lock file cannot be opened.', $rvcode));

            return 1;
        }

        $logger->pushProcessor(static fn(LogRecord $record): LogRecord => $record->with(extra: $record->extra + ['rvcode' => $rvcode]));

        try {
            Episciences_Review::setCurrentReviewId($journal->getRvid());
            $journal->loadSettings();

            return $this->createProcessor($logger)->process($journal, $dryRun);
        } catch (Throwable $e) {
            $logger->error(sprintf('%s: %s', $e::class, $e->getMessage()), ['exception' => $e]);

            return 1;
        } finally {
            $logger->popProcessor();
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return resource|null null when another run holds it
     */
    private function acquireLock(string $rvcode)
    {
        $directory = CACHE_PATH_METADATA . $rvcode . '/';

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return null;
        }

        $lock = @fopen($directory . 'review_reports_process.lock', 'c');

        if ($lock === false) {
            return null;
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }
}
