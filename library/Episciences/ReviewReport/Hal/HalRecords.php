<?php

declare(strict_types=1);

namespace Episciences\ReviewReport\Hal;

use Episciences\Hal\HalTeiSource;
use Episciences\Hal\Sword\HalId;
use Episciences_Hal_TeiCacheManager;
use Psr\Cache\InvalidArgumentException;

/**
 * Records of the documents online in HAL
 */
final class HalRecords
{
    /**
     * The record as HAL holds it now, never a copy kept in cache: the corrections made in HAL would be lost
     *
     * @param HalId $document the latest version is read when it has none
     * @return string|null TEI, null when HAL does not give it
     */
    public static function read(HalId $document): ?string
    {
        $source = HalTeiSource::hal($document->identifier, $document->version ?? 0);

        try {
            return Episciences_Hal_TeiCacheManager::refresh($source) ? Episciences_Hal_TeiCacheManager::getFromCache($source) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
