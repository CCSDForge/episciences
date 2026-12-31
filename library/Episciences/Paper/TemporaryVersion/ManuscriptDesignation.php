<?php

declare(strict_types=1);

namespace Episciences\Paper\TemporaryVersion;

use Closure;
use Episciences_Paper;
use Episciences_Paper_File;
use Episciences_Paper_FilesManager;
use Episciences_Tools;
use RuntimeException;
use Throwable;
use Zend_Db_Table_Abstract;

/**
 * Which file of a temporary version is the manuscript.
 *
 * The only file is the manuscript. Among several files, it is the one chosen by the author or the editorial staff,
 * recorded as the main file of the version; without a choice there is none: the largest file may well be the answer
 * to the reviewers. The list of the files itself is not copied to the database, the identifier holds it.
 */
final readonly class ManuscriptDesignation
{
    /** Size of the `self_link` column of the files table */
    private const int MAX_LINK_LENGTH = 750;

    /** Size of the `file_type` column of the files table */
    private const int MAX_TYPE_LENGTH = 20;

    /** @var Closure(int): ?Episciences_Paper_File */
    private Closure $chosenFileLoader;

    /**
     * @param Closure(int): ?Episciences_Paper_File|null $chosenFileLoader file recorded as the main one, by docid
     */
    public function __construct(?Closure $chosenFileLoader = null)
    {
        $this->chosenFileLoader = $chosenFileLoader
            ?? static fn(int $docId): ?Episciences_Paper_File => Episciences_Paper_FilesManager::getMainFile($docId, true);
    }

    /**
     * @return string|null name of the file, null when no file is known to be the manuscript
     */
    public function find(Episciences_Paper $paper): ?string
    {
        $files = FileList::fromIdentifier((string) $paper->getIdentifier());

        if ($files === null || $files->names === []) {
            return null;
        }

        if (!$files->hasSeveralFiles()) {
            return $files->names[0];
        }

        $name = ($this->chosenFileLoader)((int) $paper->getDocid())?->getFileName();

        return $name !== null && $files->has($name) ? $name : null;
    }

    /**
     * Records the manuscript, in place of the previous one.
     *
     * @param string $directory directory of the files of the temporary versions of the paper
     * @return bool false when the file is not one of the version, or is missing on the disk
     * @throws RuntimeException the choice could not be recorded, the previous one is kept
     */
    public function designate(Episciences_Paper $paper, string $name, string $directory): bool
    {
        $files = FileList::fromIdentifier((string) $paper->getIdentifier());
        $path = rtrim($directory, '/') . '/' . $name;

        if ($files === null || !$files->has($name) || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $this->record($this->describe($paper, $files->paperId, $name, $path));

        return true;
    }

    private function describe(Episciences_Paper $paper, int $paperId, string $name, string $path): Episciences_Paper_File
    {
        $link = Episciences_Tools::buildTmpFileUrl($paperId, $name);

        if (strlen($link) > self::MAX_LINK_LENGTH) {
            throw new RuntimeException('The link to the file is too long to be recorded.');
        }

        $file = new Episciences_Paper_File([
            'doc_id' => (int) $paper->getDocid(),
            'source' => $paper->getRepoid(),
            'file_name' => $name,
            'checksum' => (string) md5_file($path),
            'checksum_type' => 'md5',
            'self_link' => $link,
            'file_size' => (int) filesize($path),
            'file_type' => substr(strtolower(pathinfo($name, PATHINFO_EXTENSION)), 0, self::MAX_TYPE_LENGTH),
        ]);
        $file->setIsMain(true);

        return $file;
    }

    private function record(Episciences_Paper_File $file): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter()
            ?? throw new RuntimeException('No database adapter.');

        $db->beginTransaction();

        try {
            $db->update(T_PAPER_FILES, ['is_main' => 0], ['doc_id = ?' => $file->getDocId()]);

            // save() reports its failures as a warning and answers 0
            if ($file->save() < 1) {
                throw new RuntimeException('The file could not be recorded.');
            }

            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw new RuntimeException('The manuscript of the temporary version could not be recorded.', 0, $e);
        }
    }
}
