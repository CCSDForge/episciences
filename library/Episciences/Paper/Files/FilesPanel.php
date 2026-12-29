<?php

declare(strict_types=1);

namespace Episciences\Paper\Files;

use Episciences\Paper\TemporaryVersion\FileList;
use Episciences\Paper\TemporaryVersion\ManuscriptDesignation;
use Episciences_Paper;
use Episciences_Paper_File;
use Episciences_Tools;

/**
 * Files panel of a paper: the files mirrored from its repository, or those attached to a temporary version,
 * with the main one.
 */
final readonly class FilesPanel
{
    private const string PDF = 'pdf';

    /**
     * @param list<FilesPanelRow> $rows
     * @param bool $isChoiceOffered the user may designate another main file
     */
    private function __construct(
        public array $rows,
        public bool $isTemporaryVersion,
        public bool $isChoiceOffered
    ) {
    }

    /**
     * @param bool $withTemporaryVersion list the files of a temporary version, on the pages of the users who may read them
     * @param bool $withChoice offer the choice of the main file to the users allowed to make it
     * @return self|null null when there is nothing to list
     */
    public static function forPaper(
        Episciences_Paper $paper,
        bool $withTemporaryVersion,
        bool $withChoice,
        ?ManuscriptDesignation $designation = null
    ): ?self {
        $isTemporaryVersion = $paper->isTmp();

        if ($isTemporaryVersion ? !$withTemporaryVersion : !$paper->hasFilesEnrichment()) {
            return null;
        }

        $isChoiceOffered = $withChoice && $paper->isEligibleForMasterFileChoice();
        $rows = $isTemporaryVersion
            ? self::temporaryVersionRows($paper, $isChoiceOffered, $designation ?? new ManuscriptDesignation())
            : self::repositoryRows($paper, $isChoiceOffered);

        return $rows === [] ? null : new self($rows, $isTemporaryVersion, $isChoiceOffered);
    }

    public function hasMainFile(): bool
    {
        foreach ($this->rows as $row) {
            if ($row->isMain) {
                return true;
            }
        }

        return false;
    }

    public function hasSizes(): bool
    {
        foreach ($this->rows as $row) {
            if ($row->size > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<FilesPanelRow>
     */
    private static function temporaryVersionRows(
        Episciences_Paper $paper,
        bool $isChoiceOffered,
        ManuscriptDesignation $designation
    ): array {
        $files = FileList::fromIdentifier((string) $paper->getIdentifier());

        if ($files === null) {
            return [];
        }

        $manuscript = $designation->find($paper);
        $rows = [];

        foreach ($files->names as $name) {
            $url = Episciences_Tools::buildTmpFileUrl($files->paperId, $name);
            $rows[] = new FilesPanelRow(
                key: $name,
                name: $name,
                url: $url,
                downloadUrl: $url,
                isMain: $name === $manuscript,
                canBeMain: $isChoiceOffered
            );
        }

        return $rows;
    }

    /**
     * @return list<FilesPanelRow>
     */
    private static function repositoryRows(Episciences_Paper $paper, bool $isChoiceOffered): array
    {
        /** @var array<Episciences_Paper_File> $files */
        $files = $paper->getFiles();
        // The main file of a dataset or software is its descriptor, uploaded to Episciences
        $mainId = $paper->isDataSetOrSoftware() ? null : self::mainFileId($files);
        $rows = [];

        foreach ($files as $file) {
            $rows[] = new FilesPanelRow(
                key: (string) $file->getId(),
                name: $file->getName(),
                url: $file->getSelfLink(),
                downloadUrl: (string) $file->getDownloadLike(),
                size: $file->getFileSize(),
                checksum: $file->getChecksum(),
                checksumType: $file->getChecksumType(),
                isMain: $file->getId() === $mainId,
                canBeMain: $isChoiceOffered && $file->getFileType() === self::PDF
            );
        }

        return $rows;
    }

    /**
     * Same choice as Episciences_Paper_FilesManager::getMainFile(): the designated file, else the largest PDF.
     *
     * @param array<Episciences_Paper_File> $files
     */
    private static function mainFileId(array $files): ?int
    {
        $largestPdf = null;

        foreach ($files as $file) {
            if ($file->isMain()) {
                return $file->getId();
            }

            if ($file->getFileType() === self::PDF && $file->getFileSize() > ($largestPdf?->getFileSize() ?? -1)) {
                $largestPdf = $file;
            }
        }

        return $largestPdf?->getId();
    }
}
