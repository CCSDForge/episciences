<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Webhook;

use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Webhook\WebhookSignature;
use PHPUnit\Framework\TestCase;

/**
 * Reference data of the spec (§4.6): raw secret "Turnitin2018", registered as its base64 encoding. The expected
 * signature was computed outside PHP: printf '%s' BODY | openssl dgst -sha256 -hmac Turnitin2018
 */
final class WebhookSignatureTest extends TestCase
{
    private const string BODY = '{"submission_id":"e884f478-9757-41c7-80da-37b94ebb2838","status":"COMPLETE"}';
    private const string SIGNATURE = '7f42cbce36ec733957aafb061be7e55e1906b6dd5c12c4297f5f0e6e1ac048f2';

    public function testTheSignatureOfTheReferenceSecretIsAccepted(): void
    {
        self::assertTrue($this->signature()->isValid(self::BODY, self::SIGNATURE));
    }

    public function testCaseAndSurroundingSpacesOfTheHeaderAreIgnored(): void
    {
        self::assertTrue($this->signature()->isValid(self::BODY, '  ' . strtoupper(self::SIGNATURE) . "\n"));
    }

    public function testTheBodyIsSignedByteForByte(): void
    {
        // Same JSON, re-serialized: another body, another signature
        $reserialized = (string)json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT);

        self::assertFalse($this->signature()->isValid($reserialized, self::SIGNATURE));
        self::assertFalse($this->signature()->isValid(self::BODY . ' ', self::SIGNATURE));
    }

    public function testAMissingOrWrongSignatureIsRefused(): void
    {
        self::assertFalse($this->signature()->isValid(self::BODY, null));
        self::assertFalse($this->signature()->isValid(self::BODY, ''));
        self::assertFalse($this->signature()->isValid(self::BODY, 'sha256=' . self::SIGNATURE));
        self::assertFalse($this->signature()->isValid(self::BODY, hash_hmac('sha256', self::BODY, 'VHVybml0' . 'aW4yMDE4')), 'keyed with the encoded secret');
    }

    public function testWithoutSecretEveryCallIsRefused(): void
    {
        $signature = new WebhookSignature('');

        self::assertFalse($signature->isConfigured());
        self::assertFalse($signature->isValid(self::BODY, hash_hmac('sha256', self::BODY, '')));
    }

    private function signature(): WebhookSignature
    {
        $config = new TcaConfig('https://example.turnitin.com', 'api-key', 'VHVybml0' . 'aW4yMDE4', 'test');

        return new WebhookSignature($config->webhookSigningKey());
    }
}
