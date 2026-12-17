<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministrategraphabstractController;
use Ccsd_User_Models_UserMapper;
use Episciences\Paper\GraphicalAbstract\GraphicalAbstractRepository;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Episciences_User_Assignment;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;

/**
 * Access and input checks for AdministrategraphabstractController.
 */
final class AdministrategraphabstractControllerAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    protected const UID = 4101;
    private const OWNER_UID = 4102;
    private const EDITOR_UID = 4103;
    private const DOCID = 710;
    private const PAPERID = 710;

    /** @var list<array{uid: int, role: string, status: string}> */
    private array $assignments = [];

    /** @var list<array{by: int, answer: string}> */
    private array $conflicts = [];

    private int $latestDocId = self::DOCID;

    /** @var array<string, string>|null */
    private ?array $graphicalAbstractRow = null;

    /** @var array<string, mixed> */
    private array $previousServer = [];

    /** @var array<mixed> */
    private array $previousFiles = [];

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministrategraphabstractController');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousServer = $_SERVER;
        $this->previousFiles = $_FILES;
        $this->assignments = [];
        $this->conflicts = [];
        $this->latestDocId = self::DOCID;
        $this->graphicalAbstractRow = null;
        self::seedMapperCache();
    }

    protected function tearDown(): void
    {
        self::clearMapperCache();
        $_SERVER = $this->previousServer;
        $_FILES = $this->previousFiles;
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actionsProvider(): iterable
    {
        yield 'addgraphabs' => ['addgraphabs'];
        yield 'deletegraphabs' => ['deletegraphabs'];
    }

    #[DataProvider('actionsProvider')]
    public function testGuardRequiresXhrPostSessionAndValidToken(string $action): void
    {
        $this->givenJournal();
        $this->givenPaper();

        $nonXhr = $this->dispatch(
            AdministrategraphabstractController::class,
            $action,
            $this->postRequest(['docId' => (string)self::DOCID], true)
        );
        self::assertSame(404, $nonXhr->statusCode());

        $getReq = $this->getRequest(['docId' => (string)self::DOCID]);
        $getReq->setHeader('X-Requested-With', 'XMLHttpRequest');
        $nonPost = $this->dispatch(AdministrategraphabstractController::class, $action, $getReq);
        self::assertSame(405, $nonPost->statusCode());

        $anon = $this->dispatch(
            AdministrategraphabstractController::class,
            $action,
            $this->xhrPostRequest(['docId' => (string)self::DOCID], true)
        );
        self::assertSame(403, $anon->statusCode());
        self::assertSame([['http_forbidden', 'not_logged_in']], $this->loggedEvents());

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $missingCsrf = $this->dispatch(
            AdministrategraphabstractController::class,
            $action,
            $this->xhrPostRequest(['docId' => (string)self::DOCID], false)
        );
        self::assertSame(403, $missingCsrf->statusCode());

        $badCsrfReq = $this->xhrPostRequest(['docId' => (string)self::DOCID], false);
        $badCsrfReq->setHeader('X-CSRF-Token', 'bad-token');
        $badCsrf = $this->dispatch(AdministrategraphabstractController::class, $action, $badCsrfReq);
        self::assertSame(403, $badCsrf->statusCode());
        self::assertSame([], $this->db->queries());
    }

    #[DataProvider('actionsProvider')]
    public function testPostMaxSizeOverflowReturns413BeforeCsrfCheck(string $action): void
    {
        $this->givenJournal();
        $_POST = [];
        $_FILES = [];
        $_SERVER['CONTENT_LENGTH'] = '99999999';

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            $action,
            $this->xhrPostRequest([], false)
        );

        self::assertSame(413, $result->statusCode());
        self::assertSame('error', $result->json()['status'] ?? null);
        self::assertSame([], $this->db->queries());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidDocIdProvider(): iterable
    {
        foreach (['addgraphabs', 'deletegraphabs'] as $action) {
            yield $action . ' missing' => [$action, null];
            yield $action . ' zero' => [$action, '0'];
            yield $action . ' negative' => [$action, '-4'];
            yield $action . ' string' => [$action, 'abc'];
            yield $action . ' array' => [$action, [(string)self::DOCID]];
        }
    }

    #[DataProvider('invalidDocIdProvider')]
    public function testInvalidAndOtherJournalDocIdReturnIdentical404(string $action, mixed $rawDocId): void
    {
        $this->givenJournal();
        $this->givenPaper(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $post = $rawDocId === null ? [] : ['docId' => $rawDocId];
        $invalid = $this->dispatch(AdministrategraphabstractController::class, $action, $this->xhrPostRequest($post, true));

        $otherJournal = $this->dispatch(
            AdministrategraphabstractController::class,
            $action,
            $this->xhrPostRequest(['docId' => (string)self::DOCID], true)
        );

        self::assertSame(404, $invalid->statusCode());
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame($invalid->json(), $otherJournal->json());
        self::assertSame(
            [
                ['not_found_masked', 'paper_not_in_journal'],
                ['not_found_masked', 'paper_not_in_journal'],
            ],
            $this->loggedEvents()
        );
        $this->assertPaperQueriesScopedToCurrentJournal();
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function closedStatusesProvider(): iterable
    {
        yield 'deleted' => [Episciences_Paper::STATUS_DELETED];
        yield 'removed' => [Episciences_Paper::STATUS_REMOVED];
        yield 'refused' => [Episciences_Paper::STATUS_REFUSED];
        yield 'abandoned' => [Episciences_Paper::STATUS_ABANDONED];
        yield 'obsolete' => [Episciences_Paper::STATUS_OBSOLETE];
    }

    #[DataProvider('closedStatusesProvider')]
    public function testClosedStatusIsRefusedForSecretary(int $status): void
    {
        $this->givenJournal();
        $this->givenPaper(status: $status);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            'addgraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertSame([['http_forbidden', 'graphical_abstract_not_allowed']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testNonLatestVersionIsRefused(): void
    {
        $this->givenJournal();
        $this->latestDocId = self::DOCID + 1;
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => 'graphical_abstract.png'], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertSame([['http_forbidden', 'graphical_abstract_not_allowed']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, int, int, string}>
     */
    public static function conflictRolesProvider(): iterable
    {
        $yes = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
        $later = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        yield 'secretary with yes conflict' => [Episciences_Acl::ROLE_SECRETARY, self::UID, Episciences_Paper::STATUS_SUBMITTED, $yes];
        yield 'secretary with later conflict' => [Episciences_Acl::ROLE_SECRETARY, self::UID, Episciences_Paper::STATUS_SUBMITTED, $later];
        yield 'assigned editor with yes conflict' => [Episciences_Acl::ROLE_EDITOR, self::EDITOR_UID, Episciences_Paper::STATUS_BEING_REVIEWED, $yes];
        yield 'chief editor with yes conflict on published' => [Episciences_Acl::ROLE_CHIEF_EDITOR, self::UID, Episciences_Paper::STATUS_PUBLISHED, $yes];
    }

    #[DataProvider('conflictRolesProvider')]
    public function testEditorialConflictDeniesModification(string $role, int $uid, int $status, string $answer): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignments[] = ['uid' => self::EDITOR_UID, 'role' => Episciences_User_Assignment::ROLE_EDITOR, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->conflicts[] = ['by' => $uid, 'answer' => $answer];
        $this->givenPaper(status: $status);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role], $uid);

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => 'graphical_abstract.png'], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertSame([['http_forbidden', 'graphical_abstract_not_allowed']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testOwnerCanReachValidationWhenCoiIsEnabledOnInProgressPaper(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            'addgraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID], true)
        );

        // Guard accepted the owner; validator rejected missing file and alt text
        self::assertSame(400, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testDeleteHandlesArrayFileSafelyAndUpdatesOnValidRequest(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->conflicts[] = ['by' => self::UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']];
        $this->graphicalAbstractRow = [
            'file' => 'graphical_abstract.png',
            'alt' => 'Diagram',
            'license' => 'CC BY 4.0',
        ];
        $this->givenPaper(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $arrayFile = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => ['graphical_abstract.png']], true)
        );
        self::assertSame(404, $arrayFile->statusCode());

        $wrongFile = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => '../other.png'], true)
        );
        self::assertSame(404, $wrongFile->statusCode());
        $this->assertNothingWritten();

        $valid = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => 'graphical_abstract.png'], true)
        );
        self::assertSame(200, $valid->statusCode());
        self::assertSame(['status' => 'success', 'messages' => []], $valid->json());
        $updateQueries = array_filter(
            $this->db->queries(),
            static fn(array $q): bool => str_starts_with($q['sql'], 'UPDATE ')
        );
        self::assertCount(1, $updateQueries);
    }

    public function testAssignedEditorWithoutConflictCanDeleteGraphicalAbstract(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignments[] = ['uid' => self::EDITOR_UID, 'role' => Episciences_User_Assignment::ROLE_EDITOR, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->conflicts[] = ['by' => self::EDITOR_UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']];
        $this->graphicalAbstractRow = [
            'file' => 'graphical_abstract.png',
            'alt' => 'Diagram',
            'license' => 'CC BY 4.0',
        ];
        $this->givenPaper(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);

        $result = $this->dispatch(
            AdministrategraphabstractController::class,
            'deletegraphabs',
            $this->xhrPostRequest(['docId' => (string)self::DOCID, 'file' => 'graphical_abstract.png'], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame(['status' => 'success', 'messages' => []], $result->json());
    }

    private function givenPaper(?int $rvid = null, int $status = Episciences_Paper::STATUS_SUBMITTED): void
    {
        $rvid ??= RVID;
        $row = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => 'hal-00000001',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => $status === Episciences_Paper::STATUS_PUBLISHED ? '2026-01-02 00:00:00' : null,
            'RECORD' => '<record></record>',
        ];

        $this->db->respondTo('/SELECT JSON_UNQUOTE\(JSON_EXTRACT\(`DOCUMENT`/', function (): array {
            return $this->graphicalAbstractRow !== null ? [$this->graphicalAbstractRow] : [];
        });

        $this->db->respondTo('/^SELECT `PAPERS`\.`DOCID` FROM `PAPERS`/i', function (): array {
            return [['DOCID' => $this->latestDocId]];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPERS, '/') . '`/', static function (string $sql) use ($row): array {
            if (preg_match('/RVID\s*=\s*(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $row['RVID']) {
                return [];
            }

            if (preg_match('/DOCID\s*=\s*(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $row['DOCID']) {
                return [];
            }

            return [$row];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_CONFLICTS, '/') . '`/', function (): array {
            $rows = [];
            foreach ($this->conflicts as $index => $conflict) {
                $rows[] = [
                    'cid' => $index + 1,
                    'paper_id' => self::PAPERID,
                    'by' => $conflict['by'],
                    'answer' => $conflict['answer'],
                    'message' => null,
                    'date' => '2026-01-01 00:00:00',
                    'SCREEN_NAME' => 'Staff',
                ];
            }

            return $rows;
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            $rows = [];
            foreach ($this->assignments as $index => $entry) {
                if (str_contains($sql, 'ROLEID') && !str_contains($sql, $entry['role'])) {
                    continue;
                }
                $rows[] = [
                    'UID' => $entry['uid'],
                    'ID' => $index + 1,
                    'RVID' => RVID,
                    'ITEMID' => self::DOCID,
                    'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
                    'ROLEID' => $entry['role'],
                    'STATUS' => $entry['status'],
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                ];
            }

            return $rows;
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', static fn(string $sql): array => preg_match('/\bUID = (\d+)/', $sql, $match) === 1 ? [[
            'UID' => (int)$match[1],
            'uuid' => '00000000-0000-4000-8000-' . str_pad($match[1], 12, '0', STR_PAD_LEFT),
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'User ' . $match[1],
            'EMAIL' => 'user' . $match[1] . '@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
        ]] : []);
    }

    private static function seedMapperCache(): void
    {
        $accounts = [];
        foreach ([self::UID, self::OWNER_UID, self::EDITOR_UID] as $uid) {
            $accounts[$uid] = [
                'UID' => $uid,
                'USERNAME' => 'user_' . $uid,
                'EMAIL' => 'user' . $uid . '@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ];
        }
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    private static function clearMapperCache(): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, []);
    }

    private function assertPaperQueriesScopedToCurrentJournal(): void
    {
        $paperQueries = array_filter(
            $this->db->selects(),
            static fn(string $sql): bool => str_contains($sql, 'FROM `' . T_PAPERS . '`')
        );
        self::assertNotEmpty($paperQueries);
        foreach ($paperQueries as $sql) {
            self::assertMatchesRegularExpression('/`?RVID`?\s*=\s*' . RVID . '\b/', $sql);
        }
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        $writeQueries = array_filter(
            $this->db->queries(),
            static fn(array $q): bool => (bool)preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', $q['sql'])
        );
        self::assertSame([], array_values($writeQueries));
    }
}
