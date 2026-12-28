<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca;

use DateTimeImmutable;
use Episciences\Tca\Maintenance\FileMaintenanceSwitch;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Report\ReportStorageException;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * @covers \Episciences\Tca\Report\JournalFilesReportStorage
 * @covers \Episciences\Tca\Report\ReportStorageException
 * @covers \Episciences\Tca\Maintenance\FileMaintenanceSwitch
 */
final class StorageAndMaintenanceTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tca_storage_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->directory);
    }

    public function testStoresTheReportsInThePrivateFilesOfThePaperVersion(): void
    {
        $storage = $this->storage();

        $path = $storage->reportPath($this->check(null), 'e83e487a-2e88/../x');

        self::assertSame('5678/tca/report-12-e83e487a-2e88x.pdf', $path['relative']);
        self::assertSame($this->directory . '/' . $path['relative'], $path['absolute']);
        self::assertDirectoryExists(dirname($path['absolute']));
        self::assertFileDoesNotExist($path['absolute']);
    }

    public function testAPdfIdWithNothingUsableNamesNoFile(): void
    {
        $this->expectException(ReportStorageException::class);

        $this->storage()->reportPath($this->check(null), '../..');
    }

    public function testResolvesOnlyTheReportsOfTheCheck(): void
    {
        $storage = $this->storage();
        $this->write('5678/tca/report-12-pdf-1.pdf');
        $this->write('5678/tca/report-99-pdf-1.pdf');
        $this->write('5678/documents/5678.pdf');

        self::assertSame($this->directory . '/5678/tca/report-12-pdf-1.pdf', $storage->resolve($this->check('5678/tca/report-12-pdf-1.pdf')));
        self::assertNull($storage->resolve($this->check('5678/tca/report-12-missing.pdf')));
        self::assertNull($storage->resolve($this->check('5678/tca/report-99-pdf-1.pdf')), 'Another check');
        self::assertNull($storage->resolve($this->check('5678/documents/5678.pdf')), 'Another file of the paper');
        self::assertNull($storage->resolve($this->check('5678/tca/report-12-../../documents/5678.pdf')));
        self::assertNull($storage->resolve($this->check(null)));
    }

    public function testDeletesOneReportOrAllTheReportsOfTheCheck(): void
    {
        $storage = $this->storage();
        $this->write('5678/tca/report-12-pdf-1.pdf');
        $this->write('5678/tca/report-12-pdf-2.pdf');
        $this->write('5678/tca/report-12-pdf-3.pdf.part-abc123');
        $this->write('5678/tca/report-99-pdf-1.pdf');
        $this->write('5678/documents/5678.pdf');

        $storage->delete($this->check(null), '5678/tca/report-12-pdf-1.pdf');
        $storage->delete($this->check(null), '5678/documents/5678.pdf');
        self::assertFileDoesNotExist($this->directory . '/5678/tca/report-12-pdf-1.pdf');
        self::assertFileExists($this->directory . '/5678/documents/5678.pdf', 'Only report files of the check can be deleted');

        self::assertSame(2, $storage->deleteAll($this->check(null)));
        self::assertFileExists($this->directory . '/5678/tca/report-99-pdf-1.pdf');
    }

    public function testAJournalWithoutFilesDirectoryCannotStoreReports(): void
    {
        $storage = new JournalFilesReportStorage(static fn(int $rvId): ?string => null);

        self::assertNull($storage->resolve($this->check('5678/tca/report-12-pdf-1.pdf')));
        self::assertSame(0, $storage->deleteAll($this->check(null)));
        $this->expectException(ReportStorageException::class);

        $storage->reportPath($this->check(null), 'pdf-1');
    }

    public function testAnUnwritableDirectoryIsAStorageFailureNamingNoPath(): void
    {
        file_put_contents($this->directory . '/5678', 'a file where the directory should be');

        try {
            $this->storage()->reportPath($this->check(null), 'pdf-1');
            self::fail('The directory cannot be created.');
        } catch (ReportStorageException $e) {
            self::assertStringNotContainsString($this->directory, $e->getMessage());
        }
    }

    public function testTheMaintenanceSwitchIsAFlagFile(): void
    {
        $switch = new FileMaintenanceSwitch($this->directory . '/tca.maintenance');

        self::assertSame($this->directory . '/tca.maintenance', $switch->path());
        self::assertFalse($switch->isOn());
        $switch->turnOn();
        self::assertTrue($switch->isOn());
        self::assertTrue((new FileMaintenanceSwitch($this->directory . '/tca.maintenance'))->isOn(), 'Seen by every process');
        $switch->turnOff();
        $switch->turnOff();
        self::assertFalse($switch->isOn());
    }

    public function testAnUnwritableFlagIsReported(): void
    {
        $this->expectException(RuntimeException::class);

        (new FileMaintenanceSwitch($this->directory . '/missing/tca.maintenance'))->turnOn();
    }

    private function storage(): JournalFilesReportStorage
    {
        return new JournalFilesReportStorage(fn(int $rvId): string => $this->directory);
    }

    private function write(string $relative): void
    {
        $path = $this->directory . '/' . $relative;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, '%PDF-1.7');
    }

    private function check(?string $pdfPath): SubmissionRecord
    {
        $epoch = new DateTimeImmutable('@0');

        return new SubmissionRecord(12, 5678, 1234, 3, 42, 7, 's1', SubmissionState::COMPLETE, null, null, null, null, null, null, null, null, [], 'pdf-1', $pdfPath, null, null, $epoch, null, $epoch, null);
    }

    public static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }
}
