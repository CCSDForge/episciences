<?php

declare(strict_types=1);

namespace unit\library\Episciences\Website;

use Episciences\Security\AccessLog;
use Episciences_Website_Navigation_Page_Custom;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 1) . '/Security/SecurityLogCaptureTrait.php';

/**
 * Custom page content files are read and written inside the pages folder of the journal only.
 */
final class Episciences_Website_Navigation_Page_CustomContentFilesTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private string $root = '';

    private string $pageDirectory = '';

    private string $headerFile = '';

    private string $otherJournalPage = '';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 5) . '/build/phpunit-custom-content-' . bin2hex(random_bytes(6));
        $this->pageDirectory = $this->root . '/journalA/pages/';
        $layoutDir = $this->root . '/journalA/layout/';
        $otherPagesDir = $this->root . '/journalB/pages/';

        self::assertTrue(mkdir($this->pageDirectory, 0777, true));
        self::assertTrue(mkdir($layoutDir, 0777, true));
        self::assertTrue(mkdir($otherPagesDir, 0777, true));

        $this->headerFile = $layoutDir . 'header.en.html';
        $this->otherJournalPage = $otherPagesDir . 'index.en.html';
        file_put_contents($this->headerFile, '<header>journalA</header>');
        file_put_contents($this->otherJournalPage, '<p>journalB</p>');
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
            /** @var SplFileInfo $entry */
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->root);
    }

    private function page(string $pageName): Episciences_Website_Navigation_Page_Custom
    {
        return new class ($this->pageDirectory, ['languages' => ['en', 'fr'], 'page' => $pageName]) extends Episciences_Website_Navigation_Page_Custom {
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
     * @return list<string>
     */
    private function filesInPageDirectory(): array
    {
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->pageDirectory, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            if (!$entry->isLink() && $entry->isFile()) {
                $files[] = substr($entry->getPathname(), strlen($this->pageDirectory));
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pageNameOutsideFolderProvider(): array
    {
        return [
            'parent layout header' => ['../layout/header'],
            'other journal page' => ['../../journalB/pages/index'],
            'sub folder' => ['sub/page'],
            'back slash' => ['sub\\page'],
            'double dot' => ['..'],
            'single dot' => ['.'],
            'empty' => [''],
            'line feed' => ["index\n"],
            'tab' => ["about\t"],
            'escape' => ["about\x1b"],
            'nul' => ["about\0"],
        ];
    }

    #[DataProvider('pageNameOutsideFolderProvider')]
    public function testGetContentReadsOnlyPageFilesInsideThePageFolder(string $pageName): void
    {
        $page = $this->page($pageName);

        self::assertSame('', $page->getContent('en'));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLanguageCodeProvider(): array
    {
        return [
            'parent segment' => ['../../other'],
            'sub folder' => ['en/sub'],
            'upper case' => ['EN'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidLanguageCodeProvider')]
    public function testGetContentRejectsInvalidLanguageCode(string $lang): void
    {
        $page = $this->page('about');

        self::assertSame('', $page->getContent($lang));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    public function testGetContentDoesNotFollowSymlinkOutsidePageFolder(): void
    {
        symlink($this->otherJournalPage, $this->pageDirectory . 'linked.en.html');

        self::assertSame('', $this->page('linked')->getContent('en'));
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    #[DataProvider('pageNameOutsideFolderProvider')]
    public function testSetContentDoesNotWriteOutsidePageFolder(string $pageName): void
    {
        $page = $this->page($pageName);

        $page->setContent(['en' => '<p>Replaced</p>']);

        self::assertSame('<header>journalA</header>', file_get_contents($this->headerFile));
        self::assertSame('<p>journalB</p>', file_get_contents($this->otherJournalPage));
        self::assertSame([], $this->filesInPageDirectory());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    public function testSetContentRejectsLanguageOutsideCodeFormat(): void
    {
        $page = $this->page('about');

        $page->setContent(['en' => '<p>Valid</p>', '../other' => '<p>Other</p>']);

        self::assertSame([], $this->filesInPageDirectory());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_language_format']], $this->loggedEvents());
    }

    public function testSetContentDoesNotTruncateSymlinkTargetThroughLocales(): void
    {
        symlink($this->otherJournalPage, $this->pageDirectory . 'linked.en.html');
        $page = $this->page('linked');

        $page->setContent(['fr' => '<p>Fr</p>'], ['en' => 'English']);

        self::assertSame('<p>journalB</p>', file_get_contents($this->otherJournalPage));
        self::assertSame(['linked.fr.html'], $this->filesInPageDirectory());
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    public function testSetContentDoesNotWriteThroughDanglingSymlink(): void
    {
        $target = $this->root . '/journalB/pages/created.en.html';
        symlink($target, $this->pageDirectory . 'dangling.en.html');

        $this->page('dangling')->setContent(['en' => '<p>Body</p>']);

        self::assertFileDoesNotExist($target);
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    public function testSetContentDoesNotCreateMissingDirectoryForInvalidPageName(): void
    {
        $missingDirectory = $this->root . '/missing/pages/';
        $page = new class ($missingDirectory, ['languages' => ['en', 'fr'], 'page' => '../layout/header']) extends Episciences_Website_Navigation_Page_Custom {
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

        $page->setContent(['en' => '<p>Body</p>']);

        self::assertDirectoryDoesNotExist($missingDirectory);
        self::assertSame([[AccessLog::UNSAFE_PATH, 'page_file_path']], $this->loggedEvents());
    }

    public function testSetContentBackupKeepsFullPageNameWithHtmlSuffix(): void
    {
        $page = $this->page('about.html');
        $page->setContent(['en' => '<p>Version 1</p>']);
        $page->setContent(['en' => '<p>Version 2</p>']);

        $files = $this->filesInPageDirectory();
        self::assertContains('about.html.en.html', $files);
        $backups = array_values(array_filter(
            $files,
            static fn(string $file): bool => preg_match('/^about\.html\.en\.\d+\.html$/', $file) === 1
        ));
        self::assertCount(1, $backups);
        self::assertSame([], array_values(array_filter(
            $files,
            static fn(string $file): bool => str_starts_with($file, 'about.en.')
        )));
    }

    public function testRenamePageDoesNotRenameSymlinkedFile(): void
    {
        symlink($this->otherJournalPage, $this->pageDirectory . 'linked.en.html');
        $page = $this->page('linked');

        $page->renamePage('linked', 'moved');

        self::assertTrue(is_link($this->pageDirectory . 'linked.en.html'));
        self::assertFileDoesNotExist($this->pageDirectory . 'moved.en.html');
        self::assertSame('<p>journalB</p>', file_get_contents($this->otherJournalPage));
    }

    public function testSetContentAndGetContentWorkForValidAndLegacyPageNames(): void
    {
        foreach (['about-us', 'Former_Page.v1'] as $pageName) {
            $page = $this->page($pageName);
            $page->setContent(['en' => '<p>Version 1</p>']);
            self::assertSame('<p>Version 1</p>', $page->getContent('en'));

            $page->setContent(['en' => '<p>Version 2</p>']);
            self::assertSame('<p>Version 2</p>', $page->getContent('en'));
        }

        self::assertSame([], $this->loggedEvents());
    }
}
