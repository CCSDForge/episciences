<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Episciences\User\Validate\SocialMediaHandle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocialMediaHandleTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function handleProvider(): array
    {
        return [
            'X' => ['@ada_lovelace', true],
            'X, without @' => ['ada', true],
            'Mastodon' => ['@ada@social.example.org', true],
            'Bluesky' => ['@ada-l.bsky.social', true],
            'profile URL' => ['https://bsky.app/profile/ada.bsky.social', true],
            'accented letters' => ['@adaé', true],
            'surrounding spaces' => [' @ada ', true],
            'quote' => ['@ada"', false],
            'space' => ['@ada lovelace', false],
            'angle bracket' => ['@ada>', false],
            'line break' => ["@ada\n@charles", false],
            'empty' => ['', false],
            'not a text' => [['@ada'], false],
        ];
    }

    #[DataProvider('handleProvider')]
    public function testOnlyTheCharactersOfAHandleAreAccepted(mixed $value, bool $expected): void
    {
        $validator = new SocialMediaHandle();

        self::assertSame($expected, $validator->isValid($value));
        self::assertSame($expected ? [] : [SocialMediaHandle::INVALID_HANDLE], array_keys($validator->getMessages()));
    }
}
