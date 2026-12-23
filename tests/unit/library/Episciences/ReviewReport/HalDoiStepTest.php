<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use Episciences\ReviewReport\HalDoiStep;
use Episciences\ReviewReport\ReportProcessor;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences_Review;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use unit\library\Episciences\ReviewReport\Hal\ReportTei;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/ReviewReportFixtures.php';

final class HalDoiStepTest extends TestCase
{
    private const DOI = '10.12345/jtest.999310.review';

    private Zend_Db_Adapter_Abstract $db;

    /** @var array<int, array{request: RequestInterface}> */
    private array $requests = [];

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    /**
     * @param int $answer HTTP status of HAL
     */
    #[DataProvider('records')]
    public function testTheDoiIsAddedOnceAndNeverReplaced(?string $tei, int $answer, string $status, int $requests, int $failures, bool $isExplained): void
    {
        $this->givenReport();

        self::assertSame($failures, $this->process($tei, $answer));
        self::assertSame($status, $this->row()['hal_doi_status']);
        self::assertSame($isExplained, $this->row()['last_error'] !== null);
        self::assertCount($requests, $this->requests);
        self::assertSame(['public', 'done'], [$this->row()['doi_status'], $this->row()['relation_status']]);
    }

    /**
     * @return iterable<string, array{string|null, int, string, int, int, bool}>
     */
    public static function records(): iterable
    {
        yield 'added' => [ReportTei::xml(), 200, 'present', 1, 0, false];
        yield 'already there' => [ReportTei::xml(doi: strtoupper(self::DOI)), 200, 'present', 0, 0, false];
        yield 'another DOI' => [ReportTei::xml(doi: '10.12345/jtest.42'), 200, 'failed', 0, 1, true];
        yield 'record not read' => [null, 200, 'pending', 0, 1, false];
        yield 'HAL down' => [ReportTei::xml(), 503, 'pending', 1, 1, false];
        yield 'account refused' => [ReportTei::xml(), 401, 'pending', 1, 1, false];
        yield 'no right on the document' => [ReportTei::xml(), 403, 'failed', 1, 1, true];
        yield 'metadata refused' => [ReportTei::xml(), 400, 'failed', 1, 1, true];
    }

    public function testOnlyTheDepositorIsNamedToHal(): void
    {
        $this->givenReport();
        $this->givenReport(['paperid' => 999320, 'doi' => '10.12345/b.review', 'uid' => null, 'origin' => 'existing', 'metadata' => '{"isRecognized":true}']);
        $this->process(ReportTei::xml(), 200);

        self::assertCount(2, $this->requests);
        self::assertStringContainsString('42', $this->requests[0]['request']->getHeaderLine('On-Behalf-Of'));
        self::assertFalse($this->requests[1]['request']->hasHeader('On-Behalf-Of'));
        self::assertSame('PUT', $this->requests[0]['request']->getMethod());
        self::assertStringEndsWith('/hal-01234567v1', $this->requests[0]['request']->getUri()->getPath());
        self::assertStringContainsString('<idno type="doi">' . self::DOI . '</idno>', (string)$this->requests[0]['request']->getBody());
    }

    public function testADocumentOnlyAUserRecognizedIsNotChanged(): void
    {
        $this->givenReport(['uid' => null, 'origin' => 'existing', 'metadata' => '{"isRecognized":false}']);

        self::assertSame(1, $this->process(ReportTei::xml(), 200));
        self::assertSame([], $this->requests);
        self::assertSame('failed', $this->row()['hal_doi_status']);

        (new ReviewReportRepository($this->db))->retryHalDoi((int)$this->row()['id']);
        self::assertSame(0, $this->process(ReportTei::xml(doi: self::DOI), 200));
        self::assertSame('present', $this->row()['hal_doi_status']);
    }

    public function testAFailureIsTriedAgainOnRequestOnly(): void
    {
        $this->givenReport();
        $this->process(ReportTei::xml(), 403);
        self::assertSame(0, $this->process(ReportTei::xml(), 200));
        self::assertCount(1, $this->requests);

        $repository = new ReviewReportRepository($this->db);
        $id = $repository->findByPaperId(999310)->id ?? 0;
        self::assertTrue($repository->retryHalDoi($id));
        self::assertFalse($repository->retryHalDoi($id));
        self::assertNull($this->row()['last_error']);
        self::assertSame(0, $this->process(ReportTei::xml(), 200));
        self::assertSame('present', $this->row()['hal_doi_status']);
    }

    public function testADryRunSendsAndWritesNothing(): void
    {
        $this->givenReport();
        $before = $this->row();

        self::assertSame(0, $this->process(ReportTei::xml(), 200, true));
        self::assertSame(1, $this->process(ReportTei::xml(doi: '10.12345/x'), 200, true));
        self::assertSame($before, $this->row());
        self::assertSame([], $this->requests);
    }

    private function process(?string $tei, int $answer, bool $dryRun = false): int
    {
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 3, new Response($answer))));
        $stack->push(Middleware::history($this->requests));
        $client = new SwordClient(new Client(['handler' => $stack]), new SwordConfig('https://hal.test/sword', 'hal', 'login', 'password'));
        $journal = new Episciences_Review();
        $journal->setRvid(999312);
        $step = new HalDoiStep(new ReviewReportRepository($this->db), static fn(): SwordClient => $client, new NullLogger(), static fn(): ?string => $tei);

        return (new ReportProcessor([$step], new NullLogger()))->process($journal, $dryRun);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function givenReport(array $values = []): void
    {
        ReviewReportFixtures::insert($this->db, $values + ['doi_status' => 'public', 'relation_status' => 'done']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = $this->db->fetchRow($this->db->select()->from(T_REVIEW_REPORTS)->where('paperid = ?', 999310));
        self::assertIsArray($row);

        return $row;
    }
}
