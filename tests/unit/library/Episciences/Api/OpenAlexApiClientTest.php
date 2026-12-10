<?php

namespace unit\library\Episciences\Api;

use Episciences\Api\OpenAlexApiClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Unit tests for OpenAlexApiClient.
 */
class OpenAlexApiClientTest extends TestCase
{
    private function makeGuzzle(string $body, int $status = 200): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([new Response($status, [], $body)]))]);
    }

    private function makeClient(?Client $guzzle = null, ?ArrayAdapter $cache = null): OpenAlexApiClient
    {
        return new OpenAlexApiClientNoSleep(
            $guzzle ?? $this->makeGuzzle('{}'),
            $cache ?? new ArrayAdapter(),
            new NullLogger()
        );
    }

    // -------------------------------------------------------------------------
    // formatAuthors()
    // -------------------------------------------------------------------------

    public function testFormatAuthors_Empty_ReturnsEmptyString(): void
    {
        $this->assertEquals('', $this->makeClient()->formatAuthors([]));
    }

    public function testFormatAuthors_SingleAuthorNoOrcid_ReturnsName(): void
    {
        $authors = [['raw_author_name' => 'Alice Bob']];
        $this->assertEquals('Alice Bob', $this->makeClient()->formatAuthors($authors));
    }

    public function testFormatAuthors_MultipleAuthors_SemicolonSeparated(): void
    {
        $authors = [
            ['raw_author_name' => 'Alice Bob'],
            ['raw_author_name' => 'Carol Dan'],
        ];
        $this->assertEquals('Alice Bob; Carol Dan', $this->makeClient()->formatAuthors($authors));
    }

    public function testFormatAuthors_WithOrcid_StripsPrefix(): void
    {
        $authors = [[
            'raw_author_name' => 'Alice Bob',
            'author' => ['orcid' => 'https://orcid.org/0000-0001-2345-6789'],
        ]];
        $result = $this->makeClient()->formatAuthors($authors);
        $this->assertEquals('Alice Bob, 0000-0001-2345-6789', $result);
    }

    /**
     * Last author must NOT have a trailing semicolon.
     */
    public function testBugFix_004_NoTrailingSemicolon(): void
    {
        $authors = [
            ['raw_author_name' => 'First Author'],
            ['raw_author_name' => 'Last Author'],
        ];
        $result = $this->makeClient()->formatAuthors($authors);
        $this->assertStringEndsWith('Last Author', $result, 'Last author must not have trailing semicolon');
        $this->assertStringNotContainsString('Last Author;', $result);
    }

    // -------------------------------------------------------------------------
    // formatPages()
    // -------------------------------------------------------------------------

    /**
     * Null last-page must produce "fp" not "fp-".
     */
    public function testBugFix_003_NullLastPage_NoTrailingDash(): void
    {
        $result = $this->makeClient()->formatPages('10', null);
        $this->assertEquals('10', $result, 'null lp should return just fp, not "fp-"');
        $this->assertStringNotContainsString('-', $result);
    }

    public function testFormatPages_BothNull_ReturnsEmpty(): void
    {
        $this->assertEquals('', $this->makeClient()->formatPages(null, null));
    }

    public function testFormatPages_SameFirstAndLast_ReturnsSingle(): void
    {
        $this->assertEquals('10', $this->makeClient()->formatPages('10', '10'));
    }

    public function testFormatPages_DifferentPages_ReturnsDashSeparated(): void
    {
        $this->assertEquals('10-20', $this->makeClient()->formatPages('10', '20'));
    }

    // -------------------------------------------------------------------------
    // removeHalString()
    // -------------------------------------------------------------------------

    public function testRemoveHalString_UnwantedHalString_ReturnsEmpty(): void
    {
        $unwanted = 'HAL (Le Centre pour la Communication Scientifique Directe)';
        $this->assertEquals('', $this->makeClient()->removeHalString($unwanted));
    }

    public function testRemoveHalString_OtherString_Unchanged(): void
    {
        $this->assertEquals('Nature', $this->makeClient()->removeHalString('Nature'));
    }

    // -------------------------------------------------------------------------
    // resolveBestOaInfo()
    // -------------------------------------------------------------------------

    public function testResolveBestOaInfo_BestOaLocation_ReturnsBestOa(): void
    {
        $bestOa = ['source' => ['display_name' => 'PLOS ONE'], 'landing_page_url' => 'https://example.com'];
        $result = $this->makeClient()->resolveBestOaInfo(null, [], $bestOa);

        $this->assertIsArray($result);
        $this->assertEquals('PLOS ONE', $result['source_title']);
    }

    public function testResolveBestOaInfo_NoLocations_ReturnsEmptyString(): void
    {
        $result = $this->makeClient()->resolveBestOaInfo(null, [], null);
        $this->assertEquals('', $result);
    }

    // -------------------------------------------------------------------------
    // fetchMetadata() cache behaviour
    // -------------------------------------------------------------------------

    public function testFetchMetadata_CacheMiss_CallsApiAndStoresResult(): void
    {
        $body  = json_encode(['type_crossref' => 'journal-article', 'title' => 'Test']);
        $cache = new ArrayAdapter();
        $api = $this->makeClient($this->makeGuzzle($body), $cache);

        $result = $api->fetchMetadata('10.1234/test');
        $this->assertIsArray($result);
        $this->assertEquals('Test', $result['title']);
    }

    public function testFetchMetadata_CacheHit_NoApiCall(): void
    {
        $body  = json_encode(['title' => 'Cached Title']);
        $cache = new ArrayAdapter();

        // Populate cache
        $api1 = $this->makeClient($this->makeGuzzle($body), $cache);
        $api1->fetchMetadata('10.1234/cached');

        // Second client with empty mock — would fail if API is called
        $api2 = $this->makeClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), $cache);
        $result = $api2->fetchMetadata('10.1234/cached');

        $this->assertIsArray($result);
        $this->assertEquals('Cached Title', $result['title']);
    }

    /**
     * The requested URL must carry api_key only when OPENALEX_APIKEY is a non-empty string;
     * an empty key must never be sent as a query parameter.
     */
    public function testFetchMetadata_UrlReflectsApiKeyConstantState(): void
    {
        if (!defined('OPENALEX_APIURL')) {
            $this->markTestSkipped('OPENALEX_APIURL constant not available in test env');
        }

        $history = [];
        $handlerStack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $handlerStack->push(Middleware::history($history));
        $guzzle = new Client(['handler' => $handlerStack]);

        $this->makeClient($guzzle)->fetchMetadata('10.1234/apikeytest');

        $requestedUrl = (string) $history[0]['request']->getUri();

        if (defined('OPENALEX_APIKEY') && (string) constant('OPENALEX_APIKEY') !== '') {
            $this->assertStringContainsString('api_key=' . constant('OPENALEX_APIKEY'), $requestedUrl);
        } else {
            $this->assertStringNotContainsString('api_key=', $requestedUrl);
        }
    }

    public function testFetchMetadata_DoiSpellingsShareOneRequest(): void
    {
        $history      = [];
        $handlerStack = HandlerStack::create(new MockHandler([new Response(200, [], '{"title":"T"}')]));
        $handlerStack->push(Middleware::history($history));
        $api = $this->makeClient(new Client(['handler' => $handlerStack]), new ArrayAdapter(0, false));

        $this->assertSame('T', $api->fetchMetadata('10.1007/ABC')['title'] ?? null);
        $this->assertSame('T', $api->fetchMetadata('https://doi.org/10.1007/abc')['title'] ?? null);
        $this->assertCount(1, $history);
    }

    public function testFetchMetadata_InvalidJson_ReturnsNullAndIsNotCached(): void
    {
        $cache = new ArrayAdapter(0, false);
        $api = $this->makeClient($this->makeGuzzle('not json'), $cache);

        $this->assertNull($api->fetchMetadata('10.1234/bad'));
        $this->assertSame([], array_filter($cache->getValues()));
    }

    public function testFetchMetadata_HttpError_ReturnsNullAndLogsNoUrl(): void
    {
        $handler = new TestHandler();
        $api = new OpenAlexApiClientNoSleep($this->makeGuzzle('{}', 500), new ArrayAdapter(), new Logger('t', [$handler]));

        $this->assertNull($api->fetchMetadata('10.1234/err'));
        $this->assertTrue($handler->hasErrorThatContains('OpenAlex API error for DOI 10.1234/err (HTTP 500)'));
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString('api_key', $record->message);
            $this->assertStringNotContainsString('mailto', $record->message);
        }
    }

    // -------------------------------------------------------------------------
    // resolveWorkId() / fetchCitingWorks()
    // -------------------------------------------------------------------------

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> requests sent by makeHistoryGuzzle() clients */
    private array $history = [];

    /**
     * @param list<Response> $responses
     */
    private function makeHistoryGuzzle(array $responses): Client
    {
        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::history($this->history));
        return new Client(['handler' => $handlerStack]);
    }

    public function testResolveWorkId_Found_ReturnsShortIdAndCaches(): void
    {
        $cache = new ArrayAdapter(0, false);
        $api = $this->makeClient($this->makeHistoryGuzzle([new Response(200, [], '{"id":"https://openalex.org/W42"}')]), $cache);

        $this->assertSame('W42', $api->resolveWorkId('10.1234/Found'));
        $this->assertSame('W42', $api->resolveWorkId('doi:10.1234/found'));
        $this->assertCount(1, $this->history);
        $this->assertStringContainsString('doi:10.1234/Found', rawurldecode((string) $this->history[0]['request']->getUri()));
    }

    public function testResolveWorkId_NotFound_ReturnsEmptyStringAndIsNotCached(): void
    {
        // A paper just published is indexed by OpenAlex a few days later: ask again on the next run.
        $api = $this->makeClient($this->makeHistoryGuzzle([
            new Response(404, [], 'not found'),
            new Response(200, [], '{"id":"https://openalex.org/W9"}'),
        ]), new ArrayAdapter(0, false));

        $this->assertSame('', $api->resolveWorkId('10.1234/new'));
        $this->assertSame('W9', $api->resolveWorkId('10.1234/new'));
        $this->assertCount(2, $this->history);
    }

    public function testDoiWithReservedCharacters_EncodedInPath_QueryKept(): void
    {
        $api = $this->makeClient($this->makeHistoryGuzzle([
            new Response(200, [], '{"id":"https://openalex.org/W5"}'),
            new Response(200, [], '{"title":"Old"}'),
        ]), new ArrayAdapter(0, false));

        $api->resolveWorkId('10.1002/(SICI)1097#x?y&z');
        $api->fetchMetadata('10.1002/(SICI)1097#x?y&z');

        foreach ($this->history as $entry) {
            $uri = $entry['request']->getUri();
            $this->assertSame('', $uri->getFragment());
            $this->assertStringContainsString('1097%23x%3Fy%26z', $uri->getPath());
            parse_str($uri->getQuery(), $query);
            $this->assertArrayHasKey('select', $query);
            $this->assertArrayHasKey('mailto', $query);
        }
    }

    public function testFetchMetadata_SelectsOpenAlexType(): void
    {
        $api = $this->makeClient($this->makeHistoryGuzzle([new Response(200, [], '{"title":"T"}')]));

        $api->fetchMetadata('10.1234/type');

        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        $this->assertContains('type', explode(',', (string) $query['select']));
    }

    public function testConnectionError_LogsCurlCauseWithoutUrl(): void
    {
        $handler = new TestHandler();
        $request = new Request('GET', 'https://api.openalex.org/works/doi:10.1/a?api_key=secret');
        $api = new OpenAlexApiClientNoSleep(new Client(['handler' => HandlerStack::create(new MockHandler([
            new ConnectException('cURL error 28: timed out for https://api.openalex.org/works?api_key=secret', $request, null, [
                'errno' => 28,
                'error' => 'Operation timed out after 30001 milliseconds',
            ]),
        ]))]), new ArrayAdapter(), new Logger('t', [$handler]));

        $this->assertNull($api->resolveWorkId('10.1/a'));
        $this->assertTrue($handler->hasErrorThatContains('(cURL 28: Operation timed out after 30001 milliseconds)'));
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString('secret', $record->message);
        }
    }

    public function testResolveWorkId_ServerError_ReturnsNullAndIsNotCached(): void
    {
        $api = $this->makeClient($this->makeHistoryGuzzle([
            new Response(500, [], 'boom'),
            new Response(200, [], '{"id":"https://openalex.org/W7"}'),
        ]), new ArrayAdapter(0, false));

        $this->assertNull($api->resolveWorkId('10.1234/flaky'));
        $this->assertSame('W7', $api->resolveWorkId('10.1234/flaky'));
    }

    public function testFetchCitingWorks_TwoPages_FollowsCursorAndCachesTheList(): void
    {
        $api = $this->makeClient($this->makeHistoryGuzzle([
            new Response(200, [], json_encode(['meta' => ['next_cursor' => 'c2'], 'results' => [['id' => 'https://openalex.org/W2', 'doi' => null, 'title' => 'One']]])),
            new Response(200, [], json_encode(['meta' => ['next_cursor' => 'c3'], 'results' => [['id' => 'https://openalex.org/W3', 'doi' => null, 'title' => 'Two']]])),
            new Response(200, [], json_encode(['meta' => ['next_cursor' => null], 'results' => []])),
        ]), new ArrayAdapter(0, false));

        $works = $api->fetchCitingWorks('W1');

        $this->assertSame(['One', 'Two'], array_column($works ?? [], 'title'));
        $this->assertSame($works, $api->fetchCitingWorks('W1'));
        $this->assertCount(3, $this->history);

        parse_str($this->history[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('cites:W1', $query['filter']);
        $this->assertSame('c2', $query['cursor']);
        $this->assertStringContainsString('doi', $query['select']);
        $this->assertStringEndsNotWith('/', $this->history[0]['request']->getUri()->getPath());
    }

    public function testFetchCitingWorks_ListCachedOneWeekOnly(): void
    {
        $clock = new MockClock();
        $page  = static fn (string $title): Response => new Response(200, [], (string) json_encode([
            'meta' => ['next_cursor' => null], 'results' => [['id' => 'https://openalex.org/W2', 'doi' => null, 'title' => $title]],
        ]));
        $api = $this->makeClient($this->makeHistoryGuzzle([$page('Before'), $page('After')]), new ArrayAdapter(0, false, 0, 0, $clock));

        $this->assertSame(['Before'], array_column($api->fetchCitingWorks('W1') ?? [], 'title'));
        $clock->sleep(6 * 24 * 3600);
        $this->assertSame(['Before'], array_column($api->fetchCitingWorks('W1') ?? [], 'title'));
        $clock->sleep(2 * 24 * 3600);
        $this->assertSame(['After'], array_column($api->fetchCitingWorks('W1') ?? [], 'title'));
    }

    public function testFetchCitingWorks_NoCitingWork_ReturnsEmptyList(): void
    {
        $api = $this->makeClient($this->makeGuzzle(json_encode(['meta' => ['next_cursor' => null], 'results' => []])), new ArrayAdapter(0, false));

        $this->assertSame([], $api->fetchCitingWorks('W1'));
    }

    public function testFetchCitingWorks_ErrorOnSecondPage_ReturnsNullAndCachesNothing(): void
    {
        $cache = new ArrayAdapter(0, false);
        $api = $this->makeClient(new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['meta' => ['next_cursor' => 'c2'], 'results' => [['id' => 'https://openalex.org/W2', 'doi' => 'https://doi.org/10.1/x']]])),
            new Response(500, [], 'boom'),
        ]))]), $cache);

        $this->assertNull($api->fetchCitingWorks('W1'));
        $this->assertSame([], array_filter($cache->getValues()));
    }

    public function testFetchCitingWorks_PrefillsMetadataCacheWithoutOverwriting(): void
    {
        $cache = new ArrayAdapter(0, false);
        // Existing metadata entry for 10.1/known
        $this->makeClient($this->makeGuzzle('{"title":"Known before"}'), $cache)->fetchMetadata('10.1/known');

        $api = $this->makeClient($this->makeGuzzle(json_encode(['meta' => ['next_cursor' => null], 'results' => [
            ['id' => 'https://openalex.org/W2', 'doi' => 'https://doi.org/10.1/New', 'title' => 'New work'],
            ['id' => 'https://openalex.org/W3', 'doi' => 'https://doi.org/10.1/known', 'title' => 'Known from cites'],
        ]])), $cache);
        $api->fetchCitingWorks('W1');

        // No HTTP response left: any request would throw
        $offline = $this->makeClient(new Client(['handler' => HandlerStack::create(new MockHandler([]))]), $cache);
        $this->assertSame('New work', $offline->fetchMetadata('10.1/new')['title'] ?? null);
        $this->assertSame('Known before', $offline->fetchMetadata('10.1/known')['title'] ?? null);
    }

    public function testCitingWorksRequests_NeverLogApiKey(): void
    {
        $handler = new TestHandler();
        $api = new OpenAlexApiClientNoSleep(new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(500, [], 'boom'),
            new Response(429, [], 'slow down'),
            new Response(429, [], 'slow down'),
            new Response(429, [], 'slow down'),
        ]))]), new ArrayAdapter(), new Logger('t', [$handler]));

        $api->resolveWorkId('10.1234/a');
        $api->fetchCitingWorks('W1');

        $this->assertNotEmpty($handler->getRecords());
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString('api_key', $record->message);
            $this->assertStringNotContainsString('http', $record->message);
        }
    }
}

/**
 * Test double: no proactive throttle.
 */
class OpenAlexApiClientNoSleep extends OpenAlexApiClient
{
    protected function throttle(): void
    {
    }

    protected function backoff(int $seconds): void
    {
    }
}
