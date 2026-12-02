<?php

namespace unit\scripts;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Console\DoiCommandContext;
use Episciences\Crossref\DbDoiDepositRepository;
use DateTimeImmutable;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiUpdater;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use Episciences_Volume;
use Episciences\Volume\CrossrefVolumeExporter;
use Episciences\Volume\DoiQueue as VolumeDoiQueue;
use GetDoiCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;
use unit\library\Episciences\Crossref\InMemoryDoiDepositRepository;
use Episciences\Crossref\DoiDepositOperation;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../../../scripts/GetDoiCommand.php';
require_once __DIR__ . '/../library/Episciences/Crossref/CrossrefTestFixtures.php';
require_once __DIR__ . '/../library/Episciences/Crossref/InMemoryDoiDepositRepository.php';

/**
 * Unit tests for GetDoiCommand.
 *
 * bootstrap() is never run: it re-creates a Zend_Application in 'production' mode, which would
 * be unsafe from a test process. execute() runs on a subclass that skips it (the test bootstrap
 * already sets up the database and constants), logs into a Monolog TestHandler and returns a
 * canned list of journals for --all. The per-action methods are called via Reflection with an
 * unknown rvid/rvcode: the real test DB returns an empty result set for an unknown journal, or
 * the rows a test inserts inside a transaction.
 */
class GetDoiCommandTest extends TestCase
{
    private const UNKNOWN_RVID = 999999999;
    private const UNKNOWN_CODE = 'unknown-test-journal';
    private const PAPER_ID = 999999903;
    private const DOI = '10.12345/' . self::UNKNOWN_CODE . '.' . self::PAPER_ID;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sentRequests = [];

    private ?TestHandler $logs = null;
    private ?Logger $logger = null;

    /** @var list<string> cache directories created by the test */
    private array $cacheDirectories = [];

    /** processJournal() sets the current journal: restored so that later tests keep theirs. */
    private int $currentReviewId = 0;

    protected function setUp(): void
    {
        $this->logs            = new TestHandler(Level::Debug);
        $this->logger          = new Logger('test', [$this->logs]);
        $this->currentReviewId = Episciences_Review::getCurrentReviewId();
    }

    protected function tearDown(): void
    {
        Episciences_Review::setCurrentReviewId($this->currentReviewId);

        foreach ($this->cacheDirectories as $directory) {
            foreach (glob($directory . 'doi_manage_*.lock') ?: [] as $lockFile) {
                @unlink($lockFile);
            }
            if (is_dir($directory)) {
                @rmdir($directory);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @param array<int, mixed> $args */
    private function invokePrivate(object $object, string $method, array $args): mixed
    {
        $reflection = new ReflectionMethod($object, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($object, $args);
    }

    /**
     * Non-interactive, like a cron run: a confirmation gets its default answer.
     *
     * @return array{0: SymfonyStyle, 1: BufferedOutput}
     */
    private function makeIo(): array
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        return [new SymfonyStyle($input, $output), $output];
    }

    private function makeReview(int $rvid = self::UNKNOWN_RVID, string $code = self::UNKNOWN_CODE): Episciences_Review
    {
        $review = new Episciences_Review();
        $review->setRvid($rvid);
        $review->setCode($code);
        return $review;
    }

    private function makeContext(
        ?SymfonyStyle $io = null,
        ?DoiUpdater $doiUpdater = null,
        ?CrossrefSubmissionApiClient $crossrefClient = null,
        bool $dryRun = false,
        bool $force = false
    ): DoiCommandContext {
        return new DoiCommandContext(
            $io ?? $this->makeIo()[0],
            $this->logger,
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $crossrefClient ?? $this->makeCrossrefClient(),
            $doiUpdater ?? $this->makeDoiUpdater(),
            new DoiCheckRecorder(new DbDoiDepositRepository(), $this->logger),
            new DoiDepositGuard(),
            true,
            $dryRun,
            $force,
        );
    }

    /**
     * @param list<array<string, mixed>> $journalRows REVIEW rows returned for --all
     * @param bool $journalConstants whether the RVCODE environment variable defined the journal constants
     */
    private function makeCommand(array $journalRows = [], bool $journalConstants = false): GetDoiCommand
    {
        return new class($this->logger, $journalRows, $journalConstants) extends GetDoiCommand {
            /** @param list<array<string, mixed>> $journalRows */
            public function __construct(
                private readonly Logger $testLogger,
                private readonly array $journalRows,
                private readonly bool $journalConstants
            ) {
                parent::__construct('doi:manage');
            }

            protected function hasJournalConstants(): bool
            {
                return $this->journalConstants;
            }

            protected function bootstrap(): void
            {
            }

            protected function createLogger(): Logger
            {
                return $this->testLogger;
            }

            protected function findJournalRowsWithPendingDois(string $action): array
            {
                return $this->journalRows;
            }
        };
    }

    /** @param array<string, mixed> $options */
    private function runCommand(GetDoiCommand $command, array $options, int $verbosity = OutputInterface::VERBOSITY_QUIET): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($options, ['interactive' => false, 'verbosity' => $verbosity]);
        return $tester;
    }

    private function trackCacheDirectory(string $rvcode): string
    {
        $directory                = CACHE_PATH_METADATA . $rvcode . '/';
        $this->cacheDirectories[] = $directory;
        return $directory;
    }

    /** @return list<LogRecord> */
    private function errorRecords(): array
    {
        return array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->level === Level::Error));
    }

    /** @return list<string> */
    private function logMessages(Level $level): array
    {
        return array_values(array_map(
            static fn(LogRecord $record): string => $record->message,
            array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->level === $level)
        ));
    }

    /**
     * Crossref client answering with $responses in order; with none, any request makes the test error.
     *
     * @param list<Response> $responses
     */
    private function makeCrossrefClient(array $responses = []): CrossrefSubmissionApiClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sentRequests));
        $client = new Client(['handler' => $stack]);

        return new CrossrefSubmissionApiClient(
            $client,
            new Logger('test'),
            'https://deposit.example',
            'https://deposit-test.example',
            'https://query.example',
            'https://query-test.example',
            'login',
            'password'
        );
    }

    /** Never reaches Crossref in the guard-clause branches under test. */
    private function makeDoiUpdater(): DoiUpdater
    {
        return new DoiUpdater($this->makeCrossrefClient(), new DbDoiDepositRepository(), new Logger('test'), true);
    }

    /** A journal registering its DOIs with Crossref under the 10.12345 prefix. */
    private function makeDoiJournal(): Episciences_Review
    {
        $journal = CrossrefTestFixtures::journal();
        $journal->setRvid(self::UNKNOWN_RVID);
        $journal->setCode(self::UNKNOWN_CODE);

        return $journal;
    }

    /** @param list<Response> $responses */
    private function makeSendingDoiUpdater(array $responses): DoiUpdater
    {
        $journal = $this->makeDoiJournal();
        $xmlBuilder = static fn(Episciences_Paper $paper): string => CrossrefTestFixtures::depositXml(
            [(string) $paper->getDoi()],
            $journal->getUrl() . '/' . $paper->getPaperid()
        );

        return new DoiUpdater($this->makeCrossrefClient($responses), new DbDoiDepositRepository(), new Logger('test'), true, $xmlBuilder);
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        return $db;
    }

    /** A published paper of the test journal with its doi_queue entry, inside the current transaction. */
    private function insertPublishedPaper(Zend_Db_Adapter_Abstract $db, string $doiStatus, int $paperId = self::PAPER_ID): void
    {
        $db->insert(T_PAPERS, [
            'PAPERID' => $paperId, 'RVID' => self::UNKNOWN_RVID, 'UID' => 1,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'IDENTIFIER' => 'get-doi-command-test',
            'VERSION' => 1, 'REPOID' => 1, 'RECORD' => '<record/>',
            'DOI' => '10.12345/' . self::UNKNOWN_CODE . '.' . $paperId,
            'WHEN' => '2026-01-01 00:00:00', 'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => '2026-01-15 00:00:00',
        ]);
        $db->insert(T_DOI_QUEUE, [
            'paperid' => $paperId, 'doi_status' => $doiStatus,
            'last_deposit_hash' => str_repeat('a', 64),
            'date_init' => '2026-01-01 00:00:00', 'date_updated' => '2026-01-01 00:00:00',
        ]);
    }

    /** @return array{doi_status: string, last_error: string|null, last_deposit_hash: string|null} */
    private function storedQueue(Zend_Db_Adapter_Abstract $db): array
    {
        /** @var array{doi_status: string, last_error: string|null, last_deposit_hash: string|null} $row */
        $row = $db->fetchRow(
            'SELECT doi_status, last_error, last_deposit_hash FROM ' . T_DOI_QUEUE . ' WHERE paperid = ?',
            [self::PAPER_ID]
        );

        return $row;
    }

    private static function diagnostic(string $recordStatus, string $message, string $doi = self::DOI): Response
    {
        return new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<doi_batch_diagnostic status="completed" sp="test">'
            . '<record_diagnostic status="' . $recordStatus . '"><doi>' . $doi . '</doi><msg>' . $message . '</msg></record_diagnostic>'
            . '<batch_data><record_count>1</record_count><success_count>0</success_count>'
            . '<warning_count>0</warning_count><failure_count>1</failure_count></batch_data>'
            . '</doi_batch_diagnostic>');
    }

    /** @param list<Response> $responses */
    private function runCheck(array $responses, bool $dryRun = false): int
    {
        return $this->invokePrivate(new GetDoiCommand(), 'checkDois', [
            $this->makeContext(null, null, $this->makeCrossrefClient($responses), $dryRun),
            $this->makeReview(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Command metadata
    // -------------------------------------------------------------------------

    public function testCommandName(): void
    {
        $this->assertSame('doi:manage', (new GetDoiCommand())->getName());
    }

    public function testCommandHasExpectedOptions(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();

        foreach ([
            'all', 'rvcode', 'rvid', 'paperid', 'assign-accepted', 'assign-published',
            'request', 'check', 'update', 'retry-failed', 'force', 'volumes', 'fetch-journals', 'dry-run',
        ] as $option) {
            $this->assertTrue($definition->hasOption($option), "Missing option: --{$option}");
        }
    }

    public function testRvcodeOptionRequiresValue(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();
        $this->assertTrue($definition->getOption('rvcode')->isValueRequired());
    }

    public function testFlagsDoNotAcceptValue(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();

        foreach (['dry-run', 'all', 'force', 'volumes'] as $option) {
            $this->assertFalse($definition->getOption($option)->acceptValue(), "--{$option} must be a flag");
        }
    }

    // -------------------------------------------------------------------------
    // Option validation - runs before bootstrap()
    // -------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidOptionsProvider(): array
    {
        $oneTarget  = 'Provide exactly one of --all, --rvcode or --rvid';
        $oneAction  = 'Provide exactly one action';
        $allActions = '--all can only be combined with --request or --check.';
        $paperId    = '--paperid can only be combined with --update or --retry-failed.';
        $volumes    = '--volumes can only be combined with --request or --check.';

        return [
            'no target'                  => [['--request' => true], $oneTarget],
            '--all and --rvcode'         => [['--all' => true, '--rvcode' => 'X', '--request' => true], $oneTarget],
            '--all and --rvid'           => [['--all' => true, '--rvid' => '1', '--request' => true], $oneTarget],
            '--rvcode and --rvid'        => [['--rvcode' => 'X', '--rvid' => '1', '--request' => true], $oneTarget],
            'no action'                  => [['--rvcode' => 'X'], $oneAction],
            'two actions'                => [['--rvcode' => 'X', '--request' => true, '--check' => true], $oneAction],
            '--all --assign-accepted'    => [['--all' => true, '--assign-accepted' => true], $allActions],
            '--all --assign-published'   => [['--all' => true, '--assign-published' => true], $allActions],
            '--all --update'             => [['--all' => true, '--update' => true], $allActions],
            '--all --retry-failed'       => [['--all' => true, '--retry-failed' => true], $allActions],
            '--all --paperid'            => [['--all' => true, '--paperid' => '1', '--request' => true], $paperId],
            '--paperid with --request'   => [['--rvcode' => 'X', '--request' => true, '--paperid' => '1'], $paperId],
            '--volumes alone'            => [['--rvcode' => 'X', '--volumes' => true], $oneAction],
            '--volumes, two actions'     => [['--rvcode' => 'X', '--volumes' => true, '--request' => true, '--check' => true], $oneAction],
            '--volumes --assign-accepted' => [['--rvcode' => 'X', '--volumes' => true, '--assign-accepted' => true], $volumes],
            '--volumes --assign-published' => [['--rvcode' => 'X', '--volumes' => true, '--assign-published' => true], $volumes],
            '--volumes --update'         => [['--rvcode' => 'X', '--volumes' => true, '--update' => true], $volumes],
            '--volumes --retry-failed'   => [['--rvcode' => 'X', '--volumes' => true, '--retry-failed' => true], $volumes],
            '--volumes --paperid'        => [['--rvcode' => 'X', '--volumes' => true, '--request' => true, '--paperid' => '1'], $paperId],
            '--volumes --fetch-journals' => [['--volumes' => true, '--fetch-journals' => true], '--fetch-journals cannot be combined with --volumes.'],
            '--fetch-journals --all'     => [['--fetch-journals' => true, '--all' => true, '--request' => true], '--fetch-journals cannot be combined with --all, --request.'],
            '--fetch-journals --paperid' => [['--fetch-journals' => true, '--paperid' => '1'], '--fetch-journals cannot be combined with --paperid.'],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidOptionsProvider')]
    public function testInvalidOptionsFailWithMessage(array $options, string $expectedMessage): void
    {
        $tester = $this->runCommand($this->makeCommand(), $options, OutputInterface::VERBOSITY_NORMAL);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($expectedMessage, $tester->getDisplay());
        $this->assertSame([], $this->logs->getRecords(), 'Nothing must run after a validation error');
    }

    public function testValidationErrorIsWrittenEvenWithQuiet(): void
    {
        $tester = $this->runCommand($this->makeCommand(), ['--all' => true, '--update' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--all can only be combined with --request or --check.', $tester->getDisplay());
    }

    // -------------------------------------------------------------------------
    // --all - journal selection
    // -------------------------------------------------------------------------

    public function testAll_NoJournalWithPendingDois_SucceedsWithoutProcessing(): void
    {
        $tester = $this->runCommand($this->makeCommand(), ['--all' => true, '--request' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['No journal with pending DOIs for --request'], $this->logMessages(Level::Info));
        $this->assertSame('', $tester->getDisplay());
    }

    public function testAll_InactiveJournalAndPortal_AreSkipped(): void
    {
        $command = $this->makeCommand([
            ['RVID' => 0, 'CODE' => 'portal', 'STATUS' => 1],
            ['RVID' => self::UNKNOWN_RVID, 'CODE' => 'inactive-test-journal', 'STATUS' => 0],
        ]);

        $tester = $this->runCommand($command, ['--all' => true, '--check' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        // Debug, not warning: the cron runs every minute and would repeat it.
        $this->assertSame([], $this->logMessages(Level::Warning));
        $this->assertSame(
            ['inactive-test-journal: journal is not active but has DOIs pending for --check, skipped.'],
            $this->logMessages(Level::Debug)
        );
        $this->assertNotContains('Processing journal portal', $this->logMessages(Level::Info));
    }

    public function testAll_WithTheRvcodeEnvironmentVariable_FailsWithoutProcessing(): void
    {
        $command = $this->makeCommand([['RVID' => self::UNKNOWN_RVID, 'CODE' => 'doi-all-test-env', 'STATUS' => 1]], true);

        $tester = $this->runCommand($command, ['--all' => true, '--check' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(['--all cannot run with the RVCODE environment variable set: unset it.'], $this->logMessages(Level::Error));
        $this->assertNotContains('Processing journal doi-all-test-env', $this->logMessages(Level::Info));
    }

    public function testExecute_UnknownJournal_FailsWithoutProcessing(): void
    {
        $this->db();

        $tester = $this->runCommand($this->makeCommand(), ['--rvcode' => 'doi-unknown-test-journal', '--check' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(["No journal found for identifier 'doi-unknown-test-journal'."], $this->logMessages(Level::Error));
    }

    public function testHasJournalConstants_ReadsTheRvcodeEnvironmentVariable(): void
    {
        $previous = getenv('RVCODE');

        try {
            putenv('RVCODE=doi-env-test');
            $this->assertTrue($this->invokePrivate(new GetDoiCommand(), 'hasJournalConstants', []));
            putenv('RVCODE');
            $this->assertFalse($this->invokePrivate(new GetDoiCommand(), 'hasJournalConstants', []));
        } finally {
            putenv($previous === false ? 'RVCODE' : 'RVCODE=' . $previous);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function manualActionProvider(): array
    {
        return [
            '--assign-accepted'  => ['assign-accepted'],
            '--assign-published' => ['assign-published'],
            '--update'           => ['update'],
            '--retry-failed'     => ['retry-failed'],
        ];
    }

    #[DataProvider('manualActionProvider')]
    public function testProcessJournal_JournalWithoutPendingDoi_RunsTheActionAndSucceeds(string $action): void
    {
        $this->db();
        $this->trackCacheDirectory(self::UNKNOWN_CODE);

        // No response queued: any Crossref request would make the test error.
        $result = $this->invokePrivate(new GetDoiCommand(), 'processJournal', [
            $this->makeReview(), $this->makeContext(), $action, null,
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertSame([], $this->logMessages(Level::Error));
        $this->assertFileExists(CACHE_PATH_METADATA . self::UNKNOWN_CODE . '/doi_manage_' . $action . '.lock');
    }

    public function testProcessJournal_LockFileCannotBeOpened_FailsWithoutProcessing(): void
    {
        $directory = $this->trackCacheDirectory('doi-lock-unreadable-test');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $lockFile = $directory . 'doi_manage_request.lock';
        touch($lockFile);
        chmod($lockFile, 0000);
        if (is_readable($lockFile)) {
            unlink($lockFile);
            self::markTestSkipped('File permissions are not enforced for this user.');
        }

        $result = $this->invokePrivate(new GetDoiCommand(), 'processJournal', [
            $this->makeReview(self::UNKNOWN_RVID, 'doi-lock-unreadable-test'), $this->makeContext(), 'request', null,
        ]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertSame(
            ['doi-lock-unreadable-test: cannot open the lock file ' . $lockFile . '.'],
            $this->logMessages(Level::Error)
        );
    }

    public function testProcessJournal_JournalLockedByAnotherRun_SkipsItAndFails(): void
    {
        $directory = $this->trackCacheDirectory('doi-lock-test');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $otherRun = fopen($directory . 'doi_manage_request.lock', 'c');
        $this->assertNotFalse($otherRun);
        $this->assertTrue(flock($otherRun, LOCK_EX | LOCK_NB));

        try {
            // No response queued: any Crossref request would make the test error.
            $result = $this->invokePrivate(new GetDoiCommand(), 'processJournal', [
                $this->makeReview(self::UNKNOWN_RVID, 'doi-lock-test'), $this->makeContext(), 'request', null,
            ]);
        } finally {
            flock($otherRun, LOCK_UN);
            fclose($otherRun);
        }

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertSame(
            ['doi-lock-test: another doi:manage --request run is processing this journal, skipped.'],
            $this->logMessages(Level::Warning)
        );
    }

    public function testAll_ProcessesEachActiveJournalAndCreatesItsCacheDirectory(): void
    {
        $first   = $this->trackCacheDirectory('doi-all-test-one');
        $second  = $this->trackCacheDirectory('doi-all-test-two');
        $command = $this->makeCommand([
            ['RVID' => self::UNKNOWN_RVID, 'CODE' => 'doi-all-test-one', 'STATUS' => 1],
            ['RVID' => self::UNKNOWN_RVID - 1, 'CODE' => 'doi-all-test-two', 'STATUS' => 1],
        ]);

        $tester = $this->runCommand($command, ['--all' => true, '--check' => true, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $info = $this->logMessages(Level::Info);
        $this->assertContains('Processing journal doi-all-test-one', $info);
        $this->assertContains('Processing journal doi-all-test-two', $info);
        $this->assertDirectoryExists($first);
        $this->assertDirectoryExists($second);
    }

    // -------------------------------------------------------------------------
    // Multi-journal loop - error isolation, journal code on each line, exit code
    // -------------------------------------------------------------------------

    public function testProcessJournals_ExceptionOnOneJournal_ProcessesTheNextAndFails(): void
    {
        $command = new class('doi:manage') extends GetDoiCommand {
            /** @var list<string> */
            public array $processed = [];

            protected function processJournal(Episciences_Review $review, DoiCommandContext $ctx, string $action, ?int $paperId): int
            {
                $this->processed[] = $review->getCode();
                if ($review->getCode() === 'broken') {
                    throw new RuntimeException('Crossref is down');
                }
                return $review->getCode() === 'guarded' ? Command::FAILURE : Command::SUCCESS;
            }
        };
        $journals = [$this->makeReview(1, 'broken'), $this->makeReview(2, 'guarded'), $this->makeReview(3, 'fine')];

        $result = $this->invokePrivate($command, 'processJournals', [$journals, $this->makeContext(), 'request', null]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame(['broken', 'guarded', 'fine'], $command->processed);
        $errors = $this->logMessages(Level::Error);
        $this->assertContains('broken: RuntimeException: Crossref is down', $errors);
        $this->assertInstanceOf(RuntimeException::class, $this->errorRecords()[0]->context['exception'] ?? null, 'The trace must reach the log');
        $this->assertStringContainsString('DOI processing failed for 2 journal(s): broken (RuntimeException: Crossref is down); guarded (', (string) end($errors));
    }

    public function testProcessJournals_LinesLoggedDuringAJournalCarryItsCode(): void
    {
        $command = new class('doi:manage') extends GetDoiCommand {
            protected function processJournal(Episciences_Review $review, DoiCommandContext $ctx, string $action, ?int $paperId): int
            {
                $ctx->logger->info('Paper #1: deposit sent');
                return Command::SUCCESS;
            }
        };

        $result = $this->invokePrivate($command, 'processJournals', [[$this->makeReview(1, 'a'), $this->makeReview(2, 'b')], $this->makeContext(), 'check', null]);

        $this->assertSame(Command::SUCCESS, $result);
        $journalCodes = array_map(
            static fn(LogRecord $record): ?string => $record->extra['rvcode'] ?? null,
            array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->message === 'Paper #1: deposit sent'))
        );
        $this->assertSame(['a', 'b'], $journalCodes);
        $this->logger->info('after the loop');
        $this->assertArrayNotHasKey('rvcode', $this->logs->getRecords()[count($this->logs->getRecords()) - 1]->extra);
    }

    public function testProcessJournals_PaperRefusedByTheDepositRules_FailsLoudlyAndSendsNothing(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_ASSIGNED);
            $this->trackCacheDirectory(self::UNKNOWN_CODE);

            // The journal has no DOI settings: DoiUpdater refuses the paper. The mocked Crossref
            // client has no response queued, so any request would make the test error.
            $result = $this->invokePrivate(new GetDoiCommand(), 'processJournals', [
                [$this->makeReview()], $this->makeContext(), 'request', null,
            ]);

            $this->assertSame(Command::FAILURE, $result);
            $this->assertSame([], $this->sentRequests);
            $this->assertSame('assigned', $this->storedQueue($db)['doi_status']);
            $errors = $this->logMessages(Level::Error);
            $this->assertContains(self::UNKNOWN_CODE . ': 1 of 1 paper(s) were not sent to Crossref: see the log for the reason of each one.', $errors);
            $this->assertStringStartsWith('DOI processing failed for 1 journal(s): ' . self::UNKNOWN_CODE, (string) end($errors));
        } finally {
            $db->rollBack();
        }
    }

    public function testForEachEntry_ExceptionOnOnePaper_ProcessesTheNextPapers(): void
    {
        $entries = [];
        foreach ([1, 2, 3] as $paperId) {
            $entries[] = [
                'paper' => new Episciences_Paper(['PAPERID' => $paperId]),
                'doiq'  => new Episciences_Paper_DoiQueue(['paperid' => $paperId]),
            ];
        }
        $visited = [];
        $step    = static function (array $entry) use (&$visited): bool {
            $paperId   = $entry['paper']->getPaperId();
            $visited[] = $paperId;
            if ($paperId === 1) {
                throw new RuntimeException('Deadlock found');
            }
            return $paperId === 2;
        };

        $failed = $this->invokePrivate(new GetDoiCommand(), 'forEachEntry', [$this->makeContext(), 'journal', $entries, $step]);

        $this->assertSame(2, $failed);
        $this->assertSame([1, 2, 3], $visited);
        $this->assertSame(['journal: paper #1: RuntimeException: Deadlock found'], $this->logMessages(Level::Error));
        $this->assertInstanceOf(RuntimeException::class, $this->errorRecords()[0]->context['exception'] ?? null, 'The trace must reach the log');
    }

    // -------------------------------------------------------------------------
    // Confirmation above MAX_WITHOUT_CONFIRM, --force
    // -------------------------------------------------------------------------

    private function insertAssignedPapers(Zend_Db_Adapter_Abstract $db, int $count, string $doiStatus = Episciences_Paper_DoiQueue::STATUS_ASSIGNED): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->insertPublishedPaper($db, $doiStatus, self::PAPER_ID - $i);
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function largeSubmissionActionProvider(): array
    {
        return [
            '--update'       => ['updateDois', Episciences_Paper_DoiQueue::STATUS_PUBLIC],
            '--retry-failed' => ['retryFailedDois', Episciences_Paper_DoiQueue::STATUS_FAILED],
        ];
    }

    #[DataProvider('largeSubmissionActionProvider')]
    public function testAboveLimitWithoutForce_SendsNothing(string $method, string $doiStatus): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertAssignedPapers($db, 21, $doiStatus);

            $result = $this->invokePrivate(new GetDoiCommand(), $method, [
                $this->makeContext(null, $this->makeSendingDoiUpdater([])),
                $this->makeDoiJournal(),
                null,
            ]);

            $this->assertSame(Command::FAILURE, $result);
            $this->assertSame([], $this->sentRequests);
            $this->assertStringContainsString('21 DOIs pending, above the limit of 20.', $this->logMessages(Level::Warning)[0] ?? '');
        } finally {
            $db->rollBack();
        }
    }

    public function testIsLargeSubmissionAllowed_ConfirmedInteractively(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(true);
        $stream = fopen('php://memory', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, "yes\n");
        rewind($stream);
        $input->setStream($stream);
        $io = new SymfonyStyle($input, new BufferedOutput());

        $allowed = $this->invokePrivate(new GetDoiCommand(), 'isLargeSubmissionAllowed', [
            $this->makeContext($io), self::UNKNOWN_CODE, 21, 'request',
        ]);

        $this->assertTrue($allowed);
        $this->assertSame([], $this->logMessages(Level::Warning));
    }

    public function testRequestDois_AboveLimitWithoutForce_SendsNothingAndTellsHowToUnblock(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertAssignedPapers($db, 21);

            $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [
                $this->makeContext(null, $this->makeSendingDoiUpdater([])),
                $this->makeDoiJournal(),
            ]);

            $this->assertSame(Command::FAILURE, $result);
            $this->assertSame([], $this->sentRequests);
            $this->assertSame(
                [sprintf('%1$s: 21 DOIs pending, above the limit of 20. Run doi:manage --rvcode %1$s --request --force to send them.', self::UNKNOWN_CODE)],
                $this->logMessages(Level::Warning)
            );
        } finally {
            $db->rollBack();
        }
    }

    public function testRequestDois_AboveLimitWithForce_SendsEveryDoi(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertAssignedPapers($db, 21);
            [$io, $output] = $this->makeIo();
            $updater = $this->makeSendingDoiUpdater(array_fill(0, 21, new Response(200)));

            $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [
                $this->makeContext($io, $updater, null, false, true),
                $this->makeDoiJournal(),
            ]);

            $this->assertSame(Command::SUCCESS, $result, $output->fetch());
            $this->assertCount(21, $this->sentRequests);
            $this->assertContains(sprintf('%s: sending 21 DOIs with --force (--request).', self::UNKNOWN_CODE), $this->logMessages(Level::Info));
        } finally {
            $db->rollBack();
        }
    }

    // -------------------------------------------------------------------------
    // requestDois() - empty submission queue guard
    // -------------------------------------------------------------------------

    public function testRequestDois_NoAssignedDois_ReturnsSuccessWithoutCallingCrossref(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [$this->makeContext($io), $this->makeReview()]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('No DOIs to submit', $output->fetch());
    }

    public function testRequestDois_ListsTheDoisAndSendsNothingForARefusedPaper(): void
    {
        $db = \Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof \Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        $paperId = 999999902;
        $doi     = '10.12345/' . self::UNKNOWN_CODE . '.' . $paperId;
        $db->beginTransaction();

        try {
            $db->insert(T_PAPERS, [
                'PAPERID' => $paperId, 'RVID' => self::UNKNOWN_RVID, 'UID' => 1,
                'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'IDENTIFIER' => 'get-doi-command-test',
                'VERSION' => 1, 'REPOID' => 1, 'RECORD' => '<record/>', 'DOI' => $doi,
                'WHEN' => '2026-01-01 00:00:00', 'SUBMISSION_DATE' => '2026-01-01 00:00:00',
                'PUBLICATION_DATE' => '2026-01-15 00:00:00',
            ]);
            $db->insert(T_DOI_QUEUE, [
                'paperid' => $paperId, 'doi_status' => 'assigned',
                'date_init' => '2026-01-01 00:00:00', 'date_updated' => '2026-01-01 00:00:00',
            ]);
            [$io, $output] = $this->makeIo();

            // The review has no DOI settings loaded: DoiUpdater refuses the paper. The mocked
            // Crossref client has no response queued, so any request would make the test error.
            $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [$this->makeContext($io), $this->makeReview()]);
            $display = $output->fetch();

            $this->assertSame(Command::FAILURE, $result);
            $this->assertStringContainsString('DOIs to register at Crossref', $display);
            $this->assertStringContainsString($doi, $display);
            $this->assertStringContainsString('1 of 1 paper(s) were not sent to Crossref', $display);
            $this->assertSame('assigned', $db->fetchOne('SELECT doi_status FROM ' . T_DOI_QUEUE . ' WHERE paperid = ?', [$paperId]));
        } finally {
            $db->rollBack();
        }
    }

    // -------------------------------------------------------------------------
    // updateDois() - empty registered-DOI queue guard
    // -------------------------------------------------------------------------

    public function testReportSubmission_SentButNotRecorded_ReturnsFailureAndAsksForReconciliation(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'reportSubmission', [
            $this->makeContext($io),
            'jtest',
            2,
            ['notSent' => 0, 'notRecorded' => 1],
            'Submission completed.',
        ]);
        $display = $output->fetch();

        $this->assertSame(Command::FAILURE, $result);
        $this->assertStringContainsString('1 of 2 paper(s) were sent to Crossref but their DOI status', $display);
        $this->assertStringNotContainsString('were not sent to Crossref', $display);
        $this->assertStringNotContainsString('Submission completed.', $display);
    }

    /**
     * A deposit sent whose status could not be saved is counted apart from the papers not sent.
     */
    public function testSubmitAll_SentButNotRecorded_IsCountedApart(): void
    {
        $repository = new InMemoryDoiDepositRepository(
            CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_ASSIGNED),
            CrossrefTestFixtures::publishedPaper(),
            false
        );
        $xml = CrossrefTestFixtures::depositXml();
        $doiUpdater = new DoiUpdater(
            $this->makeCrossrefClient([new Response(200)]),
            $repository,
            new Logger('test'),
            true,
            static fn(Episciences_Paper $paper, \DateTimeInterface $at): string => $xml
        );
        $entry = [
            'paper' => CrossrefTestFixtures::publishedPaper(),
            'doiq' => CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_ASSIGNED),
        ];

        $outcome = $this->invokePrivate(new GetDoiCommand(), 'submitAll', [
            $this->makeContext(null, $doiUpdater),
            CrossrefTestFixtures::journal(),
            [$entry],
            static fn(): DoiDepositOperation => DoiDepositOperation::Registration,
        ]);

        $this->assertSame(['notSent' => 0, 'notRecorded' => 1], $outcome);
        $this->assertCount(1, $this->sentRequests);
    }

    public function testReportSubmission_AllSent_ReturnsSuccess(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'reportSubmission', [
            $this->makeContext($io),
            'jtest',
            2,
            ['notSent' => 0, 'notRecorded' => 0],
            'Submission completed.',
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Submission completed.', $output->fetch());
    }

    public function testUpdateDois_NoRegisteredDois_ReturnsSuccessWithoutCallingCrossref(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [$this->makeContext($io), $this->makeReview(), null]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('No registered DOIs found to update', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // checkDois() - empty collection, status query never issued
    // -------------------------------------------------------------------------

    public function testCheckDois_NoPendingDois_ReturnsSuccessWithoutFetchingStatus(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'checkDois', [$this->makeContext($io), $this->makeReview()]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('DOI status check completed', $output->fetch());
    }

    public function testCheckDois_RejectedRegistration_BecomesFailedWithTheCrossrefMessage(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_REQUESTED);

            $this->assertSame(Command::FAILURE, $this->runCheck([self::diagnostic('Failure', 'Invalid ISSN')]));

            $this->assertSame(
                ['doi_status' => 'failed', 'last_error' => 'Invalid ISSN', 'last_deposit_hash' => null],
                $this->storedQueue($db)
            );
            $this->assertTrue($this->logs->hasErrorThatContains(self::UNKNOWN_CODE . ': 1 of 1 paper(s) could not be checked or were rejected by Crossref'));
        } finally {
            $db->rollBack();
        }
    }

    public function testCheckDois_RejectedUpdate_BecomesUpdateFailed(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING);

            $this->runCheck([self::diagnostic('Failure', 'Timestamp too old')]);

            $this->assertSame(
                ['doi_status' => 'update-failed', 'last_error' => 'Timestamp too old', 'last_deposit_hash' => null],
                $this->storedQueue($db)
            );
        } finally {
            $db->rollBack();
        }
    }

    public function testCheckDois_AcceptedDeposit_BecomesPublicAndClearsTheLastError(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING);
            $db->update(T_DOI_QUEUE, ['last_error' => 'previous rejection'], ['paperid = ?' => self::PAPER_ID]);

            $this->assertSame(Command::SUCCESS, $this->runCheck([self::diagnostic('Success', 'Successfully updated')]));

            $this->assertSame(
                ['doi_status' => 'public', 'last_error' => null, 'last_deposit_hash' => str_repeat('a', 64)],
                $this->storedQueue($db)
            );
        } finally {
            $db->rollBack();
        }
    }

    public function testCheckDois_DoiMissingFromTheAnswer_LeavesTheStatusUnchanged(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_REQUESTED);

            $this->assertSame(Command::SUCCESS, $this->runCheck([self::diagnostic('Failure', 'Invalid ISSN', '10.12345/another')]), 'Not a rejection of this DOI: checked again next time');

            $this->assertSame('requested', $this->storedQueue($db)['doi_status']);
        } finally {
            $db->rollBack();
        }
    }

    public function testCheckDois_DryRun_WritesNothing(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_REQUESTED);

            $this->runCheck([self::diagnostic('Failure', 'Invalid ISSN')], dryRun: true);

            $this->assertSame(
                ['doi_status' => 'requested', 'last_error' => null, 'last_deposit_hash' => str_repeat('a', 64)],
                $this->storedQueue($db)
            );
        } finally {
            $db->rollBack();
        }
    }

    // -------------------------------------------------------------------------
    // retryFailedDois() and updateDois() --paperid
    // -------------------------------------------------------------------------

    /** @return iterable<string, array{string, string}> */
    public static function rejectedDeposits(): iterable
    {
        yield 'registration' => [Episciences_Paper_DoiQueue::STATUS_FAILED, Episciences_Paper_DoiQueue::STATUS_REQUESTED];
        yield 'update' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING];
    }

    /** @dataProvider rejectedDeposits */
    public function testRetryFailedDois_SendsTheRejectedDepositAgain(string $rejectedStatus, string $pendingStatus): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, $rejectedStatus);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'retryFailedDois', [
                $this->makeContext($io, $this->makeSendingDoiUpdater([new Response(200)])), $this->makeDoiJournal(), null,
            ]);

            $this->assertSame(Command::SUCCESS, $result, $output->fetch());
            $this->assertCount(1, $this->sentRequests);
            $stored = $this->storedQueue($db);
            $this->assertSame($pendingStatus, $stored['doi_status']);
            $this->assertNotSame(str_repeat('a', 64), $stored['last_deposit_hash']);
        } finally {
            $db->rollBack();
        }
    }

    public function testRetryFailedDois_IgnoresAPaperWhoseDepositWasNotRejected(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_REQUESTED);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'retryFailedDois', [
                $this->makeContext($io, $this->makeSendingDoiUpdater([])), $this->makeDoiJournal(), self::PAPER_ID,
            ]);

            $this->assertSame(Command::SUCCESS, $result);
            $this->assertStringContainsString('No rejected deposit to send again', $output->fetch());
            $this->assertSame([], $this->sentRequests);
        } finally {
            $db->rollBack();
        }
    }

    /** @dataProvider updatableStatuses */
    public function testUpdateDois_WithPaperId_SendsAPendingOrRejectedUpdateAgain(string $status): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, $status);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [
                $this->makeContext($io, $this->makeSendingDoiUpdater([new Response(200)])), $this->makeDoiJournal(), self::PAPER_ID,
            ]);

            $this->assertSame(Command::SUCCESS, $result, $output->fetch());
            $this->assertCount(1, $this->sentRequests);
            $this->assertSame('update-pending', $this->storedQueue($db)['doi_status']);
        } finally {
            $db->rollBack();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function updatableStatuses(): iterable
    {
        yield 'update pending' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING];
        yield 'update failed' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED];
    }

    public function testUpdateDois_WithoutPaperId_IgnoresRejectedUpdates(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED);
            [$io] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [
                $this->makeContext($io, $this->makeSendingDoiUpdater([])), $this->makeDoiJournal(), null,
            ]);

            $this->assertSame(Command::SUCCESS, $result);
            $this->assertSame([], $this->sentRequests);
            $this->assertSame('update-failed', $this->storedQueue($db)['doi_status']);
        } finally {
            $db->rollBack();
        }
    }

    public function testUpdateDois_WithPaperId_RefusesAnUnconfirmedRegistration(): void
    {
        $db = $this->db();
        $db->beginTransaction();

        try {
            $this->insertPublishedPaper($db, Episciences_Paper_DoiQueue::STATUS_REQUESTED);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [
                $this->makeContext($io, $this->makeSendingDoiUpdater([])), $this->makeDoiJournal(), self::PAPER_ID,
            ]);

            $this->assertSame(Command::FAILURE, $result);
            $this->assertStringContainsString('nothing sent', $output->fetch());
            $this->assertSame([], $this->sentRequests);
            $this->assertSame('requested', $this->storedQueue($db)['doi_status']);
        } finally {
            $db->rollBack();
        }
    }

    // -------------------------------------------------------------------------
    // assignDois() - empty paper list, loop never entered
    // -------------------------------------------------------------------------

    public function testAssignDois_NoEligiblePapers_ReturnsSuccessWithZeroAssigned(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'assignDois', [
            $this->makeContext($io),
            Episciences_Paper::STATUS_PUBLISHED,
            $this->makeReview(),
            new Episciences_Review_DoiSettings(),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Assigned 0 DOI(s)', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // fetchJournals() - HTTP mocked, no DB involved
    // -------------------------------------------------------------------------

    public function testFetchJournals_Success_WritesJournalsFileAndWarnsAboutDeprecation(): void
    {
        $targetFile = CACHE_PATH_METADATA . 'journals.json';
        $previous   = is_file($targetFile) ? file_get_contents($targetFile) : null;

        try {
            $http = new Client([
                'handler' => HandlerStack::create(new MockHandler([
                    new Response(200, [], '[{"rvcode":"epiga"}]'),
                ])),
            ]);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'fetchJournals', [$io, $http, $this->logger]);

            $this->assertSame(Command::SUCCESS, $result);
            $display = $output->fetch();
            $this->assertStringContainsString('Journals list saved to', $display);
            $this->assertStringContainsString('--fetch-journals is deprecated', $display);
            $this->assertStringContainsString('--fetch-journals is deprecated', $this->logMessages(Level::Warning)[0]);
            $this->assertSame('[{"rvcode":"epiga"}]', file_get_contents($targetFile));
        } finally {
            if ($previous === null) {
                @unlink($targetFile);
            } else {
                file_put_contents($targetFile, $previous);
            }
        }
    }

    public function testFetchJournals_HttpFailure_ReturnsFailure(): void
    {
        $http = new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new ConnectException('Connection refused', new Request('GET', 'https://example.test')),
            ])),
        ]);
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'fetchJournals', [$io, $http, new Logger('test')]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertStringContainsString('API request failed', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // --volumes - proceedings volume DOIs (queue, status writes and lock in memory)
    // -------------------------------------------------------------------------

    private const VOLUME_DOI = '10.12345/' . self::UNKNOWN_CODE . '.proceedings.51';

    /** @return array{volume: Episciences_Volume, doiq: VolumeDoiQueue} */
    private function makeVolumeEntry(int $vid, string $status, string $doi = self::VOLUME_DOI, ?string $dateUpdated = null): array
    {
        $volume = new Episciences_Volume();
        $volume->setVid($vid);
        $volume->setRvid(self::UNKNOWN_RVID);
        $volume->setTitles(['en' => 'Proceedings']);
        $volume->setSettings([
            Episciences_Volume::VOLUME_IS_PROCEEDING   => '1',
            Episciences_Volume::VOLUME_CONFERENCE_NAME => 'Conference',
            Episciences_Volume::VOLUME_CONFERENCE_DOI  => $doi,
        ]);
        $volume->setEditors([]);
        $volume->markEditorsLoaded();

        return ['volume' => $volume, 'doiq' => VolumeDoiQueue::fromRow(['id' => $vid, 'vid' => $vid, 'doi_status' => $status, 'date_updated' => $dateUpdated])];
    }

    /**
     * Runs requestVolumeDois() or checkVolumeDois() for the DOI journal, non-interactively.
     *
     * @param list<Response|\Throwable> $responses
     * @return array{0: int, 1: string} exit code and display
     */
    private function runVolumeAction(InMemoryVolumeDoiCommand $command, string $method, array $responses, bool $dryRun = false): array
    {
        [$io, $output] = $this->makeIo();
        $ctx = $this->makeContext($io, null, $this->makeCrossrefClient($responses), $dryRun);

        // As processJournal() does, the journal settings are loaded before the action: otherwise the first
        // getSetting() call (export) would load them again from the database and drop the DOI settings.
        $journal     = $this->makeDoiJournal();
        $doiSettings = $journal->getDoiSettings();
        $journal->applySettingsFromRows([]);
        $journal->setDoiSettings($doiSettings);

        $result = $this->invokePrivate($command, $method, [$ctx, $journal]);

        return [$result, $output->fetch()];
    }

    private static function volumeDiagnostic(string $batchStatus, string $recordStatus, string $doi = self::VOLUME_DOI): Response
    {
        return new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<doi_batch_diagnostic status="' . $batchStatus . '">'
            . '<record_diagnostic status="' . $recordStatus . '"><doi>' . $doi . '</doi><msg>done</msg></record_diagnostic>'
            . '<batch_data><success_count>1</success_count><failure_count>0</failure_count><warning_count>0</warning_count></batch_data>'
            . '</doi_batch_diagnostic>');
    }

    public function testRequestVolumeDois_PostsTheVolumeXmlAndClaimsTheDoi(): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_ASSIGNED)]);

        [$result, $display] = $this->runVolumeAction($command, 'requestVolumeDois', [new Response(200, [], 'queued')]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([VolumeDoiQueue::STATUS_ASSIGNED], $command->requestedStatuses);
        $this->assertCount(1, $this->sentRequests);
        $request = $this->sentRequests[0]['request'];
        $this->assertSame('https://deposit.example', (string) $request->getUri());
        $body = (string) $request->getBody();
        $this->assertStringContainsString('filename="' . self::UNKNOWN_CODE . '-volume-1134.xml"', $body);
        $this->assertStringContainsString('<doi>' . self::VOLUME_DOI . '</doi>', $body);
        $this->assertSame([['1134', VolumeDoiQueue::STATUS_REQUESTED]], $command->saved);
        $this->assertStringContainsString('Volume DOIs to register at Crossref', $display);
        $this->assertStringContainsString(self::VOLUME_DOI, $display);
        $this->assertStringContainsString('Volume DOI submission completed', $display);
    }

    public function testRequestVolumeDois_DryRun_UsesTheTestApiAndKeepsTheStatus(): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_ASSIGNED)]);

        [$result] = $this->runVolumeAction($command, 'requestVolumeDois', [new Response(200, [], 'queued')], true);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame('https://deposit-test.example', (string) $this->sentRequests[0]['request']->getUri());
        $this->assertSame([], $command->saved);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedVolumeDois(): iterable
    {
        yield 'no DOI' => ['', 'Volume #1: deposit refused, nothing sent to Crossref: Volume #1 has no proceedings DOI. It will be sent again once the volume is saved.'];
        yield 'DOI of another prefix' => [
            '10.99999/' . self::UNKNOWN_CODE . '.proceedings.51',
            'Volume #1: deposit refused, nothing sent to Crossref: the DOI 10.99999/' . self::UNKNOWN_CODE . '.proceedings.51 does not start with a prefix accepted for a registration (10.12345). It will be sent again once the volume is saved.',
        ];
    }

    #[DataProvider('refusedVolumeDois')]
    public function testRequestVolumeDois_RefusedVolume_IsLoggedAsAnErrorAndTheOthersAreSent(string $doi, string $error): void
    {
        $command = new InMemoryVolumeDoiCommand([
            $this->makeVolumeEntry(1, VolumeDoiQueue::STATUS_ASSIGNED, $doi),
            $this->makeVolumeEntry(2, VolumeDoiQueue::STATUS_ASSIGNED),
        ]);

        [$result, $display] = $this->runVolumeAction($command, 'requestVolumeDois', [new Response(200, [], 'queued')]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertCount(1, $this->sentRequests, 'Only the second volume is sent');
        $this->assertSame(
            [['1', VolumeDoiQueue::STATUS_REQUESTED], ['1', VolumeDoiQueue::STATUS_FAILED], ['2', VolumeDoiQueue::STATUS_REQUESTED]],
            $command->saved,
            'The refused DOI is unlocked for the volume form, and not sent again by the cron'
        );
        $errors = $this->logMessages(Level::Error);
        $this->assertContains($error, $errors);
        $this->assertContains(self::UNKNOWN_CODE . ': 1 of 2 volume(s) were not sent to Crossref: see the log for the reason of each one.', $errors);
        $this->assertStringContainsString('1 of 2 volume(s) were not sent to Crossref', $display);
    }

    public function testRequestVolumeDois_CrossrefFailure_GivesTheDoiBackAndSendsTheNextVolume(): void
    {
        $command = new InMemoryVolumeDoiCommand([
            $this->makeVolumeEntry(1, VolumeDoiQueue::STATUS_ASSIGNED),
            $this->makeVolumeEntry(2, VolumeDoiQueue::STATUS_ASSIGNED, '10.12345/' . self::UNKNOWN_CODE . '.proceedings.52'),
        ]);

        [$result] = $this->runVolumeAction($command, 'requestVolumeDois', [
            new ConnectException('down', new Request('POST', 'https://deposit.example')),
            new Response(200, [], 'queued'),
        ]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertCount(2, $this->sentRequests);
        $this->assertSame(
            [['1', VolumeDoiQueue::STATUS_REQUESTED], ['1', VolumeDoiQueue::STATUS_ASSIGNED], ['2', VolumeDoiQueue::STATUS_REQUESTED]],
            $command->saved
        );
        $this->assertContains(self::UNKNOWN_CODE . ': volume #1: GuzzleHttp\Exception\ConnectException: down', $this->logMessages(Level::Error));
    }

    public function testRequestVolumeDois_DoiBeingEdited_IsNotSentNorCountedAsAFailure(): void
    {
        $command            = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_ASSIGNED)]);
        $command->claimable = false;

        [$result] = $this->runVolumeAction($command, 'requestVolumeDois', []);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertSame([], $command->saved);
        $this->assertSame(
            ['Volume #1134 skipped: its DOI is being edited or is no longer assigned, it will be sent on the next run.'],
            $this->logMessages(Level::Warning)
        );
    }

    public function testRequestVolumeDois_AboveLimitWithoutForce_SendsNothingAndTellsHowToUnblock(): void
    {
        $entries = [];
        for ($vid = 1; $vid <= 21; $vid++) {
            $entries[] = $this->makeVolumeEntry($vid, VolumeDoiQueue::STATUS_ASSIGNED, self::VOLUME_DOI . $vid);
        }
        $command = new InMemoryVolumeDoiCommand($entries);

        [$result] = $this->runVolumeAction($command, 'requestVolumeDois', []);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertSame([], $command->saved);
        $this->assertSame(
            [sprintf('%1$s: 21 DOIs pending, above the limit of 20. Run doi:manage --rvcode %1$s --request --volumes --force to send them.', self::UNKNOWN_CODE)],
            $this->logMessages(Level::Warning)
        );
    }

    public function testRequestVolumeDois_EmptyQueue_ReturnsSuccess(): void
    {
        [$result, $display] = $this->runVolumeAction(new InMemoryVolumeDoiCommand([]), 'requestVolumeDois', []);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([], $this->sentRequests);
        $this->assertStringContainsString('No volume DOIs to submit', $display);
    }

    public function testCheckVolumeDois_Success_MarksTheDoiPublic(): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED)]);

        [$result, $display] = $this->runVolumeAction($command, 'checkVolumeDois', [
            self::volumeDiagnostic('completed', 'Success', strtoupper(self::VOLUME_DOI)),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([VolumeDoiQueue::STATUS_REQUESTED], $command->requestedStatuses);
        parse_str($this->sentRequests[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame(self::UNKNOWN_CODE . '-volume-1134.xml', $query['file_name']);
        $this->assertSame([['1134', VolumeDoiQueue::STATUS_PUBLIC]], $command->saved);
        $this->assertStringContainsString('Volume DOI status check completed', $display);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function unconfirmedVolumeDiagnostics(): array
    {
        return [
            'batch in progress' => ['in_process', 'Success', false],
            'dry-run success'   => ['completed', 'Success', true],
        ];
    }

    #[DataProvider('unconfirmedVolumeDiagnostics')]
    public function testCheckVolumeDois_UnconfirmedOrDryRun_KeepsTheStatus(string $batchStatus, string $recordStatus, bool $dryRun): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED)]);

        [$result] = $this->runVolumeAction($command, 'checkVolumeDois', [self::volumeDiagnostic($batchStatus, $recordStatus)], $dryRun);

        $this->assertSame(Command::SUCCESS, $result);
        $uri = $this->sentRequests[0]['request']->getUri();
        $this->assertSame($dryRun ? 'query-test.example' : 'query.example', $uri->getHost());
        $this->assertSame([], $command->saved);
    }

    public function testCheckVolumeDois_RejectedDeposit_IsAnErrorAndBecomesFailed(): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED)]);

        [$result] = $this->runVolumeAction($command, 'checkVolumeDois', [self::volumeDiagnostic('completed', 'Failure')]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame([['1134', VolumeDoiQueue::STATUS_FAILED]], $command->saved, 'Not sent again by the cron until the volume is saved');
        $errors = $this->logMessages(Level::Error);
        $this->assertContains('Volume #1134: deposit of DOI ' . self::VOLUME_DOI . ' rejected by Crossref (status: Failure, done). It will be sent again once the volume is saved.', $errors);
        $this->assertContains(self::UNKNOWN_CODE . ': 1 of 1 volume(s) could not be checked or were rejected by Crossref: see the log for the reason of each one.', $errors);
    }

    public function testCheckVolumeDois_DepositUnknownToCrossrefAfterTheGraceDelay_GoesBackToAssigned(): void
    {
        $claimedAt = date('Y-m-d H:i:s', time() - 2 * 3600);
        $command   = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED, self::VOLUME_DOI, $claimedAt)]);

        [$result] = $this->runVolumeAction($command, 'checkVolumeDois', [self::unknownSubmission()]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertSame([['1134', VolumeDoiQueue::STATUS_ASSIGNED]], $command->saved, 'Sent again on the next --request --volumes');
        $this->assertContains(
            'Volume #1134: Crossref has no deposit of DOI ' . self::VOLUME_DOI . ', it will be sent again on the next --request --volumes.',
            $this->logMessages(Level::Error)
        );
    }

    public function testCheckVolumeDois_DepositJustClaimedAndUnknownToCrossref_KeepsTheStatus(): void
    {
        $claimedAt = date('Y-m-d H:i:s', time() - 60);
        $command   = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED, self::VOLUME_DOI, $claimedAt)]);

        [$result] = $this->runVolumeAction($command, 'checkVolumeDois', [self::unknownSubmission()]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame([], $command->saved);
        $this->assertSame([], $this->logMessages(Level::Error));
    }

    private static function unknownSubmission(): Response
    {
        return new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<doi_batch_diagnostic status="unknown_submission" sp="test"><submission_id>0</submission_id><batch_id/></doi_batch_diagnostic>');
    }

    public function testProcessJournal_VolumeAction_LockFileNameHasNoSpace(): void
    {
        $this->trackCacheDirectory(self::UNKNOWN_CODE);

        $result = $this->invokePrivate(new InMemoryVolumeDoiCommand([]), 'processJournal', [
            $this->makeReview(), $this->makeContext(), 'request --volumes', null,
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertFileExists(CACHE_PATH_METADATA . self::UNKNOWN_CODE . '/doi_manage_request-volumes.lock');
    }

    public function testCheckVolumeDois_DryRunRejectedDeposit_KeepsTheStatus(): void
    {
        $command = new InMemoryVolumeDoiCommand([$this->makeVolumeEntry(1134, VolumeDoiQueue::STATUS_REQUESTED)]);

        $this->runVolumeAction($command, 'checkVolumeDois', [self::volumeDiagnostic('completed', 'Failure')], true);

        $this->assertSame([], $command->saved);
    }

    public function testCheckVolumeDois_StatusNotFetchedOrNotSaved_IsAFailure(): void
    {
        $command = new InMemoryVolumeDoiCommand([
            $this->makeVolumeEntry(1, VolumeDoiQueue::STATUS_REQUESTED),
            $this->makeVolumeEntry(2, VolumeDoiQueue::STATUS_REQUESTED),
        ]);
        $command->saveSucceeds = false;

        [$result] = $this->runVolumeAction($command, 'checkVolumeDois', [
            new Response(500),
            self::volumeDiagnostic('completed', 'Success'),
        ]);

        $this->assertSame(Command::FAILURE, $result);
        $errors = $this->logMessages(Level::Error);
        $this->assertContains('Volume #1: Crossref status could not be fetched or parsed.', $errors);
        $this->assertContains('Volume #2: DOI ' . self::VOLUME_DOI . ' registered but its status could not be saved, it will be checked again on the next run.', $errors);
        $this->assertNotContains('Volume #2: DOI ' . self::VOLUME_DOI . ' is now public.', $this->logMessages(Level::Info));
    }

    public function testAll_Volumes_SelectsTheJournalsFromTheVolumeQueue(): void
    {
        $this->trackCacheDirectory('doi-all-volumes-test');
        $command = new InMemoryVolumeDoiCommand([], $this->logger, [['RVID' => self::UNKNOWN_RVID, 'CODE' => 'doi-all-volumes-test', 'STATUS' => 1]]);

        $tester = $this->runCommand($command, ['--all' => true, '--check' => true, '--volumes' => true, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['check --volumes'], $command->journalActions);
        $this->assertSame([VolumeDoiQueue::STATUS_REQUESTED], $command->requestedStatuses);
        $this->assertContains('Processing journal doi-all-volumes-test', $this->logMessages(Level::Info));
    }
}

/**
 * doi:manage with the volume DOI queue, the status writes, the DOI lock and the exporter in memory.
 */
final class InMemoryVolumeDoiCommand extends GetDoiCommand
{
    /** @var list<array{string, string}> vid and status of each saved entry */
    public array $saved = [];

    /** @var list<string> statuses looked up in the queue */
    public array $requestedStatuses = [];

    /** @var list<string> actions the journals were looked up for (--all) */
    public array $journalActions = [];

    /** Whether the DOI can be claimed (not being edited, still assigned) */
    public bool $claimable = true;

    public bool $saveSucceeds = true;

    /**
     * @param list<array{volume: Episciences_Volume, doiq: VolumeDoiQueue}> $queue
     * @param list<array<string, mixed>> $journalRows REVIEW rows returned for --all
     */
    public function __construct(
        private readonly array $queue,
        private readonly ?Logger $testLogger = null,
        private readonly array $journalRows = []
    ) {
        parent::__construct('doi:manage');
    }

    protected function hasJournalConstants(): bool
    {
        return false;
    }

    protected function bootstrap(): void
    {
    }

    protected function createLogger(): Logger
    {
        return $this->testLogger ?? new Logger('test');
    }

    protected function findJournalRowsWithPendingDois(string $action): array
    {
        $this->journalActions[] = $action;

        return $this->journalRows;
    }

    protected function findVolumeDois(int $rvid, string $status): array
    {
        $this->requestedStatuses[] = $status;

        return array_values(array_filter($this->queue, static fn(array $entry): bool => $entry['doiq']->getStatus() === $status));
    }

    protected function saveVolumeDoiQueue(VolumeDoiQueue $doiQueue): bool
    {
        $this->saved[] = [(string) $doiQueue->getVid(), $doiQueue->getStatus()];

        return $this->saveSucceeds;
    }

    protected function claimVolumeDoi(Episciences_Volume $volume, VolumeDoiQueue $doiQueue): bool
    {
        if (!$this->claimable) {
            return false;
        }

        $doiQueue->setStatus(VolumeDoiQueue::STATUS_REQUESTED);
        $this->saved[] = [(string) $doiQueue->getVid(), $doiQueue->getStatus()];

        return true;
    }

    protected function createVolumeExporter(): CrossrefVolumeExporter
    {
        return new CrossrefVolumeExporter(
            static fn(int $rvid): bool => true,
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-15 10:00:00')
        );
    }
}
