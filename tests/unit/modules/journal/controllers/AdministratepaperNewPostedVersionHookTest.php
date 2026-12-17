<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Repositories_NewVersionSpy_Hooks;
use ReflectionProperty;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\ControllerTestCase;

/**
 * New version posted by the journal staff (administratepaper/savenewpostedversion): the repository computes the new
 * version from the current one when it does not give an explicit version number (Zenodo).
 *
 * The action runs for real on programmed rows, with a fake repository ("New Version Spy" hooks).
 */
final class AdministratepaperNewPostedVersionHookTest extends ControllerTestCase
{
    use RestoresStaticQueuePort;

    private const int DOCID = 12;
    private const int SPY_REPO_ID = 9998;
    private const int CURRENT_VERSION = 3;

    /** @var array<mixed> */
    private array $previousRepositories = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/support/NewVersionSpyHooks.php';
    }

    #[\Override]
    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');

        $this->captureStaticQueuePort(SolrIndexing::class);
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher(new SpyMessageBus(), new SpyEnqueueFailureStore())));

        $repositories = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $previous = $repositories->getValue();
        $this->previousRepositories = is_array($previous) ? $previous : [];
        $repositories->setValue(null, [
            self::SPY_REPO_ID => [
                Episciences_Repositories::REPO_LABEL => 'New Version Spy',
                Episciences_Repositories::REPO_TYPE => Episciences_Repositories::TYPE_PAPERS_REPOSITORY,
            ],
        ]);

        Episciences_Repositories_NewVersionSpy_Hooks::reset();
        Episciences_Repositories_NewVersionSpy_Hooks::$record = ['record' => '<record/>', 'enrichment' => []];

        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'VERSION' => self::CURRENT_VERSION,
            'IDENTIFIER' => '42',
            'REPOID' => self::SPY_REPO_ID,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, $this->previousRepositories);
        Episciences_Repositories_NewVersionSpy_Hooks::reset();
        $this->restoreStaticQueuePort(SolrIndexing::class);
    }

    public function testRepositoryIsGivenTheCurrentVersionToComputeTheNewOne(): void
    {
        Episciences_Repositories_NewVersionSpy_Hooks::$version = ['version' => self::CURRENT_VERSION + 1];

        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            $result = $this->dispatch(
                \AdministratepaperController::class,
                'savenewpostedversion',
                $this->xhrPostRequest(['docid' => (string)self::DOCID, 'latest-repository-version' => '10.5281/zenodo.42'], true)
            );
        } finally {
            restore_error_handler();
        }

        // First call: the posted version (the record update of the paper asks again afterwards)
        $call = Episciences_Repositories_NewVersionSpy_Hooks::$versionCalls[0] ?? null;
        self::assertIsArray($call);
        $context = $call['context'] ?? null;
        self::assertIsArray($context);
        self::assertEquals(self::CURRENT_VERSION, $context['previousVersion'] ?? null);
        $json = json_decode($result->output, true);
        self::assertIsArray($json);
        self::assertSame(self::CURRENT_VERSION + 1, (int)$json['version'], 'the version computed by the repository is saved');
    }
}
