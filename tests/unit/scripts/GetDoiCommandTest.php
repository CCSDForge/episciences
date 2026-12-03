<?php

namespace unit\scripts;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiUpdater;
use Episciences_Paper;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use GetDoiCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

require_once __DIR__ . '/../../../scripts/GetDoiCommand.php';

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

    /** Never actually invoked in the guard-clause branches under test. */
    private function makeCrossrefClient(): CrossrefSubmissionApiClient
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);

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
            'request', 'check', 'update', 'fetch-journals', 'dry-run',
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

    public function testMarkPublic_StatusNotSaved_ReturnsFalseAndDoesNotReportPublic(): void
    {
        if (!\Zend_Db_Table_Abstract::getDefaultAdapter() instanceof \Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }

        $logs = new \Monolog\Handler\TestHandler();
        // No doi_queue row has this id: the UPDATE changes nothing.
        $doiQueue = new \Episciences_Paper_DoiQueue([
            'id_doi_queue' => 999999903,
            'paperid' => 999999903,
            'doi_status' => \Episciences_Paper_DoiQueue::STATUS_REQUESTED,
        ]);

        $saved = $this->invokePrivate(new GetDoiCommand(), 'markPublic', [$doiQueue, 999999903, false, new Logger('test', [$logs])]);

        $this->assertFalse($saved);
        $this->assertTrue($logs->hasErrorThatContains('could not be saved'));
        $this->assertFalse($logs->hasInfoThatContains('DOI status is now public'));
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
            new Logger('test'),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('DOI status check completed', $output->fetch());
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
