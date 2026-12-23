<?php

declare(strict_types=1);

namespace unit\scripts;

use Closure;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiDepositRepository;
use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\ReviewReport;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Paper_Logger;
use Episciences_Review;
use ImportReviewReportsCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;
use unit\library\Episciences\Crossref\InMemoryDoiDepositRepository;
use unit\library\Episciences\ReviewReport\Hal\ReportTei;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../../../scripts/ImportReviewReportsCommand.php';
require_once __DIR__ . '/../library/Episciences/Crossref/CrossrefTestFixtures.php';
require_once __DIR__ . '/../library/Episciences/Crossref/InMemoryDoiDepositRepository.php';

/**
 * Review reports already in HAL, found from the linked data of the papers of the test database
 */
final class ImportReviewReportsCommandTest extends TestCase
{
    private const RVID = 999312;
    private const PAPER_ID = 999310;
    private const DOC_ID = 999311;

    private Zend_Db_Adapter_Abstract $db;
    private int $currentReviewId = 0;
    private int $paperId = self::PAPER_ID;

    /** @var list<string> */
    private array $reviewers = [];

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
        $this->currentReviewId = Episciences_Review::getCurrentReviewId();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        Episciences_Review::setCurrentReviewId($this->currentReviewId);
    }

    public function testTheReportsAreOnlyListedByDefault(): void
    {
        $this->givenPaper(['hal-01234567v2']);
        [$code, $display] = $this->runCommand();

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('ready', $display);
        self::assertStringContainsString('1 DOI(s) to register', $display);
        self::assertNull($this->report());
    }

    public function testAnImportedReportWaitsForItsDoi(): void
    {
        $this->givenPaper(['https://hal.science/hal-01234567v2']);
        [$code] = $this->runCommand(['--apply' => true]);
        $report = $this->report();

        self::assertSame(Command::SUCCESS, $code);
        self::assertSame(['existing', 'online', 'assigned', null], [$report?->origin->value, $report?->halStatus->value, $report?->doiStatus->value, $report?->uid]);
        self::assertSame('10.12345/jtest.42.review', $report?->doi);
        self::assertSame('hal-01234567v2', $report?->halDocument?->toString());
        self::assertSame('2026-03-02', $report?->reportDate);
        self::assertSame([Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED], $this->db->fetchCol('SELECT ACTION FROM ' . T_LOGS . ' WHERE PAPERID = ?', [self::PAPER_ID]));

        [, $display] = $this->runCommand(['--apply' => true]);
        self::assertStringContainsString('0 report(s) imported', $display);
    }

    /**
     * @param list<string> $relations
     */
    #[DataProvider('setAside')]
    public function testTheOtherCasesAreLeftToAPerson(array $relations, ?string $tei, string $doiStatus, string $reason, int $expected): void
    {
        $this->givenPaper($relations);
        [$code, $display] = $this->runCommand(['--apply' => true], $tei, $doiStatus);

        self::assertSame($expected, $code);
        self::assertStringContainsString($reason, $display);
        self::assertNull($this->report());
    }

    /**
     * @return iterable<string, array{list<string>, string|null, string, string, int}>
     */
    public static function setAside(): iterable
    {
        $public = Episciences_Paper_DoiQueue::STATUS_PUBLIC;
        $one = ['hal-01234567'];

        yield 'several reports' => [['hal-01234567', 'hal-07654321'], ReportTei::xml(), $public, 'several reports', Command::SUCCESS];
        yield 'other title' => [$one, ReportTei::xml('Open Review of "Another"'), $public, 'other title', Command::SUCCESS];
        yield 'no file' => [$one, ReportTei::xml(hasFile: false), $public, 'no file', Command::SUCCESS];
        yield 'paper without registered DOI' => [$one, ReportTei::xml(), Episciences_Paper_DoiQueue::STATUS_ASSIGNED, 'PaperDoiNotRegistered', Command::SUCCESS];
        yield 'HAL does not answer' => [$one, null, $public, 'failed: HAL does not give', Command::FAILURE];
        yield 'relation to another platform' => [['10.12345/zb'], ReportTei::xml(), $public, '0 report(s) imported', Command::SUCCESS];
    }

    public function testADocumentNamingAReviewerIsLeftToAPerson(): void
    {
        $this->givenPaper(['hal-01234567']);
        $this->reviewers = ['Hopper Grace'];
        [, $display] = $this->runCommand(['--apply' => true]);

        self::assertStringContainsString('a reviewer of the paper is named', $display);
        self::assertNull($this->report());
    }

    public function testADocumentIsTheReportOfOnePaperOnly(): void
    {
        $this->givenPaper(['hal-01234567']);
        $this->runCommand(['--apply' => true]);
        $this->givenPaper(['hal-01234567'], self::PAPER_ID + 10, self::DOC_ID + 10);
        [, $display] = $this->runCommand(['--apply' => true]);

        self::assertStringContainsString('already has a report', $display);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('refusals')]
    public function testARequestThatCannotBeDoneIsAnError(array $options, bool $isEnabled, string $message): void
    {
        $this->givenPaper(['hal-01234567']);
        [$code, $display] = $this->runCommand($options, isEnabled: $isEnabled);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString($message, $display);
        self::assertNull($this->report());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, string}>
     */
    public static function refusals(): iterable
    {
        yield 'no journal' => [['--rvcode' => ''], true, '--rvcode'];
        yield 'unknown journal' => [['--rvcode' => 'unknown'], true, 'No journal'];
        yield 'invalid paper' => [['--paperid' => '1x'], true, '--paperid'];
        yield 'deposits disabled' => [['--apply' => true], false, 'Disabled'];
    }

    /**
     * @param list<string> $relations
     */
    private function givenPaper(array $relations, int $paperId = self::PAPER_ID, int $docId = self::DOC_ID): void
    {
        $this->paperId = $paperId;
        $this->db->insert(T_PAPERS, [
            'DOCID' => $docId, 'PAPERID' => $paperId, 'RVID' => self::RVID, 'UID' => 1, 'IDENTIFIER' => 'hal-' . $docId, 'VERSION' => 1, 'REPOID' => 1,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'WHEN' => '2026-01-01', 'SUBMISSION_DATE' => '2026-01-01', 'RECORD' => '', 'CONCEPT_IDENTIFIER' => null,
        ]);

        foreach ($relations as $value) {
            $this->db->insert(T_PAPER_DATASETS, ['doc_id' => $docId, 'code' => 'publication', 'name' => 'hal', 'value' => $value, 'link' => '', 'source_id' => 1, 'relationship' => 'hasReview']);
        }
    }

    private function report(): ?ReviewReport
    {
        return (new ReviewReportRepository($this->db))->findByPaperId(self::PAPER_ID);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function runCommand(array $options = [], ?string $tei = 'default', string $doiStatus = Episciences_Paper_DoiQueue::STATUS_PUBLIC, bool $isEnabled = true): array
    {
        $journal = CrossrefTestFixtures::journal();
        $journal->setRvid(self::RVID);
        // The stored settings, once read, replace the DOI settings
        $doiSettings = $journal->getDoiSettings();
        $journal->loadSettings();
        $journal->setDoiSettings($doiSettings);
        $journal->setSetting(Episciences_Review::SETTING_HAL_REVIEW_REPORT_ENABLED, $isEnabled ? '1' : '0');
        $paper = CrossrefTestFixtures::publishedPaper();
        $paper->setPaperid($this->paperId);
        $paper->setDocid($this->paperId + 1);
        $paper->setMetadata('<record xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title xml:lang="en">Notes on the engine</dc:title></record>');
        $papers = new InMemoryDoiDepositRepository(CrossrefTestFixtures::doiQueue($doiStatus), $paper);
        $readTei = static fn(): ?string => $tei === 'default' ? ReportTei::xml() : $tei;

        $tester = new CommandTester(new class ($journal, $papers, $readTei, $this->reviewers) extends ImportReviewReportsCommand {
            public function __construct(
                private readonly Episciences_Review $journal,
                private readonly DoiDepositRepository $papers,
                private readonly Closure $readTei,
                private readonly array $reviewers,
            ) {
                parent::__construct();
            }

            protected function bootstrap(): void
            {
            }

            protected function findJournal(string $rvcode): ?Episciences_Review
            {
                return $rvcode === 'unknown' ? null : $this->journal;
            }

            protected function policy(): EligibilityPolicy
            {
                return new EligibilityPolicy(new DoiDepositGuard(), true, true, static fn(): bool => false);
            }

            protected function papers(): DoiDepositRepository
            {
                return $this->papers;
            }

            protected function reviewerNames(int $paperId): array
            {
                return $this->reviewers;
            }

            protected function readTei(HalId $document): ?string
            {
                return ($this->readTei)();
            }
        });

        return [$tester->execute($options + ['--rvcode' => 'jtest']), $tester->getDisplay()];
    }
}
