<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMXPath;
use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\AuthorRole;
use Episciences\ReviewReport\DepositService;
use Episciences\ReviewReport\DoiStatus;
use Episciences\ReviewReport\ExistingReportIssue;
use Episciences\ReviewReport\Hal\ReportRecord;
use Episciences\ReviewReport\HalDoiStatus;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\Ineligibility;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportMetadata;
use Episciences\ReviewReport\ReportOrigin;
use Episciences\ReviewReport\ReportPanel;
use Episciences\ReviewReport\ReviewReport;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\ReviewReport\Hal\ReportTei;
use unit\library\Episciences\ReviewReport\WithHalRepository;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;
use ZendX_JQuery;

/**
 * Block of the review report on the paper management page, and deposit form
 */
final class ReviewReportViewsTest extends ControllerTestCase
{
    use WithHalRepository;

    private const string SCRIPT = '"><script>alert(1)</script>';

    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
    }

    #[DataProvider('states')]
    public function testEachStateHasItsLabelAndAtMostOneMainAction(?HalStatus $status, ?string $action): void
    {
        $report = $status === null ? null : $this->report($status);
        $isOpen = $status === null || $status->isDepositable();
        $xpath = $this->panel(new ReportPanel(true, $report, $isOpen ? null : Ineligibility::ReportInProgress, true));

        if ($status !== null) {
            self::assertSame($status->label(), $xpath->evaluate('string(//section//p/strong)'));
        }
        self::assertSame($action === null ? 0.0 : 1.0, $xpath->evaluate('count(//*[contains(@class, "btn-primary")])'));
        self::assertSame($action ?? '', $xpath->evaluate('normalize-space(//*[contains(@class, "btn-primary")])'));
    }

    /**
     * @return iterable<string, array{HalStatus|null, string|null}>
     */
    public static function states(): iterable
    {
        yield 'no report' => [null, 'Déposer un rapport de relecture dans HAL'];
        yield 'depositing' => [HalStatus::Depositing, null];
        yield 'submitted' => [HalStatus::Submitted, null];
        yield 'online' => [HalStatus::Online, null];
        yield 'changes requested' => [HalStatus::ChangesRequested, 'Corriger et renvoyer le rapport'];
        yield 'refused' => [HalStatus::Refused, 'Préparer un nouveau dépôt'];
        yield 'failed' => [HalStatus::Failed, 'Recommencer le dépôt'];
    }

    public function testTheHalDocumentIsLinkedToItsPageAndNotToItsPdf(): void
    {
        $xpath = $this->panel(new ReportPanel(true, $this->report(HalStatus::Online), Ineligibility::ReportInProgress, true));

        self::assertSame('https://hal.science/hal-01234567v1', $xpath->evaluate('string(//dd/a/@href)'));
    }

    #[DataProvider('failedDois')]
    public function testAFailedDoiCanBeSentAgain(DoiStatus $status, bool $canDeposit, bool $isEnabled, bool $isOffered): void
    {
        $xpath = $this->panel(new ReportPanel($isEnabled, $this->report(HalStatus::Online, [], $status), Ineligibility::ReportInProgress, $canDeposit));

        self::assertSame($isOffered ? 1.0 : 0.0, $xpath->evaluate('count(//form[contains(@action, "/retrydoi")][input[@name="csrf_token"]]/button)'));
    }

    /**
     * @return iterable<string, array{DoiStatus, bool, bool, bool}>
     */
    public static function failedDois(): iterable
    {
        yield 'failed' => [DoiStatus::Failed, true, true, true];
        yield 'in progress' => [DoiStatus::Requested, true, true, false];
        yield 'other role' => [DoiStatus::Failed, false, true, false];
        yield 'deposits disabled' => [DoiStatus::Failed, true, false, false];
    }

    public function testAnImpossibleDepositIsExplained(): void
    {
        $xpath = $this->panel(new ReportPanel(true, null, Ineligibility::PaperNotPublished, true));

        self::assertStringContainsString(Ineligibility::PaperNotPublished->message(), $xpath->evaluate('string(//section)'));
    }

    public function testADuplicateIsOfferedWithTheRequestToken(): void
    {
        $report = $this->report(HalStatus::Failed, [DepositService::DUPLICATE_KEY => 'hal-07654321v2']);
        $xpath = $this->panel(new ReportPanel(true, $report, null, true));

        self::assertSame("C'est ce rapport : le rattacher", $xpath->evaluate('normalize-space(//button)'));
        self::assertStringContainsString('/attach', $xpath->evaluate('string(//form[@method="post"]/@action)'));
        self::assertNotSame('', $xpath->evaluate('string(//input[@name="csrf_token"]/@value)'));
        self::assertStringContainsString('hal-07654321', $xpath->evaluate('string(//form//a/@href)'));
    }

    public function testTheOtherRolesSeeNeitherTheActionsNorTheComments(): void
    {
        $xpath = $this->panel(new ReportPanel(true, $this->report(HalStatus::Refused), null, false));

        self::assertSame(0.0, $xpath->evaluate('count(//button | //*[contains(@class, "btn")])'));
        self::assertStringNotContainsString('alert(1)', $xpath->evaluate('string(//section)'));
    }

    public function testTheCommentOfHalIsEscaped(): void
    {
        $xpath = $this->panel(new ReportPanel(true, $this->report(HalStatus::Refused), null, true));

        self::assertSame(0.0, $xpath->evaluate('count(//script)'));
        self::assertStringContainsString('alert(1)', $xpath->evaluate('string(//section)'));
    }

    public function testEveryFieldOfTheFormHasALabelAndItsError(): void
    {
        $xpath = $this->form();

        foreach (['rr-report', 'rr-anonymity', 'rr-person', 'rr-domain-search', 'rr-language', 'rr-licence', 'rr-report_date'] as $id) {
            self::assertSame(1.0, $xpath->evaluate("count(//label[@for='$id'])"), $id);
        }
        foreach (['report', 'anonymity', 'authors', 'domains', 'language', 'licence', 'report_date'] as $key) {
            self::assertSame(1.0, $xpath->evaluate("count(//*[@id='rr-$key-error'])"), $key);
            self::assertSame(1.0, $xpath->evaluate("count(//*[@id='rr-$key'])"), $key);
        }
        $template = "//template[@id='rr-author-template']";
        foreach (['given', 'family', 'role', 'orcid', 'consent', 'affiliation'] as $field) {
            self::assertSame(1.0, $xpath->evaluate("count($template//label[@data-for='$field'])"), $field);
        }
    }

    public function testTheDataOfTheFormAreEscaped(): void
    {
        $xpath = $this->form();
        $authors = json_decode($xpath->evaluate('string(//form/@data-authors)'), true);

        self::assertIsArray($authors);
        self::assertSame(self::SCRIPT, $authors[0]['family']);
        self::assertSame(0.0, $xpath->evaluate('count(//script)'));
        self::assertSame('fr', $xpath->evaluate('string(//*[@id="rr-title"]/@lang)'));
    }

    public function testTheRolesOfAnExistingReportAreChosenWithTheirConsents(): void
    {
        $view = $this->view();
        $record = ReportRecord::fromTei(ReportTei::xml('Open Review of ' . self::SCRIPT));
        self::assertNotNull($record);
        $view->assign([
            'paper' => new Episciences_Paper(['docid' => 5]), 'report' => null, 'record' => $record, 'halId' => self::SCRIPT, 'seen' => 'abc', 'consenting' => [1],
            'authors' => [new ReportAuthor('Ada', self::SCRIPT), new ReportAuthor('Grace', 'Hopper', AuthorRole::Reviewer)],
            'issues' => [ExistingReportIssue::OtherTitle],
            'errors' => ['author-0-consent' => 'Consent', 'confirm' => 'Confirm'],
        ]);
        $xpath = $this->xpath($view->render('administratereviewreport/existing.phtml'));

        self::assertSame(0.0, $xpath->evaluate('count(//script)'));
        self::assertSame(0.0, $xpath->evaluate('count(//*[self::select or self::input[not(@type="hidden")]][not(@id = //label/@for)])'));
        self::assertSame('reviewer', $xpath->evaluate('string(//select[@name="role[1]"]/option[@selected]/@value)'));
        self::assertSame(1.0, $xpath->evaluate('count(//input[@type="checkbox"][@checked])'));
        self::assertNotSame('', $xpath->evaluate('string(//form[@method="post"]/input[@name="csrf_token"]/@value)'));
        foreach ($xpath->query('//*[@role="alert"]//a/@href | //*[@aria-invalid]/@aria-describedby') ?: [] as $reference) {
            self::assertSame(1.0, $xpath->evaluate(sprintf('count(//*[@id="%s"])', ltrim((string)$reference->nodeValue, '#'))), (string)$reference->nodeValue);
        }
    }

    #[DataProvider('existingActions')]
    public function testTheActionsOnAnExistingReport(?ReviewReport $report, bool $canDeposit, string $target, bool $isOffered): void
    {
        $xpath = $this->panel(new ReportPanel(true, $report, $report === null ? null : Ineligibility::ReportInProgress, $canDeposit));

        self::assertSame($isOffered ? 1.0 : 0.0, $xpath->evaluate("count(//a[contains(@href, '/$target')] | //form[contains(@action, '/$target')])"));
    }

    /**
     * @return iterable<string, array{ReviewReport|null, bool, string, bool}>
     */
    public static function existingActions(): iterable
    {
        $report = static fn(ReportOrigin $origin, DoiStatus $doi, HalDoiStatus $halDoi): ReviewReport => new ReviewReport(
            1, 1, 5, RVID, null, new HalId('hal-01234567', 1), HalStatus::Online, '', '10.12345/test.1.review', $doi, '', [], [], '', '2026-01-02', $origin, halDoiStatus: $halDoi
        );
        $waiting = $report(ReportOrigin::Existing, DoiStatus::Assigned, HalDoiStatus::Pending);
        $refused = $report(ReportOrigin::Existing, DoiStatus::Public, HalDoiStatus::Failed);

        yield 'no report' => [null, true, 'existing', true];
        yield 'no report, other role' => [null, false, 'existing', false];
        yield 'roles still unknown to Crossref' => [$waiting, true, 'existing', true];
        yield 'roles known to Crossref' => [$refused, true, 'existing', false];
        yield 'report deposited by Episciences' => [$report(ReportOrigin::Deposit, DoiStatus::Assigned, HalDoiStatus::Pending), true, 'existing', false];
        yield 'DOI refused by HAL' => [$refused, true, 'retryhaldoi', true];
        yield 'DOI refused by HAL, other role' => [$refused, false, 'retryhaldoi', false];
        yield 'DOI not sent to HAL yet' => [$waiting, true, 'retryhaldoi', false];
    }

    private function panel(ReportPanel $panel): DOMXPath
    {
        return $this->xpath($this->view()->partial('partials/paper_review_report.phtml', ['panel' => $panel, 'docid' => 5]));
    }

    private function form(): DOMXPath
    {
        $view = $this->view();
        $view->assign([
            'paper' => new Episciences_Paper(['docid' => 5]),
            'report' => $this->report(HalStatus::ChangesRequested),
            'metadata' => new ReportMetadata('Un titre ' . self::SCRIPT, 'fr', 'en', [new ReportAuthor('Ada', self::SCRIPT)], ['math']),
            'people' => ['editor' => [], 'reviewer' => [['given' => 'Grace', 'family' => self::SCRIPT]]],
            'languages' => ['en' => 'English', 'fr' => 'French'],
            'reportDate' => '2026-01-02',
            'maxFileSize' => 1024,
        ]);

        return $this->xpath($view->render('administratereviewreport/form.phtml'));
    }

    private function view(): Zend_View
    {
        $view = new Zend_View();
        ZendX_JQuery::enableView($view);
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');

        return $view;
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

    /**
     * @param array<string, mixed> $metadata
     */
    private function report(HalStatus $status, array $metadata = [], DoiStatus $doiStatus = DoiStatus::Assigned): ReviewReport
    {
        return new ReviewReport(
            1, 1, 5, RVID, 42, new HalId('hal-01234567', 1), $status, self::SCRIPT, '10.12345/test.1.review',
            $doiStatus, '', $metadata, [], 'report.pdf', '2026-01-02'
        );
    }
}
