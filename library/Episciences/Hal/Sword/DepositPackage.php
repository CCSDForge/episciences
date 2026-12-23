<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * ZIP sent to HAL: the TEI and the files it refers to. The temporary archive is deleted with the object.
 */
final class DepositPackage
{
    /** HAL refuses a name with a second dot, such as hal.tei.xml */
    public const string METADATA_FILE_NAME = 'hal.xml';

    private function __construct(
        public readonly string $path,
        public readonly string $md5,
    ) {
    }

    public function __destruct()
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /**
     * @param array<string, string> $files path of each file, by its name in the archive (see safeFileName()),
     *                                     which is the target the TEI refers to
     */
    public static function create(string $teiXml, array $files, ?string $workingDirectory = null): self
    {
        self::checkFiles($files);

        $path = tempnam($workingDirectory ?? sys_get_temp_dir(), 'hal-sword-');

        if ($path === false) {
            throw new RuntimeException('The archive of the HAL deposit could not be created');
        }

        if (!self::write($path, $teiXml, $files)) {
            unlink($path);
            throw new RuntimeException('The archive of the HAL deposit could not be written');
        }

        return new self($path, (string)md5_file($path));
    }

    /**
     * File name with ASCII letters, digits, "-" and "_" only, and a single dot before the extension
     */
    public static function safeFileName(string $name): string
    {
        $extension = strtolower((string)preg_replace('/[^a-z0-9]/i', '', pathinfo($name, PATHINFO_EXTENSION)));
        $base = trim((string)preg_replace('/[^a-z0-9_-]+/i', '-', pathinfo($name, PATHINFO_FILENAME)), '-');

        return ($base === '' ? 'file' : substr($base, 0, 100)) . ($extension === '' ? '' : '.' . $extension);
    }

    /**
     * @param array<string, string> $files
     */
    private static function checkFiles(array $files): void
    {
        foreach ($files as $name => $file) {
            if ($name !== self::safeFileName($name) || strtolower($name) === self::METADATA_FILE_NAME) {
                throw new InvalidArgumentException('Invalid file name in the HAL deposit');
            }

            if (!is_file($file) || !is_readable($file)) {
                throw new InvalidArgumentException(sprintf('The file %s of the HAL deposit cannot be read', $name));
            }
        }
    }

    /**
     * @param array<string, string> $files
     */
    private static function write(string $path, string $teiXml, array $files): bool
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        $written = $zip->addFromString(self::METADATA_FILE_NAME, $teiXml);

        foreach ($files as $name => $file) {
            $written = $zip->addFile($file, $name) && $written;
        }

        return $zip->close() && $written;
    }
}
