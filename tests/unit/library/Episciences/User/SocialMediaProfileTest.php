<?php

declare(strict_types=1);

namespace unit\library\Episciences\User;

use Episciences\User\SocialMediaProfile;
use Episciences\User\SocialNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocialMediaProfileTest extends TestCase
{
    /**
     * @return array<string, array{string, SocialNetwork, string}> handle, network, URL of the profile
     */
    public static function profileProvider(): array
    {
        return [
            'X' => ['@ada', SocialNetwork::X, 'https://x.com/ada'],
            'X, without @' => ['ada', SocialNetwork::X, 'https://x.com/ada'],
            'X, surrounding spaces' => [' @ada ', SocialNetwork::X, 'https://x.com/ada'],
            'X, other characters' => ['@a?b#c', SocialNetwork::X, 'https://x.com/a%3Fb%23c'],
            'X, profile URL' => ['https://x.com/ada', SocialNetwork::X, 'https://x.com/ada'],
            'X, Twitter URL' => ['https://www.twitter.com/ada?lang=en', SocialNetwork::X, 'https://x.com/ada'],
            'Bluesky' => ['@ada.bsky.social', SocialNetwork::Bluesky, 'https://bsky.app/profile/ada.bsky.social'],
            'Bluesky, without @' => ['ada.example.org', SocialNetwork::Bluesky, 'https://bsky.app/profile/ada.example.org'],
            'Bluesky, profile URL' => ['https://bsky.app/profile/ada.bsky.social', SocialNetwork::Bluesky, 'https://bsky.app/profile/ada.bsky.social'],
            'Mastodon' => ['@ada@social.example.org', SocialNetwork::Mastodon, 'https://social.example.org/@ada'],
            'Mastodon, without the first @' => ['ada@social.example.org', SocialNetwork::Mastodon, 'https://social.example.org/@ada'],
            'Mastodon, profile URL' => ['https://social.example.org/@ada', SocialNetwork::Mastodon, 'https://social.example.org/@ada'],
            'Mastodon, profile URL with a slash' => ['https://social.example.org/@ada/', SocialNetwork::Mastodon, 'https://social.example.org/@ada'],
            'Mastodon, URL without scheme' => ['social.example.org/@ada', SocialNetwork::Mastodon, 'https://social.example.org/@ada'],
            'Mastodon, account of another server' => ['https://social.example.org/@ada@other.example.org', SocialNetwork::Mastodon, 'https://other.example.org/@ada'],
        ];
    }

    #[DataProvider('profileProvider')]
    public function testTheNetworkAndTheUrlAreFoundFromTheHandle(string $handle, SocialNetwork $network, string $url): void
    {
        $profile = SocialMediaProfile::fromHandle($handle);

        self::assertNotNull($profile);
        self::assertSame($network, $profile->network);
        self::assertSame($url, $profile->url());
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function noProfileProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'only @' => ['@'],
            'Mastodon, without server' => ['@ada@'],
            'Mastodon, not a server name' => ['@ada@social.example.org"b'],
            'Mastodon, several servers' => ['@ada@social.example.org@other.example.org'],
            'URL without profile' => ['https://social.example.org/about'],
            'Bluesky URL without profile' => ['https://bsky.app/profile/'],
            'other scheme' => ['javascript://example.org/@ada'],
        ];
    }

    #[DataProvider('noProfileProvider')]
    public function testThereIsNoProfileForAnUnknownValue(?string $handle): void
    {
        self::assertNull(SocialMediaProfile::fromHandle($handle));
    }
}
