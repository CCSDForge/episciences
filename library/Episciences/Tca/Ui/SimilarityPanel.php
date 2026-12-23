<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

use DateInterval;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Operations\PendingChecksPoller;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionState;

/**
 * State of the similarity check panel of a paper version (spec §6.3, §6.4): what it says and which buttons it offers.
 * The endpoints accept a button only when the panel offers it: this is the single rule of what may be done.
 *
 * Messages are the French source strings of the translation catalogs, translated by the view.
 */
final readonly class SimilarityPanel
{
    /** Score bands of the badge (spec §6.3): green below 15 %, orange from 15 to 30 %, red above 30 %. */
    public const float MEDIUM_FROM = 15.0;
    public const float HIGH_ABOVE = 30.0;

    public const string MANUAL_CHECK = "L'analyse est interrompue et doit être vérifiée par le support technique avant d'être relancée.";

    /**
     * @param list<PanelAction> $actions
     */
    public function __construct(
        public PanelStatus $status,
        public ?string $message = null,
        public ?float $score = null,
        public array $actions = []
    ) {
    }

    /**
     * @param SubmissionRecord|null $check latest check of the version
     */
    public static function of(?SubmissionRecord $check, PanelContext $context): self
    {
        if (!$check instanceof SubmissionRecord) {
            return new self(PanelStatus::NOT_CHECKED, actions: $context->mayStart() ? [PanelAction::START] : []);
        }

        return match ($check->state) {
            // Erased at the end of the retention period or on request (GDPR): a new check would send the manuscript
            // again, a decision left to support (tca:submit)
            SubmissionState::PURGED => new self(PanelStatus::PURGED, "Les données de l'analyse de cette version ont été supprimées (fin de conservation ou demande d'effacement)."),
            SubmissionState::COMPLETE => self::complete($check, $context),
            SubmissionState::ERROR => self::error($check, $context),
            SubmissionState::FAILED, SubmissionState::STALLED => self::blocked($check, $context),
            SubmissionState::QUEUED, SubmissionState::CREATING, SubmissionState::CREATED,
            SubmissionState::UPLOADED, SubmissionState::REPORT_REQUESTED, SubmissionState::PDF_REQUESTED => self::running($check, $context),
        };
    }

    /** Badge colour: "low", "medium" or "high"; null without a score. */
    public function band(): ?string
    {
        return match (true) {
            $this->score === null => null,
            // On the score shown, rounded to a whole percentage
            round($this->score) < self::MEDIUM_FROM => 'low',
            round($this->score) <= self::HIGH_ABOVE => 'medium',
            default => 'high',
        };
    }

    /** Level written next to the score (French source string): the colour is not the only signal. */
    public function bandLabel(): ?string
    {
        return match ($this->band()) {
            'low' => 'faible',
            'medium' => 'modéré',
            'high' => 'élevé',
            default => null,
        };
    }

    /** True while the panel waits for Turnitin or the worker: the page asks for the status again. */
    public function isWaiting(): bool
    {
        return $this->status === PanelStatus::RUNNING;
    }

    public function offers(PanelAction $action): bool
    {
        return in_array($action, $this->actions, true);
    }

    /** Message of a final error code (spec §4.7); an unknown code reads as PROCESSING_ERROR. */
    public static function errorMessage(?string $code): string
    {
        return match ($code) {
            SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE => "Aucun fichier analysable n'a pu être obtenu pour cette version.",
            SubmissionErrorCode::MANUSCRIPT_TOO_LARGE => 'Le fichier dépasse la taille maximale acceptée par Turnitin (100 Mo).',
            SubmissionErrorCode::JOURNAL_DISABLED => "Le contrôle de similarité a été désactivé pour cette revue avant l'envoi à Turnitin : rien n'a été facturé.",
            default => match (SubmissionErrorCode::fromApi($code)) {
                SubmissionErrorCode::UNSUPPORTED_FILETYPE => 'Format de fichier non pris en charge par Turnitin.',
                SubmissionErrorCode::PROCESSING_ERROR => 'Échec du traitement du fichier par Turnitin.',
                SubmissionErrorCode::CANNOT_EXTRACT_TEXT => "Impossible d'extraire le texte (PDF scanné ou image seule).",
                SubmissionErrorCode::TOO_LITTLE_TEXT => 'Le document contient moins de 20 mots exploitables.',
                SubmissionErrorCode::TOO_MUCH_TEXT => 'Le volume de texte dépasse la limite maximale autorisée (2 Mo).',
                SubmissionErrorCode::TOO_MANY_PAGES => 'Le document dépasse la limite de 800 pages.',
                SubmissionErrorCode::FILE_LOCKED => 'Le fichier est verrouillé ou protégé par un mot de passe.',
                SubmissionErrorCode::CORRUPT_FILE => 'Le fichier téléversé semble corrompu.',
            },
        };
    }

    private static function complete(SubmissionRecord $check, PanelContext $context): self
    {
        return new self(
            PanelStatus::COMPLETE,
            $context->pdfStored ? null : "Le rapport PDF n'est pas disponible.",
            $check->overallMatchPercentage,
            $context->pdfStored ? [PanelAction::VIEW_REPORT, PanelAction::DOWNLOAD_PDF] : [PanelAction::VIEW_REPORT]
        );
    }

    /** A final error: a new check (billable, confirmed) only when it may end otherwise than a refusal of the file. */
    private static function error(SubmissionRecord $check, PanelContext $context): self
    {
        $start = $context->mayStart() && !SubmissionErrorCode::refusesTheFile($check->errorCode) ? [PanelAction::START] : [];

        return new self(PanelStatus::ERROR, self::errorMessage($check->errorCode), actions: $start);
    }

    private static function running(SubmissionRecord $check, PanelContext $context): self
    {
        if (self::neverTakenUp($check, $context)) {
            // Worker stopped or message lost: resumed as tca:retry does (queued again, or left to support)
            return new self(
                PanelStatus::BLOCKED,
                "L'analyse n'a pas démarré : elle attend depuis plus de 12 heures. Vous pouvez la relancer ; si le problème persiste, contactez le support technique.",
                actions: $context->canChange ? [PanelAction::RETRY] : []
            );
        }

        $refresh = $context->canChange && in_array($check->state, SubmissionState::awaitingWebhook(), true) ? [PanelAction::REFRESH] : [];

        if ($check->overallMatchPercentage !== null) {
            // Scores stored, PDF being rendered: the interactive report is already available
            return new self(PanelStatus::RUNNING, 'Rapport prêt, PDF en préparation…', $check->overallMatchPercentage, [PanelAction::VIEW_REPORT, ...$refresh]);
        }

        return new self(PanelStatus::RUNNING, 'Analyse en cours…', actions: $refresh);
    }

    private static function blocked(SubmissionRecord $check, PanelContext $context): self
    {
        // A check blocked after its scores were stored still has its interactive report
        $report = $check->overallMatchPercentage !== null ? [PanelAction::VIEW_REPORT] : [];

        if ($check->needsManualCheck()) {
            return new self(PanelStatus::BLOCKED, self::MANUAL_CHECK, $check->overallMatchPercentage, $report);
        }

        return new self(
            PanelStatus::BLOCKED,
            "L'analyse a été interrompue par un incident. Vous pouvez la relancer ; si le problème persiste, contactez le support technique.",
            $check->overallMatchPercentage,
            [...$report, ...($context->canChange ? [PanelAction::RETRY] : [])]
        );
    }

    /** Queued, or left in creation, for longer than the worker retries (PendingChecksPoller::WORKER_WAIT). */
    private static function neverTakenUp(SubmissionRecord $check, PanelContext $context): bool
    {
        return in_array($check->state, SubmissionState::beforeTurnitinProcessing(), true)
            && $check->statusChangedAt <= $context->now->sub(new DateInterval(PendingChecksPoller::WORKER_WAIT));
    }
}
