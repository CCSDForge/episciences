<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\ProfileAccessFacts;
use Episciences\User\ProfileAccessPolicy;
use Episciences\User\ProfileViewer;
use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileAccessPolicyTest extends TestCase
{
    private const int RVID = 8;
    private const int OTHER_RVID = 9;

    private const int VIEWER = 10;
    private const int EDITOR = 20;
    private const int AUTHOR = 30;
    private const int MEMBER_ONLY = 40;
    private const int STRANGER = 50;

    private InMemoryProfileFacts $facts;
    private ProfileAccessPolicy $policy;

    protected function setUp(): void
    {
        $this->facts = new InMemoryProfileFacts();
        $this->facts->public[self::RVID] = [self::EDITOR];
        $this->facts->participants[self::RVID] = [self::EDITOR, self::AUTHOR];
        $this->facts->withRole[self::RVID] = [self::EDITOR, self::AUTHOR, self::MEMBER_ONLY];
        $this->policy = new ProfileAccessPolicy($this->facts);
    }

    public function testOwnProfileIsAlwaysVisibleEvenOnThePortal(): void
    {
        $self = new ProfileViewer(self::MEMBER_ONLY);

        self::assertTrue($this->policy->canView($self, self::MEMBER_ONLY, self::RVID));
        self::assertTrue($this->policy->canView($self, self::MEMBER_ONLY, 0));
    }

    public function testRootSeesAnyAccountEvenOnThePortal(): void
    {
        $root = new ProfileViewer(self::VIEWER, isRoot: true);

        self::assertTrue($this->policy->canView($root, self::STRANGER, self::RVID));
        self::assertTrue($this->policy->canView($root, self::STRANGER, 0));
    }

    public function testNobodyElseSeesAThirdPartyOnThePortal(): void
    {
        $manager = new ProfileViewer(self::VIEWER, canListUsers: true);
        $this->facts->public[0] = [self::EDITOR];

        self::assertFalse($this->policy->canView($manager, self::EDITOR, 0));
        self::assertFalse($this->policy->canView(ProfileViewer::anonymous(), self::EDITOR, 0));
    }

    public function testAnonymousVisitorSeesOnlyPublicProfiles(): void
    {
        $anonymous = ProfileViewer::anonymous();

        self::assertTrue($this->policy->canView($anonymous, self::EDITOR, self::RVID));
        self::assertFalse($this->policy->canView($anonymous, self::AUTHOR, self::RVID));
        self::assertFalse($this->policy->canView($anonymous, self::STRANGER, self::RVID));
    }

    public function testPublicProfileIsScopedToTheCurrentJournal(): void
    {
        self::assertFalse($this->policy->canView(ProfileViewer::anonymous(), self::EDITOR, self::OTHER_RVID));
    }

    public function testPlainMemberSeesOnlyPublicProfiles(): void
    {
        $member = new ProfileViewer(self::MEMBER_ONLY);

        self::assertTrue($this->policy->canView($member, self::EDITOR, self::RVID));
        self::assertFalse($this->policy->canView($member, self::AUTHOR, self::RVID));
    }

    public function testParticipantSeesOtherParticipantsOnly(): void
    {
        $this->facts->participants[self::RVID][] = self::VIEWER;
        $participant = new ProfileViewer(self::VIEWER);

        self::assertTrue($this->policy->canView($participant, self::AUTHOR, self::RVID));
        self::assertFalse($this->policy->canView($participant, self::MEMBER_ONLY, self::RVID));
        self::assertFalse($this->policy->canView($participant, self::STRANGER, self::RVID));
    }

    public function testParticipantOfAnotherJournalIsNotAParticipantHere(): void
    {
        $this->facts->participants[self::OTHER_RVID] = [self::VIEWER];

        self::assertFalse($this->policy->canView(new ProfileViewer(self::VIEWER), self::AUTHOR, self::RVID));
    }

    public function testUserDirectoryViewerAlsoSeesPlainMembersOfTheJournal(): void
    {
        $manager = new ProfileViewer(self::VIEWER, canListUsers: true);

        self::assertTrue($this->policy->canView($manager, self::MEMBER_ONLY, self::RVID));
        self::assertFalse($this->policy->canView($manager, self::STRANGER, self::RVID));
    }

    public function testInvalidTargetIsRefused(): void
    {
        $root = new ProfileViewer(self::VIEWER, isRoot: true);

        self::assertFalse($this->policy->canView($root, 0, self::RVID));
        self::assertFalse($this->policy->canView(ProfileViewer::anonymous(), 0, self::RVID));
    }

    public function testDecisionIsReadOnceFromTheFacts(): void
    {
        $anonymous = ProfileViewer::anonymous();

        $this->policy->canView($anonymous, self::EDITOR, self::RVID);
        $this->policy->canView($anonymous, self::EDITOR, self::RVID);

        self::assertSame(1, $this->facts->calls);
    }

    public function testPublicRolesAreTheRolesShownOnPublicPages(): void
    {
        self::assertEqualsCanonicalizing(
            [
                Episciences_Acl::ROLE_CHIEF_EDITOR,
                Episciences_Acl::ROLE_EDITOR,
                Episciences_Acl::ROLE_GUEST_EDITOR,
                Episciences_Acl::ROLE_SECRETARY,
                Episciences_Acl::ROLE_WEBMASTER,
            ],
            ProfileAccessPolicy::PUBLIC_ROLES
        );
    }

    #[DataProvider('uuids')]
    public function testIsWellFormedUuid(mixed $uuid, bool $expected): void
    {
        self::assertSame($expected, ProfileAccessPolicy::isWellFormedUuid($uuid));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function uuids(): iterable
    {
        yield 'lowercase' => ['0f8fad5b-d9cb-469f-a165-70867728950e', true];
        yield 'uppercase' => ['0F8FAD5B-D9CB-469F-A165-70867728950E', true];
        yield 'sequential uid' => ['1804044', false];
        yield 'integer' => [1804044, false];
        yield 'array' => [['0f8fad5b-d9cb-469f-a165-70867728950e'], false];
        yield 'null' => [null, false];
        yield 'trailing newline' => ["0f8fad5b-d9cb-469f-a165-70867728950e\n", false];
        yield 'sql' => ["' OR 1=1 -- ", false];
    }

    public function testViewerFromRoles(): void
    {
        $editor = ProfileViewer::fromRoles(self::VIEWER, [Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_EDITOR]);
        $guestEditor = ProfileViewer::fromRoles(self::VIEWER, [Episciences_Acl::ROLE_GUEST_EDITOR]);
        $root = ProfileViewer::fromRoles(self::VIEWER, [Episciences_Acl::ROLE_ROOT]);

        self::assertTrue($editor->canListUsers);
        self::assertFalse($editor->isRoot);
        self::assertFalse($guestEditor->canListUsers);
        self::assertTrue($root->isRoot);
        self::assertEquals(ProfileViewer::anonymous(), ProfileViewer::fromRoles(0, [Episciences_Acl::ROLE_ROOT]));
    }
}

/**
 * Facts programmed by the test: uid lists per journal
 */
final class InMemoryProfileFacts implements ProfileAccessFacts
{
    /** @var array<int, list<int>> */
    public array $public = [];
    /** @var array<int, list<int>> */
    public array $participants = [];
    /** @var array<int, list<int>> */
    public array $withRole = [];
    public int $calls = 0;

    public function isPublicProfile(int $uid, int $rvid): bool
    {
        $this->calls++;
        return in_array($uid, $this->public[$rvid] ?? [], true);
    }

    public function isJournalParticipant(int $uid, int $rvid): bool
    {
        $this->calls++;
        return in_array($uid, $this->participants[$rvid] ?? [], true);
    }

    public function hasJournalRole(int $uid, int $rvid): bool
    {
        $this->calls++;
        return in_array($uid, $this->withRole[$rvid] ?? [], true);
    }
}
