<?php

declare(strict_types=1);

use Episciences\Reviewer\InvitationHistory;
use Episciences\Reviewer\StatsCoiFilter;
use Episciences\Reviewer\StatsQuery;
use Episciences\User\ProfileCard;

class ReviewersstatsController extends Zend_Controller_Action
{
    private const LIMIT = 50;
    private const SUGGEST_MIN_LENGTH = 2;

    public function indexAction(): void
    {
        // The filter form's checkboxes are stateless (always driven by the server-rendered
        // `checked` attribute); some browsers otherwise restore a checkbox to whatever the
        // user last set it to from their own page cache, silently overriding an unchecking
        // that was just submitted. Disabling caching of this page prevents that.
        header('Cache-Control: no-store');

        $rvid = (int)RVID;
        $currentUserId = (int)Episciences_Auth::getUid();

        // Role-based restriction (guest editor, encapsulated editor) always applies.
        // Anyone else can additionally opt in via the "only my papers" checkbox to
        // manually narrow the global view down to the same scope.
        $isRoleRestricted = $this->isRestrictedView($rvid);

        $request = $this->getRequest();
        $page = max(1, (int)$request->getParam('page', 1));
        $period = min(24, max(1, (int)$request->getParam('period', 12)));
        $search = $request->getParam('search');
        $search = is_string($search) && $search !== '' ? $search : null;

        $onlyPendingInv = (bool)$request->getParam('only_pending_inv', false);
        $onlyPendingRev = (bool)$request->getParam('only_pending_rev', false);
        $onlyOverdue = (bool)$request->getParam('only_overdue', false);
        $onlyMyResponsibility = !$isRoleRestricted && $request->getParam('only_my_responsibility', false);
        $isRestricted = $isRoleRestricted || $onlyMyResponsibility;

        $sort = (string)$request->getParam('sort', 'name');
        if (!array_key_exists($sort, StatsQuery::SORTABLE_COLUMNS)) {
            $sort = 'name';
        }
        $direction = strtolower((string)$request->getParam('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $offset = ($page - 1) * self::LIMIT;

        $queryService = new StatsQuery();
        $results = $queryService->getReviewersGlobalStats(
            $rvid,
            $isRestricted,
            $currentUserId,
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
            $this->coiFilter($rvid)
        );

        $emails = [];
        $itemIds = [];
        foreach ($results['data'] as $row) {
            if (!empty($row['EMAIL'])) {
                $emails[] = (string)$row['EMAIL'];
            }
            if (!empty($row['item_ids'])) {
                foreach (explode(',', (string)$row['item_ids']) as $itemId) {
                    $itemIds[] = (int)$itemId;
                }
            }
        }
        $remindersCount = $queryService->getReminderCounts($rvid, $itemIds, $period, $emails);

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

        $request = $this->getRequest();
        $query = trim((string)$request->getParam('q', ''));
        if (mb_strlen($query) < self::SUGGEST_MIN_LENGTH) {
            $this->_helper->json([]);
            return;
        }

        $rvid = (int)RVID;
        $isRoleRestricted = $this->isRestrictedView($rvid);
        $period = min(24, max(1, (int)$request->getParam('period', 12)));
        $onlyMyResponsibility = !$isRoleRestricted && $request->getParam('only_my_responsibility', false);

        $rows = (new StatsQuery())->getReviewerSuggestions(
            $rvid,
            $isRoleRestricted || $onlyMyResponsibility,
            (int)Episciences_Auth::getUid(),
            $period,
            $query,
            10,
            $this->coiFilter($rvid)
        );

        $deletedLabel = $this->view->translate('Compte supprimé');
        $suggestions = [];
        foreach ($rows as $row) {
            $params = self::detailUrlParams($row, $period, (bool)$onlyMyResponsibility, $deletedLabel);
            $suggestions[] = [
                'name' => $params['name'],
                'email' => $row['EMAIL'] !== null ? (string)$row['EMAIL'] : '',
                'overdue' => (int)$row['reviews_overdue'],
                'url' => $this->view->url($params, null, true),
            ];
        }

        $this->_helper->json($suggestions);
    }

    /**
     * Route params of a reviewer's detail page, shared by the list's links and the search
     * suggestions so both always open the same page. The e-mail is the identity when known
     * (rows are grouped by it), UID + TMP_USER otherwise.
     *
     * @param array<string, mixed> $row aggregate row of StatsQuery
     * @return array<string, int|string>
     */
    public static function detailUrlParams(array $row, int $period, bool $onlyMyResponsibility, string $deletedLabel): array
    {
        $params = [
            'controller' => 'reviewersstats',
            'action' => 'detail',
            'period' => $period,
            'name' => $row['SCREEN_NAME'] !== null && $row['SCREEN_NAME'] !== '' ? (string)$row['SCREEN_NAME'] : $deletedLabel,
        ];
        if ($onlyMyResponsibility) {
            $params['only_my_responsibility'] = 1;
        }
        if (!empty($row['EMAIL'])) {
            $params['email'] = (string)$row['EMAIL'];
        } else {
            $params['uid'] = (int)$row['UID'];
            $params['tmp_user'] = (int)$row['TMP_USER'];
        }

        return $params;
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
        $currentUserId = (int)Episciences_Auth::getUid();
        $isRoleRestricted = $this->isRestrictedView($rvid);

        $request = $this->getRequest();
        $email = $request->getParam('email');
        $email = is_string($email) && $email !== '' ? $email : null;
        $uid = (int)$request->getParam('uid', 0);
        $tmpUser = (int)$request->getParam('tmp_user', 0);
        $period = min(24, max(1, (int)$request->getParam('period', 24)));
        $onlyMyResponsibility = !$isRoleRestricted && $request->getParam('only_my_responsibility', false);
        $isRestricted = $isRoleRestricted || $onlyMyResponsibility;

        if ($email === null && $uid === 0) {
            $this->_helper->redirector->gotoUrl('/reviewersstats');
            return;
        }

        $queryService = new StatsQuery();
        $rows = $queryService->getReviewerInvitationDetails(
            $rvid,
            $email,
            $uid,
            $tmpUser,
            $isRestricted,
            $currentUserId,
            $period,
            $this->coiFilter($rvid)
        );

        $docIds = array_values(array_unique(array_map(static fn(array $row): int => (int)$row['docid'], $rows)));
        $papers = Episciences_PapersManager::getByDocIds($docIds);

        $reviewerProfile = self::loadReviewerProfile($rows);

        $this->view->rows = InvitationHistory::group($rows, $papers);
        $this->view->papers = $papers;
        $this->view->reviewerName = self::reviewerDisplayName($reviewerProfile, $rows, $email, $rvid, $this->view->translate('Compte supprimé'));
        $this->view->period = $period;
        $this->view->onlyMyResponsibility = $onlyMyResponsibility;
        $this->view->reviewerProfile = $reviewerProfile;
    }

    /**
     * Page title and breadcrumb of the detail page. The list's links still carry a `name`
     * parameter, but it is never trusted: a forged link would otherwise put any name above
     * another reviewer's reviews and profile card.
     *
     * @param array<string, mixed>|null $reviewerProfile loadReviewerProfile() result
     * @param array<int, array<string, mixed>> $rows
     */
    private static function reviewerDisplayName(?array $reviewerProfile, array $rows, ?string $email, int $rvid, string $deletedLabel): string
    {
        if ($reviewerProfile !== null) {
            $name = ProfileCard::fromArray($reviewerProfile, $rvid)->name;
            if ($name !== '') {
                return $name;
            }
        }

        // Rows without a loadable account: a deleted one (the list shows the same label)
        if ($rows !== []) {
            return $deletedLabel;
        }

        // Nothing visible: only echo back what was searched for, the page shows no data
        return $email ?? '';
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
     * Conflict-of-interest rule of the current viewer, see StatsCoiFilter.
     */
    private function coiFilter(int $rvid): StatsCoiFilter
    {
        $review = Episciences_ReviewsManager::find($rvid);
        $isCoiEnabled = $review instanceof Episciences_Review
            && (bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);

        return StatsCoiFilter::resolve(
            $isCoiEnabled,
            Episciences_Auth::isRoot(),
            Episciences_Auth::isAllowedToDeclareConflict()
        );
    }

    /**
     * Administrators, chief editors and secretaries always get the global view.
     * Guest editors are always restricted; standard editors are restricted only
     * when the journal has "encapsulateEditors" enabled.
     */
    private function isRestrictedView(int $rvid): bool
    {
        if (Episciences_Auth::isAdministrator() || Episciences_Auth::isChiefEditor() || Episciences_Auth::isSecretary()) {
            return false;
        }

        if (Episciences_Auth::isGuestEditor(RVID, true)) {
            return true;
        }

        if (Episciences_Auth::isEditor(RVID, true)) {
            $review = Episciences_ReviewsManager::find($rvid);
            return $review instanceof Episciences_Review && $review->getSetting('encapsulateEditors');
        }

        return true;
    }
}
