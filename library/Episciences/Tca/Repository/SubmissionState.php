<?php

declare(strict_types=1);

namespace Episciences\Tca\Repository;

/**
 * Local lifecycle of a similarity check (tca_submissions.status).
 *
 *   QUEUED -> CREATING -> CREATED -> UPLOADED -> REPORT_REQUESTED -> PDF_REQUESTED -> COMPLETE
 *
 * The worker records each step once the Turnitin call succeeded, except CREATING, recorded just before
 * POST /submissions: a check found in CREATING may have been billed without its id being known.
 * UPLOADED, REPORT_REQUESTED and PDF_REQUESTED wait for a Turnitin webhook; the polling backstop checks them when the
 * webhook is late.
 */
enum SubmissionState: string
{
    /** Check requested, message in the queue: nothing sent to Turnitin yet. */
    case QUEUED = 'QUEUED';
    /** Manuscript fetched, POST /submissions under way: the outcome is unknown until CREATED. */
    case CREATING = 'CREATING';
    /** Turnitin submission created (billable), file not uploaded yet. */
    case CREATED = 'CREATED';
    /** File uploaded: waiting for SUBMISSION_COMPLETE. */
    case UPLOADED = 'UPLOADED';
    /** Similarity report requested: waiting for SIMILARITY_COMPLETE. */
    case REPORT_REQUESTED = 'REPORT_REQUESTED';
    /** Scores stored, report PDF requested: waiting for PDF_STATUS. */
    case PDF_REQUESTED = 'PDF_REQUESTED';
    /** Scores stored and PDF archived. */
    case COMPLETE = 'COMPLETE';
    /** Final error: a Turnitin error_code, or no analysable manuscript. Never retried automatically. */
    case ERROR = 'ERROR';
    /** Retries exhausted: failed_step keeps the state tca:retry resumes from. */
    case FAILED = 'FAILED';
    /** No answer within the allowed delay: failed_step keeps the state tca:retry resumes from. */
    case STALLED = 'STALLED';
    /** Data deleted at Turnitin and locally; non-nominative audit trail only. */
    case PURGED = 'PURGED';

    /**
     * Final states: nothing will happen to the check any more, and a new check of the version may be started.
     * Must match the generated column open_docid of the migration.
     * FAILED and STALLED are not final: they are resumed with tca:retry, which does not bill a new submission.
     *
     * @return list<self>
     */
    public static function finalStates(): array
    {
        return [self::COMPLETE, self::ERROR, self::PURGED];
    }

    /**
     * Open states: running or blocked, the complement of finalStates(). At most one check of a version is open
     * (generated column open_docid of the migration).
     *
     * @return list<self>
     */
    public static function openStates(): array
    {
        return [...self::runningStates(), ...self::blockedStates()];
    }

    /** @return list<self> states in which the worker or Turnitin still has something to do */
    public static function runningStates(): array
    {
        return [self::QUEUED, self::CREATING, self::CREATED, self::UPLOADED, self::REPORT_REQUESTED, self::PDF_REQUESTED];
    }

    /** @return list<self> states of a check interrupted by an incident, resumed with tca:retry */
    public static function blockedStates(): array
    {
        return [self::FAILED, self::STALLED];
    }

    /** @return list<self> states waiting for a Turnitin webhook, checked by the polling backstop */
    public static function awaitingWebhook(): array
    {
        return [self::UPLOADED, self::REPORT_REQUESTED, self::PDF_REQUESTED];
    }

    /** @return list<self> running states handled by the worker alone, before Turnitin processes anything */
    public static function beforeTurnitinProcessing(): array
    {
        return [self::QUEUED, self::CREATING, self::CREATED];
    }

    /**
     * @param list<self> $states
     * @return list<string>
     */
    public static function values(array $states): array
    {
        return array_map(static fn(self $state): string => $state->value, $states);
    }
}
