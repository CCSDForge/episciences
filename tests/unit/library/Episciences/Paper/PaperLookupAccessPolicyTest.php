<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\PaperLookupAccessPolicy;
use Episciences\Paper\PaperLookupContext;
use Episciences\Paper\PaperLookupOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperLookupAccessPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{PaperLookupOrigin, bool, bool, bool, bool, bool}>
     */
    public static function truthTableCases(): iterable
    {
        foreach (PaperLookupOrigin::cases() as $origin) {
            foreach ([false, true] as $isOwnerOrCoAuthor) {
                foreach ([false, true] as $canManageEveryPaper) {
                    foreach ([false, true] as $isAssignedToPaper) {
                        foreach ([false, true] as $hasDeclaredConflict) {
                            $expected = match ($origin) {
                                PaperLookupOrigin::MY_SUBMISSIONS => $isOwnerOrCoAuthor,
                                PaperLookupOrigin::ASSIGNED_ARTICLES => $isAssignedToPaper && !$hasDeclaredConflict,
                                PaperLookupOrigin::MANAGE => $canManageEveryPaper && !$hasDeclaredConflict,
                            };

                            $caseName = sprintf(
                                '%s|owner=%d|manage=%d|assigned=%d|conflict=%d',
                                $origin->name,
                                (int)$isOwnerOrCoAuthor,
                                (int)$canManageEveryPaper,
                                (int)$isAssignedToPaper,
                                (int)$hasDeclaredConflict
                            );

                            yield $caseName => [
                                $origin,
                                $isOwnerOrCoAuthor,
                                $canManageEveryPaper,
                                $isAssignedToPaper,
                                $hasDeclaredConflict,
                                $expected,
                            ];
                        }
                    }
                }
            }
        }
    }

    #[DataProvider('truthTableCases')]
    public function testIsAllowedFollowsLookupOriginRules(
        PaperLookupOrigin $origin,
        bool $isOwnerOrCoAuthor,
        bool $canManageEveryPaper,
        bool $isAssignedToPaper,
        bool $hasDeclaredConflict,
        bool $expected,
    ): void {
        $context = new PaperLookupContext(
            origin: $origin,
            isOwnerOrCoAuthor: $isOwnerOrCoAuthor,
            canManageEveryPaper: $canManageEveryPaper,
            isAssignedToPaper: $isAssignedToPaper,
            hasDeclaredConflict: $hasDeclaredConflict,
        );

        self::assertSame($expected, PaperLookupAccessPolicy::isAllowed($context));
    }
}
