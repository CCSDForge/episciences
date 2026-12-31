<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_Error;
use Episciences\Repositories\OaiAccess;
use Episciences_Oai_Client;
use Episciences_Repositories_ArXiv_DataciteFallback;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Security\AccessLog;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Episciences_PapersManager;
use Episciences_Repositories;
use Episciences_Repositories_Common;
use Episciences_Repositories_NewVersionSpy_Hooks;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Statement_Exception;

/**
 * Update of the metadata of a paper from its repository (paper/updaterecorddata):
 * the record is updated even when a step fails, and the contributor is told that some data could not be stored.
 *
 * The action runs for real on programmed rows, with a fake repository ("New Version Spy" hooks).
 */
final class PaperControllerUpdateRecordDataTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    private const DOCID = 12;
    private const SPY_REPO_ID = 9998;
    private const STORED_JANE_DOE = '{"0":{"fullname":"J Doe","given":"J","family":"Doe","orcid":"0000-0002-1825-0097"}}';

    /** @var array<mixed> */
    private array $previousRepositories;

    private CacheItemPoolInterface $previousAuthorsCache;

    /** Repository and identifier of the paper row */
    private int $paperRepoId = self::SPY_REPO_ID;
    private string $paperIdentifier = '42';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/support/NewVersionSpyHooks.php';
        require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';
    }

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));

        $repositories = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $repositories->setAccessible(true);
        $this->previousRepositories = $repositories->getValue();
        $repositories->setValue(null, [
            self::SPY_REPO_ID => [
                Episciences_Repositories::REPO_LABEL => 'New Version Spy',
                Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
            ],
        ]);

        Episciences_Repositories_NewVersionSpy_Hooks::reset();
        // The repository gives the full given name: the stored record only has its initial
        Episciences_Repositories_NewVersionSpy_Hooks::$record = ['record' => self::oaiDcRecord('Doe, Jane'), 'enrichment' => []];

        // The authors of the paper are looked up through a static cache: an earlier test must not answer for them
        $this->previousAuthorsCache = Episciences_Paper_Authors_Repository::getCachePool();
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());

        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper();
    }

    protected function tearDown(): void
    {
        $repositories = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $repositories->setAccessible(true);
        $repositories->setValue(null, $this->previousRepositories);

        Episciences_Repositories_NewVersionSpy_Hooks::reset();
        Episciences_Paper_Authors_Repository::setCachePool($this->previousAuthorsCache);
        OaiAccess::setClientFactory(null);
        Episciences_Repositories_ArXiv_DataciteFallback::setHttpClient(null);
        Episciences_Repositories_ArXiv_DataciteFallback::setEnabled(null);
        $this->restoreStaticQueuePort(SolrIndexing::class);
    }

    public function testFailedStepIsToldAndTheRecordIsStillUpdated(): void
    {
        Episciences_Repositories_NewVersionSpy_Hooks::$exceptions['hookFilesProcessing'] = new Ccsd_Error('files unavailable');

        [$result, $json] = $this->updateRecordData();

        self::assertTrue($json['warning'] ?? false);
        self::assertSame(Episciences_PapersManager::RECORD_UPDATE_FAILURE_MESSAGE, $json['message']);
        self::assertArrayNotHasKey('error', $json);
        self::assertArrayHasKey('hookLinkedDataProcessing', Episciences_Repositories_NewVersionSpy_Hooks::$calls, 'the next steps run');
        self::assertNotEmpty($this->recordUpdates(), 'the record is still updated');
        self::assertSame(200, $result->statusCode());
    }

    /**
     * The authors taken from the paper metadata, when the paper has none: a failed insert is a failed step
     */
    public function testAuthorsThatCannotBeStoredAreTold(): void
    {
        $this->db->respondTo('/^INSERT INTO `' . preg_quote(T_PAPER_AUTHORS, '/') . '`/i', static function (): never {
            throw new Zend_Db_Statement_Exception('authors insert failed');
        });

        [, $json] = $this->updateRecordData();

        self::assertTrue($json['warning'] ?? false);
        self::assertSame(Episciences_PapersManager::RECORD_UPDATE_FAILURE_MESSAGE, $json['message']);
        self::assertNotEmpty($this->recordUpdates(), 'the record is still updated');
    }

    /**
     * arXiv and its fallback source (DataCite) do not answer: nothing is changed, and the user is told to try again
     */
    public function testUnavailableRepositoryIsToldAndNothingChanges(): void
    {
        $this->givenArxivPaperWhileArxivAndDataciteAreUnavailable();

        [$result, $json] = $this->updateRecordData();

        self::assertTrue($json['error'] ?? false);
        self::assertSame(Episciences_PapersManager::REPOSITORY_UNAVAILABLE_MESSAGE, $json['message']);
        self::assertSame([], $this->recordUpdates(), 'the record is not changed');
        self::assertSame(200, $result->statusCode());
    }

    /**
     * The repository has no metadata anymore: those of the paper are kept
     */
    public function testWithdrawnDocumentIsToldAndNothingChanges(): void
    {
        Episciences_Repositories_NewVersionSpy_Hooks::$exceptions['hookApiRecords'] = new Ccsd_Error(Ccsd_Error::RECORD_WITHDRAWN_CODE);

        [$result, $json] = $this->updateRecordData();

        self::assertTrue($json['error'] ?? false);
        self::assertSame(Episciences_PapersManager::RECORD_WITHDRAWN_MESSAGE, $json['message']);
        self::assertSame([], $this->recordUpdates(), 'the record is not changed');
        self::assertSame(200, $result->statusCode());
    }

    public function testNoWarningWhenEveryStepSucceeds(): void
    {
        [, $json] = $this->updateRecordData();

        self::assertArrayNotHasKey('warning', $json);
        self::assertNotEmpty(
            preg_grep('/^INSERT INTO `' . preg_quote(T_PAPER_AUTHORS, '/') . '`/i', array_column($this->db->queries(), 'sql')),
            'the authors of the paper are stored'
        );
        self::assertSame('Les métadonnées de cet article ont bien été mises à jour.', $json['message']);
    }

    /**
     * Nothing changed, but an earlier update may have saved the data without rebuilding the document:
     * it is rebuilt anyway
     */
    public function testDocumentIsRebuiltEvenWhenNothingChanged(): void
    {
        $this->db->setAffectedRows(0);
        Episciences_Repositories_NewVersionSpy_Hooks::$affectedRows = 0;
        // The stored authors already follow the record
        $this->givenStoredAuthors('{"0":{"fullname":"Jane Doe","given":"Jane","family":"Doe"}}');

        [, $json] = $this->updateRecordData();

        self::assertSame('Les métadonnées de cet article sont à jour.', $json['message']);
        self::assertNotEmpty(
            preg_grep('/^UPDATE `PAPERS` set `DOCUMENT`/i', array_column($this->db->queries(), 'sql')),
            'the document is rebuilt'
        );
    }

    /**
     * The stored authors follow the updated record, not the former one; the ORCID added by hand is kept
     */
    public function testStoredAuthorsFollowTheUpdatedRecord(): void
    {
        $this->givenStoredAuthors(self::STORED_JANE_DOE);

        [, $json] = $this->updateRecordData();

        self::assertArrayNotHasKey('warning', $json);
        $authorUpdates = $this->authorUpdates();
        self::assertCount(1, $authorUpdates);
        self::assertSame(
            ['0' => ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => '0000-0002-1825-0097']],
            json_decode($authorUpdates[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * The contributors given by the repository are stored by the enrichment step: the authors of the record
     * (OAI-DC, often less complete) do not overwrite them afterwards
     */
    public function testContributorsOfTheRepositoryAreNotOverwrittenByTheRecordAuthors(): void
    {
        $this->givenStoredAuthors(self::STORED_JANE_DOE);
        Episciences_Repositories_NewVersionSpy_Hooks::$record['enrichment'] = [
            Episciences_Repositories_Common::CONTRIB_ENRICHMENT => [
                ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe'],
                ['fullname' => 'John Roe', 'given' => 'John', 'family' => 'Roe'],
            ],
        ];

        [, $json] = $this->updateRecordData();

        self::assertArrayNotHasKey('warning', $json);
        $authorUpdates = $this->authorUpdates();
        self::assertCount(1, $authorUpdates, 'only the enrichment step writes the authors');
        self::assertSame(
            [
                '0' => ['fullname' => 'Jane Doe', 'given' => 'Jane', 'family' => 'Doe', 'orcid' => '0000-0002-1825-0097'],
                '1' => ['fullname' => 'John Roe', 'given' => 'John', 'family' => 'Roe'],
            ],
            json_decode($authorUpdates[0]['values']['authors'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Refreshing the record metadata is reserved to the paper's contributors and to the users allowed to manage
     * papers: any other member is refused before the repository is queried or anything is recorded.
     */
    public function testOtherMemberIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER], self::UID + 1);

        $result = $this->dispatch(\PaperController::class, 'updaterecorddata', $this->xhrPostRequest(['docid' => (string)self::DOCID], true));

        self::assertSame(403, $result->statusCode());
        self::assertSame([], Episciences_Repositories_NewVersionSpy_Hooks::$calls, 'the repository is not queried');
        self::assertSame([], $this->db->inserts(), 'nothing is recorded');
        self::assertSame([], $this->db->updates(), 'nothing is recorded');
    }

    public function testGetRequestIsRefusedWith405(): void
    {
        $result = $this->dispatch(\PaperController::class, 'updaterecorddata', $this->getRequest(['docid' => (string)self::DOCID]));

        self::assertSame(405, $result->statusCode());
        self::assertSame([], Episciences_Repositories_NewVersionSpy_Hooks::$calls, 'the repository is not queried');
        self::assertSame([], $this->db->inserts(), 'nothing is recorded');
        self::assertSame([], $this->db->updates(), 'nothing is recorded');
    }

    /**
     * @return iterable<string, array{?string, string}> X-CSRF-Token header, logged reason
     */
    public static function rejectedRequestTokens(): iterable
    {
        yield 'missing token' => [null, AccessLog::REASON_CSRF_MISSING];
        yield 'invalid token' => ['invalid-token', AccessLog::REASON_CSRF_MISMATCH];
    }

    /**
     * The refusal is logged, and its message tells to reload the page: updateMetaData.js displays it.
     *
     * @dataProvider rejectedRequestTokens
     */
    public function testMissingOrInvalidTokenIsRefusedWith403AndAMessage(?string $token, string $reason): void
    {
        $this->requestToken();
        $request = $this->xhrPostRequest(['docid' => (string)self::DOCID]);
        if ($token !== null) {
            $request->setHeader('X-CSRF-Token', $token);
        }

        $result = $this->dispatch(\PaperController::class, 'updaterecorddata', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame('application/json', $result->header('Content-Type'));
        self::assertSame(['error' => true, 'message' => \PaperController::EXPIRED_TOKEN_METADATA_MESSAGE], $result->json());
        self::assertSame([[AccessLog::CSRF_FAILED, $reason]], $this->loggedEvents());
        self::assertSame([], Episciences_Repositories_NewVersionSpy_Hooks::$calls, 'the repository is not queried');
        self::assertSame([], $this->db->inserts(), 'nothing is recorded');
        self::assertSame([], $this->db->updates(), 'nothing is recorded');
    }

    /**
     * @return array{0: DispatchResult, 1: array<string, mixed>}
     */
    private function givenArxivPaperWhileArxivAndDataciteAreUnavailable(): void
    {
        $repositories = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $repositories->setValue(null, [
            (int)Episciences_Repositories::ARXIV_REPO_ID => [
                Episciences_Repositories::REPO_LABEL => 'arXiv',
                Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
                Episciences_Repositories::REPO_IDENTIFIER => 'oai:arXiv.org:%%ID',
                Episciences_Repositories::REPO_BASEURL => 'https://oai.example.org/oai',
            ],
        ]);
        $this->paperRepoId = (int)Episciences_Repositories::ARXIV_REPO_ID;
        $this->paperIdentifier = '2602.07473';

        // arXiv limits the requests, twice
        OaiAccess::setClientFactory(static fn(string $baseUrl): Episciences_Oai_Client => new class($baseUrl) extends Episciences_Oai_Client {
            public function __construct(string $url)
            {
                parent::__construct($url, 'xml', 'episciences-test');
                $this->setLogger(null);
            }

            protected function fetchResponse(string $url, array $options): string
            {
                $this->lastTransferInfo = ['http_code' => 429];
                return 'Rate exceeded.';
            }

            protected function pause(int $seconds): void
            {
            }
        });
        Episciences_Repositories_ArXiv_DataciteFallback::setHttpClient(new Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(503, [], 'Service Unavailable')])),
        ]));
        Episciences_Repositories_ArXiv_DataciteFallback::setEnabled(true);
    }

    private function updateRecordData(): array
    {
        $errors = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;
            return true;
        });

        try {
            $result = $this->dispatch(\PaperController::class, 'updaterecorddata', $this->xhrPostRequest(['docid' => (string)self::DOCID], true));
        } finally {
            restore_error_handler();
        }

        $json = json_decode($result->output, true);
        self::assertIsArray($json, 'a JSON answer: ' . $result->output . ' ' . implode(' | ', $errors));

        return [$result, $json];
    }

    /**
     * @return list<array<string, mixed>> updates of the RECORD column
     */
    private function recordUpdates(): array
    {
        return array_values(array_filter(
            $this->db->updates(),
            static fn(array $update): bool => $update['table'] === T_PAPERS && array_key_exists('RECORD', $update['values'])
        ));
    }

    private function givenStoredAuthors(string $authorsJson): void
    {
        $this->db->respondTo('/FROM `' . preg_quote(T_PAPER_AUTHORS, '/') . '`/', [[
            'idauthors' => 3,
            'paperid' => self::DOCID,
            'docid' => null,
            'authors' => $authorsJson,
        ]]);
    }

    /**
     * @return list<array<string, mixed>> updates of the stored authors
     */
    private function authorUpdates(): array
    {
        return array_values(array_filter(
            $this->db->updates(),
            static fn(array $update): bool => $update['table'] === T_PAPER_AUTHORS
        ));
    }

    private static function oaiDcRecord(string $creator): string
    {
        return '<oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>A paper</dc:title><dc:creator>' . $creator . '</dc:creator></oai_dc:dc>';
    }

    /**
     * The paper row gives the record as last saved: the former one ("Doe, J") until the update saves the new one
     */
    private function givenPaper(): void
    {
        $db = $this->db;
        $this->db->respondTo('/FROM `PAPERS`/', fn(): array => [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::UID,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => $this->paperIdentifier,
            'REPOID' => $this->paperRepoId,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'RECORD' => self::lastSavedRecord($db) ?? self::oaiDcRecord('Doe, J'),
        ]]);
    }

    private static function lastSavedRecord(RecordingDbAdapter $db): ?string
    {
        $record = null;

        foreach ($db->updates() as $update) {
            if ($update['table'] === T_PAPERS && array_key_exists('RECORD', $update['values'])) {
                $record = (string)$update['values']['RECORD'];
            }
        }

        return $record;
    }
}
