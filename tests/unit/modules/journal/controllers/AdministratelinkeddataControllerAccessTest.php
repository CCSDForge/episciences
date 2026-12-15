<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratelinkeddataController;
use Ccsd_User_Models_UserMapper;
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
 * Access and input checks for AdministratelinkeddataController.
 */
final class AdministratelinkeddataControllerAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    protected const UID = 5101;
    private const OWNER_UID = 5102;
    private const EDITOR_UID = 5103;
    private const DOCID = 810;
    private const PAPERID = 810;
    private const DATASET_ID = 19;

    /** @var list<array{uid: int, role: string, status: string}> */
    private array $assignments = [];

    /** @var list<array{by: int, answer: string}> */
    private array $conflicts = [];

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratelinkeddataController');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assignments = [];
        $this->conflicts = [];
        self::seedMapperCache();
    }

    protected function tearDown(): void
    {
        self::clearMapperCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIdsProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'non numeric' => ['abc'];
        yield 'array' => [['77']];
    }

    #[DataProvider('invalidIdsProvider')]
    public function testAddLdMasksInvalidDocIdLikeOtherJournal(mixed $rawDocId): void
    {
        $this->givenJournal();
        $this->givenPaperAndDataset(rvid: RVID + 1);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $post = [
            'typeld' => 'software',
            'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
            'relationship' => 'isSupplementedBy',
        ];
        if ($rawDocId !== null) {
            $post['docId'] = $rawDocId;
        }

        $invalid = $this->dispatch(AdministratelinkeddataController::class, 'addld', $this->xhrPostRequest($post, true));
        $otherJournal = $this->dispatch(
            AdministratelinkeddataController::class,
            'addld',
            $this->xhrPostRequest(['docId' => (string)self::DOCID] + $post, true)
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
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function datasetMutationActionsWithInvalidIds(): iterable
    {
        foreach ([['removeld', 'id'], ['setnewinfold', 'ldId']] as [$action, $idField]) {
            foreach (['missing' => null, 'zero' => '0', 'negative' => '-3', 'non numeric' => 'abc', 'array' => ['9']] as $label => $rawId) {
                yield $action . ' ' . $label => [$action, $idField, $rawId];
            }
        }
    }

    #[DataProvider('datasetMutationActionsWithInvalidIds')]
    public function testDatasetActionsMaskInvalidUnknownAndOtherJournalDatasetIdentically(
        string $action,
        string $idField,
        mixed $rawId,
    ): void {
        $this->givenJournal();
        $this->givenPaperAndDataset(rvid: RVID + 1, datasetId: self::DATASET_ID);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $basePost = $action === 'setnewinfold'
            ? ['valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']
            : [];

        $invalidPost = $rawId === null ? $basePost : [$idField => $rawId] + $basePost;
        $invalid = $this->dispatch(AdministratelinkeddataController::class, $action, $this->xhrPostRequest($invalidPost, true));
        $unknown = $this->dispatch(
            AdministratelinkeddataController::class,
            $action,
            $this->xhrPostRequest([$idField => '99999'] + $basePost, true)
        );
        $otherJournal = $this->dispatch(
            AdministratelinkeddataController::class,
            $action,
            $this->xhrPostRequest([$idField => (string)self::DATASET_ID] + $basePost, true)
        );

        self::assertSame(404, $invalid->statusCode());
        self::assertSame(404, $unknown->statusCode());
        self::assertSame(404, $otherJournal->statusCode());
        self::assertSame($invalid->json(), $unknown->json());
        self::assertSame($unknown->json(), $otherJournal->json());
        self::assertSame(
            [
                ['not_found_masked', 'dataset_not_in_journal'],
                ['not_found_masked', 'dataset_not_in_journal'],
                ['not_found_masked', 'dataset_not_in_journal'],
            ],
            $this->loggedEvents()
        );
        $this->assertNothingWritten();
    }

    public function testArrayScalarInputsReturn400WithoutWarning(): void
    {
        $this->givenJournal();
        $this->givenPaperAndDataset();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY], self::UID);

        $addRes = $this->dispatch(
            AdministratelinkeddataController::class,
            'addld',
            $this->xhrPostRequest([
                'docId' => (string)self::DOCID,
                'typeld' => ['software'],
                'valueld' => ['x'],
                'relationship' => ['cites'],
            ], true)
        );
        self::assertSame(400, $addRes->statusCode());

        $updRes = $this->dispatch(
            AdministratelinkeddataController::class,
            'setnewinfold',
            $this->xhrPostRequest([
                'ldId' => (string)self::DATASET_ID,
                'typeld' => ['software'],
                'valueLd' => ['x'],
                'relationship' => ['cites'],
            ], true)
        );
        self::assertSame(400, $updRes->statusCode());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, int, string}>
     */
    public static function conflictActionCasesProvider(): iterable
    {
        $yes = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
        $later = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        $actions = [
            'addld' => ['docId' => (string)self::DOCID, 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy'],
            'removeld' => ['id' => (string)self::DATASET_ID],
            'setnewinfold' => ['ldId' => (string)self::DATASET_ID, 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites'],
        ];

        foreach ($actions as $action => $post) {
            yield $action . ' secretary yes' => [$action, $post, Episciences_Acl::ROLE_SECRETARY, self::UID, $yes];
            yield $action . ' secretary later' => [$action, $post, Episciences_Acl::ROLE_SECRETARY, self::UID, $later];
            yield $action . ' assigned editor yes' => [$action, $post, Episciences_Acl::ROLE_EDITOR, self::EDITOR_UID, $yes];
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('conflictActionCasesProvider')]
    public function testEditorialConflictDeniesLinkedDataModification(
        string $action,
        array $post,
        string $role,
        int $uid,
        string $answer,
    ): void {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignments[] = ['uid' => self::EDITOR_UID, 'role' => Episciences_User_Assignment::ROLE_EDITOR, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->conflicts[] = ['by' => $uid, 'answer' => $answer];
        $this->givenPaperAndDataset();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role], $uid);

        $result = $this->dispatch(AdministratelinkeddataController::class, $action, $this->xhrPostRequest($post, true));

        self::assertSame(403, $result->statusCode());
        self::assertSame([['http_forbidden', 'conflict_of_interest']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    #[DataProvider('closedProtectedStatusesProvider')]
    public function testDeletedOrRemovedPaperIsRefusedEvenForOwner(int $status): void
    {
        $this->givenJournal();
        $this->givenPaperAndDataset(status: $status);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        $result = $this->dispatch(
            AdministratelinkeddataController::class,
            'removeld',
            $this->xhrPostRequest(['id' => (string)self::DATASET_ID], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertSame([['http_forbidden', 'paper_deleted_or_removed']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function closedProtectedStatusesProvider(): iterable
    {
        yield 'deleted' => [Episciences_Paper::STATUS_DELETED];
        yield 'removed' => [Episciences_Paper::STATUS_REMOVED];
    }

    public function testOwnerCanModifyUnpublishedPaperWhenJournalCoiIsEnabled(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->givenPaperAndDataset(status: Episciences_Paper::STATUS_SUBMITTED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);

        // Reaches relationship validation and is rejected there
        $result = $this->dispatch(
            AdministratelinkeddataController::class,
            'addld',
            $this->xhrPostRequest([
                'docId' => (string)self::DOCID,
                'typeld' => 'software',
                'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
                'relationship' => 'unknownRelation',
            ], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        self::assertSame([false], $result->json());
        $this->assertNothingWritten();
    }

    public function testAssignedEditorWithoutConflictCanUpdateLinkedData(): void
    {
        $this->givenJournal([Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1']);
        $this->assignments[] = ['uid' => self::EDITOR_UID, 'role' => Episciences_User_Assignment::ROLE_EDITOR, 'status' => Episciences_User_Assignment::STATUS_ACTIVE];
        $this->conflicts[] = ['by' => self::EDITOR_UID, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']];
        $this->givenPaperAndDataset(status: Episciences_Paper::STATUS_BEING_REVIEWED);
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR], self::EDITOR_UID);

        $result = $this->dispatch(
            AdministratelinkeddataController::class,
            'setnewinfold',
            $this->xhrPostRequest([
                'ldId' => (string)self::DATASET_ID,
                'valueLd' => 'v',
                'typeld' => 'software',
                'relationship' => 'unknownRelation',
            ], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertSame([], $this->loggedEvents());
        self::assertSame([false], $result->json());
        $this->assertNothingWritten();
    }

    public function testAjaxGetLdFormEnforcesMethodAndRoleAndHandlesMalformedOptionsSafely(): void
    {
        $this->givenJournal();

        $nonXhr = $this->dispatch(AdministratelinkeddataController::class, 'ajaxgetldform', $this->postRequest());
        self::assertSame(404, $nonXhr->statusCode());

        $getReq = $this->getRequest();
        $getReq->setHeader('X-Requested-With', 'XMLHttpRequest');
        $nonPost = $this->dispatch(AdministratelinkeddataController::class, 'ajaxgetldform', $getReq);
        self::assertSame(405, $nonPost->statusCode());

        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::UID);
        $plainMember = $this->dispatch(AdministratelinkeddataController::class, 'ajaxgetldform', $this->xhrPostRequest());
        self::assertSame(403, $plainMember->statusCode());
        self::assertSame([['http_forbidden', 'linked_data_form_not_allowed']], $this->loggedEvents());

        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_AUTHOR], self::OWNER_UID);
        $malformed = $this->dispatch(
            AdministratelinkeddataController::class,
            'ajaxgetldform',
            $this->xhrPostRequest([
                'option' => 'not-an-array',
                'typeld' => ['dataset'],
                'placeholder' => ['example'],
            ])
        );
        self::assertSame(200, $malformed->statusCode());
        self::assertNotNull($malformed->view);
        self::assertSame('addld', $malformed->view->formId);
        self::assertSame('', $malformed->view->typeld);
    }

    private function givenPaperAndDataset(
        ?int $rvid = null,
        int $status = Episciences_Paper::STATUS_SUBMITTED,
        int $datasetId = self::DATASET_ID,
    ): void {
        $rvid ??= RVID;
        $paperRow = [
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

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_DATASETS, '/') . '`/', static function (string $sql) use ($datasetId): array {
            if (preg_match('/\bid\s*=\s*(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $datasetId) {
                return [];
            }

            return [[
                'id' => $datasetId,
                'doc_id' => self::DOCID,
                'code' => 'software',
                'value' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
                'name' => 'software',
                'id_paper_datasets_meta' => null,
            ]];
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_PAPERS, '/') . '`/', static function (string $sql) use ($paperRow): array {
            if (preg_match('/RVID\s*=\s*(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $paperRow['RVID']) {
                return [];
            }

            if (preg_match('/DOCID\s*=\s*(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $paperRow['DOCID']) {
                return [];
            }

            return [$paperRow];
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
