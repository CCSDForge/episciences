<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\AppRegistry;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Episciences_User_AssignmentsManager;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use SubmitController;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Statement_Exception;

/**
 * Document search and volume access code of the submission form: AJAX POST requests, answered in JSON.
 */
final class SubmitControllerAjaxInputTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 1234;
    private const int OWNER_UID = 1111;
    private const string NEW_VERSION_REFUSED = 'Ce document ne peut pas être enregistré comme nouvelle version de cet article.';

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'SubmitController');
    }

    protected function setUp(): void
    {
        // The assignments are cached for the process: drop those of the previous tests
        Episciences_User_AssignmentsManager::getCachePool()->clear();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ajaxActions(): iterable
    {
        yield 'document search' => ['getdoc'];
        yield 'access code' => ['accesscode'];
    }

    #[DataProvider('ajaxActions')]
    public function testActionAnswersAjaxPostRequestsOnly(string $action): void
    {
        $this->givenJournal();

        foreach ([$this->getRequest(['code' => 'abc']), $this->postRequest(['code' => 'abc'])] as $request) {
            $result = $this->dispatch(SubmitController::class, $action, $request);

            self::assertSame(405, $result->statusCode());
            self::assertSame(0, $result->json()['status'] ?? null);
            self::assertNull($result->redirectUrl());
        }
        self::assertSame([], $this->db->selects(), 'nothing is read');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidSearches(): iterable
    {
        yield 'no identifier' => [['repoId' => '1']];
        yield 'empty identifier' => [['repoId' => '1', 'docId' => '  ']];
        yield 'identifier list' => [['repoId' => '1', 'docId' => ['a', 'b']]];
        yield 'no repository' => [['docId' => '2101.00001']];
        yield 'repository list' => [['repoId' => ['1'], 'docId' => '2101.00001']];
        yield 'repository name' => [['repoId' => 'abc', 'docId' => '2101.00001']];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('invalidSearches')]
    public function testIncompleteSearchIsAnsweredWithAnError(array $post): void
    {
        $result = $this->dispatch(SubmitController::class, 'getdoc', $this->xhrPostRequest($post));

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertSame(0, $json['status'] ?? null);
        self::assertIsString($json['error'] ?? null);
        self::assertNotSame('', $json['error']);
    }

    public function testSearchWithoutRepositoryAsksToSelectOne(): void
    {
        $result = $this->dispatch(SubmitController::class, 'getdoc', $this->xhrPostRequest(['docId' => '2101.00001']));

        self::assertSame(0, $result->json()['status'] ?? null);
        self::assertSame('Veuillez sélectionner une archive.', $result->json()['error'] ?? null);
    }

    public function testSearchOfAnUnknownPreviousVersionIsAnsweredWithAnError(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);

        $this->assertNewVersionSearchIsRefused();
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testSearchOfAPreviousVersionOfAnotherJournalIsAnsweredWithTheSameError(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);
        $this->givenPaper(RVID + 1);

        $this->assertNewVersionSearchIsRefused();
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testSearchOfAPreviousVersionClosedToTheUserIsAnsweredWithTheSameError(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenConflictAnswer(null);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID);

        $this->assertNewVersionSearchIsRefused();
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'new_version_role_required']], $this->loggedEvents());
    }

    #[DataProvider('noPreviousVersion')]
    public function testSearchWithoutPreviousVersionIsNotRefused(mixed $raw): void
    {
        $params = $this->searchParams(['repoId' => '1', 'docId' => '2101.00001', 'latestObsoleteDocId' => $raw]);

        self::assertIsArray($params);
        self::assertNull($params['latestObsoleteDocId']);
        self::assertSame([], $this->loggedEvents());
    }

    public function testFailedEditorialStaffCheckIsLoggedAndClosesThePreviousVersion(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenConflictAnswer(null);
        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', static function (): array {
            throw new Zend_Db_Statement_Exception('Lost connection');
        });
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID);
        $handler = new TestHandler();
        $hadLogger = AppRegistry::isRegistered('appLogger');
        $previousLogger = $hadLogger ? AppRegistry::get('appLogger') : null;
        AppRegistry::set('appLogger', new Logger('test', [$handler]));

        try {
            $docId = $this->latestObsoleteDocId((string)self::DOCID);
        } finally {
            if ($hadLogger) {
                AppRegistry::set('appLogger', $previousLogger);
            } else {
                AppRegistry::getInstance()->offsetUnset('appLogger');
            }
        }

        self::assertNull($docId);
        self::assertTrue($handler->hasWarningThatContains('New version context: editorial staff check failed'));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'new_version_role_required']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noPreviousVersion(): iterable
    {
        yield 'not posted' => [null];
        yield 'empty' => [''];
    }

    #[DataProvider('noPreviousVersion')]
    public function testSearchWithoutPreviousVersionIsANewSubmission(mixed $raw): void
    {
        self::assertNull($this->latestObsoleteDocId($raw));
        self::assertSame([], $this->loggedEvents());
        self::assertSame([], $this->db->selects());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPreviousVersions(): iterable
    {
        yield 'list' => [[(string)self::DOCID]];
        yield 'name' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
    }

    #[DataProvider('invalidPreviousVersions')]
    public function testInvalidPreviousVersionIsIgnored(mixed $raw): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);

        self::assertNull($this->latestObsoleteDocId($raw));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertSame([], $this->db->selects(), 'nothing is read');
    }

    public function testUnknownPreviousVersionIsIgnored(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);

        self::assertNull($this->latestObsoleteDocId((string)self::DOCID));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        self::assertMatchesRegularExpression('/DOCID\W*\s*=\s*\'?' . self::DOCID . '\b.*RVID\W*\s*=\s*\'?' . RVID . '\b/', $this->db->selects()[0] ?? '');
    }

    public function testPreviousVersionOfAnotherJournalIsIgnored(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);
        $this->givenPaper(RVID + 1);

        self::assertNull($this->latestObsoleteDocId((string)self::DOCID));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testPreviousVersionOfTheJournalIsSearchedFor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::OWNER_UID);
        $this->givenPaper(RVID);

        self::assertSame(self::DOCID, $this->latestObsoleteDocId((string)self::DOCID));
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{list<string>, string|null, string|null}> roles, role assigned on the paper,
     *                                                                        answer to the conflict of interest
     */
    public static function newVersionAuthors(): iterable
    {
        $member = Episciences_Acl::ROLE_MEMBER;
        $no = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];

        yield 'secretary' => [[$member, Episciences_Acl::ROLE_SECRETARY], null, $no];
        yield 'co-author' => [[$member, Episciences_Acl::ROLE_AUTHOR], Episciences_Acl::ROLE_CO_AUTHOR, null];
        yield 'assigned guest editor' => [[$member, Episciences_Acl::ROLE_GUEST_EDITOR], Episciences_Acl::ROLE_EDITOR, $no];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('newVersionAuthors')]
    public function testPreviousVersionIsSearchedForByWhoeverMayRecordItsNewVersion(array $roles, ?string $assignedRole, ?string $answer): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenConflictAnswer($answer);
        if ($assignedRole !== null) {
            $this->givenAssignment($assignedRole);
        }
        $this->logInAs($roles);
        $this->givenPaper(RVID);

        self::assertSame(self::DOCID, $this->latestObsoleteDocId((string)self::DOCID));
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{list<string>, string|null}> roles, answer to the conflict of interest
     */
    public static function otherUsers(): iterable
    {
        $member = Episciences_Acl::ROLE_MEMBER;

        yield 'secretary in conflict of interest' => [[$member, Episciences_Acl::ROLE_SECRETARY], Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']];
        yield 'secretary who has not answered yet' => [[$member, Episciences_Acl::ROLE_SECRETARY], null];
        yield 'unassigned guest editor' => [[$member, Episciences_Acl::ROLE_GUEST_EDITOR], null];
        yield 'any other member' => [[$member], null];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('otherUsers')]
    public function testPreviousVersionIsIgnoredForOtherUsers(array $roles, ?string $answer): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenConflictAnswer($answer);
        $this->logInAs($roles);
        $this->givenPaper(RVID);

        self::assertNull($this->latestObsoleteDocId((string)self::DOCID));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'new_version_role_required']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidCodes(): iterable
    {
        yield 'not posted' => [null];
        yield 'list' => [['abcdefghijklm']];
        yield 'too short' => ['abc'];
    }

    #[DataProvider('invalidCodes')]
    public function testInvalidAccessCodeIsReported(mixed $code): void
    {
        $this->givenJournal();
        $post = $code === null ? [] : ['code' => $code];

        $result = $this->dispatch(SubmitController::class, 'accesscode', $this->xhrPostRequest($post));

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertSame(0, $json['status'] ?? null);
        self::assertSame('Code invalide', $json['error'] ?? null);
    }

    public function testUnknownAccessCodeOpensNoVolume(): void
    {
        $this->givenJournal();

        $result = $this->dispatch(SubmitController::class, 'accesscode', $this->xhrPostRequest(['code' => ' abcdefghijklm ']));

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertSame(0, $json['status'] ?? null);
        self::assertArrayNotHasKey('error', $json);
        self::assertArrayNotHasKey('vid', $json);
    }

    /**
     * The search of a new version is answered with an error, before the repository is called.
     */
    private function assertNewVersionSearchIsRefused(): void
    {
        $result = $this->dispatch(SubmitController::class, 'getdoc', $this->xhrPostRequest([
            'repoId' => '1',
            'docId' => '2101.00001',
            'latestObsoleteDocId' => (string)self::DOCID,
        ]));

        self::assertSame(200, $result->statusCode());
        self::assertSame(['status' => 0, 'error' => self::NEW_VERSION_REFUSED], $result->json());
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>|string
     */
    private function searchParams(array $post): array|string
    {
        $controller = new SubmitController(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase());

        return (new ReflectionMethod(SubmitController::class, 'searchParams'))->invoke($controller, $post);
    }

    private function latestObsoleteDocId(mixed $raw): ?int
    {
        $controller = new SubmitController(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase());

        return (new ReflectionMethod(SubmitController::class, 'latestObsoleteDocId'))->invoke($controller, $raw);
    }

    /**
     * The answer UID gave to the conflict of interest on the paper (none when $answer is null).
     */
    private function givenConflictAnswer(?string $answer): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', $answer === null ? [] : [[
            'cid' => 1,
            'paper_id' => self::DOCID,
            'by' => self::UID,
            'answer' => $answer,
            'message' => null,
            'date' => '2026-01-01 00:00:00',
            'SCREEN_NAME' => 'Staff',
        ]]);
    }

    /**
     * UID is assigned to the paper in $role (the queries on the other roles find nobody).
     */
    private function givenAssignment(string $role): void
    {
        $this->db
            ->respondTo(
                '/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/',
                // UID first: the editors are read by fetchAssoc(), keyed by the first column
                static fn(string $sql): array => str_contains($sql, "ROLEID = '" . $role . "'") ? [[
                    'UID' => self::UID,
                    'ID' => 1,
                    'RVID' => RVID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => 'paper',
                    'TMP_USER' => 0,
                    'ROLEID' => $role,
                    'STATUS' => 'active',
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ]] : []
            )
            ->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', [[
                'UID' => self::UID,
                'uuid' => '00000000-0000-4000-8000-000000004242',
                'LANGUEID' => 'en',
                'SCREEN_NAME' => 'Staff',
            ]]);
    }

    private function givenPaper(int $rvid): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION,
            'VERSION' => 1,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }
}
