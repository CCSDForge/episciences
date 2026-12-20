<?php

declare(strict_types=1);

namespace Episciences\Mail;

use Closure;
use RuntimeException;
use Episciences_Auth;
use Episciences_Editor;
use Episciences_Paper;
use Episciences_PapersManager;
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

    /**
     * @param (Closure(int): Episciences_Editor)|null $editorOf editor holding the given uid
     * @param (Closure(Episciences_Review): array<int|string>)|null $allDocIds document ids of the journal
     * @param (Closure(int): array<int|string>)|null $docIdsInConflict document ids of the papers the given uid declared
     *     a conflict of interest with
     */
    public static function forLoggedUser(
        Episciences_Review $journal,
        ?Closure $editorOf = null,
        ?Closure $allDocIds = null,
        ?Closure $docIdsInConflict = null
    ): self {
        $editorOf ??= static fn(int $uid): Episciences_Editor => new Episciences_Editor(['UID' => $uid]);
        $allDocIds ??= self::allDocIds(...);
        $docIdsInConflict ??= static fn(int $uid): array => Episciences_PapersManager::getDocIdsInConflitByUid($uid);

        if (!$journal->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED)) {
            return new self(self::withoutConflictCheck($journal, $editorOf, $allDocIds), false);
        }

        return self::withConflictCheck($journal, $editorOf, $allDocIds, $docIdsInConflict);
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
            trigger_error($e->getMessage());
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
     * @param Closure(int): array<int|string> $docIdsInConflict
     */
    private static function withConflictCheck(
        Episciences_Review $journal,
        Closure $editorOf,
        Closure $allDocIds,
        Closure $docIdsInConflict
    ): self {
        $loggedUid = (int)Episciences_Auth::getUid();
        $originalUid = (int)(Episciences_Auth::getOriginalIdentity()?->getUid() ?? $loggedUid);

        if ($originalUid !== $loggedUid) {
            return self::forSwitchedUser($journal, $editorOf($originalUid), $editorOf($loggedUid), $allDocIds);
        }

        if (Episciences_Auth::isAllowedToDeclareConflict()) {
            return new self(self::papersNotInConflict($editorOf($loggedUid)), true);
        }

        if (Episciences_Auth::isRoot()) {
            return new self(self::ids($allDocIds($journal)), false);
        }

        if (Episciences_Auth::isAdministrator(RVID, true)) {
            return new self(self::ids(array_diff($allDocIds($journal), $docIdsInConflict($loggedUid))), true);
        }

        return new self([], true);
    }

    /**
     * A switched user reads the history of the original user, unless the original user may not declare a
     * conflict of interest: then the history of the user they switched to
     *
     * @param Closure(Episciences_Review): array<int|string> $allDocIds
     */
    private static function forSwitchedUser(
        Episciences_Review $journal,
        Episciences_Editor $original,
        Episciences_Editor $logged,
        Closure $allDocIds
    ): self {
        if (!$original->isNotAllowedToDeclareConflict()) {
            return new self(self::papersNotInConflict($original), true);
        }

        if ($logged->isNotAllowedToDeclareConflict()) {
            return new self(self::ids($allDocIds($journal)), false);
        }

        return new self(self::papersNotInConflict($logged), true);
    }

    /**
     * Document ids of every version of the papers the user declared no conflict of interest with
     *
     * @return list<int>
     */
    private static function papersNotInConflict(Episciences_Editor $editor): array
    {
        $docIds = [];

        /** @var Episciences_Paper $paper */
        foreach ($editor->getPapersNotInConflict() as $paper) {
            foreach ((array)$paper->getVersionsIds() as $docId) {
                $docIds[] = $docId;
            }
        }

        return self::ids($docIds);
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
