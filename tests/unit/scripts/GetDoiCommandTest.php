<?php

namespace unit\scripts;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiUpdater;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use GetDoiCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use GuzzleHttp\Middleware;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

require_once __DIR__ . '/../../../scripts/GetDoiCommand.php';
require_once __DIR__ . '/../library/Episciences/Crossref/CrossrefTestFixtures.php';

/**
 * Unit tests for GetDoiCommand.
 *
 * execute() and bootstrap() are never invoked directly: bootstrap() re-creates a
 * Zend_Application in 'production' mode, which would be unsafe to run from a test
 * process. Instead, the private per-action methods are called directly via
 * Reflection with an unknown rvid/rvcode — same convention as
 * Episciences_ReviewsManagerTest: the real (fixture-less) test DB safely returns
 * an empty result set for an unknown journal, exercising the guard-clause branches
 * without needing fixtures or mocking the static Managers.
 */
class GetDoiCommandTest extends TestCase
{
    private const UNKNOWN_RVID = 999999999;
    private const UNKNOWN_CODE = 'unknown-test-journal';
    private const PAPER_ID = 999999903;
    private const DOI = '10.12345/' . self::UNKNOWN_CODE . '.' . self::PAPER_ID;

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sentRequests = [];

    /** Logs of the last runCheck() */
    private ?TestHandler $logs = null;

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

    /** @return array{0: SymfonyStyle, 1: BufferedOutput} */
    private function makeIo(): array
    {
        $output = new BufferedOutput();
        return [new SymfonyStyle(new ArrayInput([]), $output), $output];
    }

    private function makeReview(): Episciences_Review
    {
        $review = new Episciences_Review();
        $review->setRvid(self::UNKNOWN_RVID);
        $review->setCode(self::UNKNOWN_CODE);
        return $review;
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
    private function insertPublishedPaper(Zend_Db_Adapter_Abstract $db, string $doiStatus): void
    {
        $db->insert(T_PAPERS, [
            'PAPERID' => self::PAPER_ID, 'RVID' => self::UNKNOWN_RVID, 'UID' => 1,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'IDENTIFIER' => 'get-doi-command-test',
            'VERSION' => 1, 'REPOID' => 1, 'RECORD' => '<record/>', 'DOI' => self::DOI,
            'WHEN' => '2026-01-01 00:00:00', 'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => '2026-01-15 00:00:00',
        ]);
        $db->insert(T_DOI_QUEUE, [
            'paperid' => self::PAPER_ID, 'doi_status' => $doiStatus,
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
        [$io] = $this->makeIo();
        $this->logs = new TestHandler();
        $logger     = new Logger('test', [$this->logs]);

        return $this->invokePrivate(new GetDoiCommand(), 'checkDois', [
            $io,
            $this->makeReview(),
            $dryRun,
            $this->makeCrossrefClient($responses),
            new DoiCheckRecorder(new DbDoiDepositRepository(), $logger),
            $logger,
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
            'rvcode', 'rvid', 'paperid', 'assign-accepted', 'assign-published',
            'request', 'check', 'update', 'retry-failed', 'fetch-journals', 'dry-run',
        ] as $option) {
            $this->assertTrue($definition->hasOption($option), "Missing option: --{$option}");
        }
    }

    public function testRvcodeOptionRequiresValue(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();
        $this->assertTrue($definition->getOption('rvcode')->isValueRequired());
    }

    public function testDryRunOptionIsAFlag(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();
        $this->assertFalse($definition->getOption('dry-run')->acceptValue());
    }

    // -------------------------------------------------------------------------
    // requestDois() — empty submission queue guard
    // -------------------------------------------------------------------------

    public function testRequestDois_NoAssignedDois_ReturnsSuccessWithoutCallingCrossref(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [
            $io,
            $this->makeReview(),
            false,
            $this->makeDoiUpdater(),
            new Logger('test'),
        ]);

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
            $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [
                $io,
                $this->makeReview(),
                false,
                $this->makeDoiUpdater(),
                new Logger('test'),
            ]);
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
    // updateDois() — empty registered-DOI queue guard
    // -------------------------------------------------------------------------

    public function testReportSubmission_SentButNotRecorded_ReturnsFailureAndAsksForReconciliation(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'reportSubmission', [
            $io,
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

    public function testReportSubmission_AllSent_ReturnsSuccess(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'reportSubmission', [
            $io,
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

        $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [
            $io,
            $this->makeReview(),
            false,
            $this->makeDoiUpdater(),
            new Logger('test'),
            null,
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('No registered DOIs found to update', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // checkDois() — empty collection, status query never issued
    // -------------------------------------------------------------------------

    public function testCheckDois_NoPendingDois_ReturnsSuccessWithoutFetchingStatus(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'checkDois', [
            $io,
            $this->makeReview(),
            false,
            $this->makeCrossrefClient(),
            new DoiCheckRecorder(new DbDoiDepositRepository(), new Logger('test')),
            new Logger('test'),
        ]);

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
                $io, $this->makeDoiJournal(), false, $this->makeSendingDoiUpdater([new Response(200)]), new Logger('test'), null,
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
                $io, $this->makeDoiJournal(), false, $this->makeSendingDoiUpdater([]), new Logger('test'), self::PAPER_ID,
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
                $io, $this->makeDoiJournal(), false, $this->makeSendingDoiUpdater([new Response(200)]), new Logger('test'), self::PAPER_ID,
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
                $io, $this->makeDoiJournal(), false, $this->makeSendingDoiUpdater([]), new Logger('test'), null,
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
                $io, $this->makeDoiJournal(), false, $this->makeSendingDoiUpdater([]), new Logger('test'), self::PAPER_ID,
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
    // assignDois() — empty paper list, loop never entered
    // -------------------------------------------------------------------------

    public function testAssignDois_NoEligiblePapers_ReturnsSuccessWithZeroAssigned(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'assignDois', [
            Episciences_Paper::STATUS_PUBLISHED,
            $io,
            $this->makeReview(),
            new Episciences_Review_DoiSettings(),
            new Logger('test'),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Assigned 0 DOI(s)', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // fetchJournals() — HTTP mocked, no DB involved
    // -------------------------------------------------------------------------

    public function testFetchJournals_Success_WritesJournalsFileAndReturnsSuccess(): void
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

            $result = $this->invokePrivate(new GetDoiCommand(), 'fetchJournals', [$io, $http, new Logger('test')]);

            $this->assertSame(Command::SUCCESS, $result);
            $this->assertStringContainsString('Journals list saved to', $output->fetch());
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
    // setJournalConstants() — filesystem only, idempotent once RVCODE/CACHE_PATH
    // are already defined (as they are under the test bootstrap, RVCODE=dev)
    // -------------------------------------------------------------------------

    public function testSetJournalConstants_ConstantsAlreadyDefined_DoesNotWarn(): void
    {
        // The test bootstrap already defines RVCODE/CACHE_PATH for RVCODE=dev,
        // so setJournalConstants()'s own define() calls are all no-ops here.
        [$io, $output] = $this->makeIo();

        $this->invokePrivate(new GetDoiCommand(), 'setJournalConstants', ['some-other-code', $io]);

        $this->assertStringNotContainsString('Could not create cache directory', $output->fetch());
    }
}
