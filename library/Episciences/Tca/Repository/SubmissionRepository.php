<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Episciences\Tca\Dto\SimilarityReport;
use Episciences\Tca\Dto\TopMatch;
use Episciences\Tca\Exception\TcaApiException;
use Episciences_Paper;
use InvalidArgumentException;
use Throwable;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Exception;
use Zend_Db_Expr;
use Zend_Db_Select;

/**
 * Similarity checks of paper versions (table tca_submissions).
 *
 * Every state change is conditional on the states it may start from (UPDATE ... WHERE status IN (...)) and says
 * whether it happened: a webhook received twice, or polling crossing a webhook, can neither move a check backwards nor
 * repeat a step. Every update increments the revision column, so that MySQL, which counts changed rather than matched
 * rows, always reports the row it matched.
 *
 * The worker records a step once its Turnitin call succeeded; the webhook of that step may arrive before. So the
 * steps triggered by a webhook also accept the state before the one expected: SUBMISSION_COMPLETE proves the upload
 * went through even if UPLOADED is not recorded yet.
 *
 * Dates are written in UTC by the application (UtcDateTime), never by the database clock.
 */
class SubmissionRepository
{
    public const string TABLE = 'tca_submissions';
    public const int ERROR_CODE_MAX_LENGTH = 40;
    private const string PAPERS_TABLE = 'PAPERS';
    /** Errors of a check without manuscript: its submission, if any, was deleted (CheckSimilarityHandler). */
    private const int LAST_ERROR_MAX_LENGTH = 255;

    /** Paper statuses whose retention starts at the date of the check (spec §4.10). */
    private const array CLOSED_PAPER_STATUSES = [
        Episciences_Paper::STATUS_REFUSED,
        Episciences_Paper::STATUS_ABANDONED,
        Episciences_Paper::STATUS_DELETED,
        Episciences_Paper::STATUS_REMOVED,
    ];

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param Zend_Db_Adapter_Abstract|null $db defaults to the application database
     * @param (Closure(): DateTimeImmutable)|null $clock defaults to the current time
     */
    public function __construct(private ?Zend_Db_Adapter_Abstract $db = null, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Records a new check of a paper version, in the QUEUED state.
     *
     * The database allows a single open check per version (unique open_docid): two simultaneous requests cannot
     * both start a billed check.
     *
     * @return SubmissionRecord|null null when a check of the version is already open
     * @throws InvalidArgumentException an identifier is not a positive integer
     */
    public function create(int $docId, int $paperId, int $rvId, int $ownerUid, int $submitterUid): ?SubmissionRecord
    {
        if (min($docId, $paperId, $rvId, $ownerUid, $submitterUid) <= 0) {
            throw new InvalidArgumentException('The DOCID, PAPERID, RVID and UIDs of a check must be positive integers.');
        }

        $now = $this->now();
        $db = $this->db();

        try {
            $db->insert(self::TABLE, [
                'docid' => $docId,
                'paperid' => $paperId,
                'rvid' => $rvId,
                'owner_uid' => $ownerUid,
                'submitter_uid' => $submitterUid,
                'status' => SubmissionState::QUEUED->value,
                'status_changed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Zend_Db_Exception $e) {
            if (DuplicateKey::isViolation($e) && $this->hasOpenCheck($docId)) {
                return null;
            }

            throw $e;
        }

        return $this->get((int)$db->lastInsertId(self::TABLE, 'id'));
    }

    public function find(int $id): ?SubmissionRecord
    {
        return $this->fetchOne($this->select()->where('id = ?', $id));
    }

    /**
     * @throws InvalidArgumentException no check has this id
     */
    public function get(int $id): SubmissionRecord
    {
        return $this->find($id) ?? throw new InvalidArgumentException(sprintf('No Turnitin check #%d.', $id));
    }

    public function findBySubmissionId(string $submissionId): ?SubmissionRecord
    {
        return $this->fetchOne($this->select()->where('submission_id = ?', $submissionId));
    }

    /** Current check of a version: the latest one. */
    public function latestForDocId(int $docId): ?SubmissionRecord
    {
        return $this->fetchOne($this->select()->where('docid = ?', $docId)->order('id DESC')->limit(1));
    }

    /**
     * Current check of each version of a list (paper list of the journal): one query for a page.
     *
     * @param list<int> $docIds
     * @return array<int, SubmissionRecord> keyed by DOCID; a version never checked is missing
     */
    public function latestForDocIds(array $docIds): array
    {
        if ($docIds === []) {
            return [];
        }

        $latest = [];

        foreach ($this->fetchAll($this->select()->where('docid IN (?)', $docIds)->order('id DESC')) as $check) {
            $latest[$check->docId] ??= $check;
        }

        return $latest;
    }

    /** Whether the journal has had a check (its paper list shows the similarity column). */
    public function journalHasChecks(int $rvId): bool
    {
        return $this->db()->fetchOne($this->select(['id'])->where('rvid = ?', $rvId)->limit(1)) !== false;
    }

    /**
     * Every check of a version, latest first (tca:status).
     *
     * @return list<SubmissionRecord>
     */
    public function forDocId(int $docId): array
    {
        return $this->fetchAll($this->select()->where('docid = ?', $docId)->order('id DESC'));
    }

    /** Whether a check of the version is running or blocked: a new one must not be started (tca:submit). */
    public function hasOpenCheck(int $docId): bool
    {
        $select = $this->select(['id'])
            ->where('docid = ?', $docId)
            ->where('status NOT IN (?)', SubmissionState::values(SubmissionState::finalStates()))
            ->limit(1);

        return $this->db()->fetchOne($select) !== false;
    }

    /**
     * Turnitin ids of the earlier checks of the paper: previous versions (same PAPERID, lower DOCID) and earlier
     * checks of the same version, to exclude them from the matches (submission_auto_excludes, spec §4.5.1).
     * Purged submissions no longer exist at Turnitin; those in ERROR were never processed (or were deleted because no
     * manuscript could be uploaded to them), so they cannot match.
     *
     * @return list<string>
     */
    public function previousSubmissionIds(SubmissionRecord $current): array
    {
        $select = $this->select(['submission_id'])
            ->where('paperid = ?', $current->paperId)
            ->where('docid <= ?', $current->docId)
            ->where('id < ?', $current->id)
            ->where('submission_id IS NOT NULL')
            // Purged submissions no longer exist at Turnitin; those in ERROR were never processed, so nothing matches them
            ->where('status NOT IN (?)', SubmissionState::values([SubmissionState::PURGED, SubmissionState::ERROR]))
            ->order('id ASC');

        return array_values(array_map(strval(...), $this->db()->fetchCol($select)));
    }

    /** QUEUED -> CREATING, just before POST /submissions. */
    public function markCreating(int $id): bool
    {
        return $this->transition($id, [SubmissionState::QUEUED], SubmissionState::CREATING);
    }

    /**
     * CREATING -> QUEUED: POST /submissions failed in a way that proves nothing was created (connection refused, 429,
     * 503, 4xx), so the next attempt may create the submission. Never after an ambiguous failure.
     */
    public function abortCreation(int $id): bool
    {
        return $this->transition($id, [SubmissionState::CREATING], SubmissionState::QUEUED);
    }

    /** CREATING -> CREATED: the Turnitin submission exists (and is billed). */
    public function markCreated(int $id, string $submissionId): bool
    {
        return $this->transition($id, [SubmissionState::CREATING], SubmissionState::CREATED, ['submission_id' => $submissionId]);
    }

    /**
     * The creation of a check blocked meanwhile in CREATING (redelivered message, stall detection) did succeed: its
     * submission id is recorded and the check becomes resumable from CREATED, without a manual check nor a second,
     * billed, creation.
     */
    public function recordLateCreation(int $id, string $submissionId): bool
    {
        return $this->update($id, [SubmissionState::FAILED, SubmissionState::STALLED], [
            'submission_id' => $submissionId,
            'failed_step' => SubmissionState::CREATED->value,
        ], ['failed_step = ?' => SubmissionState::CREATING->value]);
    }

    /** CREATED -> UPLOADED: the file is uploaded, SUBMISSION_COMPLETE is awaited. */
    public function markUploaded(int $id): bool
    {
        return $this->transition($id, [SubmissionState::CREATED], SubmissionState::UPLOADED);
    }

    /**
     * UPLOADED -> REPORT_REQUESTED, on SUBMISSION_COMPLETE. Also from CREATED: the webhook may arrive before the
     * worker records the upload.
     */
    public function markReportRequested(int $id): bool
    {
        return $this->transition($id, [SubmissionState::CREATED, SubmissionState::UPLOADED], SubmissionState::REPORT_REQUESTED);
    }

    /**
     * Stores the scores of a complete report, on SIMILARITY_COMPLETE. Only a newer report replaces stored scores:
     * the same report received twice (webhook and polling) returns false, a regenerated one (spec §4.5.1) true.
     * Also accepted in UPLOADED: the webhook may arrive before the worker records the report request.
     *
     * A newer report of a check in PDF_REQUESTED or COMPLETE moves it back to REPORT_REQUESTED, its PDF id cleared:
     * the PDF of the previous report no longer matches the scores, and a retried message still finds the PDF of the new
     * report to request. The caller requests the PDF while the check is in UPLOADED or REPORT_REQUESTED. A newer report
     * of a COMPLETE check whose version has another open check is left aside (false): the open check is the current one.
     *
     * @return bool true when the scores were stored
     */
    public function saveReport(int $id, SimilarityReport $report): bool
    {
        $generated = UtcDateTime::format($report->timeGenerated);
        $topMatches = array_map(static fn(TopMatch $match): array => $match->toArray(), $report->topMatches);
        $newer = $generated === null
            ? ['time_generated IS NULL AND overall_match_percentage IS NULL']
            : ['(time_generated IS NULL OR time_generated < ?)' => $generated];

        $db = $this->db();
        $reset = sprintf(
            'status IN (%s, %s)',
            $db->quote(SubmissionState::PDF_REQUESTED->value),
            $db->quote(SubmissionState::COMPLETE->value)
        );

        // MySQL assigns from left to right with the values already updated: status must come after the CASEs reading it
        try {
            return $this->reportUpdate($id, $reset, $report, $topMatches, $generated, $newer);
        } catch (Zend_Db_Exception $e) {
            // Reopening a closed check while another check of the version is open (unique open_docid): the late
            // report of the closed check is left aside, the open check is the current one
            if (DuplicateKey::isViolation($e)) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * @param list<array<string, float|int|string|null>> $topMatches
     * @param array<int|string, mixed> $newer
     */
    private function reportUpdate(int $id, string $reset, SimilarityReport $report, array $topMatches, ?string $generated, array $newer): bool
    {
        $db = $this->db();

        return $this->update($id, [
            SubmissionState::UPLOADED,
            SubmissionState::REPORT_REQUESTED,
            SubmissionState::PDF_REQUESTED,
            SubmissionState::COMPLETE,
        ], [
            'pdf_id' => new Zend_Db_Expr(sprintf('CASE WHEN %s THEN NULL ELSE pdf_id END', $reset)),
            'status_changed_at' => new Zend_Db_Expr(sprintf('CASE WHEN %s THEN %s ELSE status_changed_at END', $reset, $db->quote($this->now()))),
            'status' => new Zend_Db_Expr(sprintf('CASE WHEN %s THEN %s ELSE status END', $reset, $db->quote(SubmissionState::REPORT_REQUESTED->value))),
            'overall_match_percentage' => $report->overallMatchPercentage,
            'internet_match_percentage' => $report->internetMatchPercentage,
            'publication_match_percentage' => $report->publicationMatchPercentage,
            'submitted_works_match_percentage' => $report->submittedWorksMatchPercentage,
            'top_source_largest_matched_word_count' => $report->topSourceLargestMatchedWordCount,
            'top_matches' => json_encode($topMatches, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'time_requested' => UtcDateTime::format($report->timeRequested),
            'time_generated' => $generated,
        ], $newer);
    }

    /**
     * -> PDF_REQUESTED: the report PDF is requested, PDF_STATUS is awaited.
     * From REPORT_REQUESTED (or UPLOADED, when SIMILARITY_COMPLETE overtook the worker) and from PDF_REQUESTED (a PDF
     * requested again). A regenerated report goes through REPORT_REQUESTED (see saveReport()).
     *
     * Only for another PDF than the one recorded: Turnitin gives every request a new PDF id.
     */
    public function markPdfRequested(int $id, string $pdfId): bool
    {
        return $this->transition($id, [
            SubmissionState::UPLOADED,
            SubmissionState::REPORT_REQUESTED,
            SubmissionState::PDF_REQUESTED,
        ], SubmissionState::PDF_REQUESTED, ['pdf_id' => $pdfId], ['(pdf_id IS NULL OR pdf_id <> ?)' => $pdfId]);
    }

    /**
     * The rendering of the report PDF failed (PDF_STATUS FAILED): blocked as if the PDF had never been requested, so
     * that tca:retry resumes in REPORT_REQUESTED and a new PDF is requested.
     */
    public function markPdfFailed(int $id): bool
    {
        return $this->transition($id, [SubmissionState::REPORT_REQUESTED, SubmissionState::PDF_REQUESTED], SubmissionState::FAILED, [
            'failed_step' => SubmissionState::REPORT_REQUESTED->value,
            'pdf_id' => null,
            'last_error' => 'PDF rendering failed',
        ]);
    }

    /**
     * -> COMPLETE: the report PDF is archived, on PDF_STATUS. Also from REPORT_REQUESTED: the webhook may arrive before
     * the worker records the PDF request, hence the PDF id given here.
     */
    public function markComplete(int $id, string $pdfId, string $pdfPath): bool
    {
        return $this->transition($id, [SubmissionState::REPORT_REQUESTED, SubmissionState::PDF_REQUESTED], SubmissionState::COMPLETE, [
            'pdf_id' => $pdfId,
            'pdf_path' => $pdfPath,
        ]);
    }

    /**
     * Final error (spec §4.7): a Turnitin error_code, or MANUSCRIPT_UNAVAILABLE / MANUSCRIPT_TOO_LARGE.
     */
    public function markError(int $id, string $errorCode): bool
    {
        return $this->transition($id, SubmissionState::openStates(), SubmissionState::ERROR, [
            'error_code' => self::storableErrorCode($errorCode),
            'failed_step' => null,
            'last_error' => null,
        ]);
    }

    /**
     * Retries exhausted: the check is blocked until tca:retry, which resumes from the state it failed in.
     * The reason kept is built from the exception (endpoint and HTTP status, or exception class), never from its
     * message, which may quote a URL or a response.
     */
    public function markFailed(int $id, Throwable $cause): bool
    {
        return $this->block($id, SubmissionState::FAILED, self::reason($cause));
    }

    /** Same state, waited for from now: a check put back in the queue (tca:retry, panel button). */
    public function restartWait(int $id, SubmissionState $state): bool
    {
        return $this->transition($id, [$state], $state);
    }

    /**
     * No progress within the allowed delay (spec §4.9). With $polled, only while the check is still in the state that
     * was polled: the worker may have moved it on during the poll.
     */
    public function markStalled(int $id, ?SubmissionState $polled = null): bool
    {
        return $this->block($id, SubmissionState::STALLED, 'No progress within the allowed delay', $polled);
    }

    /**
     * FAILED or STALLED -> the state the check was blocked in (tca:retry).
     *
     * A check blocked in CREATING may already be billed at Turnitin (see SubmissionRecord::needsManualCheck()):
     * it is only resumed when forced, and then starts again from QUEUED, which creates a new submission.
     *
     * @return SubmissionState|null the state to resume from, null when the check was not resumed
     */
    public function resume(int $id, bool $force = false): ?SubmissionState
    {
        $record = $this->find($id);

        if (!$record instanceof SubmissionRecord || !$record->failedStep instanceof SubmissionState) {
            return null;
        }

        if ($record->needsManualCheck() && !$force) {
            return null;
        }

        $resumeAt = $record->needsManualCheck() ? SubmissionState::QUEUED : $record->failedStep;
        $resumed = $this->transition($id, [SubmissionState::FAILED, SubmissionState::STALLED], $resumeAt, [
            'failed_step' => null,
            'last_error' => null,
            'last_polled_at' => null,
        ]);

        return $resumed ? $resumeAt : null;
    }

    /** Records a call of the polling backstop, which waits before the next one. */
    public function markPolled(int $id): bool
    {
        return $this->update($id, SubmissionState::awaitingWebhook(), ['last_polled_at' => $this->now()]);
    }

    /**
     * Checks waiting for a webhook for more than $delay, and not polled within $delay either (spec §4.9: 30 minutes).
     *
     * @return list<SubmissionRecord>
     */
    public function dueForPolling(DateInterval $delay, int $limit): array
    {
        $threshold = $this->ago($delay);

        return $this->fetchAll($this->select()
            ->where('status IN (?)', SubmissionState::values(SubmissionState::awaitingWebhook()))
            ->where('status_changed_at <= ?', $threshold)
            ->where('(last_polled_at IS NULL OR last_polled_at <= ?)', $threshold)
            ->order('status_changed_at ASC')
            ->limit($limit));
    }

    /**
     * Running checks without progress for more than $maxWait, to be marked STALLED.
     *
     * @param list<SubmissionState> $states SubmissionState::awaitingWebhook() (48 hours, spec §4.9) or
     *                                      SubmissionState::beforeTurnitinProcessing() (message lost or worker
     *                                      stopped: beyond the 8-hour Messenger retry window)
     * @return list<SubmissionRecord>
     */
    public function stuckSince(array $states, DateInterval $maxWait, int $limit): array
    {
        return $this->fetchAll($this->select()
            ->where('status IN (?)', SubmissionState::values($states))
            ->where('status_changed_at <= ?', $this->ago($maxWait))
            ->order('status_changed_at ASC')
            ->limit($limit));
    }

    /**
     * Blocked checks, for tca:retry --all-failed.
     *
     * @return list<SubmissionRecord>
     */
    public function blocked(int $limit): array
    {
        return $this->fetchAll($this->select()
            ->where('status IN (?)', [SubmissionState::FAILED->value, SubmissionState::STALLED->value])
            ->order('id ASC')
            ->limit($limit));
    }

    /**
     * Checks whose retention period is over (spec §4.10). The reference date depends on the current status of the
     * paper, that is of its latest version (highest DOCID of the PAPERID), read from PAPERS without the PAPER_LOG
     * history; the checks of all its versions share it:
     * - published: PAPERS.PUBLICATION_DATE (a published paper without date is never purged);
     * - refused, abandoned, deleted, removed, or no longer in PAPERS: the date of the check;
     * - any other status (under review, revision, copy editing...): never purged.
     * PUBLICATION_DATE is in the server time zone and compared with a UTC date: a few hours of difference over five
     * years, accepted.
     *
     * @param DateTimeImmutable $before checks whose reference date is earlier are due (now minus 5 years)
     * @return list<SubmissionRecord>
     */
    public function dueForRetentionPurge(DateTimeImmutable $before, int $limit): array
    {
        $referenceDate = sprintf(
            'CASE WHEN p.DOCID IS NULL THEN s.created_at WHEN p.STATUS = %d THEN p.PUBLICATION_DATE WHEN p.STATUS IN (%s) THEN s.created_at END',
            Episciences_Paper::STATUS_PUBLISHED,
            implode(', ', array_map(intval(...), self::CLOSED_PAPER_STATUSES))
        );
        $latestVersion = sprintf('p.DOCID = (SELECT MAX(v.DOCID) FROM %s v WHERE v.PAPERID = s.paperid)', self::PAPERS_TABLE);

        $select = $this->db()->select()
            ->from(['s' => self::TABLE])
            ->joinLeft(['p' => self::PAPERS_TABLE], $latestVersion, [])
            ->where('s.status <> ?', SubmissionState::PURGED->value)
            ->where($referenceDate . ' < ?', UtcDateTime::format($before))
            ->order('s.id ASC')
            ->limit($limit);

        return $this->fetchAll($select);
    }

    /**
     * Checks to delete for a GDPR erasure request (spec §4.10, article 17): those of a paper, every version included,
     * given by the DOCID of one of its versions, checked or not (its PAPERID is read from PAPERS, and from the checks
     * when the paper is gone), purged ones included so that running the purge again finishes an incomplete local
     * erasure; or the checks not purged yet whose author (owner) is the user.
     * An editorial user who started checks is erased with anonymizeSubmitter() instead: the checks belong to the
     * authors' papers.
     *
     * @return list<SubmissionRecord>
     */
    public function forErasure(?int $docId = null, ?int $ownerUid = null): array
    {
        if (($docId === null) === ($ownerUid === null)) {
            throw new InvalidArgumentException('Exactly one of the DOCID and the owner UID is expected.');
        }

        $select = $this->select()->order('id ASC');

        if ($ownerUid !== null) {
            // A purged check has no owner any more: only a purge by paper can finish one left incomplete
            return $this->fetchAll($select->where('owner_uid = ?', $ownerUid)->where('status <> ?', SubmissionState::PURGED->value));
        }

        // Purged checks included: a purge whose report files could not be deleted is finished by running it again

        $db = $this->db();
        $paperOfVersion = $db->select()->from(self::PAPERS_TABLE, ['PAPERID'])->where('DOCID = ?', $docId);
        $paperOfCheckedVersion = $db->select()->from(self::TABLE, ['paperid'])->where('docid = ?', $docId);
        $paper = sprintf('paperid IN (%s) OR paperid IN (%s)', $paperOfVersion->assemble(), $paperOfCheckedVersion->assemble());

        return $this->fetchAll($select->where($paper));
    }

    /**
     * Turnitin submissions of the checks an editorial user started, before anonymizeSubmitter() (their webhook events
     * mirror the submitter).
     *
     * @return list<string>
     */
    public function submissionIdsStartedBy(int $uid): array
    {
        $select = $this->select(['submission_id'])->where('submitter_uid = ?', $uid)->where('submission_id IS NOT NULL');

        return array_values(array_map(strval(...), $this->db()->fetchCol($select)));
    }

    /**
     * Removes an editorial user from the checks they started (GDPR erasure of that user).
     *
     * @return int number of checks updated
     */
    public function anonymizeSubmitter(int $uid): int
    {
        return $this->db()->update(self::TABLE, [
            'submitter_uid' => null,
            'updated_at' => $this->now(),
            'revision' => new Zend_Db_Expr('revision + 1'),
        ], ['submitter_uid = ?' => $uid]);
    }

    /**
     * Keeps a non-nominative audit trail: ids, Turnitin submission and PDF ids, dates. The UIDs, scores, matched
     * sources and PDF path are removed. The caller deletes the Turnitin submission, the PDF file and the webhook
     * events of the submission (WebhookEventRepository::deleteForSubmission()).
     *
     * A check purged while still QUEUED or CREATING has no Turnitin id yet: if the worker creates the submission
     * afterwards, markCreated() returns false and the worker must delete that submission at Turnitin.
     *
     * Only when the check still has $submissionId, the Turnitin submission the caller deleted (null: none): a worker
     * that recorded a submission meanwhile makes it fail, and the caller deletes that one first (CheckPurger).
     */
    public function markPurged(int $id, ?string $submissionId = null): bool
    {
        $sameSubmission = $submissionId === null ? ['submission_id IS NULL'] : ['submission_id = ?' => $submissionId];

        return $this->transition($id, [...SubmissionState::openStates(), SubmissionState::COMPLETE, SubmissionState::ERROR], SubmissionState::PURGED, [
            'owner_uid' => null,
            'submitter_uid' => null,
            'failed_step' => null,
            'last_error' => null,
            'overall_match_percentage' => null,
            'internet_match_percentage' => null,
            'publication_match_percentage' => null,
            'submitted_works_match_percentage' => null,
            'top_source_largest_matched_word_count' => null,
            'top_matches' => null,
            'pdf_path' => null,
            'purged_at' => $this->now(),
        ], $sameSubmission);
    }

    /**
     * An error code as the ascii column of 40 characters holds it: Turnitin may add longer or odd codes, which must
     * never prevent the check from ending.
     */
    public static function storableErrorCode(string $errorCode): string
    {
        $code = substr((string)preg_replace('/[^A-Za-z0-9_.-]/', '', $errorCode), 0, self::ERROR_CODE_MAX_LENGTH);

        return $code !== '' ? $code : 'UNKNOWN';
    }

    /**
     * Failure reason safe to store: never the exception message, which may quote a URL or a response body.
     */
    public static function reason(Throwable $cause): string
    {
        if ($cause instanceof TcaApiException) {
            return $cause->endpoint . ($cause->httpStatus !== null ? ': HTTP ' . $cause->httpStatus : ': no answer');
        }

        $short = strrchr($cause::class, '\\');

        return $short === false ? $cause::class : substr($short, 1);
    }

    private function block(int $id, SubmissionState $blocked, string $reason, ?SubmissionState $expected = null): bool
    {
        $record = $this->find($id);

        if (!$record instanceof SubmissionRecord || !in_array($record->state, SubmissionState::runningStates(), true)) {
            return false;
        }

        if ($expected instanceof SubmissionState && $record->state !== $expected) {
            return false;
        }

        return $this->transition($id, [$record->state], $blocked, [
            'failed_step' => $record->state->value,
            'last_error' => substr($reason, 0, self::LAST_ERROR_MAX_LENGTH),
        ]);
    }

    /**
     * @param list<SubmissionState> $from
     * @param array<string, mixed> $fields
     * @param array<int|string, mixed> $conditions additional WHERE terms, see update()
     */
    private function transition(int $id, array $from, SubmissionState $to, array $fields = [], array $conditions = []): bool
    {
        return $this->update($id, $from, ['status' => $to->value, 'status_changed_at' => $this->now()] + $fields, $conditions);
    }

    /**
     * @param list<SubmissionState> $from
     * @param array<string, mixed> $fields
     * @param array<int|string, mixed> $conditions additional WHERE terms, as Zend_Db where arrays
     *                                             ("expr ?" => value, or a bare expression under an integer key)
     */
    private function update(int $id, array $from, array $fields, array $conditions = []): bool
    {
        $fields += ['updated_at' => $this->now(), 'revision' => new Zend_Db_Expr('revision + 1')];
        $where = ['id = ?' => $id, 'status IN (?)' => SubmissionState::values($from)];

        foreach ($conditions as $term => $value) {
            if (is_int($term)) {
                $where[] = $value;
            } else {
                $where[$term] = $value;
            }
        }

        return $this->db()->update(self::TABLE, $fields, $where) > 0;
    }

    /** @param list<string>|null $columns */
    private function select(?array $columns = null): Zend_Db_Select
    {
        return $this->db()->select()->from(self::TABLE, $columns ?? '*');
    }

    private function fetchOne(Zend_Db_Select $select): ?SubmissionRecord
    {
        $row = $this->db()->fetchRow($select);

        return is_array($row) ? SubmissionRecord::fromRow($row) : null;
    }

    /** @return list<SubmissionRecord> */
    private function fetchAll(Zend_Db_Select $select): array
    {
        return array_values(array_map(SubmissionRecord::fromRow(...), $this->db()->fetchAll($select)));
    }

    private function now(): string
    {
        return (string)UtcDateTime::format(($this->clock)());
    }

    private function ago(DateInterval $interval): string
    {
        return (string)UtcDateTime::format(($this->clock)()->sub($interval));
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        return $this->db ??= DefaultDbAdapter::adapter();
    }
}
