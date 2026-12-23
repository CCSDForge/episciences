<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\ReportFileStore;
use Episciences_Tools;
use PHPUnit\Framework\TestCase;

final class ReportFileStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/review-report-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/upload', '%PDF');
    }

    protected function tearDown(): void
    {
        Episciences_Tools::deleteDir($this->directory);
    }

    public function testAReportIsKeptInTheDirectoryOfItsPaperThenDeleted(): void
    {
        $store = new ReportFileStore($this->directory);
        $name = $store->store(12, $this->directory . '/upload');
        $path = $store->path(12, $name);

        self::assertNotNull($path);
        self::assertStringEqualsFile($path, '%PDF');
        self::assertStringStartsWith($this->directory . '/12/', $path);
        self::assertNull($store->path(13, $name));

        $store->delete(12, $name);
        self::assertNull($store->path(12, $name));
    }

    public function testAFileOutOfTheDirectoryIsNeverGiven(): void
    {
        $store = new ReportFileStore($this->directory);
        $store->store(12, $this->directory . '/upload');

        self::assertNull($store->path(12, '../../upload'));
        self::assertNull($store->path(12, ''));
    }
}
