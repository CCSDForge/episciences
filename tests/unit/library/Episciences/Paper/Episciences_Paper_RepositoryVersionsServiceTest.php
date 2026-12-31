<?php

namespace unit\library\Episciences\Paper;

use Ccsd_Error;
use Ccsd_Oai_ServerErrorException;
use Episciences\Paper\RepositoryVersionsService;
use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Repositories_BioMedRxiv;
use Episciences_Repositories_Dataverse_Hooks;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Registry;

/**
 * Unit tests for Episciences\Paper\RepositoryVersionsService.
 *
 * The service fetches the versions of a paper available in its source
 * repository (HAL, Zenodo, bioRxiv/medRxiv, Dataverse, arXiv, cryptology...).
 *
 * All tests are DB-free and network-free:
 *  - Zend_Registry is seeded with fake metadataSources in setUp() so the
 *    static Episciences_Repositories helpers can resolve repos.
 *  - The static Episciences_Repositories::$_repositories cache is reset
 *    between tests via ReflectionProperty.
 *  - Network/HOAI collaborators are injected as fakes through the constructor.
 *
 * @covers \Episciences\Paper\RepositoryVersionsService
 */
final class Episciences_Paper_RepositoryVersionsServiceTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private static array $fakeSources;

    public static function setUpBeforeClass(): void
    {
        self::$fakeSources = [
            Episciences_Repositories::HAL_REPO_ID => [
                'name'       => 'HAL',
                'type'       => 'repository',
                'identifier' => 'oai:HAL:%%IDv%%VERSION',
                'base_url'   => 'https://hal.science/',
                'api_url'    => 'https://api.archives-ouvertes.fr/',
            ],
            Episciences_Repositories::ARXIV_REPO_ID => [
                'name'       => 'arXiv',
                'type'       => 'repository',
                'identifier' => 'oai:arXiv:%%IDv%%VERSION',
                'base_url'   => 'https://arxiv.org/',
                'api_url'    => '',
            ],
            Episciences_Repositories::ZENODO_REPO_ID => [
                'name'       => 'Zenodo',
                'type'       => 'repository',
                'identifier' => null,
                'base_url'   => 'https://zenodo.org/',
                'api_url'    => 'https://zenodo.org/api/',
            ],
            Episciences_Repositories::BIO_RXIV_ID => [
                'name'       => 'bioRxiv',
                'type'       => 'repository',
                'identifier' => null,
                'base_url'   => 'https://api.biorxiv.org/',
                'api_url'    => 'https://api.biorxiv.org/details/',
            ],
            99 => [
                'name'       => 'ADataverse',
                'type'       => 'dataverse',
                'identifier' => null,
                'base_url'   => 'https://demo.dataverse.org/',
                'api_url'    => 'https://demo.dataverse.org/api/',
            ],
            98 => [
                'name'       => 'SomeEprint',
                'type'       => 'repository',
                'identifier' => 'oai:eprint:%%IDv%%VERSION',
                'base_url'   => 'https://eprint.example/',
                'api_url'    => '',
            ],
        ];
    }

    private bool $hadMetadataSources;
    /** @var mixed */
    private $originalMetadataSources;

    protected function setUp(): void
    {
        $this->hadMetadataSources = Zend_Registry::isRegistered('metadataSources');
        if ($this->hadMetadataSources) {
            $this->originalMetadataSources = Zend_Registry::get('metadataSources');
        }
        Zend_Registry::set('metadataSources', self::$fakeSources);
        $this->resetRepositoriesCache();
    }

    protected function tearDown(): void
    {
        if ($this->hadMetadataSources) {
            Zend_Registry::set('metadataSources', $this->originalMetadataSources);
        } else {
            Zend_Registry::getInstance()->offsetUnset('metadataSources');
        }
        $this->resetRepositoriesCache();
    }

    private function resetRepositoriesCache(): void
    {
        $prop = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function mockPaper(array $overrides = []): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getRepoid')->willReturn($overrides['repoid'] ?? 1);
        $paper->method('getIdentifier')->willReturn($overrides['identifier'] ?? 'hal-01234567');
        $paper->method('getConcept_identifier')->willReturn($overrides['concept'] ?? 'hal-01234567');

        return $paper;
    }

    private function buildService(?callable $apiCaller = null): RepositoryVersionsService
    {
        return new RepositoryVersionsService($apiCaller);
    }

    // =========================================================================
    // HAL
    // =========================================================================

    public function testHalExtractsEditionNumbersFromXml(): void
    {
        $xml = '<record xmlns="http://www.tei-c.org/ns/1.0"><text><body><listBibl><biblFull><editionStmt>'
            . '<edition n="v1"></edition><edition n="v2"></edition><edition n="v3"></edition>'
            . '</editionStmt></biblFull></listBibl></body></text></record>';

        $service = $this->buildService(static function () use ($xml) {
            return ['response' => ['docs' => [['label_xml' => $xml]]]];
        });

        $versions = $service->getAvailableVersions($this->mockPaper());

        // Non-Zenodo results are sorted descending by arsort()
        $this->assertSame([2 => 3, 1 => 2, 0 => 1], $versions);
    }

    public function testHalReturnsEmptyWhenResponseIsNotArray(): void
    {
        $service = $this->buildService(static fn() => false);

        $this->assertSame([], $service->getAvailableVersions($this->mockPaper()));
    }

    public function testHalReturnsEmptyWhenNoDocs(): void
    {
        $service = $this->buildService(static fn() => ['response' => ['docs' => []]]);

        $this->assertSame([], $service->getAvailableVersions($this->mockPaper()));
    }

    public function testHalReturnsEmptyWhenDocsIsNotArray(): void
    {
        $service = $this->buildService(static fn() => ['response' => ['docs' => 'not-an-array']]);

        $this->assertSame([], $service->getAvailableVersions($this->mockPaper()));
    }

    public function testHalReturnsEmptyWhenNoLabelXml(): void
    {
        $service = $this->buildService(static fn() => ['response' => ['docs' => [[]]]]);

        $this->assertSame([], $service->getAvailableVersions($this->mockPaper()));
    }

    // =========================================================================
    // Zenodo
    // =========================================================================

    public function testZenodoKeepsItsOwnOrderingAndFiltersLowerIds(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::ZENODO_REPO_ID,
            'identifier' => '12345',
        ]);

        // Latest known identifier is 12345. The API returns hits in reverse order
        // (newest first): 12347 then 12346. The service maps them with a reversed
        // index and returns WITHOUT arsort-ing, so the input order is preserved.
        $service = $this->buildService(function (string $url, array $options = []) {
            $this->assertStringContainsString('/api/records/12345/versions', $url);
            return ['hits' => ['hits' => [['id' => '12347'], ['id' => '12346']]]];
        });

        $this->assertSame([2 => '12347', 1 => '12346'], $service->getAvailableVersions($paper));
    }

    public function testZenodoSkipsHitsWithoutId(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::ZENODO_REPO_ID,
            'identifier' => '10',
        ]);

        $service = $this->buildService(static fn() => ['hits' => ['hits' => [['id' => '11'], ['foo' => 'bar']]]]);

        $this->assertSame([2 => '11'], $service->getAvailableVersions($paper));
    }

    // =========================================================================
    // bioRxiv / medRxiv
    // =========================================================================

    public function testBioMedRxivExtractsVersionsFromCollection(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::BIO_RXIV_ID,
            'identifier' => '10.1101/123456',
        ]);

        $response = [
            'messages' => [['status' => Episciences_Repositories_BioMedRxiv::SUCCESS_CODE]],
            'collection' => [
                ['version' => '1'],
                ['version' => '2'],
                ['version' => '3'],
            ],
        ];

        $service = $this->buildService(static fn() => $response);

        $this->assertSame([3 => '3', 2 => '2', 1 => '1'], $service->getAvailableVersions($paper));
    }

    public function testBioMedRxivReturnsEmptyWhenStatusNotSuccess(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::BIO_RXIV_ID,
            'identifier' => '10.1101/123456',
        ]);

        $response = [
            'messages' => [['status' => 'error']],
            'collection' => [['version' => '1']],
        ];

        $service = $this->buildService(static fn() => $response);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    public function testBioMedRxivReturnsEmptyWhenMessagesMissing(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::BIO_RXIV_ID,
            'identifier' => '10.1101/123456',
        ]);

        $service = $this->buildService(static fn() => ['collection' => [['version' => '1']]]);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    public function testBioMedRxivReturnsEmptyWhenMessagesNotAnArray(): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::BIO_RXIV_ID,
            'identifier' => '10.1101/123456',
        ]);

        $service = $this->buildService(static fn() => ['messages' => 'unexpected', 'collection' => []]);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    // =========================================================================
    // Dataverse
    // =========================================================================

    public function testDataverseBuildsVersionListFromLatestVersion(): void
    {
        $paper = $this->mockPaper(['repoid' => 99, 'identifier' => 'doi:10.5072/FK2/ABC']);

        $response = [
            'status' => Episciences_Repositories_Dataverse_Hooks::SUCCESS_CODE,
            'data' => [
                'latestVersion' => [
                    'versionNumber' => 2,
                    'versionMinorNumber' => 0,
                ],
            ],
        ];

        $service = $this->buildService(static fn() => $response);

        $this->assertSame(['2.0', '1.0'], $service->getAvailableVersions($paper));
    }

    public function testDataverseReturnsEmptyWhenStatusNotSuccess(): void
    {
        $paper = $this->mockPaper(['repoid' => 99, 'identifier' => 'doi:10.5072/FK2/ABC']);

        $service = $this->buildService(static fn() => ['status' => 'ERROR']);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    public function testDataverseKeepsMajorAndMinorSeparate(): void
    {
        $paper = $this->mockPaper(['repoid' => 99, 'identifier' => 'doi:10.5072/FK2/ABC']);

        $response = [
            'status' => Episciences_Repositories_Dataverse_Hooks::SUCCESS_CODE,
            'data' => [
                'latestVersion' => [
                    'versionNumber' => 2,
                    'versionMinorNumber' => 1,
                ],
            ],
        ];

        $service = $this->buildService(static fn() => $response);

        $this->assertSame(['2.1', '1.1'], $service->getAvailableVersions($paper));
    }

    // =========================================================================
    // Hook-based repositories (no API url, not arXiv)
    // =========================================================================

    public function testNonCryptologyHookRepoReturnsEmpty(): void
    {
        $paper = $this->mockPaper(['repoid' => 98, 'identifier' => '2026/0001']);

        $hookCaller = function (string $hookName, array $params) {
            $this->assertSame('hookApiRecords', $hookName);
            return [];
        };

        $service = new RepositoryVersionsService(null, null, $hookCaller);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    /**
     * @dataProvider hookFailureProvider
     */
    public function testHookFailureOffersNoVersion(string $error, bool $expectedUnavailable, bool $expectedWithdrawn): void
    {
        $paper = $this->mockPaper([
            'repoid' => (int)Episciences_Repositories::CRYPTOLOGY_EPRINT,
            'identifier' => '2026/2892/20261114:064825',
            'concept' => '2026/2892',
        ]);
        $service = new RepositoryVersionsService(null, null, static fn(): never => throw new Ccsd_Error($error));

        $displayed = [];
        set_error_handler(static function (int $level, string $message) use (&$displayed): bool {
            $displayed[] = $message;
            return true;
        });
        try {
            $versions = $service->getAvailableVersions($paper);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $versions);
        self::assertSame([], $displayed, 'nothing is displayed with the form');
        self::assertSame($expectedUnavailable, $service->isRepositoryUnavailable());
        self::assertSame($expectedWithdrawn, $service->isRecordWithdrawn());
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function hookFailureProvider(): array
    {
        return [
            'withdrawn document' => [Ccsd_Error::RECORD_WITHDRAWN_CODE, false, true],
            'repository that does not answer' => [Ccsd_Error::REPOSITORY_UNAVAILABLE_CODE, true, false],
            'answer that is not a record' => ['Invalid OAI-PMH response', true, false],
            'unknown document' => [Ccsd_Error::ID_DOES_NOT_EXIST_CODE . ': no such document', false, false],
        ];
    }

    public function testUnknownRepoWithoutApiReturnsEmpty(): void
    {
        $paper = $this->mockPaper(['repoid' => 42, 'identifier' => 'whatever']);

        $service = new RepositoryVersionsService(null, null, static fn() => []);

        $this->assertSame([], $service->getAvailableVersions($paper));
    }

    // =========================================================================
    // arXiv (OAI path)
    // =========================================================================

    public function testDocumentWithdrawnFromArxivIsNotAnUnavailableRepository(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);
        $service = new RepositoryVersionsService(
            oaiFetcher: static fn(): never => throw new Ccsd_Error(Ccsd_Error::RECORD_WITHDRAWN_CODE),
            fallbackLoader: static fn(): ?array => null
        );

        set_error_handler(static fn(): bool => true);
        try {
            $versions = $service->getAvailableVersions($paper);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $versions);
        self::assertTrue($service->isRecordWithdrawn());
        self::assertFalse($service->isRepositoryUnavailable());
    }

    public function testArxivUsesInjectedFetcher(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        $oaiFetcher = function (string $baseUrl, string $identifier) {
            $this->assertSame('https://arxiv.org', $baseUrl);
            $this->assertSame('oai:arXiv:0123.45678', $identifier);
            return ['v3'];
        };

        $service = new RepositoryVersionsService(null, $oaiFetcher);

        $this->assertSame(['v3'], $service->getAvailableVersions($paper));
    }

    public function testArxivVersionsComeFromTheFallbackSourceWhenArxivIsUnavailable(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        $oaiFetcher = static function (): array {
            throw new Ccsd_Oai_ServerErrorException(429, 'https://arxiv.org');
        };
        $fallbackLoader = function (Ccsd_Error $oaiError, string $arxivId): array {
            $this->assertInstanceOf(Ccsd_Oai_ServerErrorException::class, $oaiError);
            $this->assertSame('0123.45678', $arxivId);
            return ['versions' => [3, 1, 2]];
        };

        $service = new RepositoryVersionsService(null, $oaiFetcher, null, null, $fallbackLoader);

        // the latest version first, as for the versions read from arXiv
        $this->assertSame(['3', '2', '1'], array_values($service->getAvailableVersions($paper)));
    }

    public function testArxivHasNoVersionWhenTheFallbackSourceFailsToo(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        $oaiFetcher = static function (): array {
            throw new Ccsd_Error(Ccsd_Error::REPOSITORY_TIMEOUT_CODE, CURLE_OPERATION_TIMEDOUT);
        };
        $fallbackLoader = static fn(): ?array => null;

        $service = new RepositoryVersionsService(null, $oaiFetcher, null, null, $fallbackLoader);

        $this->assertSame([], @$service->getAvailableVersions($paper));
        // told apart from "no newer version": the form asks to try again later
        $this->assertTrue($service->isRepositoryUnavailable());
    }

    public function testArxivIsNotUnavailableWhenTheFallbackSourceAnswers(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        $oaiFetcher = static function (): array {
            throw new Ccsd_Oai_ServerErrorException(503, 'https://arxiv.org');
        };
        $service = new RepositoryVersionsService(null, $oaiFetcher, null, null, static fn(): array => ['versions' => [1]]);

        $service->getAvailableVersions($paper);

        $this->assertFalse($service->isRepositoryUnavailable());
    }

    public function testArxivIsNotUnavailableAfterAFinalError(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        // unknown document: the repository answered, an empty list is the right answer
        $oaiFetcher = static function (): array {
            throw new Ccsd_Error(Ccsd_Error::ID_DOES_NOT_EXIST_CODE);
        };
        $service = new RepositoryVersionsService(null, $oaiFetcher, null, null, static fn(): ?array => null);

        $this->assertSame([], @$service->getAvailableVersions($paper));
        $this->assertFalse($service->isRepositoryUnavailable());
    }

    public function testUnavailabilityIsResetOnTheNextCall(): void
    {
        $paper = $this->mockPaper(['repoid' => (int)Episciences_Repositories::ARXIV_REPO_ID, 'identifier' => '0123.45678']);

        $calls = 0;
        $oaiFetcher = static function () use (&$calls): array {
            if (++$calls === 1) {
                throw new Ccsd_Error(Ccsd_Error::REPOSITORY_TIMEOUT_CODE, CURLE_OPERATION_TIMEDOUT);
            }
            return ['2'];
        };
        $service = new RepositoryVersionsService(null, $oaiFetcher, null, null, static fn(): ?array => null);

        @$service->getAvailableVersions($paper);
        $service->getAvailableVersions($paper);

        $this->assertFalse($service->isRepositoryUnavailable());
    }
}
