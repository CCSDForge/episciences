<?php

declare(strict_types=1);

namespace Episciences\Tca\Config;

use Closure;
use Episciences_Settings;
use InvalidArgumentException;

/**
 * Platform-wide Turnitin Core API settings, read from the TCA section of config/pwd.json.
 *
 * public/bdd_const.php turns every "SECTION": {"KEY": ...} entry of pwd.json into a SECTION_KEY constant:
 *   "TCA": {"BASE_URL": ..., "API_KEY": ..., "WEBHOOK_SECRET": ...}
 * gives TCA_BASE_URL, TCA_API_KEY and TCA_WEBHOOK_SECRET.
 *
 * The credentials are global to the platform, never per journal: all the journals share one Turnitin integration.
 */
final readonly class TcaConfig
{
    /**
     * Value of the X-Turnitin-Integration-Name header.
     * Declared to Turnitin at certification (question 2): it must never change afterwards.
     */
    public const string INTEGRATION_NAME = 'Episciences';

    /** Sent when the application version cannot be determined: Turnitin requires a non-empty header. */
    public const string UNKNOWN_VERSION = 'unknown';

    private const string API_PATH = '/api/v1';

    /**
     * @param string $baseUrl tenant URL, e.g. "https://episciences.turnitin.com"; normalized by normalizeBaseUrl()
     * @param string $apiKey API key of the integration scope
     * @param string $webhookSecret base64-encoded signing secret of the webhook, empty until a webhook is registered
     * @param string $integrationVersion value of the X-Turnitin-Integration-Version header
     */
    public function __construct(
        public string $baseUrl,
        public string $apiKey,
        public string $webhookSecret,
        public string $integrationVersion
    ) {
        if ($this->apiKey === '') {
            throw new InvalidArgumentException('The Turnitin API key is empty: set TCA.API_KEY in config/pwd.json.');
        }

        if ($this->integrationVersion === '') {
            throw new InvalidArgumentException('The Turnitin integration version must not be empty.');
        }

        // The webhook signature is checked with base64_decode($secret, true): a raw secret would reject every call
        if ($this->webhookSecret !== '' && in_array(base64_decode($this->webhookSecret, true), [false, ''], true)) {
            throw new InvalidArgumentException('The Turnitin webhook secret must be base64-encoded (TCA.WEBHOOK_SECRET in config/pwd.json).');
        }
    }

    /** Raw HMAC key of the webhook signatures; empty until a webhook is registered. */
    public function webhookSigningKey(): string
    {
        return $this->webhookSecret === '' ? '' : (string)base64_decode($this->webhookSecret, true);
    }

    /**
     * Builds the configuration from the pwd.json constants.
     *
     * The version is the application version (the deployed git hash), read from the APPLICATION_VERSION constant
     * when the web bootstrap has defined it, otherwise computed the same way (console commands, workers).
     *
     * @param (Closure(string): mixed)|null $read returns the value of a constant, null when undefined;
     *                                          replaced by tests, which must not depend on the local pwd.json
     * @throws InvalidArgumentException a mandatory setting is missing or invalid
     */
    public static function fromConstants(?Closure $read = null): self
    {
        $read ??= static fn(string $name): mixed => defined($name) ? constant($name) : null;
        $string = static function (string $name) use ($read): string {
            $value = $read($name);

            return is_scalar($value) ? trim((string)$value) : '';
        };

        $version = $string('APPLICATION_VERSION');

        return new self(
            self::normalizeBaseUrl($string('TCA_BASE_URL')),
            $string('TCA_API_KEY'),
            $string('TCA_WEBHOOK_SECRET'),
            $version !== '' ? $version : self::gitVersion()
        );
    }

    /**
     * Keeps the scheme and host of the tenant URL, without a trailing slash nor the /api/v1 suffix,
     * which the client adds itself: "https://x.turnitin.com/api/v1/" and "https://x.turnitin.com" are equivalent.
     *
     * Only HTTPS is accepted: the API key travels in every request.
     *
     * @throws InvalidArgumentException the URL is not an absolute HTTPS URL
     */
    public static function normalizeBaseUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        // The messages name the host only: the rejected URL may hold credentials
        if ($url === '' || $parts === false || !isset($parts['host']) || strtolower($parts['scheme'] ?? '') !== 'https') {
            throw new InvalidArgumentException('Invalid Turnitin tenant URL: an absolute https:// URL is expected (TCA.BASE_URL in config/pwd.json).');
        }

        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            throw new InvalidArgumentException(sprintf('Invalid Turnitin tenant URL for host "%s": it must not contain credentials, a query or a fragment.', $parts['host']));
        }

        $path = rtrim($parts['path'] ?? '', '/');

        // Removes every trailing /api/v1, so that a doubled suffix is fixed too
        while (str_ends_with(strtolower($path), self::API_PATH)) {
            $path = rtrim(substr($path, 0, -strlen(self::API_PATH)), '/');
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return 'https://' . strtolower($parts['host']) . $port . $path;
    }

    /** Root of the API endpoints, e.g. "https://x.turnitin.com/api/v1/". */
    public function apiRoot(): string
    {
        return $this->baseUrl . self::API_PATH . '/';
    }

    /**
     * Version computed the way the web bootstrap defines APPLICATION_VERSION (deployed git hash),
     * for the console commands and the workers, where the constant is not defined.
     */
    private static function gitVersion(): string
    {
        if (!defined('APPLICATION_PATH')) {
            return self::UNKNOWN_VERSION;
        }

        $gitHash = Episciences_Settings::getApplicationVersion()['gitHash'] ?? '';
        $version = is_string($gitHash) ? trim($gitHash) : '';

        return $version !== '' ? $version : self::UNKNOWN_VERSION;
    }
}
