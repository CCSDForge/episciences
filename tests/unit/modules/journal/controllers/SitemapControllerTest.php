<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Psr\Cache\CacheItemPoolInterface;
use SitemapController;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;

require_once APPLICATION_PATH . '/modules/journal/controllers/SitemapController.php';

/**
 * Caching, headers and XML output of SitemapController::indexAction().
 */
final class SitemapControllerTest extends ControllerTestCase
{
    /** @var list<string> */
    public static array $fetchedQueries = [];

    public static string|false $solrData = false;

    public static ?ArrayAdapter $sharedCache = null;

    protected function setUp(): void
    {
        self::$fetchedQueries = [];
        self::$solrData = false;
        self::$sharedCache = new ArrayAdapter(0, false);
    }

    public function testIndexActionOutputsEscapedXmlForPositiveDocIdsAndCachesEntries(): void
    {
        self::$solrData = json_encode([
            'response' => [
                'docs' => [
                    ['docid' => 42],
                    ['docid' => '0'],
                    ['docid' => 'bad<tag>'],
                    ['docid' => 99],
                ],
            ],
        ]);

        $first = $this->dispatch(TestableSitemapController::class, 'index', $this->getRequest());

        self::assertSame(200, $first->statusCode());
        self::assertSame('text/xml; charset=utf-8', $first->header('Content-Type'));
        $body = $first->body();
        self::assertStringContainsString('<loc>' . htmlspecialchars(APPLICATION_URL . '/42', ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>', $body);
        self::assertStringContainsString('<loc>' . htmlspecialchars(APPLICATION_URL . '/99', ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>', $body);
        self::assertStringNotContainsString('bad<tag>', $body);
        self::assertStringNotContainsString(APPLICATION_URL . '/0', $body);
        self::assertCount(1, self::$fetchedQueries);

        // Second request must be served from cache without calling Solr again
        self::$solrData = json_encode(['response' => ['docs' => [['docid' => 1000]]]]);
        $second = $this->dispatch(TestableSitemapController::class, 'index', $this->getRequest());

        self::assertCount(1, self::$fetchedQueries);
        self::assertStringContainsString('/42</loc>', $second->body());
        self::assertStringNotContainsString('/1000</loc>', $second->body());
    }

    public function testFailedBackendFetchIsNotCached(): void
    {
        self::$solrData = false;
        $this->dispatch(TestableSitemapController::class, 'index', $this->getRequest());
        self::assertCount(1, self::$fetchedQueries);

        self::$solrData = json_encode(['error' => ['msg' => 'Temporary Solr error']]);
        $this->dispatch(TestableSitemapController::class, 'index', $this->getRequest());
        self::assertCount(2, self::$fetchedQueries);

        self::$solrData = json_encode(['response' => ['docs' => [['docid' => 77]]]]);
        $second = $this->dispatch(TestableSitemapController::class, 'index', $this->getRequest());
        self::assertCount(3, self::$fetchedQueries);
        self::assertStringContainsString('/77</loc>', $second->body());
    }
}

final class TestableSitemapController extends SitemapController
{
    #[\Override]
    protected function getSitemapCache(): CacheItemPoolInterface
    {
        return SitemapControllerTest::$sharedCache ?? new ArrayAdapter(0, false);
    }

    #[\Override]
    protected function fetchSitemapResponse(string $query): string|false
    {
        SitemapControllerTest::$fetchedQueries[] = $query;
        return SitemapControllerTest::$solrData;
    }
}
