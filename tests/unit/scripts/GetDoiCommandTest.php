<?php

namespace unit\scripts;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Solr\Indexing\Enqueue\SolrIndexQueuePort;
use Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage;
use Episciences_Paper;
use Episciences_Review;
use Episciences_Review_DoiSettings;
use GetDoiCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;

require_once __DIR__ . '/../../../scripts/GetDoiCommand.php';

/**
 * Unit tests for GetDoiCommand.
 *
 * execute() and bootstrap() are never invoked directly: bootstrap() re-creates a
 * Zend_Application in 'production' mode, which would be unsafe to run from a test
 * process. Instead, the private per-action methods are called directly via
 * Reflection with an unknown rvid/rvcode — same convention as
 * Episciences_ReviewsManagerTest: the real (fixture-less) test DB safely returns
 * an empty result set for an unknown journal, exercising the guard-clause branches
 * without needing fixtures or mocking the static Managers.
 */
class GetDoiCommandTest extends TestCase
{
    use RestoresStaticQueuePort;

    private const UNKNOWN_RVID = 999999999;
    private const UNKNOWN_CODE = 'unknown-test-journal';
    private const ARTICLE_DOI = '10.46298/test.1234';
    private const PLACEHOLDER_DOI = '10.46298/.1234';
    private const DOCID = 5678;

    private ?SpyMessageBus $solrBus = null;

    protected function setUp(): void
    {
        $this->captureStaticQueuePort(SolrIndexing::class);
        $this->solrBus = new SpyMessageBus();
        SolrIndexing::setPort(new SolrIndexQueuePort(new BoundedRetryDispatcher($this->solrBus, new SpyEnqueueFailureStore())));
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(SolrIndexing::class);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @param array<int, mixed> $args */
    private function invokePrivate(object $object, string $method, array $args): mixed
    {
        $reflection = new ReflectionMethod($object, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($object, $args);
    }

    /** @return array{0: SymfonyStyle, 1: BufferedOutput} */
    private function makeIo(): array
    {
        $output = new BufferedOutput();
        return [new SymfonyStyle(new ArrayInput([]), $output), $output];
    }

    private function makeReview(): Episciences_Review
    {
        $review = new Episciences_Review();
        $review->setRvid(self::UNKNOWN_RVID);
        $review->setCode(self::UNKNOWN_CODE);
        return $review;
    }

    /** Never actually invoked in the guard-clause branches under test. */
    private function makeCrossrefClient(): CrossrefSubmissionApiClient
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);

        return new CrossrefSubmissionApiClient(
            $client,
            new Logger('test'),
            'https://deposit.example',
            'https://deposit-test.example',
            'https://query.example',
            'https://query-test.example',
            'login',
            'password'
        );
    }

    // -------------------------------------------------------------------------
    // Command metadata
    // -------------------------------------------------------------------------

    public function testCommandName(): void
    {
        $this->assertSame('doi:manage', (new GetDoiCommand())->getName());
    }

    public function testCommandHasExpectedOptions(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();

        foreach ([
            'rvcode', 'rvid', 'paperid', 'assign-accepted', 'assign-published',
            'request', 'check', 'update', 'fetch-journals', 'dry-run',
        ] as $option) {
            $this->assertTrue($definition->hasOption($option), "Missing option: --{$option}");
        }
    }

    public function testRvcodeOptionRequiresValue(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();
        $this->assertTrue($definition->getOption('rvcode')->isValueRequired());
    }

    public function testDryRunOptionIsAFlag(): void
    {
        $definition = (new GetDoiCommand())->getDefinition();
        $this->assertFalse($definition->getOption('dry-run')->acceptValue());
    }

    // -------------------------------------------------------------------------
    // requestDois() — empty submission queue guard
    // -------------------------------------------------------------------------

    public function testRequestDois_NoAssignedDois_ReturnsSuccessWithoutCallingCrossref(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'requestDois', [
            $io,
            $this->makeReview(),
            false,
            new Client(),
            $this->makeCrossrefClient(),
            new Logger('test'),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('No DOIs to submit', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // updateDois() — empty registered-DOI queue guard
    // -------------------------------------------------------------------------

    public function testUpdateDois_NoRegisteredDois_ReturnsSuccessWithoutCallingCrossref(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'updateDois', [
            $io,
            $this->makeReview(),
            false,
            new Client(),
            $this->makeCrossrefClient(),
            new Logger('test'),
            null,
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('No registered DOIs found to update', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // checkDois() — empty collection, status query never issued
    // -------------------------------------------------------------------------

    public function testCheckDois_NoPendingDois_ReturnsSuccessWithoutFetchingStatus(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'checkDois', [
            $io,
            $this->makeReview(),
            false,
            $this->makeCrossrefClient(),
            new Logger('test'),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('DOI status check completed', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // assignDois() — empty paper list, loop never entered
    // -------------------------------------------------------------------------

    public function testAssignDois_NoEligiblePapers_ReturnsSuccessWithZeroAssigned(): void
    {
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'assignDois', [
            Episciences_Paper::STATUS_PUBLISHED,
            $io,
            $this->makeReview(),
            new Episciences_Review_DoiSettings(),
            new Logger('test'),
        ]);

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Assigned 0 DOI(s)', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // fetchJournals() — HTTP mocked, no DB involved
    // -------------------------------------------------------------------------

    public function testFetchJournals_Success_WritesJournalsFileAndReturnsSuccess(): void
    {
        $targetFile = CACHE_PATH_METADATA . 'journals.json';
        $previous   = is_file($targetFile) ? file_get_contents($targetFile) : null;

        try {
            $http = new Client([
                'handler' => HandlerStack::create(new MockHandler([
                    new Response(200, [], '[{"rvcode":"epiga"}]'),
                ])),
            ]);
            [$io, $output] = $this->makeIo();

            $result = $this->invokePrivate(new GetDoiCommand(), 'fetchJournals', [$io, $http, new Logger('test')]);

            $this->assertSame(Command::SUCCESS, $result);
            $this->assertStringContainsString('Journals list saved to', $output->fetch());
            $this->assertSame('[{"rvcode":"epiga"}]', file_get_contents($targetFile));
        } finally {
            if ($previous === null) {
                @unlink($targetFile);
            } else {
                file_put_contents($targetFile, $previous);
            }
        }
    }

    public function testFetchJournals_HttpFailure_ReturnsFailure(): void
    {
        $http = new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new ConnectException('Connection refused', new Request('GET', 'https://example.test')),
            ])),
        ]);
        [$io, $output] = $this->makeIo();

        $result = $this->invokePrivate(new GetDoiCommand(), 'fetchJournals', [$io, $http, new Logger('test')]);

        $this->assertSame(Command::FAILURE, $result);
        $this->assertStringContainsString('API request failed', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // setJournalConstants() — filesystem only, idempotent once RVCODE/CACHE_PATH
    // are already defined (as they are under the test bootstrap, RVCODE=dev)
    // -------------------------------------------------------------------------

    public function testSetJournalConstants_ConstantsAlreadyDefined_DoesNotWarn(): void
    {
        // The test bootstrap already defines RVCODE/CACHE_PATH for RVCODE=dev,
        // so setJournalConstants()'s own define() calls are all no-ops here.
        [$io, $output] = $this->makeIo();

        $this->invokePrivate(new GetDoiCommand(), 'setJournalConstants', ['some-other-code', $io]);

        $this->assertStringNotContainsString('Could not create cache directory', $output->fetch());
    }

    // -------------------------------------------------------------------------
    // extractArticleDoi() — DOI of the article in a Crossref deposit
    // -------------------------------------------------------------------------

    private static function crossrefXml(string $articleDoi, string $container = 'journal_article'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<doi_batch xmlns="http://www.crossref.org/schema/5.3.1" version="5.3.1">
  <body>
    <journal>
      <journal_metadata>
        <doi_data><doi>10.46298/journal-doi</doi><resource>https://example.org</resource></doi_data>
      </journal_metadata>
      <{$container}>
        <doi_data><doi>{$articleDoi}</doi><resource>https://example.org/1234</resource></doi_data>
        <citation_list><citation key="ref1"><doi>10.1000/cited</doi></citation></citation_list>
      </{$container}>
    </journal>
  </body>
</doi_batch>
XML;
    }

    public function testExtractArticleDoi_ReturnsArticleDoiNotJournalOrCitedDoi(): void
    {
        $this->assertSame(self::ARTICLE_DOI, GetDoiCommand::extractArticleDoi(self::crossrefXml(self::ARTICLE_DOI)));
    }

    public function testExtractArticleDoi_ConferencePaper(): void
    {
        $this->assertSame(self::ARTICLE_DOI, GetDoiCommand::extractArticleDoi(self::crossrefXml(self::ARTICLE_DOI, 'conference_paper')));
    }

    public function testExtractArticleDoi_InvalidOrEmptyXml_ReturnsNull(): void
    {
        $this->assertNull(GetDoiCommand::extractArticleDoi(''));
        $this->assertNull(GetDoiCommand::extractArticleDoi('<doi_batch><body>'));
        $this->assertNull(GetDoiCommand::extractArticleDoi(self::crossrefXml('')));
    }

    // -------------------------------------------------------------------------
    // fetchCrossrefXml() — the XML sent to Crossref must carry the paper's DOI
    // -------------------------------------------------------------------------

    private function makePaper(string $doi): Episciences_Paper
    {
        $paper = new Episciences_Paper();
        $paper->setPaperid(1234);
        $paper->setDocid(self::DOCID);
        $paper->setDoi($doi);
        return $paper;
    }

    private function fetchXml(string $servedXml, string $paperDoi, bool $dryRun): ?string
    {
        if (!defined('EPISCIENCES_API_URL')) {
            define('EPISCIENCES_API_URL', 'https://api.example/');
        }

        $http = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $servedXml)]))]);

        return $this->invokePrivate(new GetDoiCommand(), 'fetchCrossrefXml', [
            $http, new Logger('test'), $this->makePaper($paperDoi), self::DOCID, self::UNKNOWN_CODE, $dryRun,
        ]);
    }

    public function testFetchCrossrefXml_XmlCarriesPaperDoi_ReturnsXml(): void
    {
        $xml = self::crossrefXml(self::ARTICLE_DOI);

        $this->assertSame($xml, $this->fetchXml($xml, strtoupper(self::ARTICLE_DOI), false));
        $this->assertSame([], $this->solrBus->dispatched);
    }

    public function testFetchCrossrefXml_StaleXmlWithPlaceholderDoi_IsNotSentAndPaperIsReindexed(): void
    {
        $this->assertNull($this->fetchXml(self::crossrefXml(self::PLACEHOLDER_DOI), self::ARTICLE_DOI, false));

        $this->assertCount(1, $this->solrBus->dispatched);
        $message = $this->solrBus->dispatched[0];
        $this->assertInstanceOf(IndexPaperMessage::class, $message);
        $this->assertSame(self::DOCID, $message->docId);
    }

    public function testFetchCrossrefXml_StaleXmlInDryRun_IsNotSentAndNothingIsQueued(): void
    {
        $this->assertNull($this->fetchXml(self::crossrefXml(self::PLACEHOLDER_DOI), self::ARTICLE_DOI, true));
        $this->assertSame([], $this->solrBus->dispatched);
    }

    public function testFetchCrossrefXml_PaperWithoutDoi_IsNotSent(): void
    {
        $this->assertNull($this->fetchXml(self::crossrefXml(self::PLACEHOLDER_DOI), '', true));
    }

    public function testFetchCrossrefXml_HttpFailure_ReturnsNull(): void
    {
        if (!defined('EPISCIENCES_API_URL')) {
            define('EPISCIENCES_API_URL', 'https://api.example/');
        }

        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new ConnectException('down', new Request('GET', 'https://api.example/')),
        ]))]);

        $result = $this->invokePrivate(new GetDoiCommand(), 'fetchCrossrefXml', [
            $http, new Logger('test'), $this->makePaper(self::ARTICLE_DOI), self::DOCID, self::UNKNOWN_CODE, false,
        ]);

        $this->assertNull($result);
        $this->assertSame([], $this->solrBus->dispatched);
    }

    // -------------------------------------------------------------------------
    // reportUpdateOutcome() — --update must not report papers it did not send
    // -------------------------------------------------------------------------

    private function reportUpdateOutcome(int $submitted, int $notSent): string
    {
        [$io, $output] = $this->makeIo();
        $this->invokePrivate(new GetDoiCommand(), 'reportUpdateOutcome', [$io, self::UNKNOWN_CODE, $submitted, $notSent]);
        return preg_replace('/\s+/', ' ', $output->fetch()) ?? '';
    }

    public function testReportUpdateOutcome_AllSent_ReportsSubmissionOnly(): void
    {
        $text = $this->reportUpdateOutcome(2, 0);

        $this->assertStringContainsString('submitted for 2 paper(s)', $text);
        $this->assertStringContainsString('--check', $text);
        $this->assertStringNotContainsString('not sent', $text);
    }

    public function testReportUpdateOutcome_NothingSent_DoesNotClaimSubmission(): void
    {
        $text = $this->reportUpdateOutcome(0, 1);

        $this->assertStringContainsString('1 paper(s) of journal ' . self::UNKNOWN_CODE . ' not sent', $text);
        $this->assertStringContainsString('Run --update again', $text);
        $this->assertStringNotContainsString('submitted', $text);
        $this->assertStringNotContainsString('--check', $text);
    }

    public function testReportUpdateOutcome_PartlySent_ReportsBoth(): void
    {
        $text = $this->reportUpdateOutcome(3, 1);

        $this->assertStringContainsString('1 paper(s) of journal ' . self::UNKNOWN_CODE . ' not sent', $text);
        $this->assertStringContainsString('submitted for 3 paper(s)', $text);
    }

    public function testReportUpdateOutcome_NothingToSend_SaysSo(): void
    {
        $this->assertStringContainsString('No DOI metadata update submitted', $this->reportUpdateOutcome(0, 0));
    }
}
