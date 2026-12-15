<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\EditorialDecisionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditorialDecisionPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function finalVersionRequests(): iterable
    {
        yield 'secretary, revisions after acceptance allowed' => [true, true, false, true];
        yield 'copy editor, revisions after acceptance allowed' => [true, false, true, true];
        yield 'secretary, revisions after acceptance not allowed' => [false, true, false, false];
        yield 'copy editor, revisions after acceptance not allowed' => [false, false, true, false];
        yield 'neither secretary nor copy editor' => [true, false, false, false];
    }

    #[DataProvider('finalVersionRequests')]
    public function testFinalVersionIsRequestedBySecretariesAndCopyEditorsWhenTheJournalAllowsIt(
        bool $revisionsAfterAcceptance,
        bool $isSecretary,
        bool $isCopyEditor,
        bool $expected
    ): void {
        self::assertSame($expected, EditorialDecisionPolicy::mayRequestFinalVersion($revisionsAfterAcceptance, $isSecretary, $isCopyEditor));
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function publications(): iterable
    {
        yield 'editorial role' => [true, false, false, true];
        yield 'assigned copy editor, paper approved by its author' => [false, true, true, true];
        yield 'assigned copy editor, paper not approved by its author' => [false, false, true, false];
        yield 'copy editor of other papers' => [false, true, false, false];
    }

    #[DataProvider('publications')]
    public function testCopyEditorPublishesTheApprovedPapersTheyCopyEdit(
        bool $hasEditorialRole,
        bool $isApprovedByAuthor,
        bool $isAssignedCopyEditor,
        bool $expected
    ): void {
        self::assertSame($expected, EditorialDecisionPolicy::mayPublish($hasEditorialRole, $isApprovedByAuthor, $isAssignedCopyEditor));
    }
}
