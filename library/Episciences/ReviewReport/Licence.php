<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Licences a review report may be deposited with; the value is the URL HAL expects
 */
enum Licence: string
{
    case By = 'https://creativecommons.org/licenses/by/4.0/';
    case BySa = 'https://creativecommons.org/licenses/by-sa/4.0/';
    case ByNc = 'https://creativecommons.org/licenses/by-nc/4.0/';
    case ByNd = 'https://creativecommons.org/licenses/by-nd/4.0/';
    case ByNcSa = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';
    case ByNcNd = 'https://creativecommons.org/licenses/by-nc-nd/4.0/';

    public const self DEFAULT = self::By;

    public function label(): string
    {
        return match ($this) {
            self::By => 'CC BY 4.0',
            self::BySa => 'CC BY-SA 4.0',
            self::ByNc => 'CC BY-NC 4.0',
            self::ByNd => 'CC BY-ND 4.0',
            self::ByNcSa => 'CC BY-NC-SA 4.0',
            self::ByNcNd => 'CC BY-NC-ND 4.0',
        };
    }
}
