<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Review;

use Episciences\Paper\Review\EmptyCandidateListReason;
use Episciences\Paper\Review\ReviewerCandidateFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReviewerCandidateFilterTest extends TestCase
{
    private const int OWNER = 1;
    private const int INELIGIBLE = 2;
    private const int INVITED = 3;
    private const int IGNORED = 4;
    private const int ELIGIBLE = 5;
    private const int OTHER_ELIGIBLE = 6;

    private const array EMAILS = [
        self::OWNER => 'owner@example.org',
        self::INELIGIBLE => 'ineligible@example.org',
        self::INVITED => 'invited@example.org',
        self::IGNORED => 'ignored@example.org',
        self::ELIGIBLE => 'eligible@example.org',
        self::OTHER_ELIGIBLE => 'other@example.org',
    ];

    /**
     * Accounts found, offered accounts, reason of an empty list
     *
     * @return iterable<string, array{list<int>, list<int>, EmptyCandidateListReason}>
     */
    public static function searches(): iterable
    {
        yield 'no account found' => [[], [], EmptyCandidateListReason::None];
        yield 'eligible account' => [[self::ELIGIBLE], [self::ELIGIBLE], EmptyCandidateListReason::None];
        yield 'two eligible accounts' => [[self::ELIGIBLE, self::OTHER_ELIGIBLE], [self::ELIGIBLE, self::OTHER_ELIGIBLE], EmptyCandidateListReason::None];
        yield 'contributor of the paper' => [[self::OWNER], [], EmptyCandidateListReason::PaperOwner];
        yield 'ineligible account' => [[self::INELIGIBLE], [], EmptyCandidateListReason::Ineligible];
        yield 'account already invited' => [[self::INVITED], [], EmptyCandidateListReason::AlreadyInvited];
        yield 'address never invited' => [[self::IGNORED], [], EmptyCandidateListReason::AlreadyInvited];
        yield 'contributor first' => [[self::INVITED, self::INELIGIBLE, self::OWNER], [], EmptyCandidateListReason::PaperOwner];
        yield 'ineligible before invited' => [[self::INVITED, self::INELIGIBLE], [], EmptyCandidateListReason::Ineligible];
        yield 'excluded accounts beside an eligible one' => [
            [self::OWNER, self::INELIGIBLE, self::INVITED, self::IGNORED, self::ELIGIBLE],
            [self::ELIGIBLE],
            EmptyCandidateListReason::None,
        ];
    }

    /**
     * @param list<int> $found
     * @param list<int> $offered
     */
    #[DataProvider('searches')]
    public function testOffersTheAccountsThatMayBeInvited(array $found, array $offered, EmptyCandidateListReason $reason): void
    {
        $filter = new ReviewerCandidateFilter(
            self::OWNER,
            [self::EMAILS[self::IGNORED]],
            [self::OWNER, self::INELIGIBLE],
            [self::INVITED]
        );

        $selection = $filter->apply(array_intersect_key(self::EMAILS, array_flip($found)));

        self::assertSame($found !== [], $selection->found);
        self::assertSame($offered, $selection->offeredUids);
        self::assertSame($reason, $selection->emptyReason);
    }

    public function testComparesTheIgnoredAddressesExactly(): void
    {
        $filter = new ReviewerCandidateFilter(self::OWNER, ['ignored@example.org'], [], []);

        self::assertSame([self::IGNORED], $filter->apply([self::IGNORED => 'Ignored@example.org'])->offeredUids);
    }

    public function testEveryReasonIsReachable(): void
    {
        $reasons = [];
        foreach (self::searches() as [, , $reason]) {
            $reasons[$reason->name] = $reason;
        }

        self::assertEqualsCanonicalizing(EmptyCandidateListReason::cases(), array_values($reasons));
    }
}
