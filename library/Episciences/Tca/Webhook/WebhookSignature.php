<?php

declare(strict_types=1);

namespace Episciences\Tca\Webhook;

/**
 * Checks the X-Turnitin-Signature header of a webhook call (spec §4.6, protocol confirmed by Turnitin).
 *
 * The signature is the HMAC-SHA256 of the raw request body, before any decoding or normalization, keyed with the
 * base64-decoded signing secret, sent in lowercase hexadecimal without prefix. Compared in constant time.
 */
final readonly class WebhookSignature
{
    /**
     * @param string $signingKey raw HMAC key (TcaConfig::webhookSigningKey()); empty when no webhook is registered,
     *                           every call is then refused
     */
    public function __construct(private string $signingKey)
    {
    }

    public static function sign(string $signingKey, string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, $signingKey);
    }

    public function isConfigured(): bool
    {
        return $this->signingKey !== '';
    }

    public function isValid(string $rawBody, ?string $signature): bool
    {
        $received = strtolower(trim((string)$signature));

        return $this->isConfigured() && $received !== '' && hash_equals(self::sign($this->signingKey, $rawBody), $received);
    }
}
