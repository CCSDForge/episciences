<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\DoiDepositGuard;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use Episciences_ReviewsManager;
use InvalidArgumentException;

/**
 * Whether the review report of a paper can be deposited in HAL. Checked before the form is shown and again before
 * the deposit: a report is never put online in HAL when its DOI could not be registered.
 */
final readonly class EligibilityPolicy
{
    /** Statuses (doi_queue) of a paper whose DOI is registered at Crossref */
    public const array REGISTERED_DOI_STATUSES = [
        Episciences_Paper_DoiQueue::STATUS_PUBLIC,
        Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING,
        Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED,
    ];

    /**
     * @param Closure(int): bool $isNewFrontSwitched whether the journal (RVID) uses the new front-end, which has no
     *                                               page for the review reports
     */
    public function __construct(
        private DoiDepositGuard $guard,
        private bool $hasCrossrefCredentials,
        private bool $hasHalAccount,
        private Closure $isNewFrontSwitched,
    ) {
    }

    public static function create(): self
    {
        return new self(
            new DoiDepositGuard(),
            CrossrefEnvironment::hasCredentials(),
            SwordClientFactory::isConfigured(),
            Episciences_ReviewsManager::isNewFrontSwitched(...)
        );
    }

    /**
     * Rules for the actions of the users
     *
     * @param string $paperDoiStatus status of the DOI of the paper (doi_queue)
     * @param ReviewReport|null $report report of the paper, if any
     */
    public function check(
        Episciences_Review $journal,
        Episciences_Paper $paper,
        string $paperDoiStatus,
        ?ReviewReport $report,
    ): ?Ineligibility {
        return $this->checkSetting($journal)
            ?? $this->checkJournal($journal)
            ?? $this->checkPaper($journal, $paper, $paperDoiStatus)
            ?? ($report === null || $report->halStatus->isDepositable() ? null : Ineligibility::ReportInProgress);
    }

    /**
     * Rules on the journal, whether or not it enabled the deposits: what the enabling itself requires
     */
    public function checkJournal(Episciences_Review $journal): ?Ineligibility
    {
        return match (true) {
            !$this->hasHalAccount => Ineligibility::HalNotConfigured,
            $this->guard->checkJournalRegistersDois($journal, $this->hasCrossrefCredentials) !== null => Ineligibility::DoiNotAvailable,
            ($this->isNewFrontSwitched)($journal->getRvid()) => Ineligibility::PageNotAvailable,
            default => null,
        };
    }

    public static function isEnabled(Episciences_Review $journal): bool
    {
        return in_array($journal->getSetting(Episciences_Review::SETTING_HAL_REVIEW_REPORT_ENABLED), [Episciences_Review::ENABLED, 1], true);
    }

    private function checkSetting(Episciences_Review $journal): ?Ineligibility
    {
        return self::isEnabled($journal) ? null : Ineligibility::Disabled;
    }

    private function checkPaper(Episciences_Review $journal, Episciences_Paper $paper, string $paperDoiStatus): ?Ineligibility
    {
        if ((int)$paper->getStatus() !== Episciences_Paper::STATUS_PUBLISHED) {
            return Ineligibility::PaperNotPublished;
        }

        if (!in_array($paperDoiStatus, self::REGISTERED_DOI_STATUSES, true)) {
            return Ineligibility::PaperDoiNotRegistered;
        }

        $paperDoi = $paper->getDoi();

        try {
            ReportDoi::forPaper(is_string($paperDoi) ? $paperDoi : '', $journal->getDoiSettings()->getDoiPrefix());
        } catch (InvalidArgumentException) {
            return Ineligibility::DoiNotAvailable;
        }

        return null;
    }
}
