<?php
declare(strict_types=1);

namespace unit\library\Episciences\Paper\Citations;

use Episciences\Api\CrossrefApiClient;
use Episciences\Api\OpenAlexApiClient;
use Episciences_CrossrefTools;
use Episciences_OpenalexTools;
use Episciences_Paper_Citations_EnrichmentService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Characterization tests of the citation entry built from OpenAlex + Crossref metadata.
 * The key order matters: the JSON is stored in this order and rendered in this order.
 */
final class EnrichmentServiceTest extends TestCase
{
    private const KEY_ORDER = ['type', 'author', 'year', 'title', 'event_place', 'source_title', 'volume', 'issue', 'page', 'doi', 'oa_link'];

    private ?MockObject $crossref = null;

    protected function setUp(): void
    {
        // Formatting helpers only: an HTTP call would fail on the empty MockHandler.
        Episciences_OpenalexTools::setClient(new OpenAlexApiClient(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            new ArrayAdapter(0, false),
            new NullLogger()
        ));
        $this->crossref = $this->createMock(CrossrefApiClient::class);
        Episciences_CrossrefTools::setClient($this->crossref);
    }

    protected function tearDown(): void
    {
        Episciences_OpenalexTools::setClient(null);
        Episciences_CrossrefTools::setClient(null);
    }

    public function testFormat_JournalArticleWithBestOaLocation_NoCrossrefCall(): void
    {
        $this->crossref->expects($this->never())->method('fetchMetadata');

        $entry = $this->format([
            'type_crossref'    => 'journal-article',
            'title'            => 'A study',
            'publication_year' => 2023,
            'authorships'      => [
                ['raw_author_name' => 'Alice Bob', 'author' => ['orcid' => 'https://orcid.org/0000-0001-2345-6789']],
                ['raw_author_name' => 'Carol Dan'],
            ],
            'biblio'           => ['volume' => '12', 'issue' => '3', 'first_page' => '10', 'last_page' => '20'],
            'best_oa_location' => ['source' => ['display_name' => 'Journal X'], 'landing_page_url' => 'https://example.org/a'],
            'primary_location' => null,
            'locations'        => [],
        ], '10.1234/citing');

        $this->assertSame([
            'type'         => 'journal-article',
            'author'       => 'Alice Bob, 0000-0001-2345-6789; Carol Dan',
            'year'         => 2023,
            'title'        => 'A study',
            'event_place'  => '',
            'source_title' => 'Journal X',
            'volume'       => '12',
            'issue'        => '3',
            'page'         => '10-20',
            'doi'          => '10.1234/citing',
            'oa_link'      => 'https://example.org/a',
        ], $entry);
        $this->assertSame(self::KEY_ORDER, array_keys($entry));
    }

    public function testFormat_ProceedingsWithoutLocation_UsesCrossrefLocationAndEventPlace(): void
    {
        $crossrefMetadata = ['message' => ['container-title' => ['Conf X']]];
        $this->crossref->expects($this->exactly(2))->method('fetchMetadata')->with('10.1234/proc')->willReturn($crossrefMetadata);
        $this->crossref->method('extractLocation')->willReturn('Conf X proceedings');
        $this->crossref->method('extractEventPlace')->willReturn('Paris');

        $entry = $this->format([
            'type_crossref'    => 'proceedings-article',
            'title'            => 'A talk',
            'publication_year' => 2022,
            'authorships'      => [],
            'biblio'           => null,
            'best_oa_location' => null,
            'primary_location' => null,
            'locations'        => [],
        ], '10.1234/proc');

        $this->assertSame([
            'type'         => 'proceedings-article',
            'author'       => '',
            'year'         => 2022,
            'title'        => 'A talk',
            'event_place'  => 'Paris',
            'source_title' => 'Conf X proceedings',
            'volume'       => '',
            'issue'        => '',
            'page'         => '',
            'doi'          => '10.1234/proc',
            'oa_link'      => '',
        ], $entry);
    }

    public function testFormat_HalLocation_IsRemoved(): void
    {
        $entry = $this->format([
            'type_crossref'    => 'posted-content',
            'title'            => 'A preprint',
            'best_oa_location' => [
                'source'           => ['display_name' => 'HAL (Le Centre pour la Communication Scientifique Directe)'],
                'landing_page_url' => 'https://hal.science/hal-1',
            ],
        ], '10.1234/hal');

        $this->assertSame('', $entry['source_title']);
        $this->assertSame('https://hal.science/hal-1', $entry['oa_link']);
        $this->assertNull($entry['year']);
    }

    /**
     * @param array<string, mixed> $openAlex
     * @return array<string, mixed>
     */
    private function format(array $openAlex, string $doi): array
    {
        return Episciences_Paper_Citations_EnrichmentService::formatEntry($openAlex, $doi);
    }

    public function testFetchAndFormat_OpenAlexError_ReturnsNull(): void
    {
        $openAlex = $this->createMock(OpenAlexApiClient::class);
        $openAlex->method('fetchMetadata')->willReturn(null);
        Episciences_OpenalexTools::setClient($openAlex);

        $this->assertNull(Episciences_Paper_Citations_EnrichmentService::fetchAndFormat('10.1234/none'));
    }

    public function testFetchAndFormat_Metadata_ReturnsFormattedEntry(): void
    {
        $openAlex = $this->getMockBuilder(OpenAlexApiClient::class)
            ->setConstructorArgs([new Client(), new ArrayAdapter(0, false), new NullLogger()])
            ->onlyMethods(['fetchMetadata'])
            ->getMock();
        $openAlex->method('fetchMetadata')->willReturn([
            'type_crossref'    => 'journal-article',
            'title'            => 'Fetched',
            'best_oa_location' => ['source' => ['display_name' => 'J'], 'landing_page_url' => 'https://example.org/f'],
        ]);
        Episciences_OpenalexTools::setClient($openAlex);

        $entry = Episciences_Paper_Citations_EnrichmentService::fetchAndFormat('10.1234/f');

        $this->assertSame('Fetched', $entry['title'] ?? null);
        $this->assertSame('10.1234/f', $entry['doi'] ?? null);
    }

    public function testFormat_WithoutDoi_NoCrossrefCallAndEmptyDoi(): void
    {
        $this->crossref->expects($this->never())->method('fetchMetadata');

        $entry = $this->format([
            'type_crossref'    => 'proceedings-article',
            'title'            => 'No DOI',
            'best_oa_location' => null,
            'primary_location' => null,
            'locations'        => [],
        ], '');

        $this->assertSame('', $entry['doi']);
        $this->assertSame('', $entry['event_place']);
        $this->assertSame('', $entry['source_title']);
        $this->assertSame(self::KEY_ORDER, array_keys($entry));
    }

    /**
     * @param list<Response> $responses OpenAlex answers, in request order
     */
    private static function useOpenAlexResponses(array $responses): void
    {
        Episciences_OpenalexTools::setClient(new OpenAlexApiClient(
            new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
            new ArrayAdapter(0, false),
            new NullLogger()
        ));
    }

    public function testMergeCitingWorks_UnionOfBothSources(): void
    {
        // Metadata of the DOI found by OpenCitations only
        self::useOpenAlexResponses([new Response(200, [], '{"title":"Found by OpenCitations only"}')]);

        $merged = Episciences_Paper_Citations_EnrichmentService::mergeCitingWorks(
            '10.46298/cited',
            [['citing' => 'doi:10.1/oc pmid:1'], ['citing' => 'doi:10.1/both'], ['citing' => 'pmid:2']],
            [['id' => 'https://openalex.org/W2', 'doi' => 'https://doi.org/10.1/BOTH', 'title' => 'Both']],
            'W1'
        );

        $this->assertSame(['10.1/BOTH', '10.1/oc'], array_column($merged, 'doi'));
        $this->assertSame('Found by OpenCitations only', $merged[1]['openalex']['title'] ?? null);
    }

    public function testMergeCitingWorks_PublishedFromOpenCitations_ReplacesPreprintFromOpenAlex(): void
    {
        self::useOpenAlexResponses([new Response(200, [], '{"title":"Strong normalization for the calculus","type":"article"}')]);

        $merged = Episciences_Paper_Citations_EnrichmentService::mergeCitingWorks(
            '10.46298/cited',
            [['citing' => 'doi:10.1007/published']],
            [['id' => 'https://openalex.org/W3', 'doi' => 'https://doi.org/10.48550/arxiv.2101.1', 'title' => 'Strong Normalization for the Calculus', 'type' => 'preprint']],
            'W1'
        );

        $this->assertSame(['10.1007/published'], array_column($merged, 'doi'));
    }

    public function testMergeCitingWorks_OpenCitationsDoiUnknownToOpenAlex_KeptWithoutMetadata(): void
    {
        self::useOpenAlexResponses([new Response(500, [], 'boom')]);

        $merged = Episciences_Paper_Citations_EnrichmentService::mergeCitingWorks('10.46298/cited', [['citing' => 'doi:10.1/oc']], [], null);

        $this->assertSame([['doi' => '10.1/oc', 'openalex' => null]], $merged);
    }

    public function testFormat_OpenAlexArticleInConference_IsProceedingsWithEventPlace(): void
    {
        $this->crossref->method('fetchMetadata')->with('10.1234/conf')->willReturn(['message' => []]);
        $this->crossref->method('extractEventPlace')->willReturn('Lyon');

        $entry = $this->format([
            'type'             => 'article',
            'title'            => 'A talk',
            'primary_location' => ['source' => ['type' => 'conference', 'display_name' => 'Conf Y'], 'is_oa' => false],
            'locations'        => [],
        ], '10.1234/conf');

        $this->assertSame('proceedings-article', $entry['type']);
        $this->assertSame('Lyon', $entry['event_place']);
    }
}
