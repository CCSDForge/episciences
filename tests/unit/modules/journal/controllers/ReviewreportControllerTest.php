<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use DOMDocument;
use DOMXPath;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use ReviewreportController;
use unit\library\Episciences\ReviewReport\WithHalRepository;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Locale;
use Zend_Registry;
use Zend_View;
use ZendX_JQuery;

/**
 * Public page of a review report: who sees it, when it exists, and what it never shows.
 */
final class ReviewreportControllerTest extends ControllerTestCase
{
    use WithHalRepository;

    private const int PAPER_ID = 321;
    private const int DOC_ID = 654;
    private const string SCRIPT = '"><script>alert(1)</script>';

    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewreportController');
        $this->givenJournal();
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
    }

    #[DataProvider('ids')]
    public function testAVisitorReadsTheReportFromAnyIdOfThePaper(int $id): void
    {
        $this->givenPapers();
        $this->givenReport();
        $result = $this->view($id);
        $html = $this->page($result);
        $xpath = $this->xpath($html);

        self::assertSame(200, $result->statusCode());
        self::assertSame('<https://' . RVCODE . '.' . DOMAIN . '/' . self::PAPER_ID . '/review>; rel="canonical"', $result->header('Link'));
        self::assertSame('Open Review of "A title"', $xpath->evaluate('string(//h2)'));
        self::assertSame('en', $xpath->evaluate('string(//h2/@lang)'));
        self::assertStringContainsString('Ada Lovelace', $html);
        self::assertSame('https://creativecommons.org/licenses/by/4.0/', $xpath->evaluate('string(//a[contains(@rel, "license")]/@href)'));
        self::assertSame('/' . self::PAPER_ID, $xpath->evaluate('string(//section[@aria-labelledby="review-report-paper"]//a/@href)'));
        self::assertSame(1.0, $xpath->evaluate('count(//a[@href="https://doi.org/10.12345/test.1"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//a[@href="https://hal.science/hal-01234567v2"])'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function ids(): iterable
    {
        yield 'published version' => [self::DOC_ID];
        yield 'earlier version, which gives its id to the paper' => [self::PAPER_ID];
    }

    public function testTheIdOfThePaperIsEnoughWhenItsFirstVersionNoLongerExists(): void
    {
        $this->givenPapers([self::DOC_ID => []]);
        $this->givenReport();

        self::assertSame(200, $this->view(self::PAPER_ID)->statusCode());
    }

    /**
     * @param array<string, mixed>|null $paper null for a paper that does not exist
     * @param array<string, mixed>|null $report null for a paper without report
     */
    #[DataProvider('hidden')]
    public function testWhateverIsNotPublicGetsTheSameAnswer(?array $paper, ?array $report): void
    {
        $unknown = $this->view(999);
        $this->givenPapers($paper === null ? [] : [self::DOC_ID => $paper]);
        if ($report !== null) {
            $this->givenReport($report);
        }
        $result = $this->view(self::DOC_ID);

        self::assertSame(404, $unknown->statusCode());
        self::assertSame(404, $result->statusCode());
        self::assertNotSame('', $unknown->body());
        self::assertSame($unknown->body(), $result->body());
        self::assertStringNotContainsString('Open Review', $result->body());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, array<string, mixed>|null}>
     */
    public static function hidden(): iterable
    {
        yield 'unknown paper' => [null, []];
        yield 'paper of another journal' => [['RVID' => RVID + 1], []];
        yield 'paper under review' => [['STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED], []];
        yield 'deleted paper' => [['STATUS' => Episciences_Paper::STATUS_DELETED], []];
        yield 'no report' => [[], null];
        yield 'report waiting for HAL' => [[], ['hal_status' => 'submitted']];
        yield 'report refused by HAL' => [[], ['hal_status' => 'refused']];
    }

    public function testTheReservedDoiIsNotShown(): void
    {
        $this->givenPapers();
        $this->givenReport();

        self::assertStringNotContainsString('test.1.review', $this->page($this->view(self::DOC_ID)));
    }

    public function testTheRegisteredDoiIsShownAsAnAddress(): void
    {
        $this->givenPapers();
        $this->givenReport(['doi_status' => 'public']);
        $xpath = $this->xpath($this->page($this->view(self::DOC_ID)));

        self::assertSame('https://doi.org/10.12345/test.1.review', $xpath->evaluate('string(//a[contains(@href, "test.1.review")])'));
    }

    public function testThePreviewReadsTheFileInHalAndKeepsALinkToIt(): void
    {
        $this->givenPapers();
        $this->givenReport();
        $xpath = $this->xpath($this->page($this->view(self::DOC_ID)));
        $pdf = 'https://hal.science/hal-01234567v2/document';

        self::assertSame($pdf, $xpath->evaluate('string(//embed/@src)'));
        self::assertNotSame('', $xpath->evaluate('string(//embed/@title)'));
        self::assertSame(1.0, $xpath->evaluate('count(//a[@href="' . $pdf . '"])'));
    }

    public function testARecordWithoutFileHasNoPreview(): void
    {
        $this->givenPapers();
        $this->givenReport(['metadata' => '{"title":"T","authors":[],"hasFile":false}']);
        $xpath = $this->xpath($this->page($this->view(self::DOC_ID)));

        self::assertSame(0.0, $xpath->evaluate('count(//embed)'));
        self::assertSame(0.0, $xpath->evaluate('count(//a[contains(@href, "/document")])'));
        self::assertSame(1.0, $xpath->evaluate('count(//a[@href="https://hal.science/hal-01234567v2"])'));
    }

    public function testInternalInformationAndUnconfirmedReviewersAreNotShown(): void
    {
        $this->givenPapers();
        $this->givenReport([
            'metadata' => json_encode(['title' => 'T', 'authors' => [
                ['given' => 'Grace', 'family' => 'Hopper', 'role' => 'reviewer'],
                ['given' => 'Mary', 'family' => 'Somerville', 'role' => 'reviewer'],
            ]]),
            'consents' => '[{"name":"Grace Hopper","confirmedBy":4242,"date":"2026-01-02T00:00:00+00:00"}]',
            'hal_comment' => 'Comment of a moderator',
            'last_error' => 'Internal error',
        ]);
        $output = $this->page($this->view(self::DOC_ID));

        self::assertStringContainsString('Grace Hopper', $output);
        self::assertStringNotContainsString('Somerville', $output);
        self::assertStringNotContainsString('moderator', $output);
        self::assertStringNotContainsString('Internal error', $output);
    }

    public function testValuesAreEscaped(): void
    {
        $this->givenPapers();
        $this->givenReport(['metadata' => json_encode([
            'title' => self::SCRIPT,
            'titleLanguage' => self::SCRIPT,
            'authors' => [['given' => 'Ada', 'family' => self::SCRIPT, 'role' => 'author']],
        ])]);

        self::assertSame(0.0, $this->xpath($this->page($this->view(self::DOC_ID)))->evaluate('count(//script)'));
    }

    private function view(int $id): DispatchResult
    {
        return $this->dispatch(ReviewreportController::class, 'view', $this->getRequest([], ['id' => $id]));
    }

    /**
     * The page as the action leaves it to its script
     */
    private function page(DispatchResult $result): string
    {
        self::assertNotNull($result->view);
        $view = new Zend_View();
        ZendX_JQuery::enableView($view);
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->assign(['paper' => $result->view->paper, 'report' => $result->view->report]);

        return $view->render('reviewreport/view.phtml');
    }

    /**
     * @param array<int, array<string, mixed>>|null $papers values by DOCID; by default a published version and an earlier one
     */
    private function givenPapers(?array $papers = null): void
    {
        $papers ??= [self::DOC_ID => [], self::PAPER_ID => ['STATUS' => Episciences_Paper::STATUS_OBSOLETE]];
        $rows = [];

        foreach ($papers as $docId => $values) {
            $rows[] = $values + [
                'DOCID' => $docId, 'PAPERID' => self::PAPER_ID, 'RVID' => RVID, 'VID' => 0, 'SID' => 0, 'UID' => 99,
                'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'VERSION' => 1, 'IDENTIFIER' => '1234', 'REPOID' => 2,
                'DOI' => '10.12345/test.1', 'FLAG' => 'submitted', 'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00', 'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'PUBLICATION_DATE' => '2026-01-01 00:00:00',
            ];
        }

        $this->db->respondTo('/FROM `PAPERS`/', static fn(string $sql): array => array_values(array_filter(
            $rows,
            static fn(array $row): bool => self::meets($sql, $row)
        )));
    }

    /**
     * Whether a paper meets the conditions of a query on its ids, its journal and its status
     *
     * @param array<string, mixed> $row
     */
    private static function meets(string $sql, array $row): bool
    {
        foreach (['DOCID', 'PAPERID', 'RVID', 'STATUS'] as $column) {
            if (preg_match('/\b' . $column . '`? = \'?(\d+)/', $sql, $match) === 1 && (int)$match[1] !== (int)$row[$column]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function givenReport(array $values = []): void
    {
        $this->db->respondTo('/FROM `review_reports`/', [$values + [
            'id' => 1, 'paperid' => self::PAPER_ID, 'docid' => self::DOC_ID, 'rvid' => RVID, 'uid' => 42,
            'hal_id' => 'hal-01234567', 'hal_version' => 2, 'hal_status' => 'online', 'hal_comment' => null,
            'doi' => '10.12345/test.1.review', 'doi_status' => 'assigned', 'last_error' => null,
            'metadata' => '{"title":"Open Review of \"A title\"","titleLanguage":"en","licence":"https://creativecommons.org/licenses/by/4.0/","authors":[{"given":"Ada","family":"Lovelace","role":"author"}]}',
            'consents' => '[]', 'file_name' => 'report.pdf', 'report_date' => '2026-01-02',
            'origin' => 'deposit', 'relation_status' => 'pending', 'hal_doi_status' => 'pending',
        ]]);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
