<?php

declare(strict_types=1);

namespace Episciences\Paper\Files;

use Episciences\Paper\TemporaryVersion\FileAccess;
use Episciences\Paper\TemporaryVersion\FileList;
use Episciences\Paper\TemporaryVersion\ManuscriptDesignation;
use Episciences\Trait\UrlBuilder;
use Episciences_Paper;
use Episciences_Paper_File;
use Episciences_Tools;

/**
 * Files panel of a paper: the files mirrored from its repository, or those attached to a temporary version,
 * with the main one.
 */
final readonly class FilesPanel
{
    use UrlBuilder;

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
     * @param bool $withChoice offer the choice of the main file to the users allowed to make it
     * @param bool|null $isReadable whether the user may read the files of a temporary version, looked up when null
     * @param array<string, string>|null $fileUrls links to the files of a temporary version, by name, in place of
     *        their usual links and of the check of the access to them (e.g. links of an invitation)
     * @return self|null null when there is nothing to list
     */
    public static function forPaper(
        Episciences_Paper $paper,
        bool $withChoice,
        ?bool $isReadable = null,
        ?array $fileUrls = null
    ): ?self {
        $isTemporaryVersion = $paper->isTmp();

        if (!$isTemporaryVersion && !$paper->hasFilesEnrichment()) {
            return null;
        }

        $isChoiceOffered = $withChoice && $paper->isEligibleForMasterFileChoice();
        $rows = $isTemporaryVersion
            ? self::temporaryVersionRows($paper, $isChoiceOffered, $isReadable, $fileUrls)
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
     * @param array<string, string>|null $fileUrls
     * @return list<FilesPanelRow>
     */
    private static function temporaryVersionRows(
        Episciences_Paper $paper,
        bool $isChoiceOffered,
        ?bool $isReadable,
        ?array $fileUrls
    ): array {
        $files = FileList::fromIdentifier((string) $paper->getIdentifier());

        if ($files === null || $files->names === []) {
            return [];
        }

        $fileUrls ??= self::usualFileUrls($files, $isReadable ?? FileAccess::isReadableByLoggedUser($files->paperId));
        $manuscript = (new ManuscriptDesignation())->find($paper);
        $rows = [];

        foreach ($files->names as $name) {
            $url = $fileUrls[$name] ?? null;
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
     * @return array<string, string> by name, empty when the user may not read the files
     */
    private static function usualFileUrls(FileList $files, bool $isReadable): array
    {
        $urls = [];

        foreach ($isReadable ? $files->names : [] as $name) {
            $urls[$name] = self::prefixPath(Episciences_Tools::buildTmpFileUrl($files->paperId, $name));
        }

        return $urls;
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
                canBeMain: $isChoiceOffered && self::isPdf($file)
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

            if (self::isPdf($file) && $file->getFileSize() > ($largestPdf?->getFileSize() ?? -1)) {
                $largestPdf = $file;
            }
        }

        return $largestPdf?->getId();
    }

    /**
     * The type is the extension given by the repository, in its own case (ARTICLE.PDF): the database ignores the case
     */
    private static function isPdf(Episciences_Paper_File $file): bool
    {
        return strtolower($file->getFileType()) === self::PDF;
    }
}
