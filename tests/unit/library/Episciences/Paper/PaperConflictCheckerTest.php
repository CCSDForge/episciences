<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper;

use Episciences\Paper\PaperConflictChecker;
use Episciences_Paper_Conflict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaperConflictCheckerTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, bool, bool, string, string, bool}>
     */
    public static function evaluationCases(): iterable
    {
        $yes = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
        $no = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];
        $later = Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];

        yield 'coi disabled even when answer is yes' => [false, true, false, false, $yes, $no, false];
        yield 'editorial role answered yes' => [true, true, false, false, $yes, $no, true];
        yield 'editorial role answered later' => [true, true, false, false, $later, $no, true];
        yield 'editorial role answered no' => [true, true, false, false, $no, $no, false];
        yield 'plain member answered yes' => [true, false, false, false, $yes, $no, false];
        yield 'admin-only answered yes' => [true, false, true, false, $yes, $no, true];
        yield 'admin-only answered later' => [true, false, true, false, $later, $no, false];
        yield 'switched user answered yes' => [true, true, false, true, $no, $yes, true];
        yield 'switched user answered later' => [true, true, false, true, $no, $later, true];
        yield 'switched user answered no while logged no' => [true, true, false, true, $no, $no, false];
    }

    #[DataProvider('evaluationCases')]
    public function testEvaluateMatchesConflictRules(
        bool $isCoiEnabled,
        bool $isAllowedToDeclareConflict,
        bool $hasOnlyAdministratorRole,
        bool $isSignedInAs,
        string $authAnswer,
        string $suAnswer,
        bool $expected,
    ): void {
        self::assertSame($expected, PaperConflictChecker::evaluate(
            isCoiEnabled: $isCoiEnabled,
            isAllowedToDeclareConflict: $isAllowedToDeclareConflict,
            hasOnlyAdministratorRole: $hasOnlyAdministratorRole,
            isSignedInAs: $isSignedInAs,
            authAnswer: $authAnswer,
            suAnswer: $suAnswer,
        ));
    }
}
