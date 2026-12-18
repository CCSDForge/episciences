<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca;

use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\FeatureDiscovery;
use Episciences\Tca\Request\SimilarityRequest;
use Episciences\Tca\Request\ViewSettings;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\FeatureDiscovery
 */
final class FeatureDiscoveryTest extends TestCase
{
    use TcaTestTrait;

    private ?TestHandler $logs = null;

    public function testCachesTheFeatures(): void
    {
        // A single answer queued: a second call to Turnitin would fail
        $discovery = $this->discovery([new Response(200, [], self::licenseJson())]);

        $first = $discovery->get();
        $second = $discovery->get();

        self::assertSame('Crossref', $second->productName);
        self::assertEquals($first, $second);
    }

    public function testTheCachedLicenseNeverCallsTurnitin(): void
    {
        // A single answer queued: cachedFeatures() must not consume it, get() does, and shares its cache
        $services = self::tcaServices([new Response(200, [], self::licenseJson())]);

        self::assertNull($services->cachedFeatures());

        $fetched = $services->featureDiscovery()->get();
        $cached = $services->cachedFeatures();

        self::assertInstanceOf(FeaturesEnabled::class, $cached);
        self::assertSame($fetched->productName, $cached->productName);
    }

    public function testRefreshCallsTurnitinAgain(): void
    {
        $discovery = $this->discovery([
            new Response(200, [], self::licenseJson()),
            new Response(200, [], self::licenseJson(['product_name' => 'Crossref v2'])),
        ]);

        $discovery->get();

        self::assertSame('Crossref v2', $discovery->refresh()->productName);
        self::assertSame('Crossref v2', $discovery->get()->productName);
    }

    public function testLogsAnErrorWhenTheEulaIsRequired(): void
    {
        $discovery = $this->discovery([new Response(200, [], self::licenseJson(['tenant' => ['require_eula' => true]]))]);

        self::assertTrue($discovery->refresh()->requireEula);
        self::assertTrue($this->logs()->hasErrorThatContains('require_eula'));
    }

    public function testAdaptKeepsTheLicensedRepositoriesAndWarns(): void
    {
        $discovery = $this->discovery([]);
        $features = $this->features('{"similarity":{"generation_settings":{"search_repositories":["INTERNET","CROSSREF"]},"view_settings":{}}}');

        $adapted = $discovery->adapt($features, new SimilarityRequest(viewSettings: new ViewSettings(false, false, false, 0)));

        self::assertSame(['INTERNET', 'CROSSREF'], $adapted->searchRepositories);
        self::assertTrue($this->logs()->hasWarningThatContains('does not cover'));
    }

    public function testAdaptLeavesAFullyLicensedRequestAlone(): void
    {
        $discovery = $this->discovery([]);
        $request = new SimilarityRequest();

        self::assertSame($request->searchRepositories, $discovery->adapt($this->features(self::licenseJson()), $request)->searchRepositories);
        self::assertFalse($this->logs()->hasWarningRecords());
    }

    public function testAdaptKeepsTheRequestWhenNoRepositoryIsLicensed(): void
    {
        $discovery = $this->discovery([]);

        self::assertSame(['INTERNET'], $discovery->adapt($this->features('{}'), new SimilarityRequest(['INTERNET']))->searchRepositories);
    }

    private function logs(): TestHandler
    {
        self::assertInstanceOf(TestHandler::class, $this->logs);

        return $this->logs;
    }

    /**
     * @param list<Response> $queue
     */
    private function discovery(array $queue): FeatureDiscovery
    {
        $this->logs = new TestHandler();

        return self::tcaServices($queue, new Logger('tca', [$this->logs]))->featureDiscovery();
    }

    private function features(string $json): FeaturesEnabled
    {
        return FeaturesEnabled::fromPayload(Payload::fromJson($json));
    }
}
