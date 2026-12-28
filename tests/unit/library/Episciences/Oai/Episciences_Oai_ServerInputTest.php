<?php

declare(strict_types=1);

namespace unit\library\Episciences\Oai;

use Ccsd_Oai_Server;
use Episciences_Oai_Server;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Zend_Controller_Request_HttpTestCase;

/**
 * Date filter validation, published record filtering, and request normalization in OAI-PMH.
 */
final class Episciences_Oai_ServerInputTest extends TestCase
{
    /**
     * @param array<int, Episciences_Paper> $papers
     */
    private function buildServerWithoutDb(string|false $solrResponse = false, array $papers = []): Episciences_Oai_Server
    {
        return new class ($solrResponse, $papers) extends Episciences_Oai_Server {
            /**
             * @param array<int, Episciences_Paper> $papers
             */
            public function __construct(
                private readonly string|false $solrResponse,
                private readonly array $papers
            ) {
            }

            public function exposeCheckDateFormat(mixed $date): bool
            {
                return $this->checkDateFormat($date);
            }

            /**
             * @return array<mixed>|false|int|string
             */
            public function exposeGetIds(string $method, string $format, ?string $until, ?string $from, ?string $set, ?string $token): array|false|int|string
            {
                return $this->getIds($method, $format, $until, $from, $set, $token);
            }

            #[\Override]
            protected function getTokenCachePool(): \Psr\Cache\CacheItemPoolInterface
            {
                return new ArrayAdapter();
            }

            #[\Override]
            protected function executeSolrQuery(string $queryString): string|false
            {
                return $this->solrResponse;
            }

            /**
             * @param array<int, mixed> $docIds
             * @return array<int, Episciences_Paper>
             */
            #[\Override]
            protected function loadPapersByDocIds(array $docIds): array
            {
                return $this->papers;
            }
        };
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validIsoDateProvider(): iterable
    {
        yield 'start of year' => ['2026-01-01'];
        yield 'leap day' => ['2024-02-29'];
        yield 'end of year' => ['2026-12-31'];
    }

    #[DataProvider('validIsoDateProvider')]
    public function testCheckDateFormatAcceptsValidIsoDates(string $date): void
    {
        $server = $this->buildServerWithoutDb();
        $method = new ReflectionMethod($server, 'exposeCheckDateFormat');

        self::assertTrue($method->invoke($server, $date));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDateProvider(): iterable
    {
        yield 'non-existent calendar date' => ['2026-02-30'];
        yield 'month 13' => ['2026-13-01'];
        yield 'solr suffix' => ['2026-01-01" TO *] OR *:*'];
        yield 'iso datetime' => ['2026-01-01T00:00:00Z'];
        yield 'trailing newline' => ["2026-01-01\n"];
        yield 'text' => ['not-a-date'];
        yield 'empty' => [''];
        yield 'array' => [['2026-01-01']];
    }

    #[DataProvider('invalidDateProvider')]
    public function testCheckDateFormatRejectsInvalidAndSuffixedDates(mixed $date): void
    {
        $server = $this->buildServerWithoutDb();
        $method = new ReflectionMethod($server, 'exposeCheckDateFormat');

        self::assertFalse($method->invoke($server, $date));
    }

    public function testGetIdsRejectsInvalidFromOrUntilWithoutQueryingSolr(): void
    {
        $server = $this->createPartialMock(Episciences_Oai_Server::class, ['executeSolrQuery', 'getTokenCachePool']);
        $server->method('getTokenCachePool')->willReturn(new ArrayAdapter());
        $server->expects(self::never())->method('executeSolrQuery');

        $method = new ReflectionMethod(Episciences_Oai_Server::class, 'getIds');
        $method->setAccessible(true);

        self::assertFalse($method->invoke($server, 'ListIdentifiers', 'oai_dc', null, '2026-01-01" OR *:*', null, null));
        self::assertFalse($method->invoke($server, 'ListIdentifiers', 'oai_dc', '2026-02-30', null, null, null));
    }

    public function testGetIdsSkipsUnpublishedPapersReturnedBySolr(): void
    {
        $published = $this->createMock(Episciences_Paper::class);
        $published->method('isPublished')->willReturn(true);
        $published->method('getOaiHeader')->willReturn('<header>10</header>');

        $unpublished = $this->createMock(Episciences_Paper::class);
        $unpublished->method('isPublished')->willReturn(false);
        $unpublished->expects(self::never())->method('getOaiHeader');

        $solr = json_encode([
            'response' => [
                'numFound' => 2,
                'docs' => [['docid' => 10], ['docid' => 11]],
            ],
            'nextCursorMark' => 'cursor-next',
        ]);

        $server = $this->buildServerWithoutDb($solr, [10 => $published, 11 => $unpublished]);
        $method = new ReflectionMethod($server, 'exposeGetIds');

        $result = $method->invoke($server, 'ListIdentifiers', 'oai_dc', null, null, null, null);

        self::assertSame(['<header>10</header>'], $result);
    }

    public function testSanitizeParamsDecodesStringsAndDropsArrays(): void
    {
        $result = Ccsd_Oai_Server::sanitizeParams([
            'verb' => 'Identify',
            'set' => 'journal%3Atest',
            'bad' => ['nested'],
            0 => 'numeric-key',
        ]);

        self::assertSame(['verb' => 'Identify', 'set' => 'journal:test'], $result);
    }

    public function testIsValidXmlAttributeNameAcceptsStandardNamesAndRejectsInvalidOnes(): void
    {
        self::assertTrue(Ccsd_Oai_Server::isValidXmlAttributeName('verb'));
        self::assertTrue(Ccsd_Oai_Server::isValidXmlAttributeName('metadataPrefix'));
        self::assertTrue(Ccsd_Oai_Server::isValidXmlAttributeName('resumptionToken'));

        self::assertFalse(Ccsd_Oai_Server::isValidXmlAttributeName('123'));
        self::assertFalse(Ccsd_Oai_Server::isValidXmlAttributeName('a<b'));
        self::assertFalse(Ccsd_Oai_Server::isValidXmlAttributeName('a b'));
        self::assertFalse(Ccsd_Oai_Server::isValidXmlAttributeName(''));
        self::assertFalse(Ccsd_Oai_Server::isValidXmlAttributeName('a=b'));
    }

    public function testResolveBaseUrlUsesConfiguredApplicationUrl(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setHeader('Host', 'rogue.example.org');
        $request->setPathInfo('/oai');

        $resolved = Ccsd_Oai_Server::resolveBaseUrl($request);

        self::assertSame(rtrim(APPLICATION_URL, '/') . '/oai', $resolved);
        self::assertStringNotContainsString('rogue.example.org', $resolved);
    }
}
