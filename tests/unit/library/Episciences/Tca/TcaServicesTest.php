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
use Episciences\Tca\Messenger\FailedCheckListener;
use Episciences\Tca\Messenger\Handler\CheckSimilarityHandler;
use Episciences\Tca\Messenger\Handler\PdfStatusHandler;
use Episciences\Tca\Messenger\Handler\SimilarityCompletedHandler;
use Episciences\Tca\Messenger\Handler\SubmissionCompletedHandler;
use Episciences\Tca\Messenger\TcaTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Tca\Messenger\InMemoryMaintenanceSwitch;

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

    public function testWiresAHandlerForEachMessageOfTheQueue(): void
    {
        $maintenance = new InMemoryMaintenanceSwitch();
        $services = new TcaServices(
            self::tcaConfig(),
            new NullLogger(),
            queue: self::queueOver(new SpyMessageBus()),
            maintenance: $maintenance
        );

        $handlers = $services->handlers();

        self::assertSame(TcaTransport::messageClasses(), array_keys($handlers));

        self::assertSame(
            [CheckSimilarityHandler::class, SubmissionCompletedHandler::class, SimilarityCompletedHandler::class, PdfStatusHandler::class],
            array_map(static fn(array $list): string => is_object($list[0]) ? $list[0]::class : '', array_values($handlers))
        );

        self::assertInstanceOf(FailedCheckListener::class, $services->failedCheckListener());
        self::assertSame($maintenance, $services->maintenance());
    }

    public function testTheMaintenanceFlagLivesInTheApplicationCache(): void
    {
        $switch = (new TcaServices(self::tcaConfig()))->maintenance();

        self::assertInstanceOf(\Episciences\Tca\Maintenance\FileMaintenanceSwitch::class, $switch);
        self::assertSame(rtrim((string)TcaServices::cacheDirectory(), '/') . '/tca.maintenance', $switch->path());
    }

    public function testTheServicesUseTheInjectedHandler(): void
    {
        $services = self::tcaServices([new Response(200, [], self::licenseJson())]);

        self::assertSame('Crossref', $services->featureDiscovery()->refresh()->productName);
    }
}
