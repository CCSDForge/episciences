<?php

declare(strict_types=1);

namespace Episciences\Tca\Maintenance;

/**
 * Platform-wide kill switch of the Turnitin integration (tca:maintenance, spec §4.11): while it is on, no new
 * submission is created and no viewer is launched; the queued messages are kept and handled once it is off.
 */
interface MaintenanceSwitch
{
    public function isOn(): bool;

    public function turnOn(): void;

    public function turnOff(): void;
}
