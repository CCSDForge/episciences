<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca;

use DateTimeImmutable;
use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Log\RedactionProcessor;
use Episciences\Tca\TcaServices;
use GuzzleHttp\Psr7\Response;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\TcaServices
 */
final class TcaServicesTest extends TestCase
{
    use TcaTestTrait;

    public function testTheDefaultLoggerMasksTheConfiguredSecrets(): void
    {
        $services = new TcaServices(new TcaConfig(self::$tcaTenant, self::$tcaApiKey, 'VHVybml0' . 'aW4yMDE4', 'v1'));

        $logger = $services->logger();

        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame('tca', $logger->getName());
        $processors = array_values(array_filter($logger->getProcessors(), static fn(callable $p): bool => $p instanceof RedactionProcessor));
        self::assertCount(1, $processors);

        $record = $processors[0](new LogRecord(new DateTimeImmutable(), 'tca', Level::Info, self::$tcaApiKey . ' VHVybml0' . 'aW4yMDE4'));
        self::assertSame('[REDACTED] [REDACTED]', $record->message);
    }

    public function testBuildsEachServiceOnce(): void
    {
        $services = self::tcaServices([new Response(200, [], self::licenseJson())]);

        self::assertSame($services->client(), $services->client());
        self::assertSame($services->featureDiscovery(), $services->featureDiscovery());
        self::assertSame($services->logger(), $services->logger());
        self::assertSame(self::$tcaApiKey, $services->config()->apiKey);
        self::assertSame($services->submissions(), $services->submissions());
        self::assertSame($services->webhookEvents(), $services->webhookEvents());
    }

    public function testTheServicesUseTheInjectedHandler(): void
    {
        $services = self::tcaServices([new Response(200, [], self::licenseJson())]);

        self::assertSame('Crossref', $services->featureDiscovery()->refresh()->productName);
    }
}
