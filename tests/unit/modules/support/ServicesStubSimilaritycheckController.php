<?php

declare(strict_types=1);

namespace unit\modules\support;

use Episciences\Tca\TcaServices;
use SimilaritycheckController;

/**
 * The similarity check endpoints with the Turnitin services given by the test (load SimilaritycheckController first),
 * and the report file recorded instead of sent. $unconfigured stands for a platform without Turnitin configuration.
 */
final class ServicesStubSimilaritycheckController extends SimilaritycheckController
{
    public static ?TcaServices $services = null;
    public static ?string $sentReport = null;
    public static ?string $sentFilename = null;
    /** @var list<string>|null */
    public static ?array $sentHeaders = null;
    public static bool $unconfigured = false;

    #[\Override]
    protected function services(): TcaServices
    {
        if (self::$unconfigured) {
            throw new \InvalidArgumentException('The Turnitin API key is empty.');
        }

        return self::$services ?? throw new \LogicException('No Turnitin services given by the test.');
    }

    #[\Override]
    protected function sendReport(string $path, string $filename): void
    {
        self::$sentReport = $path;
        self::$sentFilename = $filename;
        self::$sentHeaders = self::reportHeaders($path, $filename);
    }
}
