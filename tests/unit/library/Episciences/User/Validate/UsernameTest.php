<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Episciences\User\Validate\Username;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UsernameTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function usernames(): iterable
    {
        yield 'shortest' => ['abc', null];
        yield 'longest' => [str_repeat('a', 100), null];
        yield 'length in characters, not bytes' => [str_repeat('é', 100), null];
        yield 'every allowed sign' => ['jane doe_1-2.x+y@example.org', null];
        yield 'other alphabet' => ['Дмитрий', null];
        yield 'bot account' => ['episciences-bot', null];
        yield 'too short' => ['ab', Username::INVALID_LENGTH];
        yield 'empty' => ['', Username::INVALID_LENGTH];
        yield 'too long' => [str_repeat('a', 101), Username::INVALID_LENGTH];
        yield 'markup' => ['<b>jane</b>', Username::INVALID_CHARACTERS];
        yield 'apostrophe' => ["o'brien", Username::INVALID_CHARACTERS];
        yield 'trailing line break' => ["jane\n", Username::INVALID_CHARACTERS];
        yield 'invalid UTF-8' => ["jane\xC3", Username::INVALID_CHARACTERS];
        yield 'array' => [['jane'], Username::INVALID_CHARACTERS];
        yield 'null' => [null, Username::INVALID_CHARACTERS];
    }

    #[DataProvider('usernames')]
    public function testUsername(mixed $username, ?string $error): void
    {
        $validator = new Username();

        self::assertSame($error === null, $validator->isValid($username));
        self::assertSame($error === null ? [] : [$error], array_keys($validator->getMessages()));
    }
}
