<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Config;

use Episciences\Tca\Config\TcaConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\Config\TcaConfig
 */
final class TcaConfigTest extends TestCase
{
    /**
     * @dataProvider tenantUrlProvider
     */
    public function testNormalizesTheTenantUrl(string $url, string $expected): void
    {
        self::assertSame($expected, TcaConfig::normalizeBaseUrl($url));
    }

    /** @return array<string, array{string, string}> */
    public static function tenantUrlProvider(): array
    {
        return [
            'bare host' => ['https://jtcam.turnitin.com', 'https://jtcam.turnitin.com'],
            'trailing slash' => ['https://jtcam.turnitin.com/', 'https://jtcam.turnitin.com'],
            'api suffix' => ['https://jtcam.turnitin.com/api/v1', 'https://jtcam.turnitin.com'],
            'api suffix and slash' => ['https://jtcam.turnitin.com/api/v1/', 'https://jtcam.turnitin.com'],
            'doubled api suffix' => ['https://jtcam.turnitin.com/api/v1/api/v1/', 'https://jtcam.turnitin.com'],
            'upper case host' => ['HTTPS://JTCAM.Turnitin.com', 'https://jtcam.turnitin.com'],
            'surrounding spaces' => ['  https://jtcam.turnitin.com  ', 'https://jtcam.turnitin.com'],
            'port kept' => ['https://jtcam.turnitin.com:8443/api/v1', 'https://jtcam.turnitin.com:8443'],
        ];
    }

    /**
     * @dataProvider invalidTenantUrlProvider
     */
    public function testRejectsAnInvalidTenantUrl(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        TcaConfig::normalizeBaseUrl($url);
    }

    /** @return array<string, array{string}> */
    public static function invalidTenantUrlProvider(): array
    {
        return [
            'empty' => [''],
            'plain http' => ['http://jtcam.turnitin.com'],
            'no scheme' => ['jtcam.turnitin.com'],
            'query' => ['https://jtcam.turnitin.com/?a=b'],
            'credentials' => ['https://user:pass@jtcam.turnitin.com'],
        ];
    }

    public function testTheErrorNeverRepeatsCredentials(): void
    {
        try {
            TcaConfig::normalizeBaseUrl('https://user:s3cr3t@jtcam.turnitin.com');
            self::fail('Credentials in the URL must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString('s3cr3t', $e->getMessage());
            self::assertStringContainsString('jtcam.turnitin.com', $e->getMessage());
        }

        try {
            TcaConfig::normalizeBaseUrl('http://user:s3cr3t@jtcam.turnitin.com');
            self::fail('Plain HTTP must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    public function testDecodesTheWebhookSigningKey(): void
    {
        self::assertSame('Turnitin2018', (new TcaConfig('https://jtcam.turnitin.com', 'key', 'VHVybml0' . 'aW4yMDE4', 'v'))->webhookSigningKey());
        self::assertSame('', (new TcaConfig('https://jtcam.turnitin.com', 'key', '', 'v'))->webhookSigningKey());
    }

    public function testRejectsAWebhookSecretThatIsNotBase64(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('base64');

        new TcaConfig('https://jtcam.turnitin.com', 'key', 'Turnitin 2018!', 'v');
    }

    public function testBuildsTheApiRoot(): void
    {
        $config = new TcaConfig('https://jtcam.turnitin.com', 'key', '', 'abc123');

        self::assertSame('https://jtcam.turnitin.com/api/v1/', $config->apiRoot());
    }

    public function testRequiresAnApiKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TCA.API_KEY');

        new TcaConfig('https://jtcam.turnitin.com', '', '', 'abc123');
    }

    public function testRequiresAVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TcaConfig('https://jtcam.turnitin.com', 'key', '', '');
    }

    public function testReadsThePwdJsonConstants(): void
    {
        $config = TcaConfig::fromConstants($this->constants([
            'TCA_BASE_URL' => 'https://jtcam.turnitin.com/api/v1/',
            'TCA_API_KEY' => ' key-0123456789 ',
            'TCA_WEBHOOK_SECRET' => 'VHVybml0' . 'aW4yMDE4',
            'APPLICATION_VERSION' => 'a1b2c3d',
        ]));

        self::assertSame('https://jtcam.turnitin.com', $config->baseUrl);
        self::assertSame('key-0123456789', $config->apiKey);
        self::assertSame('VHVybml0' . 'aW4yMDE4', $config->webhookSecret);
        self::assertSame(TcaConfig::INTEGRATION_VERSION, $config->integrationVersion, 'never the application version');
    }

    public function testTheWebhookSecretIsOptional(): void
    {
        $config = TcaConfig::fromConstants($this->constants([
            'TCA_BASE_URL' => 'https://jtcam.turnitin.com',
            'TCA_API_KEY' => 'key-0123456789',
            'APPLICATION_VERSION' => 'a1b2c3d',
        ]));

        self::assertSame('', $config->webhookSecret);
    }

    public function testTheIntegrationVersionIsFixedWhateverIsDeployed(): void
    {
        $config = TcaConfig::fromConstants($this->constants([
            'TCA_BASE_URL' => 'https://jtcam.turnitin.com',
            'TCA_API_KEY' => 'key-0123456789',
        ]));

        // Declared to Turnitin at certification: the same on every server and after every deployment
        self::assertSame('1.0.0', $config->integrationVersion);
    }

    public function testAMissingTenantUrlIsAConfigurationError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TCA.BASE_URL');

        TcaConfig::fromConstants($this->constants(['TCA_API_KEY' => 'key-0123456789', 'APPLICATION_VERSION' => 'v']));
    }

    public function testAMissingKeyIsAConfigurationError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TCA.API_KEY');

        TcaConfig::fromConstants($this->constants(['TCA_BASE_URL' => 'https://jtcam.turnitin.com', 'TCA_API_KEY' => ['not', 'a', 'string']]));
    }

    public function testTheIntegrationNameIsTheDeclaredOne(): void
    {
        self::assertSame('Episciences', TcaConfig::INTEGRATION_NAME);
    }

    /**
     * @param array<string, mixed> $values
     * @return \Closure(string): mixed
     */
    private function constants(array $values): \Closure
    {
        return static fn(string $name): mixed => $values[$name] ?? null;
    }
}
