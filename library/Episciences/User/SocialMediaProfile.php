<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Social media profile designated by the handle, or the profile URL, stored in an account.
 *
 * Accepted values: @name@server or https://server/@name (Mastodon), @name.bsky.social or
 * https://bsky.app/profile/name (Bluesky), @name or https://x.com/name (X). The first @ is optional.
 */
final readonly class SocialMediaProfile
{
    private const string URL_PATTERN = '~^(?:https?://)?([^/@]+)/([^?#]+)~i';
    private const string SERVER_PATTERN = '~^[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+(?::\d+)?$~Du';
    private const array X_HOSTS = ['x.com', 'twitter.com', 'mobile.twitter.com'];

    /**
     * @param string $name name of the account on the network, without the first @ nor the Mastodon server
     * @param string|null $server Mastodon server, null for the other networks
     */
    private function __construct(
        public SocialNetwork $network,
        public string $name,
        public ?string $server = null
    ) {
    }

    /**
     * Null when the value does not designate a profile of a known network.
     */
    public static function fromHandle(?string $handle): ?self
    {
        $handle = trim((string)$handle);

        if (str_contains($handle, '/')) {
            return self::fromUrl($handle);
        }

        $handle = ltrim($handle, '@');
        if (str_contains($handle, '@')) {
            [$name, $server] = explode('@', $handle, 2);

            return self::mastodon($name, $server);
        }

        // An X handle never has a dot, a Bluesky handle is a domain name
        return self::named(str_contains($handle, '.') ? SocialNetwork::Bluesky : SocialNetwork::X, $handle);
    }

    public function url(): string
    {
        $name = rawurlencode($this->name);

        return match ($this->network) {
            SocialNetwork::Mastodon => 'https://' . $this->server . '/@' . $name,
            SocialNetwork::Bluesky => 'https://bsky.app/profile/' . $name,
            SocialNetwork::X => 'https://x.com/' . $name,
        };
    }

    private static function fromUrl(string $url): ?self
    {
        if (preg_match(self::URL_PATTERN, $url, $matches) !== 1) {
            return null;
        }

        $host = strtolower($matches[1]);
        $knownHost = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $segments = array_map(rawurldecode(...), explode('/', $matches[2]));

        if ($knownHost === 'bsky.app') {
            return $segments[0] === 'profile' ? self::named(SocialNetwork::Bluesky, $segments[1] ?? '') : null;
        }

        if (in_array($knownHost, self::X_HOSTS, true)) {
            return self::named(SocialNetwork::X, $segments[0]);
        }

        if (!str_starts_with($segments[0], '@')) {
            return null;
        }

        // https://server/@name, or https://server/@name@other for an account of another server
        $account = explode('@', substr($segments[0], 1), 2);

        return self::mastodon($account[0], $account[1] ?? $host);
    }

    private static function named(SocialNetwork $network, string $name): ?self
    {
        $name = ltrim($name, '@');

        return $name === '' ? null : new self($network, $name);
    }

    private static function mastodon(string $name, string $server): ?self
    {
        if ($name === '' || preg_match(self::SERVER_PATTERN, $server) !== 1) {
            return null;
        }

        return new self(SocialNetwork::Mastodon, $name, strtolower($server));
    }
}
