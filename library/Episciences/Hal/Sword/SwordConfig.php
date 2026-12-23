<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Where and with which account the HAL SWORD API is called
 */
final readonly class SwordConfig
{
    public string $url;

    /**
     * @param string $url base URL of the API, without the portal (https://api.archives-ouvertes.fr/sword)
     * @param string $portal HAL portal receiving the deposits ("hal" for the generic one)
     */
    public function __construct(
        string $url,
        public string $portal,
        public string $login,
        #[SensitiveParameter]
        public string $password,
    ) {
        $url = rtrim(trim($url), '/');

        if (filter_var($url, FILTER_VALIDATE_URL) === false || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new InvalidArgumentException('The URL of the HAL SWORD API must be an HTTPS URL');
        }

        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/Di', $portal) !== 1) {
            throw new InvalidArgumentException('Invalid HAL portal');
        }

        if ($login === '' || $password === '') {
            throw new InvalidArgumentException('The account of the HAL SWORD API is not configured');
        }

        $this->url = $url;
    }

    public function depositUrl(): string
    {
        return $this->url . '/' . $this->portal . '/';
    }

    public function documentUrl(HalId $document): string
    {
        return $this->url . '/' . $document->toString();
    }
}
