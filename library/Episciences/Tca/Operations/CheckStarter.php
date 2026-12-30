<?php

declare(strict_types=1);

namespace Episciences\Tca\Operations;

use Closure;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Maintenance\MaintenanceSwitch;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences_Paper;
use Episciences_PapersManager;

/**
 * Starts a similarity check of a paper version: tca:submit, and the button of the editorial interface (Lot 2).
 *
 * Refused unless the journal of the paper switched the check on, so that nothing is billed for a journal that did not
 * choose it. Records the check (refused while another check of the version is open: unique index) and queues its
 * CheckSimilarityMessage; the worker does the billable Turnitin calls. The paper author is the Turnitin owner, the
 * editorial user starting the check the submitter (spec §4.4.1).
 */
final readonly class CheckStarter
{
    /** @var Closure(int): ?array{paperId: int, rvId: int, authorUid: int} */
    private Closure $papers;

    /**
     * @param (Closure(int): ?array{paperId: int, rvId: int, authorUid: int})|null $papers the paper version of a DOCID,
     *                                                                                    replaced by tests
     */
    public function __construct(
        private SubmissionRepository $checks,
        private TcaQueue $queue,
        private MaintenanceSwitch $maintenance,
        private JournalSettingsRepository $journals,
        ?Closure $papers = null
    ) {
        $this->papers = $papers ?? static function (int $docId): ?array {
            $paper = Episciences_PapersManager::get($docId, false);

            return $paper instanceof Episciences_Paper
                ? ['paperId' => (int)$paper->getPaperid(), 'rvId' => (int)$paper->getRvid(), 'authorUid' => (int)$paper->getUid()]
                : null;
        };
    }

    /** Why the check cannot be started now, null when it can (to ask for a confirmation first). */
    public function refusal(int $docId): ?StartRefusal
    {
        if ($this->maintenance->isOn()) {
            return StartRefusal::MAINTENANCE;
        }

        $paper = ($this->papers)($docId);

        if ($paper === null) {
            return StartRefusal::UNKNOWN_PAPER;
        }

        if (!$this->journals->forJournal($paper['rvId'])->enabled) {
            return StartRefusal::JOURNAL_DISABLED;
        }

        return $this->checks->hasOpenCheck($docId) ? StartRefusal::ALREADY_OPEN : null;
    }

    /**
     * @param int $editorUid the editorial user starting the check
     */
    public function start(int $docId, int $editorUid): SubmissionRecord|StartRefusal
    {
        $refusal = $this->refusal($docId);
        $paper = ($this->papers)($docId);

        if ($refusal instanceof StartRefusal || $paper === null) {
            return $refusal ?? StartRefusal::UNKNOWN_PAPER;
        }

        $check = $this->checks->create($docId, $paper['paperId'], $paper['rvId'], $paper['authorUid'], $editorUid);

        if (!$check instanceof SubmissionRecord) {
            return StartRefusal::ALREADY_OPEN;
        }

        $this->queue->dispatch(new CheckSimilarityMessage($check->id, $docId));

        return $check;
    }
}
