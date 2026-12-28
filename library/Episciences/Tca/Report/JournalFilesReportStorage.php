<?php

declare(strict_types=1);

namespace Episciences\Tca\Report;

use Closure;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences_Review;
use Episciences_ReviewsManager;

/**
 * Where the archived report PDFs live (spec §4.5.3): local secure storage, tied to the paper version, served by the
 * application, never through a direct file URL.
 *
 * Report PDFs in the private files of the journal: data/{journal code}/files/{docid}/tca/report-{check}-{pdf id}.pdf.
 * The data directory is not served by the web server; the Lot 2 download action reads the file after its access
 * check. Built from the journal of the check, like RepositoryManuscriptSource: REVIEW_FILES_PATH is only defined for
 * the requests of a journal site.
 */
final readonly class JournalFilesReportStorage
{
    public const string DIRECTORY = 'tca';

    /** @var Closure(int): ?string journal files directory of an RVID */
    private Closure $journalFilesDirectory;

    /**
     * @param (Closure(int): ?string)|null $journalFilesDirectory replaced by tests
     */
    public function __construct(?Closure $journalFilesDirectory = null)
    {
        $this->journalFilesDirectory = $journalFilesDirectory ?? static function (int $rvId): ?string {
            $journal = Episciences_ReviewsManager::find($rvId);

            return $journal instanceof Episciences_Review && defined('APPLICATION_PATH')
                ? sprintf('%s/../data/%s/files', APPLICATION_PATH, $journal->getCode())
                : null;
        };
    }

    /**
     * Path of the report file of a PDF of the check, its directory created. The file itself may not exist yet.
     *
     * @return array{absolute: string, relative: string} relative is the value stored in tca_submissions.pdf_path
     * @throws ReportStorageException the journal or its directory is unusable
     */
    public function reportPath(SubmissionRecord $check, string $pdfId): array
    {
        $safePdfId = preg_replace('/[^A-Za-z0-9_-]/', '', $pdfId) ?? '';

        if ($safePdfId === '') {
            // Turnitin ids are UUIDs: an id with nothing usable would make the files of two PDFs collide
            throw new ReportStorageException(sprintf('The PDF id of check %d cannot name a file.', $check->id));
        }

        $relative = sprintf('%s/report-%d-%s.pdf', $this->checkDirectory($check), $check->id, $safePdfId);
        $absolute = $this->root($check) . '/' . $relative;
        $directory = dirname($absolute);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new ReportStorageException(sprintf('The report directory of check %d cannot be created.', $check->id));
        }

        return ['absolute' => $absolute, 'relative' => $relative];
    }

    /** Absolute path of a stored report, null when the journal or the file is gone. */
    public function resolve(SubmissionRecord $check): ?string
    {
        $root = ($this->journalFilesDirectory)($check->rvId);

        if ($root === null || $check->pdfPath === null || !$this->isOwnPath($check, $check->pdfPath)) {
            return null;
        }

        $path = $root . '/' . $check->pdfPath;

        return is_file($path) ? $path : null;
    }

    /** Deletes one stored report, given by its path relative to the journal files. */
    public function delete(SubmissionRecord $check, string $relativePath): void
    {
        $root = ($this->journalFilesDirectory)($check->rvId);

        if ($root !== null && $this->isOwnPath($check, $relativePath) && is_file($root . '/' . $relativePath)) {
            unlink($root . '/' . $relativePath);
        }
    }

    /**
     * Deletes every report file of the check, those of earlier PDFs and unfinished downloads included (GDPR and
     * retention purges, spec §4.10).
     *
     * @return int number of files deleted
     */
    public function deleteAll(SubmissionRecord $check): int
    {
        return count(array_filter($this->reportFiles($check), static fn(string $file): bool => @unlink($file)));
    }

    /**
     * Report files of the check still on disk, e.g. after a deletion refused by the file system.
     *
     * @return list<string> absolute paths
     */
    public function remaining(SubmissionRecord $check): array
    {
        return $this->reportFiles($check);
    }

    /** @return list<string> absolute paths of the report files of the check */
    private function reportFiles(SubmissionRecord $check): array
    {
        $root = ($this->journalFilesDirectory)($check->rvId);

        if ($root === null) {
            return [];
        }

        $files = glob(sprintf('%s/%s/report-%d-*', $root, $this->checkDirectory($check), $check->id)) ?: [];

        return array_values(array_filter($files, is_file(...)));
    }

    /** Only the report files of this check: no other file of the journal can be read or deleted through a path. */
    private function isOwnPath(SubmissionRecord $check, string $relativePath): bool
    {
        $prefix = sprintf('%s/report-%d-', $this->checkDirectory($check), $check->id);

        return str_starts_with($relativePath, $prefix) && preg_match('/^[A-Za-z0-9_.-]+$/', substr($relativePath, strlen($prefix))) === 1;
    }

    private function checkDirectory(SubmissionRecord $check): string
    {
        return sprintf('%d/%s', $check->docId, self::DIRECTORY);
    }

    /**
     * @throws ReportStorageException
     */
    private function root(SubmissionRecord $check): string
    {
        return ($this->journalFilesDirectory)($check->rvId)
            ?? throw new ReportStorageException(sprintf('The journal of check %d has no files directory.', $check->id));
    }
}
