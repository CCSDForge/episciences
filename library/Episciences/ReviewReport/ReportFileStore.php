<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Upload\SafeFileName;
use RuntimeException;

/**
 * PDF of the review reports, in the private directory of their paper: the public reads them in HAL
 */
final readonly class ReportFileStore
{
    private const string DIRECTORY = 'review-report';

    /**
     * @param string $baseDirectory private directory of the papers of the journal (REVIEW_FILES_PATH)
     */
    public function __construct(private string $baseDirectory)
    {
    }

    /**
     * Keep an uploaded PDF
     *
     * @return string name given to the file
     */
    public function store(int $docId, string $uploadedPath): string
    {
        $directory = $this->directory($docId);

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('The directory of the review report cannot be created');
        }

        $name = sprintf('report-%s.pdf', bin2hex(random_bytes(8)));

        if (!copy($uploadedPath, $directory . $name)) {
            throw new RuntimeException('The review report cannot be stored');
        }

        return $name;
    }

    /**
     * @return string|null null when there is no such file
     */
    public function path(int $docId, string $name): ?string
    {
        $path = $this->directory($docId) . $name;

        return SafeFileName::isBare($name) && is_file($path) ? $path : null;
    }

    public function delete(int $docId, string $name): void
    {
        $path = $this->path($docId, $name);

        if ($path !== null) {
            unlink($path);
        }
    }

    private function directory(int $docId): string
    {
        return rtrim($this->baseDirectory, '/') . '/' . $docId . '/' . self::DIRECTORY . '/';
    }
}
