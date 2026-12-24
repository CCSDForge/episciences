<?php

declare(strict_types=1);

namespace unit\library\Episciences\Hal\Sword;

use Episciences\Hal\Sword\DepositPackage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class DepositPackageTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = (string)tempnam(sys_get_temp_dir(), 'report');
        file_put_contents($this->file, '%PDF-1.4 test');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testArchiveHoldsTheTeiAndTheFiles(): void
    {
        $package = DepositPackage::create('<TEI/>', ['report.pdf' => $this->file]);
        $zip = new ZipArchive();

        self::assertTrue($zip->open($package->path));
        self::assertSame(2, $zip->numFiles);
        self::assertSame('<TEI/>', $zip->getFromName('hal.xml'));
        self::assertSame('%PDF-1.4 test', $zip->getFromName('report.pdf'));
        self::assertSame(md5_file($package->path), $package->md5);
        $zip->close();
    }

    public function testArchiveIsDeletedWithThePackage(): void
    {
        $package = DepositPackage::create('<TEI/>', []);
        $path = $package->path;
        self::assertFileExists($path);

        unset($package);

        self::assertFileDoesNotExist($path);
    }

    #[DataProvider('unsafeNames')]
    public function testUnsafeNamesAreRefused(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        DepositPackage::create('<TEI/>', [$name => $this->file]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeNames(): iterable
    {
        yield 'parent directory' => ['../report.pdf'];
        yield 'two dots' => ['report.v1.pdf'];
        yield 'metadata file' => ['hal.xml'];
    }

    public function testMissingFileIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DepositPackage::create('<TEI/>', ['report.pdf' => $this->file . '-missing']);
    }

    #[DataProvider('names')]
    public function testSafeFileName(string $name, string $expected): void
    {
        self::assertSame($expected, DepositPackage::safeFileName($name));
        self::assertSame($expected, DepositPackage::safeFileName($expected));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'spaces and dots' => ['Open review v1.2 (final).PDF', 'Open-review-v1-2-final.pdf'];
        yield 'path' => ['../../etc/passwd', 'passwd'];
        yield 'nothing left' => ['???.pdf', 'file.pdf'];
    }
}
