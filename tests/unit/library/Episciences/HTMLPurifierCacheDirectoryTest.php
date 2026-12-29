<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Episciences_HTMLPurifier;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The definition cache follows the temporary directory configured for PHP.
 */
final class HTMLPurifierCacheDirectoryTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/purifier-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testCacheIsWrittenInTheConfiguredTemporaryDirectory(): void
    {
        // sys_get_temp_dir() keeps its first answer for the whole process: a new process is needed
        $code = sprintf(
            'require %s; require_once %s; echo (new Episciences_HTMLPurifier())->purifyHtml("<p>text</p><script>x</script>");',
            var_export(dirname(APPLICATION_PATH) . '/vendor/autoload.php', true),
            var_export((new ReflectionClass(Episciences_HTMLPurifier::class))->getFileName(), true)
        );
        $process = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . $this->directory, '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);

        self::assertSame(0, proc_close($process), $output . $errors);
        self::assertStringContainsString('text', $output);
        self::assertStringNotContainsString('<script>', $output);
        self::assertNotEmpty(glob($this->directory . '/HTMLPurifier/DefinitionCache/*') ?: [], $output . $errors);
    }
}
