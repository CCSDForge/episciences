<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Closure;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use Episciences\ReviewReport\CrossrefExporter;
use Episciences\ReviewReport\DoiConfirmationStep;
use Episciences\ReviewReport\DoiRegistrationStep;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\ModerationStep;
use Episciences\ReviewReport\RelationStep;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportProcessor;
use Episciences\ReviewReport\ReviewReport;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences_Paper_DatasetsManager;
use Episciences_Paper_DoiQueue;
use Episciences_Paper_Logger;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use Episciences_Submit;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use ReflectionMethod;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;
use unit\library\Episciences\Crossref\InMemoryDoiDepositRepository;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Expr;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../Crossref/CrossrefTestFixtures.php';
require_once __DIR__ . '/../Crossref/InMemoryDoiDepositRepository.php';
require_once __DIR__ . '/ReviewReportFixtures.php';

/**
 * The steps of review-reports:process on the test database, HAL and Crossref being replaced by their answers
 */
final class ReportProcessorTest extends TestCase
{
    private const PAPER_ID = 999310;
    private const DOC_ID = 999311;
    private const DOI = '10.12345/jtest.999310.review';

    private Zend_Db_Adapter_Abstract $db;
    private TestHandler $logs;

    /** @var array<int, array{request: RequestInterface}> */
    private array $crossrefRequests = [];

    /** @var array<int, array{request: RequestInterface}> */
    private array $halRequests = [];

    /** @var list<array{HalStatus, string}> */
    private array $notifications = [];

    /** @var list<int> */
    private array $manualUpdates = [];

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
        $this->logs = new TestHandler();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    /**
     * @param list<string> $logged
     */
    #[DataProvider('moderations')]
    public function testTheReportFollowsTheModerationOfHal(string $from, string $answer, string $expected, int $mails, array $logged): void
    {
        $this->givenReport(['hal_status' => $from]);

        self::assertSame(0, $this->process(hal: [self::halStatus($answer)], paperDoiStatus: 'requested'));

        $row = $this->row();
        self::assertSame($expected, $row['hal_status']);
        self::assertSame($expected === 'online', $row['date_online'] !== null);
        self::assertCount($mails, $this->notifications);
        self::assertSame($logged, $this->history());
    }

    /**
     * @return iterable<string, array{string, string, string, int, list<string>}>
     */
    public static function moderations(): iterable
    {
        $online = [Episciences_Paper_Logger::CODE_REVIEW_REPORT_ONLINE];

        yield 'accept' => ['submitted', 'accept', 'online', 0, $online];
        yield 'replace' => ['submitted', 'replace', 'online', 0, $online];
        yield 'verify' => ['submitted', 'verify', 'submitted', 0, []];
        yield 'update' => ['submitted', 'update', 'changes_requested', 1, []];
        yield 'delete' => ['submitted', 'delete', 'refused', 1, [Episciences_Paper_Logger::CODE_REVIEW_REPORT_REFUSED]];
        yield 'changes still expected: no second mail' => ['changes_requested', 'update', 'changes_requested', 0, []];
        yield 'corrected in HAL itself' => ['changes_requested', 'accept', 'online', 0, $online];
    }

    public function testTheCommentOfHalIsKeptAndSent(): void
    {
        $this->givenReport(['hal_status' => 'submitted']);
        $this->process(hal: [self::halStatus('update', 'Fix the date')]);

        self::assertSame('Fix the date', $this->row()['hal_comment']);
        self::assertSame([[HalStatus::ChangesRequested, 'Fix the date']], $this->notifications);
    }

    public function testAnInterruptedDepositIsNeverSentAgainByItself(): void
    {
        $this->givenReport(['hal_status' => 'depositing', 'hal_id' => null, 'hal_version' => null, 'claimed_at' => self::hoursAgo(2)]);

        self::assertSame(0, $this->process());

        self::assertSame('failed', $this->row()['hal_status']);
        self::assertStringContainsString('Résultat inconnu', (string)$this->row()['last_error']);
        self::assertSame([], $this->halRequests);
    }

    public function testAnInterruptedUpdateIsFollowedInHal(): void
    {
        $this->givenReport(['hal_status' => 'depositing', 'claimed_at' => self::hoursAgo(2)]);
        $this->process();

        self::assertSame('submitted', $this->row()['hal_status']);
    }

    public function testADepositInProgressIsLeftAlone(): void
    {
        $this->givenReport(['hal_status' => 'depositing', 'claimed_at' => self::hoursAgo(0)]);
        $this->process();

        self::assertSame('depositing', $this->row()['hal_status']);
    }

    public function testTheDoiIsSentOnceThePaperDoiIsRegistered(): void
    {
        $this->givenReport();

        self::assertSame(0, $this->process(paperDoiStatus: Episciences_Paper_DoiQueue::STATUS_REQUESTED));
        self::assertSame('assigned', $this->row()['doi_status']);
        self::assertSame([], $this->crossrefRequests);

        self::assertSame(0, $this->process(crossref: [new Response(200)]));
        self::assertSame('requested', $this->row()['doi_status']);
        self::assertNotNull($this->row()['claimed_at']);
        $body = (string)$this->crossrefRequests[0]['request']->getBody();
        self::assertStringContainsString('filename="jtest-review-999310.xml"', $body);
        self::assertStringContainsString('<doi>' . self::DOI . '</doi>', $body);
    }

    public function testTheRolesChangedJustBeforeTheDoiIsTakenAreTheOnesSent(): void
    {
        $this->givenReport(['origin' => 'existing']);
        $repository = new ReviewReportRepository($this->db);
        $stale = $this->report();
        self::assertTrue($repository->updateAuthors($stale, [new ReportAuthor('Charles', 'Babbage')], []));
        $published = CrossrefTestFixtures::publishedPaper();
        $papers = new InMemoryDoiDepositRepository(CrossrefTestFixtures::doiQueue(Episciences_Paper_DoiQueue::STATUS_PUBLIC), $published);
        $logger = new Logger('test', [$this->logs]);
        $crossref = new CrossrefSubmissionApiClient(self::http([new Response(200)], $this->crossrefRequests), $logger, 'https://crossref.test/d', 'https://crossref.test/t', 'https://crossref.test/q', 'https://crossref.test/qt', 'login', 'password');

        (new DoiRegistrationStep($repository, $papers, new CrossrefExporter('depositor@example.org'), $crossref, new DoiDepositGuard(), true, $logger))
            ->process($stale, CrossrefTestFixtures::journal(), false);

        $body = (string)$this->crossrefRequests[0]['request']->getBody();
        self::assertStringContainsString('Babbage', $body);
        self::assertStringNotContainsString('Hopper', $body);
        self::assertFalse($repository->updateAuthors($stale, [new ReportAuthor('Ada', 'Lovelace')], []));
    }

    public function testADoiNotSentIsGivenBack(): void
    {
        $this->givenReport();
        $down = new ConnectException('down', new Request('POST', 'https://crossref.test'));

        self::assertSame(1, $this->process(crossref: [$down]));
        self::assertSame('assigned', $this->row()['doi_status']);
    }

    public function testADoiTheJournalMayNotRegisterFails(): void
    {
        $this->givenReport();
        $journal = CrossrefTestFixtures::journal(assignMode: Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_DISABLED);

        self::assertSame(1, $this->process(journal: $journal));
        self::assertSame('failed', $this->row()['doi_status']);
        self::assertSame([], $this->crossrefRequests);
        self::assertTrue($this->logs->hasRecords(Level::Error));
    }

    public function testWithoutCredentialsTheDoiWaits(): void
    {
        $this->givenReport();

        self::assertSame(1, $this->process(hasCredentials: false));
        self::assertSame('assigned', $this->row()['doi_status']);
    }

    public function testARegisteredDoiIsPublicAndLinkedToThePaper(): void
    {
        $this->givenReport(['doi_status' => 'requested', 'claimed_at' => self::hoursAgo(1)]);
        $this->givenRelation('hal', 'hal-01234567v1');
        $this->givenRelation('hal', 'hal-09999999');

        self::assertSame(0, $this->process(crossref: [self::crossrefAnswer('Success')]));

        self::assertSame(['public', 'done'], [$this->row()['doi_status'], $this->row()['relation_status']]);
        self::assertSame([self::DOI, 'hal-09999999'], $this->relations());
        self::assertSame([Episciences_Paper_Logger::CODE_REVIEW_REPORT_DOI_REGISTERED, Episciences_Paper_Logger::CODE_LD_CHANGED], $this->history());
        self::assertSame([self::PAPER_ID], $this->manualUpdates);

        $relation = Episciences_Paper_DatasetsManager::findByValue(self::DOC_ID, self::DOI);
        self::assertSame('hasReview', $relation?->getRelationship());
        $citation = json_decode((string)$this->db->fetchOne('SELECT metatext FROM ' . T_PAPER_DATASETS_META . ' WHERE id = ?', [$relation?->getIdPaperDatasetsMeta()]), true);
        self::assertIsArray($citation);
        self::assertSame(self::DOI, $citation['DOI']);
        self::assertSame(['Lovelace', 'Babbage', 'Hopper'], array_column($citation['author'], 'family'));
    }

    public function testAnInterruptedRelationIsFinishedWithoutDuplicate(): void
    {
        $this->givenReport(['doi_status' => 'public']);

        self::assertSame(1, $this->process(updateDocument: static fn(): bool => false));
        self::assertSame('pending', $this->row()['relation_status']);

        self::assertSame(0, $this->process());
        self::assertSame('done', $this->row()['relation_status']);
        self::assertSame([self::DOI], $this->relations());
        self::assertSame([Episciences_Paper_Logger::CODE_LD_ADDED], $this->history());
    }

    public function testARejectedDoiWaitsForAUser(): void
    {
        $this->givenReport(['doi_status' => 'requested', 'claimed_at' => self::hoursAgo(1)]);

        self::assertSame(1, $this->process(crossref: [self::crossrefAnswer('Failure', 'Bad prefix')]));
        self::assertSame('failed', $this->row()['doi_status']);
        self::assertStringContainsString('Bad prefix', (string)$this->row()['last_error']);

        self::assertSame(0, $this->process());

        $repository = new ReviewReportRepository($this->db);
        self::assertTrue($repository->retryDoi($this->report()->id));
        self::assertFalse($repository->retryDoi($this->report()->id));
        self::assertSame('assigned', $this->row()['doi_status']);
    }

    #[DataProvider('claims')]
    public function testADoiCrossrefNeverReceivedIsSentAgainAfterOneHour(int $hours, string $expected): void
    {
        $this->givenReport(['doi_status' => 'requested', 'claimed_at' => self::hoursAgo($hours)]);
        $unknown = new Response(200, [], '<doi_batch_diagnostic status="unknown_submission"/>');

        self::assertSame(0, $this->process(crossref: [$unknown], paperDoiStatus: 'requested'));
        self::assertSame($expected, $this->row()['doi_status']);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function claims(): iterable
    {
        yield 'just sent' => [0, 'requested'];
        yield 'lost' => [2, 'assigned'];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Response> $hal
     * @param list<Response> $crossref
     */
    #[DataProvider('dryRuns')]
    public function testADryRunWritesNothing(array $row, array $hal, array $crossref): void
    {
        $this->givenReport($row);
        $before = $this->row();
        $this->process($hal, $crossref, dryRun: true);

        self::assertSame($before, $this->row());
        self::assertSame([], $this->history());
        self::assertSame([], $this->relations());
        self::assertSame([], $this->notifications);
        self::assertSame([], $this->manualUpdates);

        foreach ($this->crossrefRequests as $exchange) {
            self::assertSame('test.crossref.test', $exchange['request']->getUri()->getHost());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<Response>, list<Response>}>
     */
    public static function dryRuns(): iterable
    {
        yield 'interrupted' => [['hal_status' => 'depositing', 'claimed_at' => self::hoursAgo(2)], [], []];
        yield 'refused' => [['hal_status' => 'submitted'], [self::halStatus('delete')], []];
        yield 'to register' => [[], [], [new Response(200)]];
        yield 'registered' => [['doi_status' => 'requested'], [], [self::crossrefAnswer('Success')]];
        yield 'rejected' => [['doi_status' => 'requested'], [], [self::crossrefAnswer('Failure')]];
        yield 'relation' => [['doi_status' => 'public'], [], []];
    }

    public function testAFailureDoesNotStopTheOtherReports(): void
    {
        $this->givenReport(['hal_status' => 'submitted']);
        $this->givenReport(['paperid' => 999320, 'doi' => '10.12345/other.review', 'hal_status' => 'submitted']);

        self::assertSame(1, $this->process(hal: [new Response(404), self::halStatus('delete')]));
        self::assertSame('refused', $this->row(999320)['hal_status']);
    }

    public function testTheReportIsNotLinkedAgainWhenTheTeiIsReadAgain(): void
    {
        $this->givenReport(['doi_status' => 'public']);
        $this->db->insert(T_PAPERS, [
            'DOCID' => self::DOC_ID, 'PAPERID' => self::PAPER_ID, 'RVID' => 999312, 'UID' => 1, 'IDENTIFIER' => 'hal-07654321', 'VERSION' => 1, 'REPOID' => 1,
            'WHEN' => '2026-01-01', 'SUBMISSION_DATE' => '2026-01-01', 'RECORD' => '', 'CONCEPT_IDENTIFIER' => null,
        ]);
        $failures = [];
        $arguments = [self::DOC_ID, 'hal-01234567v1', 'publication', ['relationship' => 'hasReview'], &$failures];

        self::assertSame(0, (new ReflectionMethod(Episciences_Submit::class, 'addHalDataset'))->invokeArgs(null, $arguments));
        self::assertSame([], $this->relations());
    }

    public function testOnlyTheJournalsWithSomethingToWaitForAreListed(): void
    {
        $this->givenReport(['rvid' => 999401]);
        $this->givenReport(['paperid' => 999321, 'rvid' => 999402, 'doi' => '10.12345/a', 'doi_status' => 'public', 'relation_status' => 'done', 'hal_doi_status' => 'present']);
        $this->givenReport(['paperid' => 999324, 'rvid' => 999405, 'doi' => '10.12345/d', 'doi_status' => 'public', 'relation_status' => 'done']);
        $this->givenReport(['paperid' => 999322, 'rvid' => 999403, 'doi' => '10.12345/b', 'hal_status' => 'failed']);
        $this->givenReport(['paperid' => 999323, 'rvid' => 999404, 'doi' => '10.12345/c', 'doi_status' => 'public']);

        $ids = (new ReviewReportRepository($this->db))->findJournalIdsInProgress();

        $ids = array_values(array_intersect($ids, [999401, 999402, 999403, 999404, 999405]));
        sort($ids);
        self::assertSame([999401, 999404, 999405], $ids);
    }

    /**
     * @param list<Response> $hal
     * @param list<Response|ConnectException> $crossref
     */
    private function process(
        array $hal = [],
        array $crossref = [],
        string $paperDoiStatus = Episciences_Paper_DoiQueue::STATUS_PUBLIC,
        bool $hasCredentials = true,
        bool $dryRun = false,
        ?Episciences_Review $journal = null,
        ?Closure $updateDocument = null,
    ): int {
        $logger = new Logger('test', [$this->logs]);
        $repository = new ReviewReportRepository($this->db);
        $published = CrossrefTestFixtures::publishedPaper();
        $published->setDocid(self::DOC_ID);
        $papers = new InMemoryDoiDepositRepository(CrossrefTestFixtures::doiQueue($paperDoiStatus), $published);
        $crossrefClient = new CrossrefSubmissionApiClient(
            self::http($crossref, $this->crossrefRequests), $logger,
            'https://crossref.test/deposit', 'https://test.crossref.test/deposit', 'https://crossref.test/query', 'https://test.crossref.test/query', 'login', 'password'
        );
        $halClient = new SwordClient(self::http($hal, $this->halRequests), new SwordConfig('https://hal.test/sword', 'hal', 'login', 'password'), static function (): void {
        });
        $notify = function (ReviewReport $report, HalStatus $status, string $comment): bool {
            $this->notifications[] = [$status, $comment];

            return true;
        };
        $journal ??= CrossrefTestFixtures::journal();
        $journal->setRvid(999312);

        return (new ReportProcessor([
            new ModerationStep($repository, static fn(): SwordClient => $halClient, $notify, $logger),
            new DoiConfirmationStep($repository, $crossrefClient, $logger),
            new DoiRegistrationStep($repository, $papers, new CrossrefExporter('depositor@example.org'), $crossrefClient, new DoiDepositGuard(), $hasCredentials, $logger),
            new RelationStep($repository, $papers, $logger, function (string $rvcode, int $paperId): void {
                $this->manualUpdates[] = $paperId;
            }, $updateDocument ?? static fn(): bool => true),
        ], $logger))->process($journal, $dryRun);
    }

    /**
     * @param list<Response|ConnectException> $answers
     * @param array<int, array{request: RequestInterface}> $requests
     */
    private static function http(array $answers, array &$requests): Client
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($requests));

        return new Client(['handler' => $stack]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function givenReport(array $values = []): void
    {
        ReviewReportFixtures::insert($this->db, $values);
    }

    private function givenRelation(string $name, string $value): void
    {
        Episciences_Paper_DatasetsManager::addDatasetFromSubmissionOrFail(self::DOC_ID, $name, $value, 'publication', null, ['relationship' => 'hasReview']);
    }

    private function report(): ReviewReport
    {
        return ReviewReport::fromRow($this->row());
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $paperId = self::PAPER_ID): array
    {
        $row = $this->db->fetchRow($this->db->select()->from(T_REVIEW_REPORTS)->where('paperid = ?', $paperId));
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function history(): array
    {
        return array_values($this->db->fetchCol($this->db->select()->from(T_LOGS, ['ACTION'])->where('PAPERID = ?', self::PAPER_ID)->order('LOGID')));
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        $values = array_column(Episciences_Paper_DatasetsManager::getByDocId(self::DOC_ID), 'value');
        sort($values);

        return $values;
    }

    private static function hoursAgo(int $hours): Zend_Db_Expr
    {
        return new Zend_Db_Expr(sprintf('NOW() - INTERVAL %d HOUR', $hours));
    }

    private static function halStatus(string $status, string $comment = ''): Response
    {
        return new Response(200, [], sprintf('<document><status>%s</status><comment>%s</comment></document>', $status, $comment));
    }

    private static function crossrefAnswer(string $status, string $message = ''): Response
    {
        return new Response(200, [], sprintf(
            '<doi_batch_diagnostic status="completed"><record_diagnostic status="%s"><doi>%s</doi><msg>%s</msg></record_diagnostic></doi_batch_diagnostic>',
            $status,
            self::DOI,
            $message
        ));
    }
}
