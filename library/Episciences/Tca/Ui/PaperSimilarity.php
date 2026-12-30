<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

use Closure;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Operations\PollOutcome;
use Episciences\Tca\Operations\RetryOutcome;
use Episciences\Tca\Operations\StartRefusal;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;
use Episciences\Tca\Request\ViewerLaunchRequest;
use Episciences\Tca\TcaServices;
use Episciences_Paper;
use InvalidArgumentException;

/**
 * The similarity check of a paper version as the paper page uses it (spec §6.3, §6.4): its panel and its buttons,
 * on top of the Lot 1 services. Access rights are checked by the caller (SimilarityAccess).
 *
 * A button is accepted only when the panel offers it (SimilarityPanel::offers()): a forged request cannot start a
 * billable check the page would not offer. Nothing here waits for Turnitin longer than one call: the steps found
 * finished are queued for the worker. Messages are the French source strings of the translation catalogs.
 */
final readonly class PaperSimilarity
{
    public const string MAINTENANCE = 'Le contrôle de similarité est en maintenance. Réessayez plus tard.';
    public const string TURNITIN_UNREACHABLE = "Turnitin n'a pas pu être joint. Réessayez dans quelques minutes.";
    public const string TURNITIN_REFUSED = 'Turnitin ne reconnaît pas cette analyse. Contactez le support technique.';
    public const string REPORT_UNAVAILABLE = "Le rapport interactif n'est pas disponible pour le moment.";
    public const string NOTHING_TO_REFRESH = "Aucune étape n'attend Turnitin pour cette version.";
    public const string NOTHING_TO_RETRY = 'Aucune analyse interrompue à relancer pour cette version.';
    /** Sort key of the similarity column of the paper list (AdministratepaperController::DATATABLE_COLUMNS). */
    public const string LIST_SORT = 'similarity_sort';

    /**
     * @param (Closure(int): ?array{paperId: int, rvId: int, authorUid: int})|null $papers paper version of a DOCID,
     *                                                                                    replaced by tests
     */
    public function __construct(private TcaServices $services, private ?Closure $papers = null)
    {
    }

    /**
     * Panel of the paper management page for the logged user, null when it is not shown to them (SimilarityAccess,
     * the rule of the endpoints) or for this journal (pagePanel()).
     */
    public function forPaperPage(Episciences_Paper $paper): ?SimilarityPanel
    {
        return SimilarityAccess::allows($paper) ? $this->pagePanel((int)$paper->getDocid(), $this->contextOf($paper)) : null;
    }

    /**
     * Whether the paper list of the journal shows the similarity column to the logged user (spec §6.5): a journal
     * that switched the check on, or that has checks.
     */
    public function listColumnShown(int $rvId): bool
    {
        if (!SimilarityAccess::mayUseSomePapers()) {
            return false;
        }

        // Read first: without the Turnitin table (migration not applied), this fails and the column stays hidden
        $hasChecks = $this->services->submissions()->journalHasChecks($rvId);

        return $hasChecks || $this->services->journalSettings()->forJournal($rvId)->enabled;
    }

    /**
     * Order of the paper list (DataTables keys and directions, e.g. "similarity_sort DESC") without the similarity
     * sort when the user may not see every score, as it would reveal the order of the hidden ones, or when the column
     * is not shown.
     *
     * @param list<string> $order
     * @return list<string>
     */
    public static function allowedListOrder(array $order, bool $columnShown): array
    {
        $sortable = $columnShown && SimilarityAccess::mayUseEveryPaper();

        return array_values(array_filter($order, static fn(string $value): bool => $sortable || !str_starts_with($value, self::LIST_SORT)));
    }

    /**
     * Badges of a page of the paper list: the state and score of the current check of each version, null for a
     * paper whose check the user may not see (SimilarityAccess). One query for the checks of the page, one for the
     * versions the user is a co-author of.
     *
     * @param list<Episciences_Paper> $papers
     * @param (Closure(Episciences_Paper): bool)|null $hidden papers whose check is hidden whatever the role, as the
     *                                                       page refuses them: own submission, conflict of interest
     * @return array<int, SimilarityPanel|null> keyed by DOCID
     */
    public function listBadges(array $papers, ?Closure $hidden = null): array
    {
        $docIds = array_map(static fn(Episciences_Paper $paper): int => (int)$paper->getDocid(), $papers);
        $checks = $this->services->submissions()->latestForDocIds($docIds);
        $coAuthored = SimilarityAccess::coAuthoredAmong($docIds);
        $badges = [];

        foreach ($papers as $paper) {
            $docId = (int)$paper->getDocid();
            // Only the state and the score are shown: the buttons are on the paper page
            $visible = SimilarityAccess::allowsInList($paper, isset($coAuthored[$docId])) && (!$hidden instanceof Closure || !$hidden($paper));
            $badges[$docId] = $visible ? SimilarityPanel::of($checks[$docId] ?? null, new PanelContext(true)) : null;
        }

        return $badges;
    }

    /** What the panel of this paper version may offer: journal switched on (read as the check starter reads it), paper state. */
    public function contextOf(Episciences_Paper $paper): PanelContext
    {
        return new PanelContext(
            $this->services->journalSettings()->forJournal((int)$paper->getRvid())->enabled,
            canChange: !$paper->isDeleted() && !$paper->isRemoved(),
            latestVersion: !$paper->isObsolete()
        );
    }

    /**
     * Panel of the paper page, null when it is not shown: a journal that has not switched the check on only sees
     * the checks already made.
     */
    public function pagePanel(int $docId, PanelContext $context): ?SimilarityPanel
    {
        $panel = $this->panel($docId, $context);

        return $context->journalEnabled || $panel->status !== PanelStatus::NOT_CHECKED ? $panel : null;
    }

    public function panel(int $docId, PanelContext $context): SimilarityPanel
    {
        return $this->panelOf($this->latest($docId), $context);
    }

    /** "Start the check" (billable): a version never checked, or a new check after a failure of Turnitin. */
    public function start(int $docId, int $editorUid, PanelContext $context): ActionOutcome
    {
        if (!$this->panel($docId, $context)->offers(PanelAction::START)) {
            return ActionOutcome::refused($this->whyNotStarted($context));
        }

        $started = $this->services->checkStarter($this->papers)->start($docId, $editorUid);

        return $started instanceof StartRefusal
            ? ActionOutcome::refused(self::startRefusal($started))
            : ActionOutcome::done("L'analyse a été lancée. Le résultat s'affichera ici dans quelques minutes.");
    }

    /** "Refresh the status": asks Turnitin about the step the check waits for (tca:status --refresh). */
    public function refresh(int $docId, PanelContext $context): ActionOutcome
    {
        $check = $this->latest($docId);

        if (!$check instanceof SubmissionRecord || !$this->panelOf($check, $context)->offers(PanelAction::REFRESH)) {
            return ActionOutcome::refused(self::NOTHING_TO_REFRESH);
        }

        if ($this->services->maintenance()->isOn()) {
            return ActionOutcome::refused(self::MAINTENANCE);
        }

        return match ($this->services->poller()->pollOne($check, $this->services->queue()->dispatch(...))->outcome) {
            PollOutcome::PROGRESS => ActionOutcome::done("Turnitin a terminé cette étape : la suite de l'analyse est en cours."),
            PollOutcome::WAITING => ActionOutcome::done('Turnitin traite encore le document.'),
            PollOutcome::REFUSED => ActionOutcome::refused(self::TURNITIN_REFUSED),
            PollOutcome::ERROR => ActionOutcome::refused(self::TURNITIN_UNREACHABLE),
        };
    }

    /**
     * "Start the check again" (tca:retry, never forced): resumes an interrupted check, or one the worker never took
     * up, without billing a new submission. A check needing a manual check is left to support.
     */
    public function retry(int $docId, PanelContext $context): ActionOutcome
    {
        $check = $this->latest($docId);

        if (!$check instanceof SubmissionRecord || !$this->panelOf($check, $context)->offers(PanelAction::RETRY)) {
            return ActionOutcome::refused($check?->needsManualCheck() ? SimilarityPanel::MANUAL_CHECK : self::NOTHING_TO_RETRY);
        }

        if ($this->services->maintenance()->isOn()) {
            return ActionOutcome::refused(self::MAINTENANCE);
        }

        return match ($this->services->retrier()->retry($check)) {
            RetryOutcome::REQUEUED, RetryOutcome::POLLED => ActionOutcome::done("L'analyse a été relancée."),
            RetryOutcome::NEEDS_MANUAL_CHECK => ActionOutcome::refused(SimilarityPanel::MANUAL_CHECK),
            RetryOutcome::NOTHING_TO_RETRY => ActionOutcome::refused(self::NOTHING_TO_RETRY),
        };
    }

    /**
     * Signed URL of the Turnitin viewer (spec §4.5.2), valid for less than a minute. It embeds a bearer token: the
     * caller hands it to the browser once and never logs nor stores it.
     *
     * @param string $locale interface language of the editor
     * @return string|ActionOutcome the URL, or why it is not available
     */
    public function viewerUrl(int $docId, int $editorUid, string $locale, PanelContext $context): string|ActionOutcome
    {
        $check = $this->latest($docId);

        if (!$check instanceof SubmissionRecord || $check->submissionId === null || !$this->panelOf($check, $context)->offers(PanelAction::VIEW_REPORT)) {
            return ActionOutcome::refused(self::REPORT_UNAVAILABLE);
        }

        if ($this->services->maintenance()->isOn()) {
            return ActionOutcome::refused(self::MAINTENANCE);
        }

        try {
            return $this->services->client()->createViewerUrl($check->submissionId, new ViewerLaunchRequest($editorUid, $locale));
        } catch (TcaApiException | InvalidArgumentException $e) {
            // The exception never carries the URL: it is only in a successful answer
            $this->services->logger()->warning('Turnitin viewer URL not available', $check->logContext() + ['error' => $e->getMessage()]);

            return ActionOutcome::refused(self::TURNITIN_UNREACHABLE);
        }
    }

    /** Archived PDF report of the latest check of the version, null when the panel does not offer it. */
    public function latestPdf(int $docId, PanelContext $context): ?string
    {
        $check = $this->latest($docId);

        return $check instanceof SubmissionRecord && $this->panelOf($check, $context)->offers(PanelAction::DOWNLOAD_PDF)
            ? $this->services->reportStorage()->resolve($check)
            : null;
    }

    private function latest(int $docId): ?SubmissionRecord
    {
        return $this->services->submissions()->latestForDocId($docId);
    }

    private function panelOf(?SubmissionRecord $check, PanelContext $context): SimilarityPanel
    {
        // The report file is only looked for when it may be offered: complete checks
        $pdfStored = $check instanceof SubmissionRecord
            && $check->state === SubmissionState::COMPLETE
            && $this->services->reportStorage()->resolve($check) !== null;

        return SimilarityPanel::of($check, $context->withPdfStored($pdfStored));
    }

    private function whyNotStarted(PanelContext $context): string
    {
        return match (true) {
            !$context->journalEnabled => self::startRefusal(StartRefusal::JOURNAL_DISABLED),
            !$context->latestVersion => "Une analyse ne peut être lancée que sur la dernière version de l'article.",
            !$context->canChange => 'Cet article ne peut plus être modifié.',
            default => 'Cette version a déjà été analysée.',
        };
    }

    private static function startRefusal(StartRefusal $refusal): string
    {
        return match ($refusal) {
            StartRefusal::MAINTENANCE => self::MAINTENANCE,
            StartRefusal::UNKNOWN_PAPER => 'Le document demandé n’existe pas.',
            StartRefusal::JOURNAL_DISABLED => "Le contrôle de similarité n'est pas activé pour cette revue.",
            StartRefusal::ALREADY_OPEN => 'Une analyse de cette version est déjà en cours.',
        };
    }
}
