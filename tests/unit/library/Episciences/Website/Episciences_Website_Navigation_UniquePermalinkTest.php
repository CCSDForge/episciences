<?php

declare(strict_types=1);

namespace unit\library\Episciences\Website;

use Episciences_Website_Navigation;
use Episciences_Website_Navigation_Page_Custom;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Custom pages saved with the menu get a permalink of their own.
 *
 * The folder of the pages is a folder under build/; the menu rows are recorded, not written.
 */
final class Episciences_Website_Navigation_UniquePermalinkTest extends TestCase
{
    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    private string $root = '';

    /** @var list<array<string, mixed>> */
    private array $insertedRows = [];

    protected function setUp(): void
    {
        $build = dirname(__DIR__, 5) . '/build';
        $this->root = $build . '/phpunit-unique-permalink-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/pages', 0777, true), 'temporary folder created');
        self::assertStringStartsWith(realpath($build) . '/', (string)realpath($this->root));

        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertNotNull($this->previousAdapter);
        $adapter = $this->getMockBuilder($this->previousAdapter::class)
            ->setConstructorArgs([$this->previousAdapter->getConfig()])
            ->onlyMethods(['insert', 'update', 'delete', 'fetchAll', 'fetchRow'])
            ->getMock();
        $adapter->method('insert')->willReturnCallback(function (mixed $table, array $bind): int {
            $this->insertedRows[] = $bind;
            return 1;
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($adapter);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function page(string $permalien, string $label): Episciences_Website_Navigation_Page_Custom
    {
        $options = ['languages' => ['en'], 'permalien' => $permalien, 'labels' => ['en' => $label]];

        return new class ($this->root . '/pages/', $options) extends Episciences_Website_Navigation_Page_Custom {
            /**
             * @param array<string, mixed> $options
             */
            public function __construct(private readonly string $directory, array $options)
            {
                parent::__construct($options);
            }

            #[\Override]
            protected function getPageDirectory(): string
            {
                return $this->directory;
            }

            /**
             * Saved as a custom page
             */
            #[\Override]
            public function getPageClass(): string
            {
                return Episciences_Website_Navigation_Page_Custom::class;
            }
        };
    }

    /**
     * Saves $second after $first, both custom pages of the menu, and returns the permalink saved for $second
     */
    private function saveSecond(Episciences_Website_Navigation_Page_Custom $first, Episciences_Website_Navigation_Page_Custom $second): string
    {
        $navigation = new Episciences_Website_Navigation(['sid' => 1, 'languages' => ['en']]);
        $navigation->addPage($first);
        $navigation->addPage($second);

        $navigation->savePage($second);

        self::assertCount(1, $this->insertedRows);
        return (string)$this->insertedRows[0]['ACTION'];
    }

    /**
     * @return iterable<string, array{string, string}> permalink of both pages, permalink saved for the second one
     */
    public static function duplicatePermalinksProvider(): iterable
    {
        yield 'short permalink' => ['my-page', 'my-page1'];
        yield 'numbered permalink' => ['my-page-2', 'my-page-3'];
        yield '100 characters' => [str_repeat('a', 100), str_repeat('a', 99) . '1'];
        yield '100 characters, numbered' => [str_repeat('a', 98) . '-9', str_repeat('a', 97) . '-10'];
    }

    #[DataProvider('duplicatePermalinksProvider')]
    public function testDuplicatePermalinkIsNumbered(string $permalien, string $expected): void
    {
        $saved = $this->saveSecond($this->page($permalien, 'First page'), $this->page($permalien, 'Second page'));

        self::assertSame($expected, $saved);
        self::assertTrue(Episciences_Website_Navigation_Page_Custom::isValidPermalien($saved));
    }
}
