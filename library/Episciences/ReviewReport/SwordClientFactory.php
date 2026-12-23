<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use GuzzleHttp\Client;
use InvalidArgumentException;

/**
 * HAL SWORD client with the account of the platform (HAL_SWORD section of config/pwd.json)
 */
final class SwordClientFactory
{
    public static function isConfigured(): bool
    {
        try {
            self::config();
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * @throws InvalidArgumentException when the account is not configured
     */
    public static function create(): SwordClient
    {
        return new SwordClient(new Client(), self::config());
    }

    private static function config(): SwordConfig
    {
        return new SwordConfig(HAL_SWORD_URL, HAL_SWORD_PORTAL, HAL_SWORD_LOGIN, HAL_SWORD_PASSWORD);
    }
}
