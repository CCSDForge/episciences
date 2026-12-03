<?php

namespace unit\scripts;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use MergePdfVolCommand;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputDefinition;

require_once __DIR__ . '/../../../scripts/MergePdfVolCommand.php';

/**
 * Unit tests for MergePdfVolCommand.
 *
 * Focuses on pure static logic (no bootstrap, no DB, no HTTP).
 */
class MergePdfVolCommandTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Command metadata
    // -------------------------------------------------------------------------

    public function testCommandName(): void
    {
        $command = new MergePdfVolCommand();
        $this->assertSame('volume:merge-pdf', $command->getName());
    }

    public function testCommandHasRvcodeOption(): void
    {
        $definition = (new MergePdfVolCommand())->getDefinition();
        $this->assertInstanceOf(InputDefinition::class, $definition);
        $this->assertTrue($definition->hasOption('rvcode'));
        $this->assertTrue($definition->getOption('rvcode')->isValueRequired(), 'rvcode must require a value');
    }

    public function testCommandHasDryRunOption(): void
    {
        $definition = (new MergePdfVolCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('dry-run'));
        $this->assertFalse($definition->getOption('dry-run')->acceptValue(), 'dry-run must be a flag');
    }

    public function testCommandHasIgnoreCacheOption(): void
    {
        $definition = (new MergePdfVolCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('ignore-cache'));
        $this->assertFalse($definition->getOption('ignore-cache')->acceptValue(), 'ignore-cache must be a flag');
    }

    public function testCommandHasRemoveCacheOption(): void
    {
        $definition = (new MergePdfVolCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('remove-cache'));
        $this->assertFalse($definition->getOption('remove-cache')->acceptValue(), 'remove-cache must be a flag');
    }

    // -------------------------------------------------------------------------
    // getPaperIdCollection() — public static, pure
    // -------------------------------------------------------------------------

    public function testGetPaperIdCollection_EmptyArray_ReturnsEmpty(): void
    {
        $this->assertSame([], MergePdfVolCommand::getPaperIdCollection([]));
    }

    public function testGetPaperIdCollection_ExtractsPaperIds(): void
    {
        $data = [
            ['paperid' => 101, 'title' => 'A'],
            ['paperid' => 202, 'title' => 'B'],
            ['paperid' => 303, 'title' => 'C'],
        ];
        $this->assertSame([101, 202, 303], MergePdfVolCommand::getPaperIdCollection($data));
    }

    public function testGetPaperIdCollection_MissingPaperid_RowSkipped(): void
    {
        // array_column() silently skips rows where the key is absent
        $data = [
            ['title' => 'A'],          // no 'paperid' -> skipped
            ['paperid' => 5, 'title' => 'B'],
        ];
        $result = MergePdfVolCommand::getPaperIdCollection($data);
        $this->assertCount(1, $result);
        $this->assertContains(5, $result);
    }

    // -------------------------------------------------------------------------
    // isValidPdf() — public static
    // -------------------------------------------------------------------------

    public function testIsValidPdf_NonExistentFile_ReturnsFalse(): void
    {
        $this->assertFalse(MergePdfVolCommand::isValidPdf('/nonexistent/path/to/file.pdf'));
    }

    public function testIsValidPdf_FileWithPdfHeader_ReturnsTrue(): void
    {
        // Create a temp file with a valid PDF header and correct MIME type
        $tmp = tempnam(sys_get_temp_dir(), 'test_pdf_');
        try {
            // A minimal valid PDF document
            $minimalPdf = "%PDF-1.0\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
                        . "2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
                        . "3 0 obj<</Type/Page/MediaBox[0 0 3 3]>>endobj\n"
                        . "xref\n0 4\n0000000000 65535 f\n0000000009 00000 n\n"
                        . "0000000058 00000 n\n0000000115 00000 n\n"
                        . "trailer<</Size 4/Root 1 0 R>>\nstartxref\n190\n%%EOF";
            file_put_contents($tmp, $minimalPdf);
            $this->assertTrue(MergePdfVolCommand::isValidPdf($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    public function testIsValidPdf_NonPdfFile_ReturnsFalse(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'test_notpdf_');
        try {
            file_put_contents($tmp, 'This is not a PDF file at all.');
            $this->assertFalse(MergePdfVolCommand::isValidPdf($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    // -------------------------------------------------------------------------
    // APICALLVOL constant
    // -------------------------------------------------------------------------

    public function testApiCallVolConstant(): void
    {
        $this->assertStringStartsWith('volumes', MergePdfVolCommand::APICALLVOL);
        $this->assertStringContainsString('rvcode=', MergePdfVolCommand::APICALLVOL);
    }

    // -------------------------------------------------------------------------
    // retrieveJournalCodes() - "allJournals" mode
    // -------------------------------------------------------------------------

    /**
     * Build a command with a silent logger, and an HTTP client answering with the given responses.
     *
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history Filled with the sent requests
     * @return array{0: MergePdfVolCommand, 1: Client}
     */
    private function makeCommandAndClient(array $responses, array &$history): array
    {
        if (!defined('EPISCIENCES_API_URL')) {
            define('EPISCIENCES_API_URL', 'https://api.episciences.org/api/');
        }

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $command = new MergePdfVolCommand();
        $logger  = new Logger('test');
        $logger->pushHandler(new NullHandler());
        (new \ReflectionProperty(MergePdfVolCommand::class, 'logger'))->setValue($command, $logger);

        return [$command, new Client(['handler' => $stack])];
    }

    public function testRetrieveJournalCodes_PlainJsonList_ReturnsCodes(): void
    {
        $history = [];
        $body    = json_encode([['rvid' => 1, 'code' => 'dmtcs'], ['rvid' => 2, 'code' => 'jdmdh']], JSON_THROW_ON_ERROR);
        [$command, $client] = $this->makeCommandAndClient([new Response(200, [], $body)], $history);

        $this->assertSame(['dmtcs', 'jdmdh'], $command->retrieveJournalCodes($client));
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
        [$command, $client] = $this->makeCommandAndClient([new Response(200, [], $body)], $history);

        $this->assertSame(['dmtcs', 'jdmdh'], $command->retrieveJournalCodes($client));
    }

    public function testRetrieveJournalCodes_HttpError_ReturnsEmpty(): void
    {
        $history = [];
        [$command, $client] = $this->makeCommandAndClient([new Response(500)], $history);

        $this->assertSame([], $command->retrieveJournalCodes($client));
    }

    public function testRetrieveJournalCodes_NonArrayJson_ReturnsEmpty(): void
    {
        $history = [];
        [$command, $client] = $this->makeCommandAndClient([new Response(200, [], 'null')], $history);

        $this->assertSame([], $command->retrieveJournalCodes($client));
    }

    // -------------------------------------------------------------------------
    // mergePdfFromVolume() - cache check before the per-paper API calls
    // -------------------------------------------------------------------------

    public function testMergePdfFromVolume_UnchangedVolume_MakesNoApiCall(): void
    {
        $rvCode = 'test-pdf-cache-' . uniqid('', true);
        MergePdfVolCommand::setCacheDocIdsList('42', [101, 102], $rvCode);

        try {
            // Count the requests: getDocIdsSortedByPosition() swallows HTTP errors, so a failing
            // handler alone would not reveal a call
            $calls   = 0;
            $handler = static function () use (&$calls) {
                $calls++;
                return Create::promiseFor(new Response(404));
            };

            $command = new MergePdfVolCommand();
            $logger  = new Logger('test');
            $logger->pushHandler(new NullHandler());
            (new \ReflectionProperty(MergePdfVolCommand::class, 'logger'))->setValue($command, $logger);

            $method = new \ReflectionMethod(MergePdfVolCommand::class, 'mergePdfFromVolume');
            $result = $method->invoke(
                $command,
                ['vid' => 42, 'papers' => [['paperid' => 101], ['paperid' => 102]]],
                new Client(['handler' => $handler]),
                $rvCode,
                false,
                true
            );

            $this->assertSame('skipped', $result);
            $this->assertSame(0, $calls);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove(CACHE_PATH_METADATA . $rvCode);
        }
    }
}
