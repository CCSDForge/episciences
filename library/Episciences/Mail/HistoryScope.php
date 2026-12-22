<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Closure;
use Episciences\AppRegistry;
use RuntimeException;
use Episciences_Auth;
use Episciences_Editor;
use Episciences_Paper_Conflict;
use Episciences_Paper_ConflictsManager;
use Episciences_Review;
use Zend_Db_Table_Abstract;
use Zend_Exception;

/**
 * Part of the journal mail log the logged user reads in the mail history (see Episciences_Mail::getHistory()):
 * the documents whose mails they see, and whether the mails without document are left out ("strict").
 * Conflicts of interest, encapsulation of the editors and the original identity of a switched user decide;
 * the user always sees the mails they sent.
 */
final readonly class HistoryScope
{
    /**
     * @param list<int> $docIds
     */
    private function __construct(
        public array $docIds,
        public bool $strict
    ) {
    }

    public static function forLoggedUser(Episciences_Review $journal): self
    {
        return self::fromSources(
            $journal,
            static fn(int $uid): Episciences_Editor => new Episciences_Editor(['UID' => $uid]),
            self::allDocIds(...),
            static fn(int $uid, string $answer): array => Episciences_Paper_ConflictsManager::findDocIdsByUidAndAnswer(
                $uid,
                $answer,
                (int)$journal->getRvid()
            )
        );
    }

    /**
     * @internal for forLoggedUser() and the tests, which give their own sources
     *
     * @param Closure(int): Episciences_Editor $editorOf editor holding the given uid
     * @param Closure(Episciences_Review): array<int|string> $allDocIds document ids of the journal
     * @param Closure(int, string): array<int|string> $docIdsByAnswer document ids of the papers of the journal for
     *     which the given uid gave this answer about a conflict of interest
     */
    public static function fromSources(
        Episciences_Review $journal,
        Closure $editorOf,
        Closure $allDocIds,
        Closure $docIdsByAnswer
    ): self {
        if (!$journal->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED)) {
            return new self(self::withoutConflictCheck($journal, $editorOf, $allDocIds), false);
        }

        return self::withConflictCheck($journal, $editorOf, $allDocIds, $docIdsByAnswer);
    }

    /**
     * Options of the history queries (Episciences_Mail::getHistory(), isInHistory()...), $options completed
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function historyOptions(array $options = []): array
    {
        $options['strict'] = $this->strict;

        return $options;
    }

    /**
     * Document ids of the journal: only the identifiers, the papers are not hydrated (memory)
     *
     * @return list<int>
     */
    public static function allDocIds(Episciences_Review $journal): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter');
        $select = $db->select()->from(T_PAPERS, ['DOCID'])->where('RVID = ?', $journal->getRvid());

        return array_values(array_map('intval', $db->fetchCol($select)));
    }

    /**
     * Secretaries read every mail; encapsulated editors the mails of their assigned papers; the others the mails
     * without document. Every user reads the mails they sent.
     *
     * @param Closure(int): Episciences_Editor $editorOf
     * @param Closure(Episciences_Review): array<int|string> $allDocIds
     * @return list<int>
     */
    private static function withoutConflictCheck(Episciences_Review $journal, Closure $editorOf, Closure $allDocIds): array
    {
        if (Episciences_Auth::isSecretary()) {
            return self::ids($allDocIds($journal));
        }

        if (!$journal->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS)) {
            return [];
        }

        try {
            $papers = $editorOf((int)Episciences_Auth::getUid())->getAssignedPapers();
        } catch (Zend_Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Mail history: assigned papers lookup failed', [
                'exception' => $e->getMessage(),
            ]);
            $papers = [];
        }

        return self::ids(array_keys($papers));
    }

    /**
     * The mails without document are left out, except for the users who may not declare a conflict of interest
     * and read the whole history.
     *
     * @param Closure(int): Episciences_Editor $editorOf
     * @param Closure(Episciences_Review): array<int|string> $allDocIds
     * @param Closure(int, string): array<int|string> $docIdsByAnswer
     */
    private static function withConflictCheck(
        Episciences_Review $journal,
        Closure $editorOf,
        Closure $allDocIds,
        Closure $docIdsByAnswer
    ): self {
        $loggedUid = (int)Episciences_Auth::getUid();
        $originalUid = (int)(Episciences_Auth::getOriginalIdentity()?->getUid() ?? $loggedUid);

        if ($originalUid !== $loggedUid) {
            return self::forSwitchedUser($journal, $editorOf($originalUid), $editorOf($loggedUid), $allDocIds, $docIdsByAnswer);
        }

        if (Episciences_Auth::isAllowedToDeclareConflict()) {
            return new self(self::papersNotInConflict($loggedUid, $docIdsByAnswer), true);
        }

        if (Episciences_Auth::isRoot()) {
            return new self(self::ids($allDocIds($journal)), false);
        }

        if (Episciences_Auth::isAdministrator((int)$journal->getRvid(), true)) {
            $docIdsInConflict = $docIdsByAnswer($loggedUid, Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']);

            return new self(self::ids(array_diff($allDocIds($journal), $docIdsInConflict)), true);
        }

        return new self([], true);
    }

    /**
     * A switched user reads the history of the original user, unless the original user may not declare a
     * conflict of interest: then the history of the user they switched to
     *
     * @param Closure(Episciences_Review): array<int|string> $allDocIds
     * @param Closure(int, string): array<int|string> $docIdsByAnswer
     */
    private static function forSwitchedUser(
        Episciences_Review $journal,
        Episciences_Editor $original,
        Episciences_Editor $logged,
        Closure $allDocIds,
        Closure $docIdsByAnswer
    ): self {
        if (!$original->isNotAllowedToDeclareConflict()) {
            return new self(self::papersNotInConflict((int)$original->getUid(), $docIdsByAnswer), true);
        }

        if ($logged->isNotAllowedToDeclareConflict()) {
            return new self(self::ids($allDocIds($journal)), false);
        }

        return new self(self::papersNotInConflict((int)$logged->getUid(), $docIdsByAnswer), true);
    }

    /**
     * Document ids of every version of the papers the user declared no conflict of interest with
     *
     * @param Closure(int, string): array<int|string> $docIdsByAnswer
     * @return list<int>
     */
    private static function papersNotInConflict(int $uid, Closure $docIdsByAnswer): array
    {
        return self::ids($docIdsByAnswer($uid, Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']));
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_map('intval', array_filter($ids, 'is_numeric')));
    }
}
