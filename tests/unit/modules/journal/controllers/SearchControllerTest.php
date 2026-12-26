<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_Search_Solr;
use Episciences_Settings;
use ReflectionProperty;
use SearchController;
use Solarium\Client;
use Solarium\Core\Client\Adapter\AdapterInterface;
use Solarium\Core\Client\Endpoint;
use Solarium\Core\Client\Request;
use Solarium\Core\Client\Response;
use Symfony\Component\EventDispatcher\EventDispatcher;
use unit\modules\ControllerTestCase;

/**
 * Search page, with the answer of the Solr server programmed by the test.
 */
final class SearchControllerTest extends ControllerTestCase
{
    private ?Client $previousClient = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'SearchController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->previousClient = $this->searchClient()->getValue();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->searchClient()->setValue(null, $this->previousClient);
    }

    private function searchClient(): ReflectionProperty
    {
        return new ReflectionProperty(Ccsd_Search_Solr::class, 'solrSearchClient');
    }

    /**
     * @return list<string>
     */
    private static function facetNames(): array
    {
        return array_column(Episciences_Settings::getConfigFile('solr.es.facets.json'), 'fieldName');
    }

    /**
     * @param array<string, mixed> $answer
     * @return AdapterInterface&object{requests: list<Request>}
     */
    private function givenSolrAnswer(array $answer): AdapterInterface
    {
        $server = new class (json_encode($answer, JSON_THROW_ON_ERROR)) implements AdapterInterface {
            /** @var list<Request> */
            public array $requests = [];

            public function __construct(private readonly string $body)
            {
            }

            public function execute(Request $request, Endpoint $endpoint): Response
            {
                $this->requests[] = $request;

                return new Response($this->body, ['HTTP/1.1 200 OK']);
            }
        };

        Ccsd_Search_Solr::setSolrSearchClient(new Client($server, new EventDispatcher(), [
            'endpoint' => ['search' => ['host' => 'solr.test', 'port' => 8983, 'core' => 'test']],
        ]));

        return $server;
    }

    public function testResultsAndFacetsAreReadFromAJsonAnswer(): void
    {
        $facetNames = self::facetNames();
        $server = $this->givenSolrAnswer([
            'response' => ['numFound' => 42, 'start' => 0, 'docs' => [['docid' => 7], ['docid' => 8]]],
            'facet_counts' => ['facet_fields' => array_fill_keys($facetNames, ['First', 3, 'Second', 1])],
        ]);

        $view = $this->dispatch(SearchController::class, 'index', $this->getRequest(['q' => 'proof'], ['q' => 'proof']))->view;

        self::assertCount(1, $server->requests);
        self::assertSame('json', $server->requests[0]->getParam('wt'));
        self::assertSame('proof', $server->requests[0]->getParam('q'));

        self::assertNotNull($view);
        self::assertSame(42, $view->numFound);
        self::assertSame([7, 8], array_map(static fn($document) => $document['docid'], $view->results->getDocuments()));
        self::assertSame($facetNames, array_column($view->facetsArray, 'fieldName'));
        self::assertSame(['First' => 3, 'Second' => 1], $view->facetsArray[0]['values']);
    }

    public function testNoRequestIsSentWithoutSearchedText(): void
    {
        $server = $this->givenSolrAnswer([]);

        $this->dispatch(SearchController::class, 'index', $this->getRequest());

        self::assertSame([], $server->requests);
    }
}
