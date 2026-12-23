<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\DoiStatus;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\ReportDraft;
use Episciences\ReviewReport\ReviewReport;
use Episciences\ReviewReport\ReviewReportRepository;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Runs on the test database: the statuses are ENUM columns and the paper and DOI are unique keys.
 */
final class ReviewReportRepositoryTest extends TestCase
{
    private const PAPER_ID = 999301;
    private const DOI = '10.12345/test.999301.review';

    private Zend_Db_Adapter_Abstract $db;
    private ReviewReportRepository $repository;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
        $this->repository = new ReviewReportRepository($db);
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
    }

    public function testAReservedReportIsHeldWithItsDoi(): void
    {
        $report = $this->reserve();

        self::assertSame(self::PAPER_ID, $report->paperId);
        self::assertSame(HalStatus::Depositing, $report->halStatus);
        self::assertSame(self::DOI, $report->doi);
        self::assertSame(DoiStatus::Assigned, $report->doiStatus);
        self::assertSame(['licence' => 'é'], $report->metadata);
        self::assertSame(42, $report->uid);
        self::assertNull($report->halDocument);
    }

    public function testAPaperHasASingleReport(): void
    {
        $this->reserve();

        self::assertNull($this->repository->reserve(self::PAPER_ID, 7, self::DOI . '2', $this->draft()));
    }

    public function testChangesRequestedKeepTheHalDocument(): void
    {
        $report = $this->reserve();
        self::assertTrue($this->repository->markSubmitted($report->id, new HalId('hal-01234567', 1)));
        $this->setStatus(HalStatus::ChangesRequested);

        $claimed = $this->repository->claim($this->find(), $this->draft());

        self::assertSame(HalStatus::Depositing, $claimed?->halStatus);
        self::assertSame('hal-01234567v1', $claimed->halDocument?->toString());
    }

    public function testARefusedReportIsDepositedAsANewDocumentWithTheSameDoi(): void
    {
        $report = $this->reserve();
        $this->repository->markSubmitted($report->id, new HalId('hal-01234567', 1));
        $this->setStatus(HalStatus::Refused);

        $claimed = $this->repository->claim($this->find(), $this->draft());

        self::assertInstanceOf(ReviewReport::class, $claimed);
        self::assertNull($claimed->halDocument);
        self::assertSame(self::DOI, $claimed->doi);
    }

    public function testAReportIsClaimedOnce(): void
    {
        $report = $this->reserve();
        $this->repository->markNotDeposited($report->id, HalStatus::Failed, 'error');
        $failed = $this->find();

        self::assertSame('error', $failed->lastError);
        self::assertNotNull($this->repository->claim($failed, $this->draft()));
        self::assertNull($this->repository->claim($failed, $this->draft()));
    }

    public function testAnOnlineReportCannotBeClaimed(): void
    {
        $this->reserve();
        $this->setStatus(HalStatus::Online);

        $this->expectException(InvalidArgumentException::class);
        $this->repository->claim($this->find(), $this->draft());
    }

    public function testOnlyAFailedReportIsAttachedToAHalDocument(): void
    {
        $report = $this->reserve();
        $document = new HalId('hal-01234567', 2);

        self::assertFalse($this->repository->attach($report->id, $document, HalStatus::Online, ''));

        $this->repository->markNotDeposited($report->id, HalStatus::Failed, 'unknown');

        self::assertTrue($this->repository->attach($report->id, $document, HalStatus::Online, ''));
        self::assertSame(HalStatus::Online, $this->find()->halStatus);
        self::assertSame('hal-01234567v2', $this->find()->halDocument?->toString());
    }

    public function testReportsOfAMergedAccount(): void
    {
        $this->reserve();

        self::assertSame(0, $this->repository->updateUid(0, 43));
        self::assertSame(1, $this->repository->updateUid(42, 999999));
        self::assertSame(999999, $this->find()->uid);
    }

    private function reserve(): ReviewReport
    {
        $report = $this->repository->reserve(self::PAPER_ID, 7, self::DOI, $this->draft());
        self::assertInstanceOf(ReviewReport::class, $report);

        return $report;
    }

    private function find(): ReviewReport
    {
        $report = $this->repository->findByPaperId(self::PAPER_ID);
        self::assertInstanceOf(ReviewReport::class, $report);

        return $report;
    }

    private function draft(): ReportDraft
    {
        return new ReportDraft(5, 42, ['licence' => 'é'], [], 'report.pdf', '2026-01-02');
    }

    private function setStatus(HalStatus $status): void
    {
        $this->db->update(T_REVIEW_REPORTS, ['hal_status' => $status->value], ['paperid = ?' => self::PAPER_ID]);
    }
}
