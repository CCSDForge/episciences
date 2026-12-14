<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\PaperEditAccessPolicy;
use Episciences\Paper\PaperEditContext;
use Episciences\Paper\PaperEditRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperEditAccessPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{PaperEditContext, ?PaperEditRefusal}>
     */
    public static function contributorOrEditorialCases(): iterable
    {
        yield 'deleted or removed' => [self::context(isDeletedOrRemoved: true, isOwner: true, isSecretary: true), PaperEditRefusal::DELETED_OR_REMOVED];
        yield 'owner allowed' => [self::context(isOwner: true, hasConflict: true), null];
        yield 'co-author allowed' => [self::context(isCoAuthor: true, hasConflict: true), null];
        yield 'not editorial staff' => [self::context(isEditorialStaffOfPaper: false), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'editorial staff with conflict' => [self::context(isEditorialStaffOfPaper: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'editorial staff without conflict' => [self::context(isEditorialStaffOfPaper: true), null];
    }

    #[DataProvider('contributorOrEditorialCases')]
    public function testCheckContributorOrEditorialAccess(PaperEditContext $context, ?PaperEditRefusal $expected): void
    {
        self::assertSame($expected, PaperEditAccessPolicy::checkContributorOrEditorialAccess($context));
    }

    /**
     * @return iterable<string, array{PaperEditContext, ?PaperEditRefusal}>
     */
    public static function authorMetadataEditCases(): iterable
    {
        yield 'deleted or removed' => [self::context(isDeletedOrRemoved: true, isOwner: true, isSecretary: true), PaperEditRefusal::DELETED_OR_REMOVED];
        yield 'owner on unpublished paper' => [self::context(isPublished: false, isOwner: true, hasConflict: true), null];
        yield 'co-author on unpublished paper' => [self::context(isPublished: false, isCoAuthor: true), null];
        yield 'owner on published paper without editorial role' => [self::context(isPublished: true, isOwner: true), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'secretary on published paper without conflict' => [self::context(isPublished: true, isSecretary: true), null];
        yield 'assigned editor without conflict' => [self::context(isPublished: true, isAssignedEditor: true), null];
        yield 'secretary with conflict' => [self::context(isPublished: false, isSecretary: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'assigned editor with conflict' => [self::context(isPublished: true, isAssignedEditor: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'unassigned editorial staff' => [self::context(isEditorialStaffOfPaper: true), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'plain member' => [self::context(), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
    }

    #[DataProvider('authorMetadataEditCases')]
    public function testCheckAuthorMetadataEdit(PaperEditContext $context, ?PaperEditRefusal $expected): void
    {
        self::assertSame($expected, PaperEditAccessPolicy::checkAuthorMetadataEdit($context));
    }

    /**
     * @return iterable<string, array{PaperEditContext, ?PaperEditRefusal}>
     */
    public static function masterFileEditCases(): iterable
    {
        yield 'deleted or removed' => [self::context(isDeletedOrRemoved: true, isOwner: true, isSecretary: true), PaperEditRefusal::DELETED_OR_REMOVED];
        yield 'owner allowed' => [self::context(isOwner: true, hasConflict: true), null];
        yield 'co-author refused without editorial role' => [self::context(isCoAuthor: true), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'secretary without conflict' => [self::context(isSecretary: true), null];
        yield 'assigned editor without conflict' => [self::context(isAssignedEditor: true), null];
        yield 'secretary with conflict' => [self::context(isSecretary: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'assigned editor with conflict' => [self::context(isAssignedEditor: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'unassigned editorial staff' => [self::context(isEditorialStaffOfPaper: true), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
    }

    #[DataProvider('masterFileEditCases')]
    public function testCheckMasterFileEdit(PaperEditContext $context, ?PaperEditRefusal $expected): void
    {
        self::assertSame($expected, PaperEditAccessPolicy::checkMasterFileEdit($context));
    }

    /**
     * @return iterable<string, array{PaperEditContext, ?PaperEditRefusal}>
     */
    public static function abandonCases(): iterable
    {
        yield 'deleted or removed' => [self::context(isDeletedOrRemoved: true, isAbandonableStatus: true, isSecretary: true), PaperEditRefusal::DELETED_OR_REMOVED];
        yield 'non-abandonable status' => [self::context(isAbandonableStatus: false, isSecretary: true), PaperEditRefusal::STATUS_NOT_EDITABLE];
        yield 'owner with setting enabled' => [self::context(isAbandonableStatus: true, isOwner: true, canOwnerAbandon: true), null];
        yield 'owner with setting disabled' => [self::context(isAbandonableStatus: true, isOwner: true, canOwnerAbandon: false), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'assigned editor with setting enabled' => [self::context(isAbandonableStatus: true, isAssignedEditor: true, canEditorAbandon: true), null];
        yield 'assigned editor with setting disabled' => [self::context(isAbandonableStatus: true, isAssignedEditor: true, canEditorAbandon: false), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'assigned editor with setting enabled and conflict' => [self::context(isAbandonableStatus: true, isAssignedEditor: true, canEditorAbandon: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'secretary without conflict' => [self::context(isAbandonableStatus: true, isSecretary: true), null];
        yield 'secretary with conflict' => [self::context(isAbandonableStatus: true, isSecretary: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
    }

    #[DataProvider('abandonCases')]
    public function testCheckAbandonPublicationProcess(PaperEditContext $context, ?PaperEditRefusal $expected): void
    {
        self::assertSame($expected, PaperEditAccessPolicy::checkAbandonPublicationProcess($context));
    }

    /**
     * @return iterable<string, array{PaperEditContext, ?PaperEditRefusal}>
     */
    public static function continueCases(): iterable
    {
        yield 'not abandoned' => [self::context(isAbandoned: false, isSecretary: true), PaperEditRefusal::NOT_ABANDONED];
        yield 'not secretary' => [self::context(isAbandoned: true, isAssignedEditor: true), PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED];
        yield 'secretary who is owner' => [self::context(isAbandoned: true, isSecretary: true, isOwner: true), PaperEditRefusal::OWN_SUBMISSION];
        yield 'secretary who is co-author' => [self::context(isAbandoned: true, isSecretary: true, isCoAuthor: true), PaperEditRefusal::OWN_SUBMISSION];
        yield 'secretary with conflict' => [self::context(isAbandoned: true, isSecretary: true, hasConflict: true), PaperEditRefusal::CONFLICT_OF_INTEREST];
        yield 'secretary without conflict' => [self::context(isAbandoned: true, isSecretary: true), null];
    }

    #[DataProvider('continueCases')]
    public function testCheckContinuePublicationProcess(PaperEditContext $context, ?PaperEditRefusal $expected): void
    {
        self::assertSame($expected, PaperEditAccessPolicy::checkContinuePublicationProcess($context));
    }

    private static function context(
        bool $isDeletedOrRemoved = false,
        bool $isPublished = false,
        bool $isAbandoned = false,
        bool $isAbandonableStatus = false,
        bool $isOwner = false,
        bool $isCoAuthor = false,
        bool $isSecretary = false,
        bool $isEditorialStaffOfPaper = false,
        bool $isAssignedEditor = false,
        bool $hasConflict = false,
        bool $canOwnerAbandon = false,
        bool $canEditorAbandon = false,
    ): PaperEditContext {
        return new PaperEditContext(
            isDeletedOrRemoved: $isDeletedOrRemoved,
            isPublished: $isPublished,
            isAbandoned: $isAbandoned,
            isAbandonableStatus: $isAbandonableStatus,
            isOwner: $isOwner,
            isCoAuthor: $isCoAuthor,
            isSecretary: $isSecretary,
            isEditorialStaffOfPaper: $isEditorialStaffOfPaper,
            isAssignedEditor: $isAssignedEditor,
            hasConflict: $hasConflict,
            canOwnerAbandon: $canOwnerAbandon,
            canEditorAbandon: $canEditorAbandon,
        );
    }
}
