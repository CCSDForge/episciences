<?php

declare(strict_types=1);

use Episciences\Repositories\ConceptIdentifierInterface;

/**
 * Hooks of a fake repository labelled "Dated Version Spy", which versions its documents by date-time.
 * Mirrors Cryptology ePrint: no version number, the record gives the date and the concept identifier.
 *
 * Global and named after the repository label, as Episciences_Repositories::hasHook() resolves it.
 * Loaded with require_once by the tests that register the fake repository.
 */
final class Episciences_Repositories_DatedVersionSpy_Hooks implements ConceptIdentifierInterface
{
    /** @var array<string, mixed> repository record returned by hookApiRecords() */
    public static array $record = [];

    /**
     * @param array<string, mixed> $hookParams
     * @return array<string, mixed>
     */
    public static function hookApiRecords(array $hookParams): array
    {
        return self::$record;
    }

    /**
     * @param array<string, mixed> $hookParams
     * @return array<string, mixed>
     */
    public static function hookVersion(array $hookParams): array
    {
        return [];
    }

    /**
     * @return array{result: bool}
     */
    public static function hookIsRequiredVersion(): array
    {
        return ['result' => false];
    }
}
