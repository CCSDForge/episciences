<?php

declare(strict_types=1);

use Episciences\Http\PositiveId;
use Episciences\Paper\PaperConflictChecker;
use Episciences\Reviewer\InvitationHistory;
use Episciences\Reviewer\StatsCoiFilter;
use Episciences\Reviewer\StatsQuery;
use Episciences\Security\AccessLog;
use Episciences\User\EditorialScope;
use Episciences\User\ProfileCard;

class ReviewersstatsController extends Zend_Controller_Action
{
    private const LIMIT = 50;
    private const SUGGEST_MIN_LENGTH = 2;
    /** Far above any real list: keeps the SQL offset an integer whatever the URL says */
    private const int MAX_PAGE = 100_000;
    private const int MAX_PERIOD_MONTHS = 24;

    public function indexAction(): void
    {
        // The filter form's checkboxes are stateless (always driven by the server-rendered
        // `checked` attribute); some browsers otherwise restore a checkbox to whatever the
        // user last set it to from their own page cache, silently overriding an unchecking
        // that was just submitted. Disabling caching of this page prevents that.
        header('Cache-Control: no-store');

        $rvid = (int)RVID;
        $request = $this->getRequest();
        $page = min(self::MAX_PAGE, PositiveId::from($request->getParam('page')) ?? 1);
        $period = $this->requestedPeriod(12);
        $search = $this->stringParam('search');

        $onlyPendingInv = (bool)$request->getParam('only_pending_inv', false);
        $onlyPendingRev = (bool)$request->getParam('only_pending_rev', false);
        $onlyOverdue = (bool)$request->getParam('only_overdue', false);
        $isRoleRestricted = $this->isRestrictedView($rvid);
        $onlyMyResponsibility = $this->onlyMyResponsibility($isRoleRestricted);

        $sort = $this->stringParam('sort') ?? 'name';
        if (!array_key_exists($sort, StatsQuery::SORTABLE_COLUMNS)) {
            $sort = 'name';
        }
        $direction = strtolower($this->stringParam('dir') ?? 'asc') === 'desc' ? 'desc' : 'asc';

        $offset = ($page - 1) * self::LIMIT;

        $queryService = new StatsQuery();
        $results = $queryService->getReviewersGlobalStats(
            $rvid,
            $isRoleRestricted || $onlyMyResponsibility,
            (int)Episciences_Auth::getUid(),
            $period,
            $search,
            $onlyPendingInv,
            $onlyPendingRev,
            $onlyOverdue,
            false,
            self::LIMIT,
            $offset,
            $sort,
            $direction,
            $this->coiFilter($rvid),
            PaperConflictChecker::switchedFromUid()
        );

        $docIdsByEmail = [];
        foreach ($results['data'] as $row) {
            if (!empty($row['EMAIL'])) {
                $docIdsByEmail[(string)$row['EMAIL']] = array_map('intval', array_filter(explode(',', (string)($row['item_ids'] ?? ''))));
            }
        }
        $remindersCount = $queryService->getReminderCounts($rvid, $docIdsByEmail, $period);

        $totalPages = (int)ceil($results['total'] / self::LIMIT);

        $this->view->stats = $results['data'];
        $this->view->remindersCount = $remindersCount;
        $this->view->totalCount = $results['total'];
        $this->view->currentPage = $page;
        $this->view->totalPages = $totalPages;
        $this->view->pageRange = self::buildPageRange($page, $totalPages);
        $this->view->period = $period;
        $this->view->search = $search;
        $this->view->onlyPendingInv = $onlyPendingInv;
        $this->view->onlyPendingRev = $onlyPendingRev;
        $this->view->onlyOverdue = $onlyOverdue;
        $this->view->onlyMyResponsibility = $onlyMyResponsibility;
        $this->view->canFilterByResponsibility = !$isRoleRestricted;
        $this->view->sort = $sort;
        $this->view->direction = $direction;
    }

    /**
     * JSON suggestions for the list's search field (public/js/reviewersstats/reviewer-suggest.js):
     * picking one opens that reviewer's detail page. Same scope as indexAction() for the given
     * period/responsibility filters, restriction included.
     */
    public function suggestAction(): void
    {
        $this->getResponse()->setHeader('Cache-Control', 'no-store', true);

        $query = $this->stringParam('q') ?? '';
        if (mb_strlen($query) < self::SUGGEST_MIN_LENGTH) {
            $this->_helper->json([]);
            return;
        }

        $rvid = (int)RVID;
        $isRoleRestricted = $this->isRestrictedView($rvid);
        $period = $this->requestedPeriod(12);
        $onlyMyResponsibility = $this->onlyMyResponsibility($isRoleRestricted);

        $rows = (new StatsQuery())->getReviewerSuggestions(
            $rvid,
            $isRoleRestricted || $onlyMyResponsibility,
            (int)Episciences_Auth::getUid(),
            $period,
            $query,
            10,
            $this->coiFilter($rvid),
            PaperConflictChecker::switchedFromUid()
        );

        $deletedLabel = $this->view->translate('Compte supprimé');
        $detailUrl = $this->view->url(['controller' => 'reviewersstats', 'action' => 'detail'], null, true);
        $suggestions = [];
        foreach ($rows as $row) {
            $detailQuery = self::detailQuery($row, $period, $onlyMyResponsibility);
            if ($detailQuery === null) {
                continue;
            }
            $suggestions[] = [
                'name' => (string)$row['SCREEN_NAME'] !== '' ? (string)$row['SCREEN_NAME'] : $deletedLabel,
                'email' => (string)$row['EMAIL'],
                'overdue' => (int)$row['reviews_overdue'],
                'url' => $detailUrl . '?' . http_build_query($detailQuery),
            ];
        }

        $this->_helper->json($suggestions);
    }

    /**
     * Query string of a reviewer's detail page, shared by the list's links and the search suggestions
     * so both always open the same page. The e-mail is the identity when known (rows are grouped by
     * it), UID + TMP_USER otherwise. Query string rather than path segments: Apache refuses an
     * encoded slash in a path.
     *
     * @param array<string, mixed> $row aggregate row of StatsQuery
     * @return array<string, int|string>|null null for a deleted or disabled account, which has no detail page
     */
    public static function detailQuery(array $row, int $period, bool $onlyMyResponsibility): ?array
    {
        $isTmpUser = (int)$row['TMP_USER'] === 1;
        if ((int)$row['no_identity'] === 1 && !$isTmpUser) {
            return null;
        }

        $query = ['period' => $period];
        if ($onlyMyResponsibility) {
            $query['only_my_responsibility'] = 1;
        }

        return $query + (empty($row['EMAIL'])
            ? ['uid' => (int)$row['UID'], 'tmp_user' => (int)$isTmpUser]
            : ['email' => (string)$row['EMAIL']]);
    }

    /**
     * Drill-down behind one aggregate row of indexAction(): every individual invitation/
     * assignment for a single reviewer, so an editor can see exactly which papers made up
     * the numbers (e.g. why "pending invitations" shows 11).
     */
    public function detailAction(): void
    {
        header('Cache-Control: no-store');

        $rvid = (int)RVID;
        $email = $this->stringParam('email');
        $uid = PositiveId::from($this->getRequest()->getParam('uid'));

        if ($email === null && $uid === null) {
            $this->_helper->redirector->gotoUrl('/reviewersstats');
            return;
        }

        $period = $this->requestedPeriod(self::MAX_PERIOD_MONTHS);
        $isRoleRestricted = $this->isRestrictedView($rvid);
        $onlyMyResponsibility = $this->onlyMyResponsibility($isRoleRestricted);

        $queryService = new StatsQuery();
        $rows = $queryService->getReviewerInvitationDetails(
            $rvid,
            $email,
            $uid ?? 0,
            $this->stringParam('tmp_user') === '1' ? 1 : 0,
            $isRoleRestricted || $onlyMyResponsibility,
            (int)Episciences_Auth::getUid(),
            $period,
            $this->coiFilter($rvid),
            PaperConflictChecker::switchedFromUid()
        );

        if ($rows === []) {
            // Unknown reviewer, reviewer of another journal or out of the viewer's scope: same answer
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'reviewer_not_visible');
            $this->getResponse()->setHttpResponseCode(404);
        }

        $docIds = array_values(array_unique(array_map(static fn(array $row): int => (int)$row['docid'], $rows)));
        $papers = Episciences_PapersManager::getByDocIds($docIds);

        $reviewerProfile = self::loadReviewerProfile($rows);

        $this->view->rows = InvitationHistory::group($rows, $papers);
        $this->view->papers = $papers;
        $this->view->reviewerName = $rows === []
            ? $this->view->translate('Impossible de trouver le relecteur')
            : self::reviewerDisplayName($reviewerProfile, $rvid, $this->view->translate('Compte supprimé'));
        $this->view->period = $period;
        $this->view->onlyMyResponsibility = $onlyMyResponsibility;
        $this->view->reviewerProfile = $reviewerProfile;
    }

    /**
     * Page title and breadcrumb of the detail page, never read from the URL: a forged link would
     * otherwise put any name above another reviewer's reviews and profile card.
     *
     * @param array<string, mixed>|null $reviewerProfile loadReviewerProfile() result, null without a loadable account
     */
    private static function reviewerDisplayName(?array $reviewerProfile, int $rvid, string $deletedLabel): string
    {
        $name = $reviewerProfile === null ? '' : ProfileCard::fromArray($reviewerProfile, $rvid)->name;

        return $name !== '' ? $name : $deletedLabel;
    }

    /**
     * Identity shown on the detail page's profile card. Rows are grouped by e-mail, so the same
     * person may appear both as an account-less invitee (TMP_USER = 1) and, after registering,
     * as a real account: the registered account wins since it carries the full profile.
     *
     * Only ever resolved from the rows the viewer is allowed to see (restriction, period,
     * conflicts of interest): never from the URL's uid/email, which would otherwise turn this
     * page into a lookup of any account's private details.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>|null Episciences_User::toArray() or Episciences_User_Tmp::toArray()
     */
    private static function loadReviewerProfile(array $rows): ?array
    {
        $registeredUid = 0;
        $tmpUserId = 0;
        foreach ($rows as $row) {
            if ((int)$row['tmp_user'] === 0) {
                $registeredUid = (int)$row['uid'];
                break;
            }
            $tmpUserId = $tmpUserId ?: (int)$row['uid'];
        }

        if ($registeredUid > 0) {
            $user = new Episciences_User();
            if ($user->find($registeredUid) !== []) {
                // CAS data: e-mail, names, registration date — same as UserDefaultController::viewAction()
                (new Ccsd_User_Models_UserMapper())->find($registeredUid, $user);
                return $user->toArray() + ['editorSections' => null];
            }
        }

        if ($tmpUserId > 0) {
            $tmpUser = new Episciences_User_Tmp();
            if ($tmpUser->find($tmpUserId) !== []) {
                $tmpUser->generateScreen_name();
                return $tmpUser->toArray();
            }
        }

        return null;
    }

    /**
     * Builds a compact page list for the pagination widget: first page, last page,
     * a small window around the current page, and `null` markers for the gaps
     * (rendered as an ellipsis) — avoids listing every page when there are many.
     *
     * @return list<int|null>
     */
    private static function buildPageRange(int $current, int $totalPages, int $delta = 2): array
    {
        if ($totalPages <= 1) {
            return $totalPages === 1 ? [1] : [];
        }

        $windowStart = max(2, $current - $delta);
        $windowEnd = min($totalPages - 1, $current + $delta);

        // Collapsing a single skipped page into an ellipsis saves nothing: extend the
        // window to include it instead of showing "…" in place of one page number.
        if ($windowStart === 3) {
            $windowStart = 2;
        }
        if ($windowEnd === $totalPages - 2) {
            $windowEnd = $totalPages - 1;
        }

        $range = [1];
        if ($windowStart > 2) {
            $range[] = null;
        }
        for ($page = $windowStart; $page <= $windowEnd; $page++) {
            $range[] = $page;
        }
        if ($windowEnd < $totalPages - 1) {
            $range[] = null;
        }
        $range[] = $totalPages;

        return $range;
    }

    /**
     * Text parameter of the request, null when it is empty or not a text (array)
     */
    private function stringParam(string $name): ?string
    {
        $value = $this->getRequest()->getParam($name);
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }

    private function requestedPeriod(int $default): int
    {
        return min(self::MAX_PERIOD_MONTHS, PositiveId::from($this->getRequest()->getParam('period')) ?? $default);
    }

    /**
     * Whether someone who sees every reviewer chose to only see those of their own papers.
     */
    private function onlyMyResponsibility(bool $isRoleRestricted): bool
    {
        return !$isRoleRestricted && (bool)$this->getRequest()->getParam('only_my_responsibility', false);
    }

    /**
     * Conflict-of-interest rule of the current viewer, see StatsCoiFilter.
     */
    private function coiFilter(int $rvid): StatsCoiFilter
    {
        return StatsCoiFilter::resolve(
            (bool)self::journal($rvid)?->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED),
            Episciences_Auth::isRoot(),
            Episciences_Auth::isAllowedToDeclareConflict()
        );
    }

    /**
     * Administrators, chief editors and secretaries always get the global view.
     * The editors, guest editors or not, get it too unless the journal encapsulates them;
     * those who are only guest editors are always restricted.
     */
    private function isRestrictedView(int $rvid): bool
    {
        return !EditorialScope::managesEveryPaper(self::journal($rvid));
    }

    private static function journal(int $rvid): ?Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find($rvid);

        return $journal instanceof Episciences_Review ? $journal : null;
    }
}
