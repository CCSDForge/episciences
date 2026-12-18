<?php

declare(strict_types=1);

namespace unit\library\Episciences\Repositories;

use Ccsd_Error;
use Ccsd_Oai_Client;
use Ccsd_Oai_ServerErrorException;
use Episciences\Repositories\OaiAccess;
use Episciences_Oai_Client;
use Episciences_PapersManager;
use Episciences_Repositories;
use Episciences_Repositories_ArXiv_DataciteFallback;
use Episciences_Repositories_ArXiv_SubmissionHooks;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Zend_Registry;

/**
 * OAI-PMH access shared by the submission, the update of the metadata and the editing of the version:
 * request options and fallback source (DataCite for arXiv)
 */
final class OaiAccessTest extends TestCase
{
    private const ARXIV_ID = '2602.07473';

    private const OAI_RECORD = '<?xml version="1.0"?><OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/"><GetRecord>'
        . '<record><header><identifier>oai:arXiv.org:2602.07473</identifier></header><metadata>'
        . '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        . '<dc:title>From arXiv</dc:title><dc:type>text</dc:type></oai_dc:dc></metadata></record></GetRecord></OAI-PMH>';

    /** @var array<int, array<string, mixed>> */
    private array $dataciteHistory = [];
    private bool $hadSources = false;
    private mixed $previousSources = null;
    private mixed $previousRepositoriesCache = null;
    private bool $repositoriesSeeded = false;

    protected function tearDown(): void
    {
        OaiAccess::setClientFactory(null);
        Episciences_Repositories_ArXiv_DataciteFallback::setHttpClient(null);
        Episciences_Repositories_ArXiv_DataciteFallback::setEnabled(null);

        if ($this->repositoriesSeeded) {
            if ($this->hadSources) {
                Zend_Registry::set('metadataSources', $this->previousSources);
            } else {
                Zend_Registry::getInstance()->offsetUnset('metadataSources');
            }
            $cache = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
            $cache->setValue(null, $this->previousRepositoriesCache);
        }

        parent::tearDown();
    }

    public function testArxivClientGetsTheRequestOptionsOfArxiv(): void
    {
        $oai = new Episciences_Oai_Client('https://oai.example.org/oai', 'xml', 'episciences-test');

        OaiAccess::configureClient($oai, (int)Episciences_Repositories::ARXIV_REPO_ID);

        self::assertSame(Episciences_Repositories_ArXiv_SubmissionHooks::OAI_MAX_ATTEMPTS, $this->property($oai, 'maxAttempts'));
        self::assertSame(Episciences_Repositories_ArXiv_SubmissionHooks::OAI_REQUEST_TIMEOUT, $this->property($oai, 'requestTimeout'));
        self::assertSame(Episciences_Repositories_ArXiv_SubmissionHooks::OAI_CONNECT_TIMEOUT, $this->property($oai, 'connectTimeout'));
    }

    public function testOtherRepositoriesKeepTheDefaultRequestOptions(): void
    {
        $oai = new Episciences_Oai_Client('https://oai.example.org/oai', 'xml', 'episciences-test');

        OaiAccess::configureClient($oai, (int)Episciences_Repositories::HAL_REPO_ID);

        self::assertSame(1, $this->property($oai, 'maxAttempts'));
        self::assertSame(Ccsd_Oai_Client::REQUEST_TIMEOUT, $this->property($oai, 'requestTimeout'));
        self::assertSame(Ccsd_Oai_Client::CONNECT_TIMEOUT, $this->property($oai, 'connectTimeout'));
    }

    public function testFallbackReadsDataciteAfterATransientFailureOfArxiv(): void
    {
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));

        $fallback = OaiAccess::loadFallback($this->rateLimited(), (int)Episciences_Repositories::ARXIV_REPO_ID, self::ARXIV_ID);

        self::assertNotNull($fallback);
        self::assertStringContainsString('From DataCite', $fallback['record']);
        self::assertSame([1, 2], $fallback['versions']);
        self::assertSame(Episciences_Repositories_ArXiv_DataciteFallback::SOURCE, $fallback['source']);
        self::assertCount(1, $this->dataciteHistory);
    }

    public function testFallbackIsNotReadForAFinalError(): void
    {
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));

        $fallback = OaiAccess::loadFallback(
            new Ccsd_Error(Ccsd_Error::ID_DOES_NOT_EXIST_CODE),
            (int)Episciences_Repositories::ARXIV_REPO_ID,
            self::ARXIV_ID
        );

        self::assertNull($fallback);
        self::assertSame([], $this->dataciteHistory);
    }

    public function testOtherRepositoriesHaveNoFallback(): void
    {
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));

        self::assertNull(OaiAccess::loadFallback($this->rateLimited(), (int)Episciences_Repositories::HAL_REPO_ID, 'hal-01234567'));
        self::assertSame([], $this->dataciteHistory);
    }

    public function testFallbackFailureKeepsTheOaiFailure(): void
    {
        $this->dataciteResponds(new Response(503, [], 'Service Unavailable'));

        self::assertNull(OaiAccess::loadFallback($this->rateLimited(), (int)Episciences_Repositories::ARXIV_REPO_ID, self::ARXIV_ID));
    }

    public function testSwitchedOffFallbackIsNotRead(): void
    {
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));
        Episciences_Repositories_ArXiv_DataciteFallback::setEnabled(false);

        self::assertNull(OaiAccess::loadFallback($this->rateLimited(), (int)Episciences_Repositories::ARXIV_REPO_ID, self::ARXIV_ID));
        self::assertSame([], $this->dataciteHistory);
    }

    public function testMetadataUpdateReadsDataciteWhenArxivLimitsTheRequests(): void
    {
        $rateLimit = ['body' => 'Rate exceeded.', 'http_code' => 429];
        $oai = $this->useArxivAnswering([$rateLimit, $rateLimit]);
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));

        $recordData = $this->fetchArxivRecordData();

        self::assertSame(2, $oai->calls);
        self::assertStringContainsString('From DataCite', $recordData['record']);
        self::assertSame(Episciences_Repositories_ArXiv_DataciteFallback::SOURCE, $recordData['source']);
    }

    public function testMetadataUpdateReadsArxivWhenItAnswers(): void
    {
        $oai = $this->useArxivAnswering([['body' => self::OAI_RECORD, 'http_code' => 200]]);
        $this->dataciteResponds(new Response(200, [], $this->dataciteBody()));

        $recordData = $this->fetchArxivRecordData();

        self::assertSame(1, $oai->calls);
        self::assertStringContainsString('From arXiv', $recordData['record']);
        self::assertNull($recordData['source']);
        self::assertSame([], $this->dataciteHistory);
    }

    public function testMetadataUpdateKeepsTheArxivFailureWhenDataciteFailsToo(): void
    {
        $this->useArxivAnswering([$this->timeout(), $this->timeout()]);
        $this->dataciteResponds(new Response(503, [], 'Service Unavailable'));

        $this->expectException(Ccsd_Error::class);
        $this->expectExceptionMessage(Ccsd_Error::REPOSITORY_TIMEOUT_CODE);
        $this->fetchArxivRecordData();
    }

    /**
     * @return array{record: string, enrichment: array, source?: string|null}
     */
    private function fetchArxivRecordData(): array
    {
        $method = new ReflectionMethod(Episciences_PapersManager::class, 'fetchRecordData');
        $context = [
            'docId' => 1,
            'identifier' => self::ARXIV_ID,
            'repoId' => (int)Episciences_Repositories::ARXIV_REPO_ID,
            'version' => 1.0,
            'paperId' => 1,
            'doi' => '',
            'status' => 0,
        ];

        return $method->invokeArgs(null, [&$context]);
    }

    private function property(Ccsd_Oai_Client $oai, string $name): mixed
    {
        return (new ReflectionProperty(Ccsd_Oai_Client::class, $name))->getValue($oai);
    }

    private function rateLimited(): Ccsd_Oai_ServerErrorException
    {
        return new Ccsd_Oai_ServerErrorException(429, 'https://oai.example.org/oai');
    }

    private function timeout(): Ccsd_Error
    {
        return new Ccsd_Error('Timeout was reached', CURLE_OPERATION_TIMEDOUT, Ccsd_Error::CURL_ERROR_TYPE);
    }

    private function dataciteResponds(Response ...$responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $this->dataciteHistory = [];
        $stack->push(Middleware::history($this->dataciteHistory));
        Episciences_Repositories_ArXiv_DataciteFallback::setHttpClient(new Client(['handler' => $stack]));
        Episciences_Repositories_ArXiv_DataciteFallback::setEnabled(true);
    }

    private function dataciteBody(): string
    {
        return (string)json_encode(['data' => ['attributes' => [
            'titles' => [['title' => 'From DataCite']],
            'creators' => [['name' => 'Doe, Jane', 'givenName' => 'Jane', 'familyName' => 'Doe']],
            'descriptions' => [['description' => 'An abstract.', 'descriptionType' => 'Abstract']],
            'dates' => [
                ['date' => '2026-02-07T10:09:41Z', 'dateType' => 'Submitted', 'dateInformation' => 'v1'],
                ['date' => '2026-11-06T14:35:09Z', 'dateType' => 'Submitted', 'dateInformation' => 'v2'],
            ],
            'version' => '2',
            'updated' => '2026-11-09T05:24:31.000Z',
        ]]]);
    }

    /**
     * Configures arXiv and makes its OAI-PMH client answer with $script: a Ccsd_Error to throw,
     * or ['body' => string, 'http_code' => int] (no network, no pause)
     */
    private function useArxivAnswering(array $script): Episciences_Oai_Client
    {
        $this->seedArxivRepository();
        $oai = new class('https://oai.example.org/oai', $script) extends Episciences_Oai_Client {
            public int $calls = 0;
            private array $script;

            public function __construct(string $url, array $script)
            {
                parent::__construct($url, 'xml', 'episciences-test');
                $this->setLogger(null);
                $this->script = $script;
            }

            protected function fetchResponse(string $url, array $options): string
            {
                $step = $this->script[$this->calls++];
                if ($step instanceof Ccsd_Error) {
                    $this->lastTransferInfo = ['http_code' => 0];
                    throw $step;
                }
                $this->lastTransferInfo = ['http_code' => $step['http_code']];
                return $step['body'];
            }

            protected function pause(int $seconds): void
            {
            }
        };
        OaiAccess::setClientFactory(static fn(string $baseUrl): Episciences_Oai_Client => $oai);

        return $oai;
    }

    private function seedArxivRepository(): void
    {
        if (!$this->repositoriesSeeded) {
            $this->hadSources = Zend_Registry::isRegistered('metadataSources');
            $this->previousSources = $this->hadSources ? Zend_Registry::get('metadataSources') : null;
            $cache = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
            $this->previousRepositoriesCache = $cache->getValue();
            $cache->setValue(null, []);
            $this->repositoriesSeeded = true;
        }

        Zend_Registry::set('metadataSources', [
            2 => [
                'name' => 'arXiv',
                'type' => 'repository',
                'identifier' => 'oai:arXiv.org:%%ID',
                'base_url' => 'https://oai.example.org/oai',
                'api_url' => '',
            ],
        ]);
    }
}
