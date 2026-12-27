<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Auth;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_Rating_Report;
use Episciences_Review;
use Episciences_User_Assignment;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;

/**
 * Attachments of a rating report given by FileController::reportAction() to each user, compared with the criteria that
 * the paper page shows them.
 *
 * The journal, the paper, the assignments and the report are read from the programmed database rows, the criteria from
 * data/rating_report/report.xml: one attachment for each criterion visibility. Only the file delivery is recorded.
 */
final class FileControllerReportVisibilityTest extends ControllerTestCase
{
    private const int DOCID = 12;
    private const int REPORT_ID = 7;
    private const int AUTHOR_UID = 99;
    private const int REVIEWER_UID = 77;

    private const array NO_FILE = [];
    private const array AUTHOR_FILES = ['public.pdf', 'contributor.pdf'];
    private const array ALL_FILES = ['public.pdf', 'contributor.pdf', 'editors.pdf'];

    /** @var list<string> */
    public static array $opened = [];

    private int $paperStatus = Episciences_Paper::STATUS_ACCEPTED;
    private int $reportStatus = Episciences_Rating_Report::STATUS_COMPLETED;

    /** @var array{role: string, uid: int}|null */
    private ?array $assignment = null;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'FileController');
    }

    protected function setUp(): void
    {
        self::$opened = [];

        $this->db
            ->respondTo('/FROM `REVIEWER_REPORT`/', fn(): array => [[
                'ID' => self::REPORT_ID,
                'DOCID' => self::DOCID,
                'UID' => self::REVIEWER_UID,
                'STATUS' => $this->reportStatus,
                // Not a column: read the criteria from the test data rather than from the files of the journal
                'PATH' => __DIR__ . '/data/rating_report/',
            ]])
            ->respondTo('/FROM `USER_ASSIGNMENT` AS `a`/', fn(string $sql): array =>
                $this->assignment !== null && str_contains($sql, "ROLEID = '" . $this->assignment['role'] . "'")
                    ? [['UID' => $this->assignment['uid'], 'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE, 'WHEN' => '2026-01-01 00:00:00']]
                    : [])
            ->respondTo('/FROM `PAPERS`/', fn(): array => [[
                'DOCID' => self::DOCID,
                'PAPERID' => self::DOCID,
                'RVID' => RVID,
                'UID' => self::AUTHOR_UID,
                'STATUS' => $this->paperStatus,
            ]]);
    }

    // ------------------------------------------------------------------
    // Users who are not the author of the paper
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{list<string>, string|null, string, string, list<string>}> roles, role assigned on
     *         the paper, "encapsulate editors" setting, "encapsulate copy editors" setting, attachments given
     */
    public static function staff(): iterable
    {
        $editor = Episciences_Acl::ROLE_EDITOR;
        $copyEditor = Episciences_Acl::ROLE_COPY_EDITOR;

        yield 'secretary' => [[Episciences_Acl::ROLE_SECRETARY], null, '1', '1', self::ALL_FILES];
        yield 'chief editor' => [[Episciences_Acl::ROLE_CHIEF_EDITOR], null, '1', '1', self::ALL_FILES];
        yield 'editor' => [[$editor], null, '0', '0', self::ALL_FILES];
        yield 'encapsulated editor' => [[$editor], null, '1', '0', self::NO_FILE];
        yield 'encapsulated editor, assigned' => [[$editor], $editor, '1', '0', self::ALL_FILES];
        yield 'encapsulated editor and copy editor' => [[$editor, $copyEditor], null, '1', '0', self::NO_FILE];
        yield 'encapsulated editor and copy editor, assigned' => [[$editor, $copyEditor], $editor, '1', '0', self::ALL_FILES];
        yield 'copy editor' => [[$copyEditor], null, '0', '0', self::ALL_FILES];
        yield 'encapsulated copy editor' => [[$copyEditor], null, '0', '1', self::NO_FILE];
        yield 'encapsulated copy editor, assigned' => [[$copyEditor], $copyEditor, '0', '1', self::ALL_FILES];
        yield 'guest editor' => [[Episciences_Acl::ROLE_GUEST_EDITOR], null, '0', '0', self::NO_FILE];
        yield 'member' => [[Episciences_Acl::ROLE_MEMBER], null, '0', '0', self::NO_FILE];
    }

    /**
     * @param list<string> $roles
     * @param list<string> $expected
     */
    #[DataProvider('staff')]
    public function testStaffGetsTheAttachmentsOfThePapersTheyHandle(
        array $roles,
        ?string $assignedRole,
        string $encapsulateEditors,
        string $encapsulateCopyEditors,
        array $expected
    ): void {
        $this->givenEncapsulation($encapsulateEditors, $encapsulateCopyEditors);
        $this->assignment = $assignedRole === null ? null : ['role' => $assignedRole, 'uid' => self::UID];
        $this->logInAs($roles);

        self::assertSame($expected, $this->downloadableFiles());

        $this->reportStatus = Episciences_Rating_Report::STATUS_WIP;
        self::assertSame(self::NO_FILE, $this->downloadableFiles(), 'report in progress');
    }

    public function testVisitorGetsNoAttachment(): void
    {
        $this->givenEncapsulation('0', '0');

        self::assertSame(self::NO_FILE, $this->downloadableFiles());
    }

    public function testReviewerGetsTheAttachmentsOfTheirOwnReport(): void
    {
        $this->givenEncapsulation('0', '0');
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER], self::REVIEWER_UID);

        self::assertSame(self::ALL_FILES, $this->downloadableFiles());
        self::assertSame(self::ALL_FILES, $this->filesShownOnThePaperPage());

        $this->reportStatus = Episciences_Rating_Report::STATUS_WIP;
        self::assertSame(self::ALL_FILES, $this->downloadableFiles(), 'report in progress');
    }

    // ------------------------------------------------------------------
    // Author of the paper
    // ------------------------------------------------------------------

    /**
     * @return iterable<string, array{list<string>, string|null, string}> other roles of the author, role assigned on
     *         their own paper, encapsulation settings
     */
    public static function authors(): iterable
    {
        $roles = [
            Episciences_Acl::ROLE_MEMBER,
            Episciences_Acl::ROLE_SECRETARY,
            Episciences_Acl::ROLE_ADMIN,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
            Episciences_Acl::ROLE_EDITOR,
            Episciences_Acl::ROLE_GUEST_EDITOR,
            Episciences_Acl::ROLE_COPY_EDITOR,
            Episciences_Acl::ROLE_REVIEWER,
        ];

        foreach (['0' => 'open journal', '1' => 'encapsulated staff'] as $setting => $journal) {
            foreach ($roles as $role) {
                yield "$role, $journal" => [[$role], null, (string)$setting];
            }
            yield "editor and copy editor, $journal" => [
                [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_COPY_EDITOR], null, (string)$setting,
            ];
            yield "editor assigned to their paper, $journal" => [
                [Episciences_Acl::ROLE_EDITOR], Episciences_Acl::ROLE_EDITOR, (string)$setting,
            ];
            yield "copy editor assigned to their paper, $journal" => [
                [Episciences_Acl::ROLE_COPY_EDITOR], Episciences_Acl::ROLE_COPY_EDITOR, (string)$setting,
            ];
        }
    }

    /**
     * Whatever their other roles, the author gets the attachments that the paper page shows them, and no other.
     *
     * @param list<string> $roles
     */
    #[DataProvider('authors')]
    public function testAuthorGetsTheAttachmentsShownOnThePaperPage(array $roles, ?string $assignedRole, string $encapsulation): void
    {
        $this->givenEncapsulation($encapsulation, $encapsulation);
        $this->assignment = $assignedRole === null ? null : ['role' => $assignedRole, 'uid' => self::AUTHOR_UID];
        $this->logInAs($roles, self::AUTHOR_UID);

        self::assertSame(self::AUTHOR_FILES, $this->filesShownOnThePaperPage());
        self::assertSame(self::AUTHOR_FILES, $this->downloadableFiles());

        $this->paperStatus = Episciences_Paper::STATUS_BEING_REVIEWED;
        self::assertSame(self::NO_FILE, $this->downloadableFiles(), 'before the decision');

        $this->paperStatus = Episciences_Paper::STATUS_ACCEPTED;
        $this->reportStatus = Episciences_Rating_Report::STATUS_WIP;
        self::assertSame(self::NO_FILE, $this->downloadableFiles(), 'report in progress');
    }

    public function testAuthorKeepsTheAuthorRulesWhenSignedInAsAnotherUser(): void
    {
        $this->givenEncapsulation('0', '0');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::AUTHOR_UID);
        $this->impersonate([Episciences_Acl::ROLE_SECRETARY], self::UID);

        self::assertSame(self::AUTHOR_FILES, $this->downloadableFiles());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function givenEncapsulation(string $editors, string $copyEditors): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_ENCAPSULATE_EDITORS => $editors,
            Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS => $copyEditors,
        ]);
    }

    /**
     * Attachments that the logged user gets when requesting each one by its URL.
     *
     * @return list<string>
     */
    private function downloadableFiles(): array
    {
        $files = [];
        foreach (self::ALL_FILES as $file) {
            self::$opened = [];
            $request = $this->getRequest([], [
                'id' => (string)self::REPORT_ID,
                'filename' => pathinfo($file, PATHINFO_FILENAME),
                'extension' => pathinfo($file, PATHINFO_EXTENSION),
            ]);
            $result = $this->dispatch($this->controllerClass(), 'report', $request);

            $opened = $this->openedFiles();
            if ($opened === []) {
                self::assertSame(404, $result->statusCode(), $file);
                continue;
            }

            self::assertSame([$file], $opened);
            self::assertSame(200, $result->statusCode(), $file);
            $files[] = $file;
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private function openedFiles(): array
    {
        return self::$opened;
    }

    /**
     * Attachments of the criteria that PaperController::viewAction() gives to the view for the logged user.
     *
     * @return list<string>
     */
    private function filesShownOnThePaperPage(): array
    {
        $paper = Episciences_PapersManager::get(self::DOCID, false, RVID);
        self::assertInstanceOf(Episciences_Paper::class, $paper);
        $paper->loadRatings();
        $reports = $paper->filterReportsByStatus($paper->getRatings(), Episciences_Rating_Report::STATUS_COMPLETED);

        $files = [];
        foreach ($paper->filterReportsByUserRole($reports, Episciences_Auth::getUser()) as $report) {
            foreach ($report->getCriteria() ?? [] as $criterion) {
                $files[] = (string)$criterion->getAttachment();
            }
        }

        return $files;
    }

    /**
     * FileController whose file delivery is recorded
     *
     * @return class-string<\FileController>
     */
    private function controllerClass(): string
    {
        $controller = new class (new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase()) extends \FileController {
            protected function resolveSafePath(string $baseDir, string $relativePath): string
            {
                return $relativePath;
            }

            protected function openFile(string $file, bool $forceDownload = false): void
            {
                FileControllerReportVisibilityTest::$opened[] = $file;
            }
        };

        return $controller::class;
    }
}
