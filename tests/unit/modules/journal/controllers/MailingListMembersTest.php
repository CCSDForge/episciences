<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratemailinglistController;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

final class MailingListMembersTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const LIST_ID = 5;
    private const OTHER_RVID = RVID + 1;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratemailinglistController');
    }

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_CHIEF_EDITOR]);
    }

    /**
     * @param list<int> $journalUids
     */
    private function givenList(int $rvid, array $journalUids = [], string $name = 'staff@example.org'): void
    {
        $this->db
            ->respondTo('/FROM `?mailing_lists`? ml/', static fn(string $sql, array $bind): array => $bind === [self::LIST_ID]
                ? [[
                    'id' => self::LIST_ID, 'rvid' => $rvid, 'name' => $name, 'type' => 'mailing_list_type_open', 'status' => 1,
                    'users_json' => null, 'roles_json' => null,
                ]]
                : [])
            // role counts of the management page (grouped query)
            ->respondTo('/SELECT `USER_ROLES`\.`ROLEID`.*FROM `USER_ROLES`.*GROUP BY/s', static fn(): array => $journalUids === []
                ? []
                : [['ROLEID' => Episciences_Acl::ROLE_EDITOR, 'user_count' => count($journalUids)]])
            ->respondTo('/FROM `USER_ROLES`/', static fn(string $sql, array $bind): array => preg_match('/\bRVID = ' . RVID . '\b/', $sql . ' ' . implode(' ', $bind)) === 1
                ? array_map(static fn(int $uid): array => ['UID' => $uid], $journalUids)
                : []);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function postManage(array $post, mixed $id = self::LIST_ID): DispatchResult
    {
        $post += $this->formToken('mailing_list_manage_' . (int)$id);

        return $this->dispatch(AdministratemailinglistController::class, 'manage', $this->postRequest($post, false, ['id' => $id]));
    }

    /**
     * @return list<mixed> uids stored by the last save of the list
     */
    private function storedUids(): array
    {
        foreach ($this->db->queries() as $query) {
            if (str_contains($query['sql'], 'INSERT INTO mailing_list_users')) {
                return array_values(array_filter($query['bind'], static fn($v, $k): bool => $k % 2 === 1, ARRAY_FILTER_USE_BOTH));
            }
        }

        return [];
    }

    private function assertMaskedAndNothingWritten(DispatchResult $result): void
    {
        self::assertNotNull($result->redirectUrl());
        self::assertStringContainsString('administratemailinglist', (string)$result->redirectUrl());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->storedUids());
        self::assertSame(
            [[AccessLog::NOT_FOUND_MASKED, 'mailing_list_not_in_journal']],
            $this->loggedEvents()
        );
    }

    public function testMembersAreLimitedToThePeopleOfTheJournalWithoutDuplicates(): void
    {
        $this->givenList(RVID, [12, 13, 14, 0, -3]);

        $this->postManage(['uids' => ['12', '99', '13', '12', '0', '-3', 'abc', '']]);

        self::assertSame([12, 13], $this->storedUids());
        self::assertSame([], $this->loggedEvents());
    }

    public function testListWithoutAnyJournalMemberStoresNoMember(): void
    {
        $this->givenList(RVID, [12]);

        $this->postManage(['uids' => ['0', '-1', '77']]);

        self::assertSame([], $this->storedUids());
    }

    public function testListOfAnotherJournalIsTreatedAsUnknown(): void
    {
        $this->givenList(self::OTHER_RVID, [12]);

        $this->assertMaskedAndNothingWritten($this->postManage(['uids' => ['12']]));
    }

    public function testUnknownListIsTreatedAsUnknown(): void
    {
        $this->db->respondTo('/FROM `?mailing_lists`? ml/', []);

        $this->assertMaskedAndNothingWritten($this->postManage(['uids' => ['12']]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIds(): iterable
    {
        yield 'not a positive integer' => ['0'];
        yield 'negative integer' => ['-5'];
        yield 'non-numeric text' => ['5abc'];
        yield 'empty value' => [''];
        yield 'array value' => [['5']];
    }

    /**
     * @dataProvider invalidIds
     */
    public function testInvalidListIdIsTreatedAsUnknownWithoutLoadingAList(mixed $id): void
    {
        $this->givenList(RVID, [12]);
        $request = $this->getRequest([], ['id' => $id]);

        $result = $this->dispatch(AdministratemailinglistController::class, 'manage', $request);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], $this->db->selects());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'mailing_list_not_in_journal']], $this->loggedEvents());
    }

    public function testListOfTheJournalIsDisplayed(): void
    {
        $this->givenList(RVID, [12]);

        $result = $this->dispatch(AdministratemailinglistController::class, 'manage', $this->getRequest([], ['id' => (string)self::LIST_ID]));

        self::assertNull($result->redirectUrl());
        self::assertSame([], $this->loggedEvents());
    }

    private function postDelete(mixed $id): DispatchResult
    {
        return $this->dispatch(
            AdministratemailinglistController::class,
            'delete',
            $this->postRequest(['id' => $id] + $this->formToken('mailing_list_delete'))
        );
    }

    public function testListOfTheJournalIsDeleted(): void
    {
        $this->givenList(RVID);

        $this->postDelete((string)self::LIST_ID);

        self::assertNotSame([], $this->db->deletes());
        self::assertSame([], $this->loggedEvents());
    }

    public function testListOfAnotherJournalIsNotDeleted(): void
    {
        $this->givenList(self::OTHER_RVID);

        $result = $this->postDelete((string)self::LIST_ID);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], $this->db->deletes());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'mailing_list_not_in_journal']], $this->loggedEvents());
    }

    /**
     * @dataProvider invalidIds
     */
    public function testInvalidListIdIsNotDeleted(mixed $id): void
    {
        $this->givenList(RVID);

        $this->postDelete($id);

        self::assertSame([], $this->db->deletes());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'mailing_list_not_in_journal']], $this->loggedEvents());
    }
}
