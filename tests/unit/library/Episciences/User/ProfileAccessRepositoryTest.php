<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\ProfileAccessRepository;
use Episciences_Acl;
use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;

final class ProfileAccessRepositoryTest extends TestCase
{
    private const string UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    private RecordingDbAdapter $db;
    private ProfileAccessRepository $repository;

    protected function setUp(): void
    {
        $this->db = new RecordingDbAdapter();
        $this->repository = new ProfileAccessRepository($this->db);
    }

    public function testMalformedUuidIsRefusedWithoutQuery(): void
    {
        self::assertNull($this->repository->findUidByUuid('1804044'));
        self::assertNull($this->repository->findUidByUuid(['x']));
        self::assertNull($this->repository->findUidByUuid(null));
        self::assertSame([], $this->db->queries());
    }

    public function testUuidIsResolvedFromTheUserTableOnly(): void
    {
        $this->db->respondTo('/FROM `USER`/', [['UID' => '42']]);

        self::assertSame(42, $this->repository->findUidByUuid(strtoupper(self::UUID)));

        $sql = $this->db->selects()[0];
        // An account linked by a paper or an assignment only has no USER_ROLES row
        self::assertStringNotContainsString('USER_ROLES', $sql);
        self::assertStringContainsString("uuid = '" . self::UUID . "'", $sql);
    }

    public function testUnknownUuidResolvesToNull(): void
    {
        self::assertNull($this->repository->findUidByUuid(self::UUID));
    }

    public function testPublicProfileLooksForThePublicRolesInTheJournal(): void
    {
        $this->db->respondTo('/USER_ROLES/', [['FOUND' => '1']]);

        self::assertTrue($this->repository->isPublicProfile(42, 8));

        $sql = $this->db->selects()[0];
        self::assertStringContainsString("RVID = 8", $sql);
        self::assertStringContainsString("'" . Episciences_Acl::ROLE_CHIEF_EDITOR . "'", $sql);
        self::assertStringContainsString("'" . Episciences_Acl::ROLE_WEBMASTER . "'", $sql);
        self::assertStringNotContainsString("'" . Episciences_Acl::ROLE_MEMBER . "'", $sql);
    }

    public function testNoRowMeansNoPublicProfile(): void
    {
        self::assertFalse($this->repository->isPublicProfile(42, 8));
        self::assertFalse($this->repository->hasJournalRole(42, 8));
    }

    public function testParticipantCombinesRolesAssignmentsAndPapersInOneQuery(): void
    {
        $this->db->respondTo('/PARTICIPANT/', [['PARTICIPANT' => '1']]);

        self::assertTrue($this->repository->isJournalParticipant(42, 8));

        $queries = $this->db->queries();
        self::assertCount(1, $queries);
        self::assertStringContainsString('`USER_ROLES`', $queries[0]['sql']);
        self::assertStringContainsString('`USER_ASSIGNMENT`', $queries[0]['sql']);
        self::assertStringContainsString('TMP_USER = 0', $queries[0]['sql']);
        self::assertStringContainsString('`PAPERS`', $queries[0]['sql']);
        // "member" (any account after its first login) does not make a participant
        self::assertSame([42, 8, Episciences_Acl::ROLE_MEMBER, 42, 8, 42, 8], $queries[0]['bind']);
    }

    public function testNotAParticipant(): void
    {
        $this->db->respondTo('/PARTICIPANT/', [['PARTICIPANT' => '0']]);

        self::assertFalse($this->repository->isJournalParticipant(42, 8));
    }
}
