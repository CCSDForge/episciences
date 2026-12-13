<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Episciences\Security\AccessLog;
use Episciences_Tools;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once __DIR__ . '/Security/SecurityLogCaptureTrait.php';

/**
 * Translation files are written in one folder per language code, directly under the given path.
 */
final class ToolsWriteTranslationsTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private string $root = '';

    /** Folder given to writeTranslations() */
    private string $path = '';

    protected function setUp(): void
    {
        // build/ of the project: ignored by git, and writable by the test user (see make test-php)
        $this->root = dirname(__DIR__, 4) . '/build/phpunit-write-translations-' . bin2hex(random_bytes(6));
        $this->path = $this->root . '/journal/languages/';
        self::assertTrue(mkdir($this->path, 0777, true), 'temporary folder created');
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    /**
     * @return list<string> files under the temporary root, relative to it
     */
    private function writtenFiles(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isFile()) {
                $files[] = substr($entry->getPathname(), strlen($this->root) + 1);
            }
        }
        sort($files);

        return $files;
    }

    public function testWritesOneFilePerLanguage(): void
    {
        $written = Episciences_Tools::writeTranslations(
            ['fr' => ['b' => 'deux', 'a' => 'un'], 'en' => ['a' => 'one'], 'pt_BR' => ['a' => 'um']],
            $this->path,
            'mails.php'
        );

        self::assertIsInt($written);
        self::assertGreaterThan(0, $written);
        self::assertSame(
            ['journal/languages/en/mails.php', 'journal/languages/fr/mails.php', 'journal/languages/pt_BR/mails.php'],
            $this->writtenFiles()
        );
        self::assertSame(['a' => 'un', 'b' => 'deux'], require $this->path . 'fr/mails.php');
        self::assertSame([], $this->loggedEvents());
    }

    public function testNumericLanguageKeysAreSkipped(): void
    {
        Episciences_Tools::writeTranslations(['en' => ['a' => 'one'], 0 => ['a' => 'zero']], $this->path, 'mails.php');

        self::assertSame(['journal/languages/en/mails.php'], $this->writtenFiles());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function languageKeyOutsideTheCodeFormatProvider(): array
    {
        return [
            'parent segment' => ['../../other'],
            'separator' => ['en/emails'],
            'upper case' => ['EN'],
            'too long' => ['english'],
            'empty' => [''],
            'trailing line feed' => ["en\n"],
        ];
    }

    #[DataProvider('languageKeyOutsideTheCodeFormatProvider')]
    public function testLanguageKeysFollowTheLanguageCodeFormat(string $language): void
    {
        $written = Episciences_Tools::writeTranslations(
            ['en' => ['a' => 'one'], $language => ['a' => 'other']],
            $this->path,
            'mails.php'
        );

        self::assertFalse($written);
        self::assertSame([], $this->writtenFiles(), 'nothing is written, not even the valid languages');
        self::assertSame([[AccessLog::UNSAFE_PATH, 'translation_language_format']], $this->loggedEvents());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fileNameWithSeveralSegmentsProvider(): array
    {
        return [
            'parent segment' => ['../mails.php'],
            'sub-folder' => ['emails/mails.php'],
            'back slash' => ['emails\\mails.php'],
            'current folder' => ['.'],
            'empty' => [''],
        ];
    }

    #[DataProvider('fileNameWithSeveralSegmentsProvider')]
    public function testFileNameIsASingleSegment(string $file): void
    {
        $written = Episciences_Tools::writeTranslations(['en' => ['a' => 'one']], $this->path, $file);

        self::assertFalse($written);
        self::assertSame([], $this->writtenFiles());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'translation_file_name']], $this->loggedEvents());
    }

    public function testLanguageFolderResolvesUnderThePath(): void
    {
        mkdir($this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->path . 'fr');

        $written = Episciences_Tools::writeTranslations(['en' => ['a' => 'one'], 'fr' => ['a' => 'un']], $this->path, 'mails.php');

        self::assertFalse($written);
        self::assertSame([], $this->writtenFiles());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'outside_base_directory']], $this->loggedEvents());
    }

    public function testMissingPathIsNotCreated(): void
    {
        self::assertFalse(Episciences_Tools::writeTranslations(['en' => ['a' => 'one']], $this->root . '/missing/', 'mails.php'));
        self::assertDirectoryDoesNotExist($this->root . '/missing');
    }
}
