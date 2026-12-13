<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\CoiManagementContext;
use Episciences\Paper\CoiManagementPolicy;
use Episciences\Paper\CoiManagementRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoiManagementPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{CoiManagementContext, ?CoiManagementRefusal}>
     */
    public static function deletionCases(): iterable
    {
        yield 'non secretary is refused first even with other conditions' => [
            new CoiManagementContext(false, true, true, true),
            CoiManagementRefusal::NOT_SECRETARY,
        ];
        yield 'secretary on deleted or removed paper is refused' => [
            new CoiManagementContext(true, true, true, true),
            CoiManagementRefusal::DELETED_OR_REMOVED,
        ];
        yield 'secretary who is author or co-author is refused' => [
            new CoiManagementContext(true, false, true, true),
            CoiManagementRefusal::OWN_SUBMISSION,
        ];
        yield 'secretary with conflict is refused' => [
            new CoiManagementContext(true, false, false, true),
            CoiManagementRefusal::CONFLICT_OF_INTEREST,
        ];
        yield 'eligible secretary on active paper is allowed' => [
            new CoiManagementContext(true, false, false, false),
            null,
        ];
    }

    #[DataProvider('deletionCases')]
    public function testCheckDeletionFollowsPrecedenceRules(
        CoiManagementContext $context,
        ?CoiManagementRefusal $expected
    ): void {
        self::assertSame($expected, CoiManagementPolicy::checkDeletion($context));
    }

    /**
     * @return iterable<string, array{bool, bool, ?CoiManagementRefusal}>
     */
    public static function declarationCases(): iterable
    {
        yield 'deleted or removed paper is refused first' => [true, true, CoiManagementRefusal::DELETED_OR_REMOVED];
        yield 'deleted or removed paper alone is refused' => [true, false, CoiManagementRefusal::DELETED_OR_REMOVED];
        yield 'author or co-author is refused' => [false, true, CoiManagementRefusal::OWN_SUBMISSION];
        yield 'non-author on active paper is allowed' => [false, false, null];
    }

    #[DataProvider('declarationCases')]
    public function testCheckDeclarationFollowsPrecedenceRules(
        bool $isDeletedOrRemoved,
        bool $isOwnerOrCoAuthor,
        ?CoiManagementRefusal $expected
    ): void {
        self::assertSame($expected, CoiManagementPolicy::checkDeclaration($isDeletedOrRemoved, $isOwnerOrCoAuthor));
    }
}
