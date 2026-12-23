<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Closure;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use Episciences\ReviewReport\DepositOutcome;
use Episciences\ReviewReport\DepositResult;
use Episciences\ReviewReport\DepositService;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportDraft;
use Episciences\ReviewReport\ReportMetadata;
use Episciences\ReviewReport\ReviewReport;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences_Paper;
use Episciences_Paper_Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

final class DepositServiceTest extends TestCase
{
    private const PAPER_ID = 999303;
    private const DOI = '10.12345/test.999303.review';
    private const RECEIPT = '<entry xmlns="http://www.w3.org/2005/Atom" xmlns:hal="http://hal.archives-ouvertes.fr/"><id>hal-01234567</id><hal:version>1</hal:version></entry>';
    private const DUPLICATE = '<error xmlns:sword="http://purl.org/net/sword/"><sword:verboseDescription>{"duplicate-entry":"already in hal-07654321v2"}</sword:verboseDescription></error>';

    private Zend_Db_Adapter_Abstract $db;
    private ReviewReportRepository $repository;
    private string $file = '';

    /** @var list<RequestInterface> */
    private array $requests = [];

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
        $this->repository = new ReviewReportRepository($db);
        $this->file = (string)tempnam(sys_get_temp_dir(), 'report');
        file_put_contents($this->file, '%PDF-1.4 test');
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        unlink($this->file);
    }

    public function testANewReportIsDepositedInTheNameOfTheUserAndLogged(): void
    {
        $result = $this->deposit(null, new Response(201, [], self::RECEIPT));

        self::assertSame(DepositOutcome::Submitted, $result->outcome);
        self::assertSame('POST', $this->requests[0]->getMethod());
        self::assertSame('uid|42', $this->requests[0]->getHeaderLine('On-Behalf-Of'));

        $report = $this->report();
        self::assertSame(HalStatus::Submitted, $report->halStatus);
        self::assertSame('hal-01234567v1', $report->halDocument?->toString());
        self::assertSame(self::DOI, $report->doi);

        $log = $this->db->fetchRow($this->db->select()->from(T_LOGS)->where('PAPERID = ?', self::PAPER_ID));
        self::assertIsArray($log);
        self::assertSame(Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED, $log['ACTION']);
        self::assertStringContainsString('hal-01234567v1', $log['DETAIL']);
        self::assertStringContainsString('Grace', $log['DETAIL']);
    }

    #[DataProvider('failures')]
    public function testAFailedDepositCanBeTriedAgain(Response $answer, DepositOutcome $expected): void
    {
        self::assertSame($expected, $this->deposit(null, $answer)->outcome);
        self::assertSame(HalStatus::Failed, $this->report()->halStatus);
        self::assertNull($this->report()->halDocument);
        self::assertSame(DepositOutcome::Submitted, $this->deposit($this->report(), new Response(201, [], self::RECEIPT))->outcome);
        self::assertSame(self::DOI, $this->report()->doi);
    }

    /**
     * @return iterable<string, array{Response, DepositOutcome}>
     */
    public static function failures(): iterable
    {
        yield 'lost answer' => [new Response(504), DepositOutcome::UnknownResult];
        yield 'account refused' => [new Response(401), DepositOutcome::NotAuthorized];
        yield 'metadata refused' => [new Response(400, [], '<error><summary>Missing domain</summary></error>'), DepositOutcome::RefusedByHal];
        yield 'duplicate' => [new Response(400, [], self::DUPLICATE), DepositOutcome::Duplicate];
    }

    public function testARequestedCorrectionReplacesTheSameDocument(): void
    {
        $this->givenChangesRequested();

        $result = $this->deposit($this->report(), new Response(200, [], ''));

        self::assertSame(DepositOutcome::Submitted, $result->outcome);
        self::assertSame('PUT', $this->requests[1]->getMethod());
        self::assertStringEndsWith('/hal-01234567', $this->requests[1]->getUri()->getPath());
        self::assertSame('hal-01234567v1', $this->report()->halDocument?->toString());
    }

    #[DataProvider('correctionFailures')]
    public function testAFailedCorrectionKeepsTheDocument(int $statusCode, HalStatus $expected): void
    {
        $this->givenChangesRequested();

        $this->deposit($this->report(), new Response($statusCode));

        self::assertSame($expected, $this->report()->halStatus);
        self::assertSame('hal-01234567v1', $this->report()->halDocument?->toString());
    }

    /**
     * @return iterable<string, array{int, HalStatus}>
     */
    public static function correctionFailures(): iterable
    {
        yield 'lost answer: the status in HAL will tell' => [504, HalStatus::Submitted];
        yield 'refused' => [400, HalStatus::ChangesRequested];
    }

    public function testADuplicateIsAttachedOnlyOnRequestWithItsStatusInHal(): void
    {
        $this->deposit(null, new Response(400, [], self::DUPLICATE));
        self::assertSame('hal-07654321v2', DepositService::duplicateOf($this->report())?->toString());

        $status = $this->service(new Response(200, [], '<document><status>accept</status></document>'))->attachDuplicate($this->report());

        self::assertSame(HalStatus::Online, $status);
        self::assertSame('hal-07654321v2', $this->report()->halDocument?->toString());
    }

    public function testAReportWithoutDuplicateHasNothingToAttach(): void
    {
        $this->deposit(null, new Response(504));

        self::assertNull($this->service()->attachDuplicate($this->report()));
    }

    public function testTheSamePaperIsNotDepositedTwiceAtOnce(): void
    {
        $this->repository->reserve(self::PAPER_ID, 7, self::DOI, $this->draft());

        self::assertSame(DepositOutcome::AlreadyInProgress, $this->deposit(null)->outcome);
        self::assertSame([], $this->requests);
    }

    public function testAnInvalidReportIsNeitherReservedNorSent(): void
    {
        $metadata = new ReportMetadata('A title', 'not a language', 'en', [new ReportAuthor('Ada', 'Lovelace')], ['math']);
        $result = $this->service()->deposit($this->paper(), null, self::DOI, $metadata, $this->draft(), $this->file);

        self::assertSame(DepositOutcome::InvalidReport, $result->outcome);
        self::assertNull($this->repository->findByPaperId(self::PAPER_ID));
    }

    private function givenChangesRequested(): void
    {
        $this->deposit(null, new Response(201, [], self::RECEIPT));
        $this->db->update(T_REVIEW_REPORTS, ['hal_status' => HalStatus::ChangesRequested->value], ['paperid = ?' => self::PAPER_ID]);
    }

    private function deposit(?ReviewReport $report, Response ...$answers): DepositResult
    {
        $metadata = new ReportMetadata('A title', 'en', 'en', [new ReportAuthor('Ada', 'Lovelace')], ['math']);

        return $this->service(...$answers)->deposit($this->paper(), $report, self::DOI, $metadata, $this->draft(), $this->file);
    }

    private function service(Response ...$answers): DepositService
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(fn(callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
            $this->requests[] = $request;

            return $handler($request, $options);
        });

        return new DepositService($this->repository, static fn(): SwordClient => new SwordClient(
            new Client(['handler' => $stack]),
            new SwordConfig('https://api.example.org/sword/', 'hal', 'login', 'password'),
            static function (int $seconds): void {
            }
        ));
    }

    private function draft(): ReportDraft
    {
        return new ReportDraft(5, 42, ['title' => 'x'], [['name' => 'Grace Hopper']], 'report.pdf', '2026-01-02');
    }

    private function report(): ReviewReport
    {
        $report = $this->repository->findByPaperId(self::PAPER_ID);
        self::assertInstanceOf(ReviewReport::class, $report);

        return $report;
    }

    private function paper(): Episciences_Paper
    {
        $paper = new Episciences_Paper(['paperid' => self::PAPER_ID, 'docid' => self::PAPER_ID, 'rvid' => 7]);
        $paper->setDoi('10.12345/test.999303');

        return $paper;
    }
}
