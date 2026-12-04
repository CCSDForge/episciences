<?php

namespace unit\scripts;

use CreateDoajVolumeExportsCommand;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputDefinition;

require_once __DIR__ . '/../../../scripts/CreateDoajVolumeExportsCommand.php';

/**
 * Unit tests for CreateDoajVolumeExportsCommand.
 *
 * Focuses on pure static logic and XML-stripping (no bootstrap, no DB, no HTTP).
 */
class CreateDoajVolumeExportsCommandTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Command metadata
    // -------------------------------------------------------------------------

    public function testCommandName(): void
    {
        $command = new CreateDoajVolumeExportsCommand();
        $this->assertSame('doaj:export-volumes', $command->getName());
    }

    public function testCommandHasRvcodeOption(): void
    {
        $definition = (new CreateDoajVolumeExportsCommand())->getDefinition();
        $this->assertInstanceOf(InputDefinition::class, $definition);
        $this->assertTrue($definition->hasOption('rvcode'));
        $this->assertTrue($definition->getOption('rvcode')->isValueRequired(), 'rvcode must require a value');
    }

    public function testCommandHasDryRunOption(): void
    {
        $definition = (new CreateDoajVolumeExportsCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('dry-run'));
        $this->assertFalse($definition->getOption('dry-run')->acceptValue(), 'dry-run must be a flag');
    }

    public function testCommandHasIgnoreCacheOption(): void
    {
        $definition = (new CreateDoajVolumeExportsCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('ignore-cache'));
        $this->assertFalse($definition->getOption('ignore-cache')->acceptValue(), 'ignore-cache must be a flag');
    }

    public function testCommandHasRemoveCacheOption(): void
    {
        $definition = (new CreateDoajVolumeExportsCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('remove-cache'));
        $this->assertFalse($definition->getOption('remove-cache')->acceptValue(), 'remove-cache must be a flag');
    }

    // -------------------------------------------------------------------------
    // getPaperIdCollection() — public static, pure
    // -------------------------------------------------------------------------

    public function testGetPaperIdCollection_EmptyArray_ReturnsEmpty(): void
    {
        $this->assertSame([], CreateDoajVolumeExportsCommand::getPaperIdCollection([]));
    }

    public function testGetPaperIdCollection_ExtractsPaperIds(): void
    {
        $data = [
            ['paperid' => 10, 'title' => 'A'],
            ['paperid' => 20, 'title' => 'B'],
            ['paperid' => 30, 'title' => 'C'],
        ];
        $this->assertSame([10, 20, 30], CreateDoajVolumeExportsCommand::getPaperIdCollection($data));
    }

    public function testGetPaperIdCollection_MissingPaperid_RowSkipped(): void
    {
        // array_column() silently skips rows where the key is absent
        $data = [
            ['title' => 'A'],          // no 'paperid' -> skipped
            ['paperid' => 5, 'title' => 'B'],
        ];
        $result = CreateDoajVolumeExportsCommand::getPaperIdCollection($data);
        $this->assertCount(1, $result);
        $this->assertContains(5, $result);
    }

    // -------------------------------------------------------------------------
    // fetchDoajExport() — XML stripping logic via partial mock
    // -------------------------------------------------------------------------

    /**
     * Build a partial mock with $logger injected via reflection.
     *
     * @param string $rawXml Response returned by downloadDoajExport()
     */
    private function makeCommandWithLogger(string $rawXml): CreateDoajVolumeExportsCommand
    {
        $command = $this->getMockBuilder(CreateDoajVolumeExportsCommand::class)
            ->onlyMethods(['downloadDoajExport'])
            ->getMock();

        $command->method('downloadDoajExport')->willReturn($rawXml);

        // Inject a silent logger so $this->logger->info() produces no output
        $logger = new Logger('test');
        $logger->pushHandler(new \Monolog\Handler\NullHandler());
        $prop   = new \ReflectionProperty(CreateDoajVolumeExportsCommand::class, 'logger');
        $prop->setAccessible(true);
        $prop->setValue($command, $logger);

        return $command;
    }

    public function testFetchDoajExport_StripsXmlDeclarationAndRecordsTags(): void
    {
        $rawXml  = '<?xml version="1.0"?>' . PHP_EOL
                 . '<records>' . PHP_EOL
                 . '<record><title>Test</title></record>' . PHP_EOL
                 . '</records>';
        $command = $this->makeCommandWithLogger($rawXml);

        $result = $command->fetchDoajExport(42);

        $this->assertStringNotContainsString('<?xml version="1.0"?>', $result);
        $this->assertStringNotContainsString('<records>', $result);
        $this->assertStringNotContainsString('</records>', $result);
        $this->assertStringContainsString('<record><title>Test</title></record>', $result);
    }

    public function testFetchDoajExport_EmptyResponse_ReturnsEmpty(): void
    {
        $command = $this->makeCommandWithLogger('');
        $this->assertSame('', $command->fetchDoajExport('doc123'));
    }

    public function testFetchDoajExport_MultipleRecords_PreservesInnerXml(): void
    {
        $rawXml  = '<?xml version="1.0"?><records><record><id>1</id></record><record><id>2</id></record></records>';
        $command = $this->makeCommandWithLogger($rawXml);

        $result = $command->fetchDoajExport(1);

        $this->assertStringContainsString('<record><id>1</id></record>', $result);
        $this->assertStringContainsString('<record><id>2</id></record>', $result);
    }

    // -------------------------------------------------------------------------
    // APICALLVOL constant
    // -------------------------------------------------------------------------

    public function testApiCallVolConstant(): void
    {
        $this->assertStringStartsWith('volumes', CreateDoajVolumeExportsCommand::APICALLVOL);
        $this->assertStringContainsString('rvcode=', CreateDoajVolumeExportsCommand::APICALLVOL);
    }

    // -------------------------------------------------------------------------
    // retrieveJournalCodes() - "allJournals" mode
    // -------------------------------------------------------------------------

    /**
     * Build a command whose HTTP client answers with the given responses.
     *
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history Filled with the sent requests
     */
    private function makeCommandWithClient(array $responses, array &$history): CreateDoajVolumeExportsCommand
    {
        if (!defined('EPISCIENCES_API_URL')) {
            define('EPISCIENCES_API_URL', 'https://api.episciences.org/api/');
        }

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $command = new CreateDoajVolumeExportsCommand();
        $logger  = new Logger('test');
        $logger->pushHandler(new \Monolog\Handler\NullHandler());

        (new \ReflectionProperty(CreateDoajVolumeExportsCommand::class, 'logger'))->setValue($command, $logger);
        (new \ReflectionProperty(CreateDoajVolumeExportsCommand::class, 'client'))->setValue($command, new Client(['handler' => $stack]));

        return $command;
    }

    public function testRetrieveJournalCodes_PlainJsonList_ReturnsCodes(): void
    {
        $history = [];
        $body    = json_encode([['rvid' => 1, 'code' => 'dmtcs'], ['rvid' => 2, 'code' => 'jdmdh']], JSON_THROW_ON_ERROR);
        $command = $this->makeCommandWithClient([new Response(200, [], $body)], $history);

        $this->assertSame(['dmtcs', 'jdmdh'], $command->retrieveJournalCodes());
        $this->assertCount(1, $history);
        $this->assertSame('application/json', $history[0]['request']->getHeaderLine('Accept'));
        $this->assertStringContainsString('pagination=false', $history[0]['request']->getUri()->getQuery());
    }

    public function testRetrieveJournalCodes_HydraResponse_ReturnsCodes(): void
    {
        $history = [];
        $body    = json_encode([
            '@type'        => 'hydra:Collection',
            'hydra:member' => [['rvid' => 1, 'code' => 'dmtcs'], ['rvid' => 2, 'code' => 'jdmdh']],
        ], JSON_THROW_ON_ERROR);
        $command = $this->makeCommandWithClient([new Response(200, [], $body)], $history);

        $this->assertSame(['dmtcs', 'jdmdh'], $command->retrieveJournalCodes());
    }

    public function testRetrieveJournalCodes_HttpError_ReturnsEmpty(): void
    {
        $history = [];
        $command = $this->makeCommandWithClient([new Response(500)], $history);

        $this->assertSame([], $command->retrieveJournalCodes());
    }

    public function testRetrieveJournalCodes_InvalidJson_ReturnsEmpty(): void
    {
        $history = [];
        $command = $this->makeCommandWithClient([new Response(200, [], 'not json')], $history);

        $this->assertSame([], $command->retrieveJournalCodes());
    }

    public function testRetrieveJournalCodes_NonArrayJson_ReturnsEmpty(): void
    {
        $history = [];
        $command = $this->makeCommandWithClient([new Response(200, [], 'null')], $history);

        $this->assertSame([], $command->retrieveJournalCodes());
    }

    // -------------------------------------------------------------------------
    // mergeDoajExportFromVolume() - cache check before the per-paper API calls
    // -------------------------------------------------------------------------

    public function testMergeDoajExportFromVolume_UnchangedVolume_MakesNoApiCall(): void
    {
        $rvCode = 'test-doaj-cache-' . uniqid('', true);
        CreateDoajVolumeExportsCommand::setCacheDocIdsList('42', [101, 102], $rvCode);

        try {
            $history = [];
            // No queued response: any HTTP request would throw
            $command = $this->makeCommandWithClient([], $history);
            $method  = new \ReflectionMethod(CreateDoajVolumeExportsCommand::class, 'mergeDoajExportFromVolume');
            $method->invoke($command, ['vid' => 42, 'papers' => [['paperid' => 101], ['paperid' => 102]]], $rvCode, false, true);

            $this->assertSame([], $history);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove(CACHE_PATH_METADATA . $rvCode);
        }
    }
}
