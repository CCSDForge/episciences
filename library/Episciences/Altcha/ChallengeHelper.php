<?php

declare(strict_types=1);

namespace Episciences\Altcha;

use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Algorithm\Argon2id;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\CreateChallengeOptions;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

class ChallengeHelper
{
    private const EXPIRY_SECONDS = 120;
    public const DEFAULT_COST = 2;
    public const DEFAULT_MEMORY_COST = 16384;

    public static function createAltcha(): Altcha
    {
        return new Altcha(hmacSignatureSecret: ALTCHA_HMAC_SECRET);
    }

    public static function createChallenge(
        ?int $cost = null,
        ?int $memoryCost = null,
        ?int $counter = null,
    ): Challenge {
        // Default cost=2 / memoryCost=16384 (16 MiB) targets ~1-3 s on mobile, <1 s on desktop.
        // Values can be overridden via the ALTCHA section of pwd.json (ALTCHA_COST, ALTCHA_MEMORY_COST, ALTCHA_COUNTER).
        $resolvedCost = $cost !== null
            ? max(1, $cost)
            : self::configuredInt('ALTCHA_COST', self::DEFAULT_COST, 1);
        $resolvedMemoryCost = $memoryCost !== null
            ? max(1, $memoryCost)
            : self::configuredInt('ALTCHA_MEMORY_COST', self::DEFAULT_MEMORY_COST, 1);
        $resolvedCounter = $counter !== null
            ? ($counter >= 0 ? $counter : null)
            : self::configuredOptionalInt('ALTCHA_COUNTER', 0);

        return self::createAltcha()->createChallenge(
            new CreateChallengeOptions(
                algorithm: new Argon2id(),
                cost: $resolvedCost,
                counter: $resolvedCounter,
                memoryCost: $resolvedMemoryCost,
                expiresAt: time() + self::EXPIRY_SECONDS,
            )
        );
    }

    private static function configuredInt(string $name, int $default, int $min): int
    {
        return self::configuredOptionalInt($name, $min) ?? $default;
    }

    private static function configuredOptionalInt(string $name, int $min): ?int
    {
        if (!\defined($name)) {
            return null;
        }

        $value = \constant($name);
        if (!\is_int($value) || $value < $min) {
            return null;
        }

        return $value;
    }

    public static function isReplay(string $nonce, CacheItemPoolInterface $cache): bool
    {
        return $cache->getItem('n_' . hash('sha256', $nonce))->isHit();
    }

    public static function markUsed(string $nonce, CacheItemPoolInterface $cache): void
    {
        $item = $cache->getItem('n_' . hash('sha256', $nonce));
        $item->set(true)->expiresAfter(self::EXPIRY_SECONDS);
        $cache->save($item);
    }

    public static function getCache(): CacheItemPoolInterface
    {
        return new FilesystemAdapter('altcha', 0, APPLICATION_PATH . '/../cache');
    }
}
