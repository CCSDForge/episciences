<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\ReviewReport\ExistingReportIssue;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\Licence;
use Episciences\ReviewReport\ReportAuthor;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Paper_Logger;
use Episciences_Review;
use Episciences_Tools;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\ReviewReport\Hal\ReportTei;
use unit\library\Episciences\ReviewReport\ReviewReportFixtures;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\TestableReviewReportController;
use Zend_Controller_Request_HttpTestCase;

require_once __DIR__ . '/../../../library/Episciences/ReviewReport/ReviewReportFixtures.php';

/**
 * Deposit of a review report: who may do it, on which paper, and what is stored and sent.
 */
final class AdministratereviewreportControllerTest extends ControllerTestCase
{
    private const int PAPER_ID = 321;
    private const int DOC_ID = 654;

    private string $directory;
    private string $upload;

    /** @var array<string, mixed>|null row of review_reports, as the last write left it */
    private ?array $report = null;

    /** @var list<int> */
    private array $reviewerUids = [];

    /** JSON written by MySQL (JSON_SET), which the recording adapter does not run */
    private ?string $storedMetadata = null;

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratereviewreportController');
        $this->directory = sys_get_temp_dir() . '/review-report-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->upload = $this->directory . '/upload';
        file_put_contents($this->upload, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        TestableReviewReportController::$tei = null;
        $_FILES = [];
        Episciences_Tools::deleteDir($this->directory);
    }

    public function testTheFormStartsWithTheAuthorsOfThePaperAndNoReviewer(): void
    {
        $this->givenPaper();
        $result = $this->runAction('form', $this->getRequest([], ['docid' => self::DOC_ID]));

        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view);
        self::assertSame(['Ada Lovelace'], array_map(static fn(ReportAuthor $author): string => $author->fullName(), $result->view->metadata->authors));
        self::assertArrayHasKey('en', $result->view->languages);
    }

    public function testAReportIsStoredAndDeposited(): void
    {
        $this->givenPaper();
        $result = $this->save();

        self::assertSame(['redirect' => '/administratepaper/view?id=' . self::DOC_ID], $result->json());
        self::assertSame('10.12345/test.1.review', $this->report['doi'] ?? null);
        self::assertSame(HalStatus::Submitted->value, $this->report['hal_status'] ?? null);
        self::assertSame('hal-01234567', $this->report['hal_id'] ?? null);
        self::assertSame(self::UID, $this->report['uid'] ?? null);
        self::assertFileExists($this->directory . '/' . self::DOC_ID . '/review-report/' . $this->report['file_name']);
    }

    public function testARefusalOfHalIsExplained(): void
    {
        $this->givenPaper();
        TestableReviewReportController::$answer = new Response(400, [], '<error><summary>Missing domain</summary></error>');
        $result = $this->save();
        $answer = $result->json();

        self::assertSame(502, $result->statusCode());
        self::assertIsArray($answer);
        self::assertStringContainsString('Missing domain', $answer['detail']);
        self::assertSame(HalStatus::Failed->value, $this->report['hal_status'] ?? null);
    }

    /**
     * @param array<string, mixed> $answers
     */
    #[DataProvider('invalidForms')]
    public function testAnInvalidFormSendsNothing(array $answers, ?string $fileContent, string $field): void
    {
        $this->givenPaper();
        if ($fileContent !== null) {
            file_put_contents($this->upload, $fileContent);
        }
        $result = $this->save($answers);
        $answer = $result->json();

        self::assertSame(422, $result->statusCode());
        self::assertIsArray($answer);
        self::assertSame([$field], array_keys($answer['errors']));
        self::assertNull($this->report);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string}>
     */
    public static function invalidForms(): iterable
    {
        yield 'not a PDF' => [[], '<html><body>x</body></html>', 'report'];
        yield 'empty file' => [[], '', 'report'];
        yield 'PDF not checked' => [['anonymity' => ''], null, 'anonymity'];
        yield 'reviewer without consent' => [
            ['authors' => '[{"given":"Grace","family":"Hopper","role":"reviewer"}]'], null, 'author-0-consent',
        ];
    }

    public function testAReviewerOfThePaperIsNotNamedAsAnAuthorWithoutConsent(): void
    {
        $this->givenPaper();
        $this->reviewerUids = [88];
        $answer = $this->save(['authors' => '[{"given":"Grace","family":"Hopper","role":"author"}]'])->json();

        self::assertIsArray($answer);
        self::assertSame(['author-0-consent'], array_keys($answer['errors']));
        self::assertNull($this->report);

        $this->reviewerUids = [];
        self::assertSame(200, $this->save(['authors' => '[{"given":"Grace","family":"Hopper","role":"author"}]'])->statusCode());
    }

    public function testARequestWithoutTokenIsRefused(): void
    {
        $this->givenPaper();
        $result = $this->save([], false);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->queries());
    }

    #[DataProvider('refusedRoles')]
    public function testOtherRolesAreRefused(string $role): void
    {
        $this->givenPaper();
        $this->logInAs([$role]);

        self::assertSame(403, $this->save()->statusCode());
        self::assertNull($this->report);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedRoles(): iterable
    {
        yield 'editor' => [Episciences_Acl::ROLE_EDITOR];
        yield 'reviewer' => [Episciences_Acl::ROLE_REVIEWER];
        yield 'member' => [Episciences_Acl::ROLE_MEMBER];
    }

    public function testNoDepositInTheNameOfAnotherPerson(): void
    {
        $this->givenPaper();
        $this->impersonate([Episciences_Acl::ROLE_SECRETARY], 77);

        self::assertSame(403, $this->save()->statusCode());
        self::assertNull($this->report);
    }

    #[DataProvider('actions')]
    public function testAPaperOfAnotherJournalIsAnsweredAsAnUnknownOne(string $action): void
    {
        $this->givenJournal();
        $unknown = $this->runAction($action, $this->xhrPostRequest([], true, ['docid' => self::DOC_ID]));
        $this->givenPaper(['RVID' => RVID + 1]);
        $foreign = $this->runAction($action, $this->xhrPostRequest([], true, ['docid' => self::DOC_ID]));

        self::assertSame(404, $unknown->statusCode());
        self::assertSame(404, $foreign->statusCode());
        self::assertSame($unknown->output, $foreign->output);
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actions(): iterable
    {
        yield 'form' => ['form'];
        yield 'save' => ['save'];
        yield 'attach' => ['attach'];
        yield 'retrydoi' => ['retrydoi'];
        yield 'retryhaldoi' => ['retryhaldoi'];
        yield 'existing' => ['existing'];
        yield 'file' => ['file'];
    }

    public function testARecognizedDuplicateIsAttachedAndLogged(): void
    {
        $this->givenPaper();
        TestableReviewReportController::$answer = new Response(400, [], '<error><verboseDescription>{"duplicate-entry":"already in hal-07654321v2"}</verboseDescription></error>');
        $this->save();
        $this->storedMetadata = '{"halDuplicate":"hal-07654321v2"}';
        TestableReviewReportController::$answer = new Response(200, [], '<document><status>accept</status></document>');
        $result = $this->runAction('attach', $this->postRequest([], true, ['docid' => self::DOC_ID]));
        $this->reportRows();

        self::assertSame(302, $result->statusCode());
        self::assertSame(HalStatus::Online->value, $this->report['hal_status'] ?? null);
        self::assertSame('hal-07654321', $this->report['hal_id'] ?? null);
        self::assertContains(Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED, array_column(array_column($this->db->inserts(), 'values'), 'ACTION'));
    }

    public function testAPaperThatIsNotPublishedIsRefused(): void
    {
        $this->givenPaper(['STATUS' => Episciences_Paper::STATUS_ACCEPTED]);

        self::assertSame(409, $this->save()->statusCode());
        self::assertNull($this->report);
    }

    public function testNothingIsDepositedWhenTheJournalDisabledIt(): void
    {
        $this->givenPaper(settings: [Episciences_Review::SETTING_HAL_REVIEW_REPORT_ENABLED => '0']);

        self::assertSame(409, $this->save()->statusCode());
        self::assertNull($this->report);
    }

    public function testAReportAlreadySubmittedIsNotSentAgain(): void
    {
        $this->givenPaper();
        $this->save();

        self::assertSame(409, $this->save()->statusCode());
    }

    public function testAttachingNeedsAToken(): void
    {
        $this->givenPaper();
        $this->runAction('attach', $this->postRequest([], false, ['docid' => self::DOC_ID]));

        self::assertSame([], $this->db->updates());
    }

    public function testTheFileOfAPaperWithoutReportIsNotFound(): void
    {
        $this->givenPaper();

        self::assertSame(404, $this->runAction('file', $this->getRequest([], ['docid' => self::DOC_ID]))->statusCode());
    }

    public function testTheFileIsRefusedToTheOtherRoles(): void
    {
        $this->givenPaper();
        $this->save();
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        $result = $this->runAction('file', $this->getRequest([], ['docid' => self::DOC_ID]));

        self::assertSame(302, $result->statusCode());
        self::assertStringNotContainsString('%PDF', $result->output);
    }

    /**
     * @param array<string, mixed> $answers
     */
    private function save(array $answers = [], bool $withToken = true): DispatchResult
    {
        $_FILES = ['report' => [
            'name' => 'report.pdf', 'tmp_name' => $this->upload, 'type' => 'application/pdf',
            'size' => filesize($this->upload), 'error' => UPLOAD_ERR_OK,
        ]];

        return $this->runAction('save', $this->xhrPostRequest($answers + [
            'authors' => '[{"given":"Ada","family":"Lovelace","role":"author"}]',
            'domains' => ['math'],
            'language' => 'en',
            'licence' => Licence::By->value,
            'report_date' => '2026-01-02',
            'anonymity' => '1',
        ], $withToken, ['docid' => self::DOC_ID]));
    }

    public function testTheRecordOfHalIsShownBeforeItIsAttached(): void
    {
        $this->givenPaper();
        TestableReviewReportController::$tei = ReportTei::xml('Open Review of "Another"');
        $result = $this->runAction('existing', $this->getRequest(['halid' => 'https://hal.science/hal-01234567'], ['docid' => self::DOC_ID]));

        self::assertSame(200, $result->statusCode());
        self::assertSame('hal-01234567v2', $result->view?->record->document->toString());
        self::assertSame([ExistingReportIssue::OtherTitle], $result->view->issues);
        self::assertNull($this->report);
    }

    public function testADocumentHalDoesNotGiveIsAnError(): void
    {
        $this->givenPaper();
        $result = $this->runAction('existing', $this->getRequest(['halid' => 'hal-01234567'], ['docid' => self::DOC_ID]));

        self::assertSame(422, $result->statusCode());
        self::assertSame(['halid'], array_keys($result->view->errors ?? []));
    }

    /**
     * @param array<string, mixed> $answers
     * @param list<string> $errors
     */
    #[DataProvider('existingReports')]
    public function testAnExistingReportIsAttachedOnceChecked(array $answers, bool $withToken, array $errors, bool $isAttached): void
    {
        $this->givenPaper();
        TestableReviewReportController::$tei = ReportTei::xml('Open Review of "Another"');
        $result = $this->runAction('existing', $this->postRequest($answers + ['halid' => 'hal-01234567v2', 'seen' => $this->seen(['halid' => 'hal-01234567v2'])], $withToken, ['docid' => self::DOC_ID]));
        $this->reportRows();

        self::assertSame($errors === [] ? 302 : 422, $result->statusCode());
        // The view is not filled by a redirection
        self::assertSame($errors, $errors === [] ? [] : array_keys($result->view->errors ?? []));
        self::assertSame($isAttached, $this->report !== null);

        if ($isAttached) {
            $metadata = json_decode((string)($this->report['metadata'] ?? ''), true);
            self::assertSame(['existing', 'online', 'assigned', null], [$this->report['origin'], $this->report['hal_status'], $this->report['doi_status'], $this->report['uid']]);
            self::assertSame(['editor', 'reviewer'], array_column($metadata['authors'], 'role'));
            self::assertStringContainsString('Grace Hopper', (string)$this->report['consents']);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, list<string>, bool}>
     */
    public static function existingReports(): iterable
    {
        $roles = ['editor', 'reviewer'];

        yield 'checked' => [['role' => $roles, 'consent' => [1 => '1'], 'confirm' => '1'], true, [], true];
        yield 'reviewer without consent' => [['role' => $roles, 'confirm' => '1'], true, ['author-1-consent'], false];
        yield 'other title not confirmed' => [['role' => $roles, 'consent' => [1 => '1']], true, ['confirm'], false];
        yield 'without token' => [['role' => $roles, 'consent' => [1 => '1'], 'confirm' => '1'], false, [], false];
    }

    public function testTheAnswersAreRefusedWhenTheDocumentChangedMeanwhile(): void
    {
        $this->givenPaper();
        TestableReviewReportController::$tei = ReportTei::xml('Open Review of "Another"');
        $seen = $this->seen(['halid' => 'hal-01234567v2']);
        TestableReviewReportController::$tei = str_replace(['Grace', 'Hopper'], ['Charles', 'Babbage'], (string)TestableReviewReportController::$tei);
        $result = $this->runAction('existing', $this->postRequest([
            'halid' => 'hal-01234567v2', 'seen' => $seen, 'role' => ['editor', 'reviewer'], 'consent' => [1 => '1'], 'confirm' => '1',
        ], true, ['docid' => self::DOC_ID]));
        $this->reportRows();

        self::assertSame(422, $result->statusCode());
        self::assertSame(['changed'], array_keys($result->view->errors ?? []));
        self::assertSame([], $result->view->consenting ?? null);
        self::assertNull($this->report);
    }

    /**
     * What the page showed before the answers
     *
     * @param array<string, string> $query
     */
    private function seen(array $query = []): string
    {
        return (string)($this->runAction('existing', $this->getRequest($query, ['docid' => self::DOC_ID]))->view->seen ?? '');
    }

    #[DataProvider('roleChanges')]
    public function testTheRolesAreChangedUntilCrossrefKnowsThem(string $origin, string $doiStatus, bool $isChanged): void
    {
        $this->givenPaper();
        $this->db->insert(T_REVIEW_REPORTS, ReviewReportFixtures::row([
            'paperid' => self::PAPER_ID, 'docid' => self::DOC_ID, 'origin' => $origin, 'doi_status' => $doiStatus,
        ]));
        $before = count($this->db->updates());
        $result = $this->runAction('existing', $this->postRequest(['role' => ['editor', 'author', 'author', 'author'], 'seen' => $this->seen()], true, ['docid' => self::DOC_ID]));
        $updates = array_column(array_slice($this->db->updates(), $before), 'values');

        self::assertSame(302, $result->statusCode());
        self::assertCount($isChanged ? 1 : 0, $updates);

        if ($isChanged) {
            $metadata = json_decode((string)$updates[0]['metadata'], true);
            self::assertSame(['editor', 'author', 'author', 'author'], array_column($metadata['authors'], 'role'));
            self::assertSame('en', $metadata['language']);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function roleChanges(): iterable
    {
        yield 'not sent yet' => ['existing', 'assigned', true];
        yield 'rejected' => ['existing', 'failed', true];
        yield 'being registered' => ['existing', 'requested', false];
        yield 'registered' => ['existing', 'public', false];
        yield 'deposited by Episciences' => ['deposit', 'assigned', false];
    }

    public function testARefusedAdditionOfTheDoiIsAskedAgain(): void
    {
        $this->givenPaper();
        $this->db->insert(T_REVIEW_REPORTS, ReviewReportFixtures::row(['paperid' => self::PAPER_ID, 'docid' => self::DOC_ID, 'hal_doi_status' => 'failed']));
        $this->db->setAffectedRows(1);
        $before = count($this->db->updates());
        $this->runAction('retryhaldoi', $this->postRequest([], true, ['docid' => self::DOC_ID]));

        self::assertSame([['hal_doi_status' => 'pending', 'last_error' => null]], array_column(array_slice($this->db->updates(), $before), 'values'));
    }

    #[DataProvider('doiRetries')]
    public function testOnlyAFailedDoiIsSentAgain(string $enabled, bool $withToken, int $updatedRows, bool $isAsked): void
    {
        $this->givenPaper([], [Episciences_Review::SETTING_HAL_REVIEW_REPORT_ENABLED => $enabled]);
        $this->db->insert(T_REVIEW_REPORTS, ReviewReportFixtures::row(['paperid' => self::PAPER_ID, 'docid' => self::DOC_ID, 'doi_status' => 'failed']));
        $this->db->setAffectedRows($updatedRows);
        $before = count($this->db->updates());

        $result = $this->runAction('retrydoi', $this->postRequest([], $withToken, ['docid' => self::DOC_ID]));
        $updates = array_slice($this->db->updates(), $before);

        self::assertSame(302, $result->statusCode());
        self::assertSame($isAsked ? [['doi_status' => 'assigned', 'last_error' => null]] : [], array_column($updates, 'values'));
    }

    /**
     * @return iterable<string, array{string, bool, int, bool}>
     */
    public static function doiRetries(): iterable
    {
        yield 'failed' => ['1', true, 1, true];
        yield 'no longer failed' => ['1', true, 0, true];
        yield 'without token' => ['1', false, 1, false];
        yield 'deposits disabled' => ['0', true, 1, false];
    }

    private function runAction(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        TestableReviewReportController::$directory = $this->directory;
        $result = $this->dispatch(TestableReviewReportController::class, $action, $request);
        TestableReviewReportController::$answer = null;

        return $result;
    }

    /**
     * @param array<string, mixed> $paper
     * @param array<string, string> $settings
     */
    private function givenPaper(array $paper = [], array $settings = []): void
    {
        $this->givenJournal($settings + [
            Episciences_Review::SETTING_HAL_REVIEW_REPORT_ENABLED => '1',
            'doiPrefix' => '10.12345',
            'doiRegistrationAgency' => 'crossref',
            'doiAssignMode' => 'manual',
        ]);
        $this->db
            // Both queries hold a subquery on PAPERS: answered first
            ->respondTo('/^SELECT `USER_ASSIGNMENT`.*ROLEID = .reviewer/s', fn(): array => array_map(static fn(int $uid): array => ['UID' => $uid], $this->reviewerUids))
            ->respondTo('/FROM `REVIEWER_REPORT`/', [])
            ->respondTo('/FROM `PAPERS`/', [$paper + [
                'DOCID' => self::DOC_ID, 'PAPERID' => self::PAPER_ID, 'RVID' => RVID, 'VID' => 0, 'SID' => 0, 'UID' => 99,
                'STATUS' => Episciences_Paper::STATUS_PUBLISHED, 'VERSION' => 1, 'IDENTIFIER' => '1234', 'REPOID' => 2,
                'DOI' => '10.12345/test.1', 'FLAG' => 'submitted', 'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00', 'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'PUBLICATION_DATE' => '2026-01-01 00:00:00',
            ]])
            ->respondTo('/FROM `doi_queue`/', [['paperid' => self::PAPER_ID, 'doi_status' => Episciences_Paper_DoiQueue::STATUS_PUBLIC]])
            ->respondTo('/FROM `review_reports`/', fn(): array => $this->reportRows());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reportRows(): array
    {
        $row = null;

        foreach (array_merge($this->db->inserts(), $this->db->updates()) as $write) {
            if ($write['table'] === T_REVIEW_REPORTS) {
                $row = $write['values'] + ($row ?? [
                    'id' => 1, 'relation_status' => 'pending', 'hal_doi_status' => 'pending', 'hal_id' => null, 'last_error' => null,
                ]);
            }
        }
        if ($row !== null && $this->storedMetadata !== null) {
            $row['metadata'] = $this->storedMetadata;
        }
        $this->report = $row;

        return $row === null ? [] : [$row];
    }
}
