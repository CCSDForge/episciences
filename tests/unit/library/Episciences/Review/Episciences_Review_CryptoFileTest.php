<?php

declare(strict_types=1);

namespace unit\library\Episciences\Review;

use Episciences_Repositories;
use Episciences_Review;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * File creation mode and error handling for Episciences_Review::checkAndCreateIfNotExistsCryptoFile().
 */
final class Episciences_Review_CryptoFileTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = dirname(__DIR__, 5) . '/build/phpunit-crypto-' . bin2hex(random_bytes(5));
        self::assertTrue(mkdir($this->tempDir, 0755, true));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir === '' || !is_dir($this->tempDir)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            @chmod($entry->getPathname(), 0700);
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->tempDir);
    }

    private function buildReview(): TestableCryptoReview
    {
        $review = new TestableCryptoReview();
        $review->setRvid(1);
        $review->setSetting(Episciences_Review::SETTING_REPOSITORIES, [(string)Episciences_Repositories::ARXIV_REPO_ID]);
        $review->setSetting(Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD, '1');

        return $review;
    }

    public function testCryptoFileIsReadOnlyForOwnerAndGroupOfTheJournalFolder(): void
    {
        $path = $this->tempDir . '/journal-crypto.json';
        $this->buildReview()->createCryptoAt($path);

        self::assertFileExists($path);
        clearstatcache(true, $path);
        self::assertSame(0440, fileperms($path) & 0777);
        self::assertSame(filegroup($this->tempDir), filegroup($path));
    }

    public function testFailureToWriteCryptoFileThrowsGenericRuntimeExceptionWithoutExposingPath(): void
    {
        $missingDirPath = $this->tempDir . '/nonexistent/dir/journal-crypto.json';

        try {
            $this->buildReview()->createCryptoAt($missingDirPath);
            self::fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            self::assertStringNotContainsString($missingDirPath, $exception->getMessage());
            self::assertStringNotContainsString($this->tempDir, $exception->getMessage());
        }
    }
}

final class TestableCryptoReview extends Episciences_Review
{
    public function createCryptoAt(string $path): void
    {
        $this->checkAndCreateIfNotExistsCryptoFile($path);
    }
}
