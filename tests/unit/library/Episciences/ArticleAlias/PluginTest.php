<?php

declare(strict_types=1);

namespace unit\library\Episciences\ArticleAlias;

use Episciences_ArticleAlias_Plugin;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Controller_Front;
use Zend_Controller_Request_Http;
use Zend_Controller_Router_Rewrite;

/**
 * The /articles/... aliases are addressed by paper id, while PaperController expects a
 * docid: these tests cover the translation done by Episciences_ArticleAlias_Plugin.
 *
 * The database lookup is stubbed out, so only the routing side is exercised here.
 */
final class PluginTest extends TestCase
{
    private const PAPER_ID = '18700';
    private const PUBLISHED_DOC_ID = 18732;

    private ReflectionProperty $currentRoute;
    private mixed $previousRoute;

    protected function setUp(): void
    {
        // Routing a request changes the router's current route: restore it for the next tests
        $this->currentRoute = new ReflectionProperty(Zend_Controller_Router_Rewrite::class, '_currentRoute');
        $this->currentRoute->setAccessible(true);
        $this->previousRoute = $this->currentRoute->getValue($this->router());
    }

    protected function tearDown(): void
    {
        $this->currentRoute->setValue($this->router(), $this->previousRoute);
    }

    /**
     * @dataProvider aliasedPathProvider
     */
    public function testPaperIdIsReplacedByThePublishedDocId(string $path): void
    {
        $request = $this->route($path);

        $this->plugin()->routeShutdown($request);

        self::assertSame(self::PUBLISHED_DOC_ID, $request->getParam('id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function aliasedPathProvider(): array
    {
        return [
            'view' => ['/articles/' . self::PAPER_ID],
            'download' => ['/articles/' . self::PAPER_ID . '/download'],
            'view, language prefix' => ['/en/articles/' . self::PAPER_ID],
            'download, language prefix' => ['/fr/articles/' . self::PAPER_ID . '/download'],
            'review report' => ['/articles/' . self::PAPER_ID . '/review'],
            'review report, language prefix' => ['/en/articles/' . self::PAPER_ID . '/review'],
        ];
    }

    /**
     * The legacy URLs address a given version and must keep serving it.
     *
     * @dataProvider legacyPathProvider
     */
    public function testLegacyRoutesAreLeftUntouched(string $path): void
    {
        $request = $this->route($path);

        $this->plugin()->routeShutdown($request);

        self::assertSame(self::PAPER_ID, $request->getParam('id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function legacyPathProvider(): array
    {
        return [
            'view' => ['/' . self::PAPER_ID],
            'pdf' => ['/' . self::PAPER_ID . '/pdf'],
            'csl' => ['/' . self::PAPER_ID . '/csl'],
            'review report' => ['/' . self::PAPER_ID . '/review'],
        ];
    }

    /**
     * An id that is not the paper id of a published paper is a docid, or does not exist at
     * all: either way PaperController is left to deal with it.
     */
    public function testUnresolvedIdIsLeftUntouched(): void
    {
        $request = $this->route('/articles/' . self::PAPER_ID);

        $this->plugin(0)->routeShutdown($request);

        self::assertSame(self::PAPER_ID, $request->getParam('id'));
    }

    /**
     * @return Zend_Controller_Request_Http the routed request, as the front controller
     *                                      hands it over to the plugin
     */
    private function route(string $path): Zend_Controller_Request_Http
    {
        $request = new Zend_Controller_Request_Http('http://localhost' . $path);
        $this->router()->route($request);

        return $request;
    }

    private function router(): Zend_Controller_Router_Rewrite
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();

        if (!$router instanceof Zend_Controller_Router_Rewrite) {
            self::fail('The front controller router is not a Zend_Controller_Router_Rewrite');
        }

        return $router;
    }

    private function plugin(int $publishedDocId = self::PUBLISHED_DOC_ID): Episciences_ArticleAlias_Plugin
    {
        return new class ($publishedDocId) extends Episciences_ArticleAlias_Plugin {
            public function __construct(private readonly int $publishedDocId)
            {
            }

            protected function getPublishedDocId(int $paperId): int
            {
                return $this->publishedDocId;
            }
        };
    }
}