<?php

declare(strict_types=1);

namespace Episciences\Tca\Maintenance;

use RuntimeException;

/**
 * The maintenance switch as a flag file. A file rather than a database row: the switch must work when the cause of the
 * maintenance is precisely an overloaded database.
 *
 * TcaServices puts it in the application cache directory (CACHE_PATH_METADATA). Two operating assumptions, to be
 * stated in the operations guide: the web servers and the workers must see the same directory, and the cache must not
 * be wiped while the maintenance mode is on, or the switch would silently turn off.
 */
final readonly class FileMaintenanceSwitch implements MaintenanceSwitch
{
    public const string FILE_NAME = 'tca.maintenance';

    public function __construct(private string $flagFile)
    {
    }

    public function path(): string
    {
        return $this->flagFile;
    }

    #[\Override]
    public function isOn(): bool
    {
        clearstatcache(true, $this->flagFile);

        return is_file($this->flagFile);
    }

    #[\Override]
    public function turnOn(): void
    {
        if (@file_put_contents($this->flagFile, date(DATE_ATOM) . PHP_EOL) === false) {
            throw new RuntimeException('The Turnitin maintenance flag cannot be written.');
        }
    }

    #[\Override]
    public function turnOff(): void
    {
        if (is_file($this->flagFile) && !@unlink($this->flagFile)) {
            throw new RuntimeException('The Turnitin maintenance flag cannot be removed.');
        }
    }
}
