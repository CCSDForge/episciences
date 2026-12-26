<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Review;

use Episciences\Paper\Review\EmptyCandidateListReason;
use Episciences\Paper\Review\ReviewerCandidateSearch;
use Episciences_Paper;
use PHPUnit\Framework\TestCase;

final class ReviewerCandidateSearchTest extends TestCase
{
    private const int OWNER = 1;

    /** @var list<string> */
    private array $lookups = [];

    /** @var list<list<int>> uids passed to the eligibility check */
    private array $checkedUids = [];

    private int $invitationReads = 0;

    /**
     * @param list<array<string, mixed>> $accounts
     * @param list<int> $ineligible
     * @param list<int> $invited
     * @param list<string> $ignoredEmails
     * @param list<int> $uidsOfAddress every account with the searched address, activated or not
     */
    private function search(array $accounts, array $ineligible = [], array $invited = [], array $ignoredEmails = [], array $uidsOfAddress = []): ReviewerCandidateSearch
    {
        return new ReviewerCandidateSearch(
            function (string $email) use ($accounts): array {
                $this->lookups[] = 'email:' . $email;
                return $accounts;
            },
            function (string $lastname) use ($accounts): array {
                $this->lookups[] = 'lastname:' . $lastname;
                return $accounts;
            },
            function (Episciences_Paper $paper, array $uids, bool $conflictsEnabled) use ($ineligible): array {
                $this->checkedUids[] = $uids;
                return $ineligible;
            },
            function () use ($invited): array {
                $this->invitationReads++;
                return $invited;
            },
            $ignoredEmails,
            static fn(): array => $uidsOfAddress
        );
    }

    private function paper(): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getUid')->willReturn(self::OWNER);

        return $paper;
    }

    /**
     * @return array<string, mixed>
     */
    private static function account(mixed $uid, string $email): array
    {
        return ['UID' => $uid, 'USERNAME' => 'user' . (string)$uid, 'EMAIL' => $email, 'LASTNAME' => 'Lovelace'];
    }

    public function testSearchesByEmailAddressOrByLastName(): void
    {
        $search = $this->search([]);

        $search->byEmail($this->paper(), 'ada@example.org', false);
        $search->byLastname($this->paper(), 'Lovelace', false);

        self::assertSame(['email:ada@example.org', 'lastname:Lovelace'], $this->lookups);
    }

    public function testKeepsTheRowsOfTheOfferedAccountsOnly(): void
    {
        $search = $this->search(
            [
                self::account(self::OWNER, 'owner@example.org'),
                self::account('7', 'ineligible@example.org'),
                self::account(8, 'invited@example.org'),
                self::account(9, 'ignored@example.org'),
                self::account(10, 'eligible@example.org'),
            ],
            [7],
            [8],
            ['ignored@example.org']
        );

        $result = $search->byLastname($this->paper(), 'Lovelace', false);

        self::assertTrue($result->selection->found);
        self::assertSame([10], array_keys($result->accounts));
        self::assertSame('eligible@example.org', $result->accounts[10]['EMAIL']);
        self::assertSame([[self::OWNER, 7, 8, 9, 10]], $this->checkedUids);
    }

    public function testSkipsTheRowsWithoutAValidAccountId(): void
    {
        $search = $this->search([self::account(0, 'zero@example.org'), self::account('abc', 'text@example.org'), ['EMAIL' => 'none@example.org']]);

        $result = $search->byEmail($this->paper(), 'zero@example.org', false);

        self::assertFalse($result->selection->found);
        self::assertSame([], $result->accounts);
        self::assertSame(EmptyCandidateListReason::None, $result->selection->emptyReason);
        self::assertSame([], $this->checkedUids, 'no eligibility check without account');
        self::assertSame(0, $this->invitationReads);
    }

    public function testReportsTheAddressOfAnIneligibleAccountNotActivatedYet(): void
    {
        $result = $this->search([], [7], [], [], [7])->byEmail($this->paper(), 'ada@example.org', false);

        self::assertTrue($result->selection->found);
        self::assertSame(EmptyCandidateListReason::Ineligible, $result->selection->emptyReason);
        self::assertSame([], $result->accounts);
    }

    public function testDoesNotReportTheAddressOfAnEligibleAccountNotActivatedYet(): void
    {
        $result = $this->search([], [], [], [], [7])->byEmail($this->paper(), 'ada@example.org', false);

        self::assertFalse($result->selection->found);
        self::assertSame(EmptyCandidateListReason::None, $result->selection->emptyReason);
        self::assertSame([[7]], $this->checkedUids);
    }

    public function testOffersTheActiveAccountOfAnAddressSharedWithAnIneligibleOne(): void
    {
        $result = $this->search([self::account(10, 'ada@example.org')], [7], [], [], [7, 10])->byEmail($this->paper(), 'ada@example.org', false);

        self::assertSame([10], array_keys($result->accounts));
    }

    public function testPassesTheConflictOfInterestOption(): void
    {
        $options = [];
        $search = new ReviewerCandidateSearch(
            static fn(): array => [self::account(10, 'eligible@example.org')],
            null,
            static function (Episciences_Paper $paper, array $uids, bool $conflictsEnabled) use (&$options): array {
                $options[] = $conflictsEnabled;
                return [];
            },
            static fn(): array => [],
            []
        );

        $search->byEmail($this->paper(), 'eligible@example.org', true);
        $search->byEmail($this->paper(), 'eligible@example.org', false);

        self::assertSame([true, false], $options);
    }
}
