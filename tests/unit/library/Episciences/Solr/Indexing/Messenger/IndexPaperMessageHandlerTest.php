<?php

declare(strict_types=1);

namespace unit\library\Episciences\Solr\Indexing\Messenger;

use Ccsd_Search_Solr;
use Episciences\Paper\Export;
use Episciences\Solr\Indexing\Build\AuthorFieldsBuilder;
use Episciences\Solr\Indexing\Build\DateFieldsBuilder;
use Episciences\Solr\Indexing\Build\DocumentBuilder;
use Episciences\Solr\Indexing\Build\ExportFieldsBuilder;
use Episciences\Solr\Indexing\Build\KeywordFieldsBuilder;
use Episciences\Solr\Indexing\Build\LocaleFieldsBuilder;
use Episciences\Solr\Indexing\Build\VolumeSectionResolver;
use Episciences\Solr\Indexing\Client\SolariumClientFactory;
use Episciences\Solr\Indexing\Messenger\Handler\IndexPaperMessageHandler;
use Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage;
use Episciences_BibliographicalsReferencesTools;
use Episciences\Api\BiblioRefApiClient;
use Episciences_Paper;
use Episciences_Paper_XmlExportManager as XmlExportManager;
use Episciences_User;
use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Solarium\Client;
use Solarium\Core\Client\Adapter\AdapterInterface;
use Solarium\Core\Client\Endpoint;
use Solarium\Core\Client\Request;
use Solarium\Core\Client\Response;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Locale;
use Zend_Registry;

/**
 * An indexed paper is sent to Solr without an explicit commit: Solr commits within the requested delay.
 */
final class IndexPaperMessageHandlerTest extends TestCase
{
    private const int DOCID = 5;
    private const int RVID_UNDER_TEST = 989;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private mixed $previousClient = null;
    private mixed $previousLocale = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->previousClient = (new ReflectionProperty(Ccsd_Search_Solr::class, 'solrIndexingClient'))->getValue();
        $this->previousLocale = Zend_Registry::isRegistered('Zend_Locale') ? Zend_Registry::get('Zend_Locale') : null;
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Episciences_User::clearStaticCache();
        // No base URL: the reference API is never called
        Episciences_BibliographicalsReferencesTools::setClient(
            new BiblioRefApiClient(new GuzzleClient(), new NullAdapter(), new NullLogger())
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        (new ReflectionProperty(Ccsd_Search_Solr::class, 'solrIndexingClient'))->setValue(null, $this->previousClient);
        Episciences_BibliographicalsReferencesTools::setClient(null);
        Export::clearRegistryCache();
        Episciences_User::clearStaticCache();
        if ($this->previousLocale === null) {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        } else {
            Zend_Registry::set('Zend_Locale', $this->previousLocale);
        }
    }

    public function testThePaperIsSentWithoutExplicitCommit(): void
    {
        $solr = $this->index(Episciences_Paper::STATUS_PUBLISHED);

        self::assertCount(1, $solr->bodies);
        self::assertMatchesRegularExpression('/"docid":"?' . self::DOCID . '\b|<field name="docid">' . self::DOCID . '</', $solr->bodies[0]);
        self::assertMatchesRegularExpression('/commitWithin"?[:=]"?5000\b/', $solr->bodies[0]);
        self::assertDoesNotMatchRegularExpression('/"commit"|<commit\b|\bcommit=/', $solr->bodies[0]);
    }

    public function testAnUnpublishedPaperIsNotSent(): void
    {
        self::assertSame([], $this->index(Episciences_Paper::STATUS_SUBMITTED)->bodies);
    }

    /** The stored JSON document, reduced to what the CSL export reads. */
    private static function storedDocument(): string
    {
        return json_encode([
            XmlExportManager::DATABASE_KEY => [
                'current' => ['type' => ['title' => Episciences_Paper::ARTICLE_TYPE_TITLE], 'volume' => null, 'section' => null],
            ],
            XmlExportManager::JOURNAL_KEY => [
                XmlExportManager::JOURNAL_METADATA_KEY => ['full_title' => 'Test journal'],
                XmlExportManager::JOURNAL_ARTICLE_KEY => [
                    'titles' => ['title' => 'Notes'],
                    'contributors' => ['person_name' => [['given_name' => 'Ada', 'surname' => 'Lovelace']]],
                    'doi_data' => ['doi' => '10.1234/test'],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function index(int $status): RecordingSolrAdapter
    {
        $paper = [
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => self::RVID_UNDER_TEST,
            'VID' => 0,
            'SID' => 0,
            'UID' => 42,
            'STATUS' => $status,
            'DOI' => '10.1234/test',
            'IDENTIFIER' => 'test-5',
            'VERSION' => 1,
            'REPOID' => 0,
            'RECORD' => '<record><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                . '<dc:title xml:lang="en">Notes</dc:title><dc:creator>Lovelace, Ada</dc:creator><dc:language>en</dc:language></oai_dc:dc></metadata></record>',
            'DOCUMENT' => '{}',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => '2026-02-01 00:00:00',
            'MODIFICATION_DATE' => '2026-02-01 00:00:00',
        ];
        Zend_Db_Table_Abstract::setDefaultAdapter((new RecordingDbAdapter())
            ->respondTo('/FROM `REVIEW`/', [['RVID' => self::RVID_UNDER_TEST, 'CODE' => 'testjournal', 'NAME' => 'Test journal', 'STATUS' => 1, 'is_new_front_switched' => 'no']])
            ->respondTo('/FROM `REVIEW_SETTING`/', [['SETTING' => 'ISSN_PRINT', 'VALUE' => '']])
            ->respondTo('/FROM `USER` WHERE/', [[
                'UID' => 42, 'uuid' => '00000000-0000-4000-8000-000000000042', 'LANGUEID' => 'en', 'SCREEN_NAME' => 'Ada Lovelace',
                'USERNAME' => 'alovelace', 'EMAIL' => 'ada.lovelace@example.org', 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace', 'ORCID' => '',
            ]])
            ->respondTo('/^SELECT `PAPERS`.`DOCUMENT` FROM/', [['DOCUMENT' => self::storedDocument()]])
            ->respondTo('/FROM `PAPERS`.*DOCID = /s', [$paper]));

        $solr = new RecordingSolrAdapter();
        Ccsd_Search_Solr::setSolrIndexingClient(new Client($solr, new EventDispatcher(), [
            'endpoint' => ['test' => ['host' => 'solr.example.org', 'port' => 8983, 'path' => '/', 'core' => 'test']],
        ]));

        $handler = new IndexPaperMessageHandler(
            new DocumentBuilder(
                new ExportFieldsBuilder(),
                new AuthorFieldsBuilder(),
                new DateFieldsBuilder(),
                new LocaleFieldsBuilder(),
                new VolumeSectionResolver(new ArrayAdapter(0, false)),
                new KeywordFieldsBuilder(),
            ),
            new SolariumClientFactory()
        );
        $handler(new IndexPaperMessage(self::DOCID));

        return $solr;
    }
}

/**
 * Solarium adapter that records the request bodies and never connects.
 */
final class RecordingSolrAdapter implements AdapterInterface
{
    /** @var list<string> */
    public array $bodies = [];

    #[\Override]
    public function execute(Request $request, Endpoint $endpoint): Response
    {
        $this->bodies[] = (string)$request->getRawData() . http_build_query($request->getParams());

        return new Response('{"responseHeader":{"status":0,"QTime":1}}', ['HTTP/1.1 200 OK']);
    }
}
