<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\HalId;
use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Review;

/**
 * Block of the paper management page: where the review report is, and what the user can do next
 */
final readonly class ReportPanel
{
    /**
     * @param bool $canDeposit whether the user has the role to deposit reports
     */
    public function __construct(
        public bool $isEnabled,
        public ?ReviewReport $report,
        public ?Ineligibility $ineligibility,
        public bool $canDeposit,
    ) {
    }

    public static function forPaper(Episciences_Paper $paper, Episciences_Review $journal, string $paperDoiStatus, bool $canDeposit): self
    {
        $report = (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());

        return new self(
            EligibilityPolicy::isEnabled($journal),
            $report,
            EligibilityPolicy::create()->check($journal, $paper, $paperDoiStatus, $report),
            $canDeposit
        );
    }

    /**
     * A report already deposited stays visible when the journal disables the deposits
     */
    public function isVisible(): bool
    {
        return $this->isEnabled || $this->report !== null;
    }

    /**
     * Label of the deposit button (translation key), null when the report cannot be deposited
     */
    public function actionLabel(): ?string
    {
        if (!$this->canDeposit || $this->ineligibility !== null) {
            return null;
        }

        return match ($this->report?->halStatus) {
            null => 'Déposer un rapport de relecture dans HAL',
            HalStatus::ChangesRequested => 'Corriger et renvoyer le rapport',
            HalStatus::Refused => 'Préparer un nouveau dépôt',
            HalStatus::Failed => 'Recommencer le dépôt',
            HalStatus::Depositing, HalStatus::Submitted, HalStatus::Online => null,
        };
    }

    /**
     * Why there is no button (translation key), null when the status of the report already tells it
     */
    public function explanation(): ?string
    {
        return $this->canDeposit && $this->ineligibility !== Ineligibility::ReportInProgress
            ? $this->ineligibility?->message()
            : null;
    }

    /**
     * Document HAL reported as a duplicate, which the user may recognize as the report
     */
    public function duplicate(): ?HalId
    {
        return $this->report?->halStatus === HalStatus::Failed && $this->actionLabel() !== null
            ? DepositService::duplicateOf($this->report)
            : null;
    }

    /**
     * Whether the user may have the DOI refused by Crossref sent again
     */
    public function canRetryDoi(): bool
    {
        return $this->canDeposit && $this->isEnabled && $this->report?->doiStatus === DoiStatus::Failed;
    }

    /**
     * Whether the user may have the DOI sent to HAL again
     */
    public function canRetryHalDoi(): bool
    {
        return $this->canDeposit && $this->isEnabled && $this->report?->halDoiStatus === HalDoiStatus::Failed;
    }

    /**
     * Whether the user may tie the paper to a report that is already in HAL
     */
    public function canAttachExisting(): bool
    {
        return $this->canDeposit && $this->ineligibility === null && $this->report === null;
    }

    public function canChangeRoles(): bool
    {
        return $this->canDeposit && $this->isEnabled && $this->report?->canChangeRoles() === true;
    }

    /**
     * Page of the document in HAL, not its PDF
     */
    public static function halUrl(HalId $document): string
    {
        return Episciences_Repositories::getDocUrl(Episciences_Repositories::HAL_REPO_ID, $document->identifier, $document->version ?? 1) ?? '';
    }
}
