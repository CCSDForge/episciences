<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\TemporaryVersion;

use Episciences\Paper\TemporaryVersion\FileAccess;
use Episciences_Paper;
use Episciences_Reviewer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rule for a single version; its use on every version of a paper is covered by FileControllerTemporaryVersionFileTest.
 */
final class FileAccessTest extends TestCase
{
    private const int UID = 7;

    /**
     * @return iterable<string, array{array<string, bool>, bool, bool, bool}> version, conflict, read, write
     */
    public static function accessProvider(): iterable
    {
        yield 'unrelated user' => [[], false, false, false];
        yield 'author' => [['isOwnerOrCoAuthor' => true, 'isOwnerOrCoAuthorOfAnyVersion' => true], false, true, true];
        yield 'co-author in conflict of interest' => [['isOwnerOrCoAuthor' => true], true, true, true];
        yield 'author of a removed version' => [['isOwnerOrCoAuthor' => true, 'isOwnerOrCoAuthorOfAnyVersion' => true, 'isRemoved' => true], false, false, true];
        yield 'active reviewer' => [['isReviewer' => true], false, true, false];
        yield 'reviewer of a deleted version' => [['isReviewer' => true, 'isDeleted' => true], false, false, false];
        yield 'assigned editor' => [['getEditor' => true], false, true, true];
        yield 'assigned editor in conflict of interest' => [['getEditor' => true], true, false, false];
        yield 'assigned editor, co-author of a removed version' => [['getEditor' => true, 'isOwnerOrCoAuthor' => true, 'isOwnerOrCoAuthorOfAnyVersion' => true, 'isRemoved' => true], false, false, true];
        yield 'assigned editor, co-author of another version' => [['getEditor' => true, 'isOwnerOrCoAuthorOfAnyVersion' => true], false, false, false];
        yield 'assigned copy editor of a removed version' => [['getCopyEditor' => true, 'isRemoved' => true], false, true, true];
    }

    /**
     * @param array<string, bool> $version
     */
    #[DataProvider('accessProvider')]
    public function testAccess(array $version, bool $hasConflict, bool $mayRead, bool $mayWrite): void
    {
        $access = new FileAccess(self::UID, false, static fn(Episciences_Paper $paper): bool => $hasConflict);

        self::assertSame($mayRead, $access->isGrantedBy($this->version($version)));
        self::assertSame($mayWrite, $access->isGrantedBy($this->version($version), true));
    }

    public function testTheStaffOfEveryPaperNeedsNoAssignment(): void
    {
        $access = new FileAccess(self::UID, true, static fn(Episciences_Paper $paper): bool => false);

        self::assertTrue($access->isGrantedBy($this->version([])));
    }

    public function testAVisitorWhoIsNotLoggedInReadsNothing(): void
    {
        self::assertFalse(FileAccess::isReadableByLoggedUser(12));
        self::assertFalse(FileAccess::isReadableByLoggedUser(0));
    }

    /**
     * @param array<string, bool> $answers
     */
    private function version(array $answers): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        foreach (['isOwnerOrCoAuthor', 'isOwnerOrCoAuthorOfAnyVersion', 'isRemoved', 'isDeleted', 'getEditor', 'getCopyEditor'] as $method) {
            $paper->method($method)->willReturn($answers[$method] ?? false);
        }
        $paper->method('getReviewers')->willReturn(
            ($answers['isReviewer'] ?? false) ? [self::UID => new Episciences_Reviewer()] : []
        );

        return $paper;
    }
}
