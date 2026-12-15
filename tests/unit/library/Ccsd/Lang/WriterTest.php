<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Lang;

use Ccsd_Lang_Writer;
use Episciences\Security\AccessLog;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 2) . '/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Translation files written by Ccsd_Lang_Writer stay under the base folder and keep values literal.
 */
final class WriterTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private string $root = '';

    private string $path = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 5) . '/build/phpunit-lang-writer-' . bin2hex(random_bytes(6));
        $this->path = $this->root . '/journal/languages/';
        self::assertTrue(mkdir($this->path, 0777, true), 'temporary folder created');
        unset($GLOBALS['ccsd_lang_writer_probe'], $GLOBALS['ccsd_lang_reader_probe']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['ccsd_lang_writer_probe'], $GLOBALS['ccsd_lang_reader_probe']);

        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @return list<string>
     */
    private function writtenFiles(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isFile()) {
                $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
            }
        }
        sort($files);

        return $files;
    }

    public function testWriteCreatesOneFilePerLanguageAndPreservesSpecialCharacters(): void
    {
        $frenchQuoted = 'Menu \\"; $GLOBALS[\'ccsd_lang_writer_probe\'] = true; //';
        $data = [
            'menu_item_1' => [
                'en' => 'News & "$var" ${foo} \'quoted\'',
                'fr' => $frenchQuoted,
            ],
            'menu_item_2' => [
                'en' => "Line 1\nLine 2 \\\"ok\\\"",
                'fr' => 'Accueil',
            ],
        ];

        $writer = new Ccsd_Lang_Writer($data);
        $written = $writer->write($this->path, 'menu');

        self::assertTrue($written);
        self::assertFalse(isset($GLOBALS['ccsd_lang_writer_probe']));
        self::assertSame(
            ['journal/languages/en/menu.php', 'journal/languages/fr/menu.php'],
            $this->writtenFiles()
        );

        /** @var array<string, string> $en */
        $en = include $this->path . 'en/menu.php';
        /** @var array<string, string> $fr */
        $fr = include $this->path . 'fr/menu.php';

        self::assertFalse(isset($GLOBALS['ccsd_lang_writer_probe']));
        self::assertSame([
            'menu_item_1' => 'News & "$var" ${foo} \'quoted\'',
            'menu_item_2' => "Line 1\nLine 2 \\\"ok\\\"",
        ], $en);
        self::assertSame([
            'menu_item_1' => $frenchQuoted,
            'menu_item_2' => 'Accueil',
        ], $fr);
        self::assertSame([], $this->loggedEvents());
    }

    public function testAddMergesExistingEntriesAndPreservesSpecialCharacters(): void
    {
        mkdir($this->path . 'fr', 0777, true);
        file_put_contents($this->path . 'fr/news.php', "<?php\nreturn ['title_1' => 'Ancien titre'];\n");

        $specialTitle = 'Nouveau \\"; $GLOBALS[\'ccsd_lang_writer_probe\'] = true; $var //';
        $writer = new Ccsd_Lang_Writer([
            'title_2' => ['fr' => $specialTitle],
        ]);
        $added = $writer->add($this->path, 'news');

        self::assertTrue($added);
        /** @var array<string, string> $fr */
        $fr = include $this->path . 'fr/news.php';

        self::assertFalse(isset($GLOBALS['ccsd_lang_writer_probe']));
        self::assertSame([
            'title_1' => 'Ancien titre',
            'title_2' => $specialTitle,
        ], $fr);
        self::assertSame([], $this->loggedEvents());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function languageKeyOutsideCodeFormatProvider(): array
    {
        return [
            'parent segment' => ['../../other'],
            'separator' => ['en/sub'],
            'upper case' => ['EN'],
            'too long' => ['english'],
            'empty' => [''],
            'trailing line feed' => ["en\n"],
        ];
    }

    #[DataProvider('languageKeyOutsideCodeFormatProvider')]
    public function testWriteRejectsLanguageKeysOutsideCodeFormat(string $language): void
    {
        $writer = new Ccsd_Lang_Writer([
            'item_1' => ['en' => 'Home', $language => 'Other'],
        ]);

        self::assertFalse($writer->write($this->path, 'menu'));
        self::assertSame([], $this->writtenFiles());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'translation_language_format']], $this->loggedEvents());
    }

    #[DataProvider('languageKeyOutsideCodeFormatProvider')]
    public function testAddRejectsLanguageKeysOutsideCodeFormat(string $language): void
    {
        $externalDir = $this->root . '/other';
        mkdir($externalDir, 0777, true);
        $externalFile = $externalDir . '/news.php';
        file_put_contents($externalFile, "<?php\n\$GLOBALS['ccsd_lang_reader_probe'] = true;\nreturn ['k' => 'v'];\n");

        $writer = new Ccsd_Lang_Writer([
            'title_1' => ['en' => 'News', $language => 'Value'],
        ]);

        self::assertFalse($writer->add($this->path, 'news'));
        self::assertFalse(isset($GLOBALS['ccsd_lang_reader_probe']));
        self::assertSame(['other/news.php'], $this->writtenFiles());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'translation_language_format']], $this->loggedEvents());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function multiSegmentPrefixProvider(): array
    {
        return [
            'parent segment' => ['../menu'],
            'sub folder' => ['sub/menu'],
            'back slash' => ['sub\\menu'],
            'dot' => ['.'],
            'empty' => [''],
        ];
    }

    #[DataProvider('multiSegmentPrefixProvider')]
    public function testWriteAndAddRejectMultiSegmentPrefixFileName(string $prefix): void
    {
        $writer = new Ccsd_Lang_Writer(['item_1' => ['en' => 'Home']]);

        self::assertFalse($writer->write($this->path, $prefix));
        self::assertFalse($writer->add($this->path, $prefix));
        self::assertSame([], $this->writtenFiles());
        self::assertSame([
            [AccessLog::UNSAFE_PATH, 'translation_file_name'],
            [AccessLog::UNSAFE_PATH, 'translation_file_name'],
        ], $this->loggedEvents());
    }

    public function testWriteAndAddRejectSymlinkOutsideBaseDirectory(): void
    {
        mkdir($this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->path . 'fr');

        $writer = new Ccsd_Lang_Writer([
            'item_1' => ['en' => 'Home', 'fr' => 'Accueil'],
        ]);

        self::assertFalse($writer->write($this->path, 'menu'));
        self::assertFalse($writer->add($this->path, 'menu'));
        self::assertSame([], $this->writtenFiles());
        self::assertSame([
            [AccessLog::UNSAFE_PATH, 'outside_base_directory'],
            [AccessLog::UNSAFE_PATH, 'outside_base_directory'],
        ], $this->loggedEvents());
    }

    public function testWriteCreatesMissingRootDirectory(): void
    {
        $missing = $this->root . '/missing/languages/';
        $writer = new Ccsd_Lang_Writer(['item_1' => ['en' => 'Home']]);

        self::assertTrue($writer->write($missing, 'menu'));
        self::assertSame(['item_1' => 'Home'], include $missing . 'en/menu.php');
    }

    public function testAddCreatesMissingRootDirectory(): void
    {
        $missing = $this->root . '/other/languages/';
        $writer = new Ccsd_Lang_Writer(['item_1' => ['en' => 'Home']]);

        self::assertTrue($writer->add($missing, 'menu'));
        self::assertSame(['item_1' => 'Home'], include $missing . 'en/menu.php');
    }

    public function testMissingRootDirectoryIsNotCreatedForAnUnsafeFileName(): void
    {
        $missing = $this->root . '/unsafe/';
        $writer = new Ccsd_Lang_Writer(['item_1' => ['en' => 'Home']]);

        self::assertFalse($writer->write($missing, '../menu'));
        self::assertDirectoryDoesNotExist($missing);
    }
}
