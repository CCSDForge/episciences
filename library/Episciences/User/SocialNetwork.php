<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Social networks whose handles are accepted in the profile of an account.
 */
enum SocialNetwork: string
{
    case Mastodon = 'Mastodon';
    case Bluesky = 'Bluesky';
    case X = 'X';

    public function iconClass(): string
    {
        return match ($this) {
            self::Mastodon => 'fa-brands fa-mastodon',
            self::Bluesky => 'fa-brands fa-bluesky',
            self::X => 'fa-brands fa-x-twitter',
        };
    }

    public function cssClass(): string
    {
        return match ($this) {
            self::Mastodon => 'mastodon',
            self::Bluesky => 'bluesky',
            self::X => 'twitter',
        };
    }
}
