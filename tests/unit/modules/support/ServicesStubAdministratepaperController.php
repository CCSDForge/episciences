<?php

declare(strict_types=1);

namespace unit\modules\support;

use AdministratepaperController;
use Episciences\Tca\TcaServices;
use RuntimeException;

/**
 * The paper management pages with the Turnitin services given by the test (load AdministratepaperController first);
 * no services stand for a failure of the Turnitin services.
 */
final class ServicesStubAdministratepaperController extends AdministratepaperController
{
    public static ?TcaServices $services = null;

    #[\Override]
    protected function similarityServices(): TcaServices
    {
        return self::$services ?? throw new RuntimeException('Turnitin services unavailable.');
    }
}
