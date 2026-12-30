<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Maintenance\MaintenanceSwitch;

final class InMemoryMaintenanceSwitch implements MaintenanceSwitch
{
    public function __construct(private bool $on = false)
    {
    }

    public function isOn(): bool
    {
        return $this->on;
    }

    public function turnOn(): void
    {
        $this->on = true;
    }

    public function turnOff(): void
    {
        $this->on = false;
    }
}
