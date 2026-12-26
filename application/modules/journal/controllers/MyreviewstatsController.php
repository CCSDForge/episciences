<?php

declare(strict_types=1);

use Episciences\Reviewer\StatsQuery;

/**
 * The reviewers' own statistics: their figures over their whole history and over the period the
 * journal managers see (ReviewersstatsController). Their reviews are listed by paper/ratings.
 */
class MyreviewstatsController extends Zend_Controller_Action
{
    /** Rolling period the journal managers see at most, see StatsQuery::getReviewersGlobalStats() */
    private const int MANAGERS_PERIOD_MONTHS = 24;

    public function indexAction(): void
    {
        $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);

        $rvid = (int)RVID;
        $uid = (int)Episciences_Auth::getUid();
        $queryService = new StatsQuery();

        $stats = self::ownStats($queryService, $rvid, $uid, null);

        $journal = Episciences_ReviewsManager::find($rvid);

        $this->view->stats = $stats;
        $this->view->recentStats = $stats === null ? null : self::ownStats($queryService, $rvid, $uid, self::MANAGERS_PERIOD_MONTHS);
        $this->view->managersPeriod = self::MANAGERS_PERIOD_MONTHS;
        $this->view->areEditorsRestricted = $journal instanceof Episciences_Review
            && (bool)$journal->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS);
        $this->view->isCoiEnabled = $journal instanceof Episciences_Review
            && (bool)$journal->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);
    }

    /**
     * @param int|null $periodMonths null for the whole history
     * @return array<string, mixed>|null aggregate row of StatsQuery, with the 'reminders' received; null without invitation
     */
    private static function ownStats(StatsQuery $queryService, int $rvid, int $uid, ?int $periodMonths): ?array
    {
        $results = $queryService->getReviewersGlobalStats(
            $rvid,
            false,
            $uid,
            $periodMonths,
            isPersonal: true,
            limit: 1
        );

        $stats = $results['data'][0] ?? null;
        if ($stats === null) {
            return null;
        }

        $email = strtolower((string)($stats['EMAIL'] ?? ''));
        $itemIds = array_map('intval', array_filter(explode(',', (string)($stats['item_ids'] ?? ''))));
        $stats['reminders'] = $email === ''
            ? 0
            : ($queryService->getReminderCounts($rvid, [$email => $itemIds], $periodMonths)[$email] ?? 0);

        return $stats;
    }
}
