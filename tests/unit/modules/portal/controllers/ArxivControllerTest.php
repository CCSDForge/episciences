<?php

declare(strict_types=1);

namespace unit\modules\portal\controllers;

use ArxivController;
use Episciences_Paper;
use Episciences_Review;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;

require_once APPLICATION_PATH . '/modules/portal/controllers/ArxivController.php';

/**
 * Caching, limit validation and active-journal filtering of ArxivController::bibfeedAction().
 */
final class ArxivControllerTest extends ControllerTestCase
{
    /** @var list<array<string, mixed>> */
    public static array $recordedSettings = [];

    /** @var list<Episciences_Paper> */
    public static array $papers = [];

    /** @var array<int, Episciences_Review|null> */
    public static array $reviews = [];

    public static ?ArrayAdapter $sharedCache = null;

    protected function setUp(): void
    {
        self::$recordedSettings = [];
        self::$papers = [];
        self::$reviews = [];
        self::$sharedCache = new ArrayAdapter(0, false);
    }

    private function makePaper(int $paperId, string $arxivId, int $rvid): Episciences_Paper
    {
        $paper = new Episciences_Paper();
        $paper->setDocid($paperId);
        $paper->setPaperid($paperId);
        $paper->setIdentifier($arxivId);
        $paper->setRvid($rvid);
        $paper->setVid(0);
        $paper->setSid(0);
        $paper->setPublication_date('2026-01-15 10:00:00');
        $paper->setDoi('10.1234/test.' . $paperId);

        return $paper;
    }

    private function makeReview(int $rvid, string $code, string $name, int $status): Episciences_Review
    {
        $review = new Episciences_Review();
        $review->setRvid($rvid);
        $review->setCode($code);
        $review->setName($name);
        $review->setStatus($status);

        return $review;
    }

    public function testBibfeedSkipsInactiveJournalsAndCachesXml(): void
    {
        self::$papers = [
            $this->makePaper(101, '2601.00001', 1),
            $this->makePaper(102, '2601.00002', 2),
        ];
        self::$reviews = [
            1 => $this->makeReview(1, 'activejournal', 'Active Journal', Episciences_Review::STATUS_VALID),
            2 => $this->makeReview(2, 'inactivejournal', 'Inactive Journal', Episciences_Review::STATUS_NOTVALID),
        ];

        $first = $this->dispatch(TestableArxivController::class, 'bibfeed', $this->getRequest());

        self::assertSame(200, $first->statusCode());
        self::assertSame('text/xml; charset=utf-8', $first->header('Content-Type'));
        $body = $first->body();
        self::assertStringContainsString('arXiv:2601.00001', $body);
        self::assertStringNotContainsString('arXiv:2601.00002', $body);
        self::assertCount(1, self::$recordedSettings);
        self::assertSame(1000, self::$recordedSettings[0]['limit'] ?? null);

        // Second call hits cache
        $second = $this->dispatch(TestableArxivController::class, 'bibfeed', $this->getRequest());
        self::assertSame($body, $second->body());
        self::assertCount(1, self::$recordedSettings);
    }

    public function testBibfeedServesEveryLimitOtherThanAllFromTheDefaultFeed(): void
    {
        self::$sharedCache = new ArrayAdapter(0, false);

        foreach ([['50'], '999999', '1', 'abc'] as $limit) {
            $request = $this->getRequest();
            $request->setParam('limit', $limit);
            $this->dispatch(TestableArxivController::class, 'bibfeed', $request);
        }

        // Built once with the default limit, then served from the cache
        self::assertCount(1, self::$recordedSettings);
        self::assertSame(ArxivController::DEFAULT_LIMIT, self::$recordedSettings[0]['limit'] ?? null);

        $requestAll = $this->getRequest();
        $requestAll->setParam('limit', 'all');
        $this->dispatch(TestableArxivController::class, 'bibfeed', $requestAll);
        self::assertCount(2, self::$recordedSettings);
        self::assertArrayNotHasKey('limit', self::$recordedSettings[1]);
    }
}

final class TestableArxivController extends ArxivController
{
    #[\Override]
    protected function getFeedCache(): CacheItemPoolInterface
    {
        return ArxivControllerTest::$sharedCache ?? new ArrayAdapter(0, false);
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<Episciences_Paper>
     */
    #[\Override]
    protected function loadPapers(array $settings): array
    {
        ArxivControllerTest::$recordedSettings[] = $settings;
        return ArxivControllerTest::$papers;
    }

    #[\Override]
    protected function loadReview(int $journalId): ?Episciences_Review
    {
        return ArxivControllerTest::$reviews[$journalId] ?? null;
    }
}
