<?php

namespace unit\library\Episciences\paper;

use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Test suite for Episciences_Paper::isAssignedEditorOrCopyEditor(), Episciences_Paper::isAssignedEditor()
 * Episciences_Paper::findLatestVersionForAssignmentCheck() and Episciences_Paper::isEditorForReportVisibility()
 */
final class Episciences_Paper_IsAssignedEditorOrCopyEditorTest extends TestCase
{
    private const array ASSIGNMENT_LOOKUPS = ['getEditor', 'getCopyEditor', 'findLatestVersionForAssignmentCheck'];

    /**
     * Without a latest version, findLatestVersionForAssignmentCheck() is left unconfigured and returns null.
     */
    private function createPaper(bool $isEditor, bool $isCopyEditor, ?Episciences_Paper $latestVersion = null): AssignmentCheckProbePaper&MockObject
    {
        $paper = $this->createPartialMock(AssignmentCheckProbePaper::class, self::ASSIGNMENT_LOOKUPS);

        $paper->method('getEditor')->willReturn($isEditor);
        $paper->method('getCopyEditor')->willReturn($isCopyEditor);
        if ($latestVersion !== null) {
            $paper->method('findLatestVersionForAssignmentCheck')->willReturn($latestVersion);
        }

        return $paper;
    }

    /**
     * Paper whose assignments must not be looked up at all.
     */
    private function createPaperWithoutAssignmentLookup(): AssignmentCheckProbePaper&MockObject
    {
        $paper = $this->createPartialMock(AssignmentCheckProbePaper::class, self::ASSIGNMENT_LOOKUPS);
        foreach (self::ASSIGNMENT_LOOKUPS as $method) {
            $paper->expects(self::never())->method($method);
        }

        return $paper;
    }

    /**
     * @param list<non-empty-string> $methods
     */
    private function createProbe(array $methods): AssignmentCheckProbePaper&MockObject
    {
        return $this->createPartialMock(AssignmentCheckProbePaper::class, $methods);
    }

    private function createLatestVersion(bool $isEditor, bool $isCopyEditor): Episciences_Paper
    {
        $latestVersion = $this->createPartialMock(Episciences_Paper::class, ['getEditor', 'getCopyEditor']);
        $latestVersion->method('getEditor')->willReturn($isEditor);
        $latestVersion->method('getCopyEditor')->willReturn($isCopyEditor);

        return $latestVersion;
    }

    public function testEditorAssignedToThisVersionIsAssigned(): void
    {
        $paper = $this->createPaper(true, false);
        $paper->expects(self::never())->method('findLatestVersionForAssignmentCheck');

        self::assertTrue($paper->isAssignedEditorOrCopyEditor(42));
    }

    public function testCopyEditorAssignedToThisVersionIsAssigned(): void
    {
        $paper = $this->createPaper(false, true);
        $paper->expects(self::never())->method('findLatestVersionForAssignmentCheck');

        self::assertTrue($paper->isAssignedEditorOrCopyEditor(42));
    }

    public function testEditorAssignedToTheLatestVersionIsAssignedToAPreviousVersion(): void
    {
        $paper = $this->createPaper(false, false, $this->createLatestVersion(true, false));

        self::assertTrue($paper->isAssignedEditorOrCopyEditor(42));
    }

    public function testCopyEditorAssignedToTheLatestVersionIsAssignedToAPreviousVersion(): void
    {
        $paper = $this->createPaper(false, false, $this->createLatestVersion(false, true));

        self::assertTrue($paper->isAssignedEditorOrCopyEditor(42));
    }

    public function testUserNotAssignedToTheLatestVersionIsNotAssignedToAPreviousVersion(): void
    {
        $paper = $this->createPaper(false, false, $this->createLatestVersion(false, false));

        self::assertFalse($paper->isAssignedEditorOrCopyEditor(42));
    }

    public function testUnassignedUserOnTheLatestVersionIsNotAssigned(): void
    {
        self::assertFalse($this->createPaper(false, false)->isAssignedEditorOrCopyEditor(42));
    }

    public function testEditorAssignedToThisVersionIsAssignedEditor(): void
    {
        $paper = $this->createPaper(true, false);
        $paper->expects(self::never())->method('findLatestVersionForAssignmentCheck');

        self::assertTrue($paper->isAssignedEditor(42));
    }

    public function testEditorAssignedToTheLatestVersionIsAssignedEditorOfAPreviousVersion(): void
    {
        $paper = $this->createPaper(false, false, $this->createLatestVersion(true, false));

        self::assertTrue($paper->isAssignedEditor(42));
    }

    public function testCopyEditorIsNotAssignedEditor(): void
    {
        $paper = $this->createPaper(false, true, $this->createLatestVersion(false, true));

        self::assertFalse($paper->isAssignedEditor(42));
    }

    public function testUnassignedUserOnTheLatestVersionIsNotAssignedEditor(): void
    {
        self::assertFalse($this->createPaper(false, false)->isAssignedEditor(42));
    }

    /**
     * @dataProvider invalidUidProvider
     */
    public function testInvalidUidIsNeverAssigned(int $uid): void
    {
        $paper = $this->createPaperWithoutAssignmentLookup();

        self::assertFalse($paper->isAssignedEditorOrCopyEditor($uid));
        self::assertFalse($paper->isAssignedEditor($uid));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidUidProvider(): array
    {
        return [
            'anonymous visitor' => [0],
            'negative uid' => [-1],
        ];
    }

    private function isEditorForReportVisibility(AssignmentCheckProbePaper $paper, bool $hasEditorRole, bool $isEditorsEncapsulated): bool
    {
        $user = $this->createMock(Episciences_User::class);
        $user->method('getUid')->willReturn(42);
        $user->method('isEditor')->willReturn($hasEditorRole);

        return $paper->probeIsEditorForReportVisibility($user, $isEditorsEncapsulated);
    }

    /**
     * @dataProvider reportVisibilityProvider
     */
    public function testEditorForReportVisibility(
        bool $isEditorOfThisVersion,
        bool $isEditorOfTheLatestVersion,
        bool $isCopyEditorOfTheLatestVersion,
        bool $hasEditorRole,
        bool $isEditorsEncapsulated,
        bool $expected
    ): void {
        $paper = $this->createPaper(
            $isEditorOfThisVersion,
            false,
            $this->createLatestVersion($isEditorOfTheLatestVersion, $isCopyEditorOfTheLatestVersion)
        );

        self::assertSame($expected, $this->isEditorForReportVisibility($paper, $hasEditorRole, $isEditorsEncapsulated));
    }

    /**
     * @return array<string, array{bool, bool, bool, bool, bool, bool}>
     */
    public static function reportVisibilityProvider(): array
    {
        // [editor of this version, editor of the latest version, copy editor of the latest version, editor role, encapsulated, expected]
        return [
            'encapsulated: editor of this version' => [true, false, false, true, true, true],
            'encapsulated: editor of the latest version only' => [false, true, false, true, true, true],
            'encapsulated: guest editor of the latest version only' => [false, true, false, false, true, true],
            'encapsulated: unassigned editor' => [false, false, false, true, true, false],
            'encapsulated: copy editor of the latest version' => [false, false, true, false, true, false],
            'not encapsulated: unassigned editor' => [false, false, false, true, false, true],
            'not encapsulated: guest editor of the latest version only' => [false, true, false, false, false, true],
            'not encapsulated: unassigned user without editor role' => [false, false, false, false, false, false],
        ];
    }

    public function testEditorRoleWithoutEncapsulationSkipsTheAssignmentChecks(): void
    {
        self::assertTrue($this->isEditorForReportVisibility($this->createPaperWithoutAssignmentLookup(), true, false));
    }

    public function testFindLatestVersionForAssignmentCheckHoldsTheLatestVersionIdentifiers(): void
    {
        $paper = $this->createProbe(['getLatestVersionId', 'getDocid', 'getPaperid', 'getRvid']);
        $paper->method('getLatestVersionId')->willReturn('12');
        $paper->method('getDocid')->willReturn(10);
        $paper->method('getPaperid')->willReturn(10);
        $paper->method('getRvid')->willReturn(3);

        $latestVersion = $paper->probeFindLatestVersionForAssignmentCheck();

        self::assertInstanceOf(Episciences_Paper::class, $latestVersion);
        self::assertSame(12, $latestVersion->getDocid());
        self::assertSame(10, $latestVersion->getPaperid());
        self::assertSame(3, $latestVersion->getRvid());
    }

    /**
     * @dataProvider latestVersionIdProvider
     */
    public function testFindLatestVersionReturnsNullWithoutAnotherVersion(string|false $latestVersionId): void
    {
        $paper = $this->createProbe(['getLatestVersionId', 'getDocid']);
        $paper->method('getLatestVersionId')->willReturn($latestVersionId);
        $paper->method('getDocid')->willReturn(10);

        self::assertNull($paper->probeFindLatestVersionForAssignmentCheck());
    }

    /**
     * @return array<string, array{string|false}>
     */
    public static function latestVersionIdProvider(): array
    {
        return [
            'this paper is the latest version' => ['10'],
            'latest version not found' => [false],
        ];
    }

    /**
     * @dataProvider latestVersionIdToKeepProvider
     */
    public function testFindLatestVersionForAssignmentCheckLooksUpTheLatestVersionOnce(string|false $latestVersionId): void
    {
        $paper = $this->createProbe(['getLatestVersionId', 'getDocid', 'getPaperid']);
        $paper->expects(self::once())->method('getLatestVersionId')->willReturn($latestVersionId);
        $paper->method('getDocid')->willReturn(10);
        $paper->method('getPaperid')->willReturn(10);

        $first = $paper->probeFindLatestVersionForAssignmentCheck();

        self::assertSame($first, $paper->probeFindLatestVersionForAssignmentCheck());
    }

    /**
     * @dataProvider identifierChangeProvider
     */
    public function testChangingAnIdentifierLooksUpTheLatestVersionAgain(string $setter): void
    {
        $paper = $this->createProbe(['getLatestVersionId', 'getDocid', 'getPaperid']);
        $paper->expects(self::exactly(2))->method('getLatestVersionId')->willReturn('12');
        $paper->method('getDocid')->willReturn(10);
        $paper->method('getPaperid')->willReturn(10);

        $paper->probeFindLatestVersionForAssignmentCheck();
        $paper->$setter(11);
        $paper->probeFindLatestVersionForAssignmentCheck();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function identifierChangeProvider(): array
    {
        return [
            'docid' => ['setDocid'],
            'paperid' => ['setPaperid'],
        ];
    }

    /**
     * @return array<string, array{string|false}>
     */
    public static function latestVersionIdToKeepProvider(): array
    {
        return [
            'previous version' => ['12'],
            'this paper is the latest version' => ['10'],
            'latest version not found' => [false],
        ];
    }
}

/**
 * Gives the tests access to the protected assignment helpers of Episciences_Paper.
 */
class AssignmentCheckProbePaper extends Episciences_Paper
{
    public function probeIsEditorForReportVisibility(Episciences_User $user, bool $isEditorsEncapsulated): bool
    {
        return $this->isEditorForReportVisibility($user, $isEditorsEncapsulated);
    }

    public function probeFindLatestVersionForAssignmentCheck(): ?Episciences_Paper
    {
        return $this->findLatestVersionForAssignmentCheck();
    }
}
