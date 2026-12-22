<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\PasswordPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Rules of a new password: personal words and strength estimate
 */
final class PasswordPolicyTest extends TestCase
{
    public function testThePersonalWordsAreTheLoginTheAddressLocalPartItsLongPartsAndTheSiteName(): void
    {
        self::assertSame(
            ['episciences', 'jdupont', 'jeandupont', 'dupont'],
            PasswordPolicy::personalWords(['jdupont', ' Jean.Dupont@Example.org '])
        );
    }

    public function testShortIdentifiersAreNotPersonalWords(): void
    {
        self::assertSame(['episciences'], PasswordPolicy::personalWords(['abc', 'x.y@example.org', null, '']));
    }

    public function testPersonalWordsAreFoundIgnoringCaseAndSeparators(): void
    {
        self::assertTrue(PasswordPolicy::containsPersonalWord('Jean.Dupont-75 forever', ['jean.dupont@example.org']));
        self::assertFalse(PasswordPolicy::containsPersonalWord('Jean Martin forever', ['jean.dupont@example.org']));
    }

    public function testTheScoreTakesTheAccountIdentifiersIntoAccount(): void
    {
        self::assertLessThan(PasswordPolicy::MIN_SCORE, PasswordPolicy::score('zorglub2024!!', ['zorglub']));
    }

    public function testOnlyTheFirstCharactersAreScored(): void
    {
        $start = microtime(true);
        $score = PasswordPolicy::score(str_repeat('Xk9#mQ2$vL7p', 50));

        self::assertSame(4, $score);
        self::assertLessThan(2.0, microtime(true) - $start, 'a long password must not slow the check down');
    }
}
