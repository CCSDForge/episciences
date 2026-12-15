<?php

declare(strict_types=1);

namespace unit\library\Episciences\Website;

use Episciences_Website_Navigation_Page_Custom;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Files of a custom page follow its permalink, inside the folder of the pages of the journal.
 *
 * The folder of the pages is a folder under build/, a few levels deep.
 */
final class Episciences_Website_Navigation_Page_CustomPermalinkFilesTest extends TestCase
{
    private const string OLD = 'old-page';

    private string $root = '';

    private string $pageDirectory = '';

    protected function setUp(): void
    {
        $build = dirname(__DIR__, 5) . '/build';
        $this->root = $build . '/phpunit-custom-page-' . bin2hex(random_bytes(6));
        $this->pageDirectory = $this->root . '/a/b/c/d/pages/';
        self::assertTrue(mkdir($this->pageDirectory, 0777, true), 'temporary folder created');
        self::assertStringStartsWith(realpath($build) . '/', (string)realpath($this->pageDirectory));

        file_put_contents($this->pageDirectory . self::OLD . '.en.html', '<p>en</p>');
        file_put_contents($this->pageDirectory . self::OLD . '.fr.html', '<p>fr</p>');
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
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function page(string $permalien = self::OLD): Episciences_Website_Navigation_Page_Custom
    {
        return new class ($this->pageDirectory, ['languages' => ['en', 'fr'], 'permalien' => $permalien]) extends Episciences_Website_Navigation_Page_Custom {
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
        };
    }

    /**
     * @return list<string> files under the temporary folder, relative to it
     */
    private function files(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $files[] = substr($entry->getPathname(), strlen($this->root));
        }
        sort($files);

        return $files;
    }

    public function testFilesFollowTheNewPermalink(): void
    {
        $page = $this->page();

        $page->setPermalien('new-page-2');

        self::assertSame('new-page-2', $page->getPermalien());
        self::assertSame(['/a/b/c/d/pages/new-page-2.en.html', '/a/b/c/d/pages/new-page-2.fr.html'], $this->files());
    }

    public function testPermalinkSavedInAnotherFormatIsKeptWhenThePageIsLoaded(): void
    {
        $page = $this->page('Former_Page.v1');

        self::assertSame('Former_Page.v1', $page->getPermalien());
    }

    public function testPermalinkSavedInAnotherFormatCanBeReplaced(): void
    {
        rename($this->pageDirectory . self::OLD . '.en.html', $this->pageDirectory . 'Former_Page.en.html');
        rename($this->pageDirectory . self::OLD . '.fr.html', $this->pageDirectory . 'Former_Page.fr.html');
        $page = $this->page('Former_Page');

        $page->setPermalien('former-page');

        self::assertSame(['/a/b/c/d/pages/former-page.en.html', '/a/b/c/d/pages/former-page.fr.html'], $this->files());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function permalinksOutOfFormatProvider(): iterable
    {
        yield 'parent folder' => ['../moved'];
        yield 'two parent folders' => ['../../moved'];
        yield 'sub folder' => ['sub/moved'];
        yield 'leading slash' => ['/moved'];
        yield 'capital letter' => ['Moved'];
        yield 'dot' => ['moved.page'];
        yield 'underscore' => ['moved_page'];
        yield 'space' => ['moved page'];
        yield 'accent' => ['pagé'];
        yield 'leading dash' => ['-moved'];
        yield 'empty' => [''];
        yield 'line break' => ["moved\n"];
        yield 'over 100 characters' => [str_repeat('a', 101)];
    }

    #[DataProvider('permalinksOutOfFormatProvider')]
    public function testPermalinkMustBeLowercaseLettersDigitsAndDashes(string $permalien): void
    {
        $page = $this->page();

        $page->setPermalien($permalien);

        self::assertSame(self::OLD, $page->getPermalien());
        self::assertNull($page->getPreviousPermalien());
        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testPermalinkOf100CharactersIsAccepted(): void
    {
        $permalien = str_repeat('a', 100);
        $page = $this->page();

        $page->setPermalien($permalien);

        self::assertSame($permalien, $page->getPermalien());
        self::assertFileExists($this->pageDirectory . $permalien . '.en.html');
    }

    #[DataProvider('permalinksOutOfFormatProvider')]
    public function testRenamedFilesStayInTheFolderOfThePages(string $permalien): void
    {
        $this->page()->renamePage(self::OLD, $permalien);

        self::assertSame(['/a/b/c/d/pages/old-page.en.html', '/a/b/c/d/pages/old-page.fr.html'], $this->files());
    }

    public function testOnlyFilesOfTheFolderOfThePagesAreRenamed(): void
    {
        file_put_contents($this->root . '/a/b/c/d/other.en.html', '<p>other</p>');

        $this->page()->renamePage('../other', 'new-page');

        self::assertSame([
            '/a/b/c/d/other.en.html',
            '/a/b/c/d/pages/old-page.en.html',
            '/a/b/c/d/pages/old-page.fr.html',
        ], $this->files());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function permalinksOtherThanTextProvider(): iterable
    {
        yield 'list' => [['new-page']];
        yield 'null' => [null];
    }

    #[DataProvider('permalinksOtherThanTextProvider')]
    public function testPermalinkIsText(mixed $permalien): void
    {
        self::assertFalse(Episciences_Website_Navigation_Page_Custom::isValidPermalien($permalien));
    }
}
