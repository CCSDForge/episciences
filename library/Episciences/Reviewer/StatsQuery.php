<?php

declare(strict_types=1);

namespace Episciences\Reviewer;

use Episciences_Acl;
use Episciences_Paper_Conflict;
use Episciences_User_Assignment;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Builds the reviewer statistics dashboards (editors' global view and a
 * reviewer's own personal view).
 */
class StatsQuery
{
    /**
     * Date deciding whether an assignment is in the requested period. An unassignment (no invitation at
     * all) following a completed review is as old as that review: it must not bring it back.
     */
    private const string PERIOD_DATE_SQL = 'COALESCE(ui.FIRST_SENDING_DATE,'
        . ' CASE WHEN ua.INVITATION_ID IS NULL AND rr.REVIEW_ASSIGNED_AT < ua.WHEN THEN rr.REVIEW_ASSIGNED_AT END, ua.WHEN)';

    private const string JOURNAL_REVIEWERS_SQL = 'ua.RVID = :rvid AND ua.ROLEID = :role_reviewer';

    public const ACTION_REMINDER_SENT = 'reminder_sent';

    /**
     * Public sort keys (used in URLs) mapped to the SELECT alias they order by.
     * Kept as an explicit allow-list so a sort key never gets interpolated into
     * SQL directly — only these known-safe aliases can end up in ORDER BY.
     */
    public const SORTABLE_COLUMNS = [
        'name' => 'SCREEN_NAME',
        'invitations_pending' => 'invitations_pending',
        'reviews_pending' => 'reviews_pending',
        'reviews_completed' => 'reviews_completed',
        'reviews_overdue' => 'reviews_overdue',
        'max_overdue_days' => 'max_overdue_days',
        'last_invitation_date' => 'last_invitation_date',
        'last_review_completed_date' => 'last_review_completed_date',
        'response_rate' => 'response_rate',
        'acceptance_rate' => 'acceptance_rate',
        'avg_review_delay_seconds' => 'avg_review_delay_seconds',
    ];

    /** Sort key of the reminders, counted from the activity log and not by the core query */
    public const string SORT_REMINDERS = 'reminders';

    private const DEFAULT_SORT = 'name';

    /**
     * Paper statuses for which `Episciences_Paper::canBeReviewed()` returns false — mirrors
     * that method exactly (same constant arrays, same combination), so an "invitation still
     * pending" count doesn't include invitations whose paper has since moved past active
     * review (published, refused, a new version requested, copy-editing started, ...).
     * `Episciences_Reviewer_Reviewing::loadStatus()` calls this state "obsolete"; without this
     * filter USER_INVITATION.STATUS stays 'pending' forever for those, wildly inflating the
     * "pending" count.
     *
     * @return list<int>
     */
    private static function nonReviewablePaperStatuses(): array
    {
        return array_values(array_unique(array_merge(
            \Episciences_Paper::$_noEditableStatus,
            [\Episciences_Paper::STATUS_ACCEPTED],
            \Episciences_Paper::STATUS_WITH_EXPECTED_REVISION,
            [
                \Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
                \Episciences_Paper::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
                \Episciences_Paper::STATUS_CE_AUTHOR_SOURCES_DEPOSED,
                \Episciences_Paper::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED,
                \Episciences_Paper::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
                \Episciences_Paper::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
                \Episciences_Paper::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING,
                \Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
            ],
            [
                \Episciences_Paper::STATUS_CE_READY_TO_PUBLISH,
                \Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION,
            ]
        )));
    }

    private Zend_Db_Adapter_Abstract $db;

    public function __construct(?Zend_Db_Adapter_Abstract $db = null)
    {
        $adapter = $db ?? Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($adapter === null) {
            throw new \RuntimeException('No default database adapter is available.');
        }
        $this->db = $adapter;
    }

    /**
     * Calculates reviewer invitation/review statistics for a given journal.
     *
     * The GDPR rolling-history cap only applies to the editors' global view:
     * pass $isPersonal = true and no period to get a reviewer's own, uncapped history.
     *
     * @param int $rvid Current journal ID (RVID)
     * @param bool $isRestricted Applies editor partitioning/encapsulation (ignored when $isPersonal is true)
     * @param int $currentUserId ID of the logged-in user (for partitioning/personal filter)
     * @param int|null $periodMonths Rolling history limit in months (max 24); null means no limit when $isPersonal is true, 24 otherwise
     * @param string|null $search Optional. Text search on name, firstname, or email
     * @param bool $onlyPendingInvitations Filter only reviewers with pending invitations
     * @param bool $onlyPendingReviews Filter only reviewers with pending reviews
     * @param bool $onlyOverdue Filter only reviewers with overdue reviews (deadline passed)
     * @param bool $isPersonal Filter strictly for the reviewer's own personal stats (no restriction)
     * @param int $limit Results per page limit
     * @param int $offset Pagination offset
     * @param string $sort Sort key, see isSortable() (falls back to 'name' otherwise)
     * @param string $direction 'asc' or 'desc' (falls back to 'asc' otherwise)
     * @param StatsCoiFilter $coiFilter Conflict-of-interest rule of the viewer (ignored when $isPersonal is true)
     * @param int|null $switchedFromUid Original user of a switched session, see PaperConflictChecker::switchedFromUid()
     * @return array{total: int, data: array<int, array<string, mixed>>, reminders: array<string, int>|null} reminders:
     *         see countReminders(), null unless the sort had to count them
     */
    public function getReviewersGlobalStats(
        int $rvid,
        bool $isRestricted,
        int $currentUserId,
        ?int $periodMonths = 24,
        ?string $search = null,
        bool $onlyPendingInvitations = false,
        bool $onlyPendingReviews = false,
        bool $onlyOverdue = false,
        bool $isPersonal = false,
        int $limit = 50,
        int $offset = 0,
        string $sort = self::DEFAULT_SORT,
        string $direction = 'asc',
        StatsCoiFilter $coiFilter = StatsCoiFilter::None,
        ?int $switchedFromUid = null
    ): array {
        // GDPR: the rolling-history cap only binds the editors' view of someone else's data. Reviewers
        // see their whole history (null), or the period the editors see.
        $periodMonths = $isPersonal && $periodMonths === null ? null : min(24, max(1, $periodMonths ?? 24));

        [$coreSql, $params] = $this->buildCoreQuery(
            $rvid,
            $isRestricted,
            $currentUserId,
            $periodMonths,
            $search,
            $isPersonal,
            $coiFilter,
            $switchedFromUid
        );

        $havingClauses = [];
        if ($onlyPendingInvitations) {
            $havingClauses[] = 'invitations_pending > 0';
        }
        if ($onlyPendingReviews) {
            $havingClauses[] = 'reviews_pending > 0';
        }
        if ($onlyOverdue) {
            $havingClauses[] = 'reviews_overdue > 0';
        }

        $coreSql .= ' GROUP BY identity_key';
        if (!empty($havingClauses)) {
            $coreSql .= ' HAVING ' . implode(' AND ', $havingClauses);
        }

        if ($sort === self::SORT_REMINDERS) {
            return $this->pageSortedByReminders($coreSql, $params, $rvid, $periodMonths, $direction, $limit, $offset);
        }

        // Wrapping the exact same core query (WHERE + GROUP BY + HAVING) guarantees
        // the total always matches the filtered/paginated result set below.
        $countSql = 'SELECT COUNT(*) FROM (' . $coreSql . ') AS sub';
        $total = (int)$this->db->fetchOne($countSql, $params);

        $sortColumn = self::SORTABLE_COLUMNS[$sort] ?? self::SORTABLE_COLUMNS[self::DEFAULT_SORT];
        $sortDirection = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';

        // Reviewers whose account was since deleted have no name to sort on: MySQL sorts
        // NULL first in ASC order, which would otherwise flood page 1 with nameless rows.
        // SCREEN_NAME (what is actually displayed) is appended as a stable tiebreaker,
        // unless it's already the sort key.
        $orderBy = "no_identity ASC, $sortColumn $sortDirection";
        if ($sortColumn !== 'SCREEN_NAME') {
            $orderBy .= ', SCREEN_NAME ASC';
        }

        $dataSql = $coreSql . " ORDER BY $orderBy LIMIT " . max(0, $limit) . ' OFFSET ' . max(0, $offset);

        /** @var array<int, array<string, mixed>> $data */
        $data = $this->db->fetchAll($dataSql, $params);

        return [
            'total' => $total,
            'data' => $data,
            'reminders' => null,
        ];
    }

    public static function isSortable(string $sort): bool
    {
        return $sort === self::SORT_REMINDERS || array_key_exists($sort, self::SORTABLE_COLUMNS);
    }

    /**
     * Page of the list sorted by reminders: their recipient is only known once the activity log is decoded, so every
     * reviewer is loaded and counted before the page is cut. Slower than the other sorts, hence only on demand.
     *
     * @param array<string, int|string> $params
     * @return array{total: int, data: array<int, array<string, mixed>>, reminders: array<string, int>}
     */
    private function pageSortedByReminders(
        string $coreSql,
        array $params,
        int $rvid,
        ?int $periodMonths,
        string $direction,
        int $limit,
        int $offset
    ): array {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->fetchAll($coreSql . ' ORDER BY no_identity ASC, SCREEN_NAME ASC', $params);
        $reminders = $this->countReminders($rvid, $rows, $periodMonths);
        $factor = strtolower($direction) === 'desc' ? -1 : 1;
        $countOf = static fn(array $row): int => $reminders[strtolower(trim((string)$row['EMAIL']))] ?? 0;

        // usort() is stable: equal counts stay sorted by name
        usort($rows, static fn(array $a, array $b): int => ((int)$a['no_identity'] <=> (int)$b['no_identity'])
            ?: $factor * ($countOf($a) <=> $countOf($b)));

        return [
            'total' => count($rows),
            'data' => array_slice($rows, max(0, $offset), max(0, $limit)),
            'reminders' => $reminders,
        ];
    }

    /**
     * Reminders sent to the reviewers of the given rows of getReviewersGlobalStats(), on the papers of their row.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, int> Map of lowercased email => total reminders count
     */
    public function countReminders(int $rvid, array $rows, ?int $periodMonths): array
    {
        $docIdsByEmail = [];
        foreach ($rows as $row) {
            if (!empty($row['EMAIL'])) {
                $docIdsByEmail[(string)$row['EMAIL']] = array_map('intval', array_filter(explode(',', (string)($row['item_ids'] ?? ''))));
            }
        }

        return $this->getReminderCounts($rvid, $docIdsByEmail, $periodMonths);
    }

    /**
     * Reviewer search suggestions (autocomplete of the list's search field): the same core
     * query as getReviewersGlobalStats() — identity grouping, period cap and, above all, the
     * editors' restriction — so a suggestion can never reveal a reviewer missing from the list.
     * No count query: only the first rows are needed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getReviewerSuggestions(
        int $rvid,
        bool $isRestricted,
        int $currentUserId,
        int $periodMonths,
        string $search,
        int $limit = 10,
        StatsCoiFilter $coiFilter = StatsCoiFilter::None,
        ?int $switchedFromUid = null
    ): array {
        [$coreSql, $params] = $this->buildCoreQuery(
            $rvid,
            $isRestricted,
            $currentUserId,
            min(24, max(1, $periodMonths)),
            $search,
            false,
            $coiFilter,
            $switchedFromUid
        );

        $sql = $coreSql . ' GROUP BY identity_key ORDER BY no_identity ASC, SCREEN_NAME ASC LIMIT ' . max(1, min(20, $limit));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->fetchAll($sql, $params);

        return $rows;
    }

    /**
     * `Episciences_User_Invitation::save()` always INSERTs a new row (never updates one in
     * place): answering or cancelling an invitation inserts a new row under the same AID and
     * leaves the original one behind, still 'pending'. Most assignments therefore have more
     * than one USER_INVITATION row sharing the same AID. A plain `JOIN ... ON ua.ID = ui.AID`
     * fans a single assignment out into one row per state instead of one row per assignment,
     * double-counting a "pending" invitation that was really answered since.
     *
     * Mirrors `Episciences_PapersManager::getLatestInvitationByDocIdQuery()`: keep only the
     * invitation with the latest SENDING_DATE per AID.
     *
     * That latest row carries the *current state* (STATUS), but not the date the invitation
     * was actually sent: accepting/declining/cancelling inserts a new row whose SENDING_DATE
     * is the time of that transition. Every AID has exactly one 'pending' row (the
     * invitation really sent) and every accepted/declined/cancelled row is dated after it. FIRST_SENDING_DATE (earliest row of the AID) is
     * therefore the real sending date, and is what every "sent on"/period computation uses.
     *
     * `USER_INVITATION` had no index on AID (see src/mysql/2026-07-12-add-user-invitation-aid-index.sql).
     * A self-join-based dedup (`JOIN (SELECT AID, MAX(...) ... GROUP BY AID) ON ui1.AID =
     * ui2.AID`) is eligible for MySQL's derived-table merge optimization, which flattens it
     * back into the outer query — turning the join into a full table scan repeated *once per
     * outer assignment row* instead of once total: several minutes on a large journal, and a
     * gateway timeout on `/reviewersstats`. A window function is not eligible for
     * derived-table merge, so MySQL is forced to materialize this subquery exactly once.
     */
    private static function latestInvitationPerAssignmentSql(): string
    {
        return '(
            SELECT ui1.*
            FROM (
                SELECT
                    ui2.*,
                    MIN(SENDING_DATE) OVER (PARTITION BY AID) AS FIRST_SENDING_DATE,
                    ROW_NUMBER() OVER (PARTITION BY AID ORDER BY SENDING_DATE DESC, ID DESC) AS rn
                FROM `' . T_USER_INVITATIONS . '` ui2
            ) ui1
            WHERE ui1.rn = 1
        )';
    }

    /**
     * The reviewer's answer to one assignment, keyed by AID. USER_INVITATION_ANSWER points to
     * the invitation row that was answered — the original 'pending' one, *not* the later
     * accepted/declined row that latestInvitationPerAssignmentSql() keeps: joining answers on
     * the latest invitation's ID lost almost all of them (response and acceptance rates at
     * 0 %, average review time empty, sorting on them a no-op).
     * A handful of AIDs have several answers: the most recent one wins. Window function for
     * the same reason as latestInvitationPerAssignmentSql(): not merged into the outer query.
     */
    private static function latestAnswerPerAssignmentSql(): string
    {
        return '(
            SELECT uia1.ID, uia1.AID, uia1.ANSWER, uia1.ANSWER_DATE
            FROM (
                SELECT
                    uia2.ID,
                    ui3.AID,
                    uia2.ANSWER,
                    uia2.ANSWER_DATE,
                    ROW_NUMBER() OVER (PARTITION BY ui3.AID ORDER BY uia2.ANSWER_DATE DESC, uia2.ID DESC) AS rn
                FROM `' . T_USER_INVITATION_ANSWER . '` uia2
                JOIN `' . T_USER_INVITATIONS . '` ui3 ON ui3.ID = uia2.ID
            ) uia1
            WHERE uia1.rn = 1
        )';
    }

    /**
     * The report of each assignment, keyed by AID. REVIEWER_REPORT only knows (UID, DOCID), while a
     * reviewer can have several assignments for one document: the report is given to a single one, the
     * latest at or before its completion, or the latest of all while it is not completed. Resolved on
     * all the assignments, before any period or visibility rule: otherwise a later row (typically the
     * unassignment made when a new version is requested) would inherit the report of a hidden one.
     *
     * REVIEW_ASSIGNED_AT is set on every assignment of a document whose report is completed: the date
     * of the assignment holding it (see PERIOD_DATE_SQL). Binds :rvid.
     */
    private static function reportPerAssignmentSql(): string
    {
        return '(
            SELECT
                ranked.AID,
                CASE WHEN ranked.rn = 1 THEN ranked.ID END AS ID,
                CASE WHEN ranked.rn = 1 THEN ranked.STATUS END AS STATUS,
                CASE WHEN ranked.rn = 1 THEN ranked.UPDATE_DATE END AS UPDATE_DATE,
                CASE WHEN ranked.STATUS = 2 THEN ranked.OWNER_DATE END AS REVIEW_ASSIGNED_AT
            FROM (
                SELECT
                    ra.ID AS AID,
                    r.ID,
                    r.STATUS,
                    r.UPDATE_DATE,
                    ROW_NUMBER() OVER attempts AS rn,
                    FIRST_VALUE(ra.WHEN) OVER attempts AS OWNER_DATE
                FROM `' . T_REVIEWER_REPORTS . '` r
                JOIN `' . T_ASSIGNMENTS . '` ra ON ra.UID = r.UID AND ra.ITEMID = r.DOCID
                WHERE ra.TMP_USER = 0
                  AND ra.ITEM = \'paper\'
                  AND ra.RVID = :rvid
                  AND ra.ROLEID = \'' . Episciences_Acl::ROLE_REVIEWER . '\'
                WINDOW attempts AS (
                    PARTITION BY r.ID
                    ORDER BY (r.STATUS = 2 AND ra.WHEN <= r.UPDATE_DATE) DESC, ra.WHEN DESC, ra.ID DESC
                )
            ) ranked
        )';
    }

    /**
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildCoreQuery(
        int $rvid,
        bool $isRestricted,
        int $currentUserId,
        ?int $periodMonths,
        ?string $search,
        bool $isPersonal,
        StatsCoiFilter $coiFilter,
        ?int $switchedFromUid
    ): array {
        // Use of backticks is mandatory (MySQL 8.4 compatibility, `USER` is a reserved keyword).
        // Identity columns are wrapped in MAX() because they are functionally single-valued
        // per identity_key group: required by ONLY_FULL_GROUP_BY (MySQL 8 default sql_mode).
        //
        // Grouping key: email is the real-world identity, so group by it whenever one is
        // known — this merges reviewers across BOTH cases:
        // (a) the same external/unregistered reviewer (TMP_USER = 1) invited to several
        //     papers gets a brand new USER_TMP row every time, so UID alone fragments them
        //     into several rows even though it's the same person and same email;
        // (b) a reviewer first invited while unregistered (TMP_USER = 1, USER_TMP row) who
        //     later registered a real account (TMP_USER = 0, USER row): same email, two
        //     different UIDs, one per path.
        // UID is only used as a last-resort key when no email is on record at all.
        $isReviewableExpr = 'p.STATUS IS NOT NULL AND p.STATUS NOT IN (' . implode(',', self::nonReviewablePaperStatuses()) . ')';

        $sql = '
            SELECT
                CASE
                    WHEN COALESCE(u.EMAIL, ut.EMAIL) IS NOT NULL AND COALESCE(u.EMAIL, ut.EMAIL) != \'\'
                        THEN CONCAT(\'e:\', LOWER(COALESCE(u.EMAIL, ut.EMAIL)))
                    WHEN ua.TMP_USER = 0 THEN CONCAT(\'u:\', ua.UID)
                    ELSE CONCAT(\'t:\', ua.UID)
                END AS identity_key,
                MAX(ua.ID) AS assignment_id,
                MIN(ua.UID) AS UID,
                MAX(ua.TMP_USER) AS TMP_USER,
                MAX(TRIM(COALESCE(u.LASTNAME, ut.LASTNAME))) AS LASTNAME,
                MAX(TRIM(COALESCE(u.FIRSTNAME, ut.FIRSTNAME))) AS FIRSTNAME,
                MAX(TRIM(COALESCE(NULLIF(u.SCREEN_NAME, \'\'), NULLIF(TRIM(CONCAT(u.FIRSTNAME, \' \', u.LASTNAME)), \'\'), TRIM(CONCAT(ut.FIRSTNAME, \' \', ut.LASTNAME))))) AS SCREEN_NAME,
                MAX(COALESCE(u.EMAIL, ut.EMAIL)) AS EMAIL,
                MAX(CASE WHEN u.UID IS NOT NULL OR ut.ID IS NOT NULL THEN 0 ELSE 1 END) AS no_identity,
                COUNT(DISTINCT ui.ID) AS total_invitations,
                COUNT(DISTINCT uia.ID) AS total_responses,
                COUNT(DISTINCT CASE WHEN uia.ANSWER = \'yes\' THEN uia.ID END) AS total_accepted,
                COUNT(DISTINCT CASE WHEN uia.ANSWER = \'no\' THEN uia.ID END) AS total_declined,
                CASE WHEN COUNT(DISTINCT ui.ID) > 0
                    THEN (COUNT(DISTINCT uia.ID) / COUNT(DISTINCT ui.ID)) * 100
                    ELSE 0 END AS response_rate,
                CASE WHEN COUNT(DISTINCT uia.ID) > 0
                    THEN (COUNT(DISTINCT CASE WHEN uia.ANSWER = \'yes\' THEN uia.ID END) / COUNT(DISTINCT uia.ID)) * 100
                    ELSE 0 END AS acceptance_rate,
                AVG(TIMESTAMPDIFF(SECOND, ui.FIRST_SENDING_DATE, uia.ANSWER_DATE)) AS avg_response_delay_seconds,
                AVG(CASE WHEN rr.STATUS = 2 THEN TIMESTAMPDIFF(SECOND, accepted.ANSWER_DATE, rr.UPDATE_DATE) END) AS avg_review_delay_seconds,
                COUNT(DISTINCT CASE WHEN ui.STATUS = \'pending\' AND ' . $isReviewableExpr . ' AND ' . self::notReplacedSql() . ' THEN ui.ID END) AS invitations_pending,
                COUNT(DISTINCT CASE WHEN rr.STATUS IN (0, 1) AND ' . $isReviewableExpr . ' THEN rr.ID END) AS reviews_pending,
                COUNT(DISTINCT CASE WHEN rr.STATUS = 2 THEN rr.ID END) AS reviews_completed,
                COUNT(DISTINCT CASE WHEN rr.STATUS IN (0, 1) AND ' . $isReviewableExpr . ' AND ua.DEADLINE < CURDATE() THEN rr.ID END) AS reviews_overdue,
                MAX(CASE WHEN rr.STATUS IN (0, 1) AND ' . $isReviewableExpr . ' AND ua.DEADLINE < CURDATE() THEN DATEDIFF(CURDATE(), ua.DEADLINE) END) AS max_overdue_days,
                COUNT(DISTINCT CASE WHEN ui.FIRST_SENDING_DATE >= DATE_SUB(NOW(), INTERVAL 3 MONTH) THEN ui.ID END) AS recent_invitations_3m,
                COUNT(DISTINCT CASE WHEN ui.FIRST_SENDING_DATE >= DATE_SUB(NOW(), INTERVAL 6 MONTH) THEN ui.ID END) AS recent_invitations_6m,
                MAX(ui.FIRST_SENDING_DATE) AS last_invitation_date,
                MAX(CASE WHEN rr.STATUS = 2 THEN rr.UPDATE_DATE END) AS last_review_completed_date,
                GROUP_CONCAT(DISTINCT ua.ITEMID) AS item_ids
            ' . self::assignmentsSql() . '
            LEFT JOIN ' . self::latestAnswerPerAssignmentSql() . ' accepted ON accepted.AID = origin.AID AND accepted.ANSWER = \'yes\'
            WHERE ' . self::JOURNAL_REVIEWERS_SQL;

        $params = [
            'rvid' => $rvid,
            'role_reviewer' => Episciences_Acl::ROLE_REVIEWER,
        ];

        $sql .= self::appendPeriod($params, $periodMonths);

        if ($isPersonal) {
            // Strict check on TMP_USER = 0 for personal stats (registered user only).
            $sql .= ' AND ua.UID = :current_user_uid AND ua.TMP_USER = 0';
            $params['current_user_uid'] = $currentUserId;
        } else {
            $sql .= self::appendViewerScope($params, $isRestricted, $currentUserId, $coiFilter, $switchedFromUid);
        }

        if (!empty($search)) {
            $sql .= ' AND (u.LASTNAME LIKE :search OR u.FIRSTNAME LIKE :search OR ut.LASTNAME LIKE :search OR ut.FIRSTNAME LIKE :search OR u.EMAIL LIKE :search OR ut.EMAIL LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        return [$sql, $params];
    }

    /**
     * Assignments (ua) and what the list, the suggestions and the drill-down read about them: account
     * (u) or temporary user (ut), invitation (ui), answer (uia), report (rr), invitation at the origin
     * of the assignment (origin) and paper (p).
     */
    private static function assignmentsSql(): string
    {
        return 'FROM `' . T_ASSIGNMENTS . '` ua
            LEFT JOIN `' . T_USERS . '` u ON ua.TMP_USER = 0 AND ua.UID = u.UID AND u.IS_VALID = 1
            LEFT JOIN `' . T_TMP_USER . '` ut ON ua.TMP_USER = 1 AND ua.UID = ut.ID
            LEFT JOIN ' . self::latestInvitationPerAssignmentSql() . ' ui ON ua.ID = ui.AID
            LEFT JOIN ' . self::latestAnswerPerAssignmentSql() . ' uia ON ua.ID = uia.AID
            LEFT JOIN ' . self::reportPerAssignmentSql() . ' rr ON rr.AID = ua.ID
            LEFT JOIN `' . T_USER_INVITATIONS . '` origin ON origin.ID = ua.INVITATION_ID
            LEFT JOIN `' . T_PAPERS . '` p ON ua.ITEMID = p.DOCID';
    }

    /**
     * Whether no later assignment of the same person to the same document replaces this one: an expired
     * invitation stays 'pending' once the reviewer is invited again. The person may have been invited again
     * with another identity (account created meanwhile): the e-mail tells. A later pending assignment counts
     * only once its invitation is saved, see Episciences_User_AssignmentsManager::hasNewerReviewerAssignment().
     */
    private static function notReplacedSql(): string
    {
        return 'NOT EXISTS (
            SELECT 1 FROM `' . T_ASSIGNMENTS . '` later
            LEFT JOIN `' . T_USERS . '` lu ON later.TMP_USER = 0 AND later.UID = lu.UID AND lu.IS_VALID = 1
            LEFT JOIN `' . T_TMP_USER . '` lut ON later.TMP_USER = 1 AND later.UID = lut.ID
            WHERE later.ITEMID = ua.ITEMID AND later.ITEM = ua.ITEM AND later.RVID = ua.RVID AND later.ROLEID = ua.ROLEID
              AND later.ID > ua.ID
              AND (later.STATUS <> \'' . Episciences_User_Assignment::STATUS_PENDING . '\' OR later.INVITATION_ID IS NOT NULL)
              AND ((later.UID = ua.UID AND later.TMP_USER = ua.TMP_USER)
                OR LOWER(COALESCE(lu.EMAIL, lut.EMAIL)) = LOWER(NULLIF(COALESCE(u.EMAIL, ut.EMAIL), \'\')))
        )';
    }

    /**
     * Strict cap: USER_ASSIGNMENT.STATUS is not a reliable signal for "still open" (many assignments stay
     * 'pending' for years, some with a completed report), so no row is exempted from the period.
     *
     * @param array<string, int|string> $params
     * @param int|null $periodMonths null for the whole history
     */
    private static function appendPeriod(array &$params, ?int $periodMonths): string
    {
        if ($periodMonths === null) {
            return '';
        }
        $params['period_months'] = $periodMonths;

        return ' AND ' . self::PERIOD_DATE_SQL . ' >= DATE_SUB(NOW(), INTERVAL :period_months MONTH)';
    }

    /**
     * What the viewer may see, for the list, the suggestions and the drill-down.
     *
     * @param array<string, int|string> $params
     */
    private static function appendViewerScope(
        array &$params,
        bool $isRestricted,
        int $viewerUid,
        StatsCoiFilter $coiFilter,
        ?int $switchedFromUid
    ): string {
        $sql = '';
        if ($isRestricted) {
            $sql = ' AND ' . self::restrictionClauseSql();
            $params['current_user_uid'] = $viewerUid;
        }

        return $sql . self::appendPaperVisibility($params, $viewerUid, $coiFilter, $switchedFromUid);
    }

    /**
     * Same "does this editor manage this paper" test used by the restricted global view,
     * shared with getReviewerInvitationDetails() so a drill-down can never show more than
     * the aggregate row it was reached from. Binds :current_user_uid and :rvid.
     *
     * USER_ASSIGNMENT is insert-only: an unassignment adds an 'inactive' row and leaves the
     * earlier 'active' one in place, so only the viewer's latest row per paper and role counts
     * (same rule as Episciences_PapersManager::allPapersAssignedToRole()). Having sent the
     * invitation gives no access: once unassigned, the viewer no longer sees the paper either.
     */
    private static function restrictionClauseSql(): string
    {
        // Roles and status are fixed class constants (not user input), safe to inline.
        $managerRoles = "'" . implode("','", [
            Episciences_Acl::ROLE_EDITOR,
            Episciences_Acl::ROLE_GUEST_EDITOR,
            Episciences_Acl::ROLE_CHIEF_EDITOR,
        ]) . "'";

        // ROW_NUMBER() rather than a MAX(WHEN) self-join: a derived table MySQL cannot merge
        // into the outer query and re-evaluate per row.
        return 'ua.ITEMID IN (
            SELECT managed.ITEMID FROM (
                SELECT ITEMID, STATUS, ROW_NUMBER() OVER (PARTITION BY ITEMID, ROLEID ORDER BY `WHEN` DESC, ID DESC) AS rn
                FROM `' . T_ASSIGNMENTS . '`
                WHERE UID = :current_user_uid AND TMP_USER = 0 AND ITEM = \'paper\' AND RVID = :rvid AND ROLEID IN (' . $managerRoles . ')
            ) managed
            WHERE managed.rn = 1 AND managed.STATUS = \'' . Episciences_User_Assignment::STATUS_ACTIVE . '\'
        )';
    }

    /**
     * Papers whose reviewers the viewer must not see, whatever their role: the ones they
     * submitted or co-author, in any version (an author must not learn who reviews them,
     * same rule as the paper lists' reviewer filter) and, when the journal has COI enabled, the papers $coiFilter hides.
     * Shared by the list, the suggestions and the drill-down so they always agree.
     * Requires the `p` (T_PAPERS) join; binds :viewer_uid and, if needed, :coi_answer.
     *
     * @param array<string, int|string> $params
     */
    private static function appendPaperVisibility(array &$params, int $viewerUid, StatsCoiFilter $coiFilter, ?int $switchedFromUid): string
    {
        $params['viewer_uid'] = $viewerUid;
        $sql = ' AND (p.UID IS NULL OR p.UID <> :viewer_uid)';
        // Any co-author row, whatever its status: hiding a paper too many is the safe side.
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM `' . T_ASSIGNMENTS . '` co JOIN `' . T_PAPERS . '` cp ON co.ITEMID = cp.DOCID'
            . ' WHERE cp.PAPERID = p.PAPERID AND co.ITEM = \'paper\' AND co.ROLEID = \'' . Episciences_Acl::ROLE_CO_AUTHOR . '\''
            . ' AND co.UID = :viewer_uid AND co.TMP_USER = 0)';

        if ($coiFilter === StatsCoiFilter::None) {
            return $sql;
        }

        // Someone acting as another user keeps their own conflicts: same rule as PaperConflictChecker
        if ($switchedFromUid !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM `' . T_PAPER_CONFLICTS . '` spc WHERE spc.paper_id = p.PAPERID'
                . ' AND spc.`by` = :switched_from_uid AND spc.answer = :switched_from_answer)';
            $params['switched_from_uid'] = $switchedFromUid;
            $params['switched_from_answer'] = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];
        }

        $conflictSql = 'SELECT 1 FROM `' . T_PAPER_CONFLICTS . '` pc WHERE pc.paper_id = p.PAPERID AND pc.`by` = :viewer_uid AND pc.answer = :coi_answer';

        if ($coiFilter === StatsCoiFilter::ConfirmedNoConflictOnly) {
            $params['coi_answer'] = Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'];
            return $sql . ' AND EXISTS (' . $conflictSql . ')';
        }

        $params['coi_answer'] = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
        return $sql . ' AND NOT EXISTS (' . $conflictSql . ')';
    }

    /**
     * Reviewer of an assignment of the journal, in the terms getReviewerInvitationDetails() looks them up. The
     * links identify a reviewer by one of their assignments: no e-mail in the address, and the same
     * kind of id with or without an account.
     *
     * The assignment itself must be visible to the viewer (same scope as the list): the ids can be guessed, and
     * opening the page of a reviewer from a hidden assignment would tell who reviews the hidden paper.
     *
     * @return array{email: string|null, uid: int, tmp_user: int}|null null without such an assignment, or when it is hidden
     */
    public function findReviewerOfAssignment(
        int $rvid,
        int $assignmentId,
        bool $isRestricted,
        int $currentUserId,
        StatsCoiFilter $coiFilter = StatsCoiFilter::None,
        ?int $switchedFromUid = null
    ): ?array {
        $params = ['assignment_id' => $assignmentId, 'rvid' => $rvid, 'role_reviewer' => Episciences_Acl::ROLE_REVIEWER];
        $scopeSql = self::appendViewerScope($params, $isRestricted, $currentUserId, $coiFilter, $switchedFromUid);
        $row = $this->db->fetchRow(
            'SELECT ua.UID AS uid, ua.TMP_USER AS tmp_user, COALESCE(u.EMAIL, ut.EMAIL) AS reviewer_email
            FROM `' . T_ASSIGNMENTS . '` ua
            LEFT JOIN `' . T_USERS . '` u ON ua.TMP_USER = 0 AND ua.UID = u.UID AND u.IS_VALID = 1
            LEFT JOIN `' . T_TMP_USER . '` ut ON ua.TMP_USER = 1 AND ua.UID = ut.ID
            LEFT JOIN `' . T_PAPERS . '` p ON ua.ITEMID = p.DOCID
            WHERE ua.ID = :assignment_id AND ua.ITEM = \'paper\' AND ' . self::JOURNAL_REVIEWERS_SQL . $scopeSql,
            $params
        );

        if (!is_array($row)) {
            return null;
        }

        $email = (string)$row['reviewer_email'];

        return ['email' => $email !== '' ? $email : null, 'uid' => (int)$row['uid'], 'tmp_user' => (int)$row['tmp_user']];
    }

    /**
     * Lists individual invitations/assignments behind one aggregate row of
     * getReviewersGlobalStats() — the drill-down "which papers made up this number".
     * Matches the same identity resolution (email primarily, UID+TMP_USER as a last-resort
     * fallback for reviewers with no email on record) and applies the same
     * restriction/period/visibility rules, so the detail can never show more than the aggregate implied.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getReviewerInvitationDetails(
        int $rvid,
        ?string $email,
        int $uid,
        int $tmpUser,
        bool $isRestricted,
        int $currentUserId,
        ?int $periodMonths = 24,
        StatsCoiFilter $coiFilter = StatsCoiFilter::None,
        ?int $switchedFromUid = null
    ): array {
        $periodMonths = $periodMonths !== null ? min(24, max(1, $periodMonths)) : null;

        $sql = '
            SELECT
                ua.ID AS assignment_id,
                ua.ITEMID AS docid,
                ua.UID AS uid,
                ua.TMP_USER AS tmp_user,
                ua.STATUS AS assignment_status,
                ua.WHEN AS assignment_date,
                ua.DEADLINE AS deadline,
                ui.STATUS AS invitation_status,
                ui.FIRST_SENDING_DATE AS sending_date,
                uia.ANSWER AS answer,
                uia.ANSWER_DATE AS answer_date,
                rr.STATUS AS review_status,
                rr.UPDATE_DATE AS review_update_date
            ' . self::assignmentsSql() . '
            WHERE ' . self::JOURNAL_REVIEWERS_SQL;

        $params = [
            'rvid' => $rvid,
            'role_reviewer' => Episciences_Acl::ROLE_REVIEWER,
        ];

        if (!empty($email)) {
            $sql .= ' AND LOWER(COALESCE(u.EMAIL, ut.EMAIL)) = :email';
            $params['email'] = strtolower($email);
        } else {
            // Disabled accounts are ignored, like the list and the e-mail lookup above
            $sql .= ' AND ua.UID = :uid AND ua.TMP_USER = :tmp_user AND (ua.TMP_USER = 1 OR u.UID IS NOT NULL)';
            $params['uid'] = $uid;
            $params['tmp_user'] = $tmpUser;
        }

        $sql .= self::appendPeriod($params, $periodMonths);
        $sql .= self::appendViewerScope($params, $isRestricted, $currentUserId, $coiFilter, $switchedFromUid);

        $sql .= ' ORDER BY COALESCE(ui.FIRST_SENDING_DATE, ua.WHEN) DESC';

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->fetchAll($sql, $params);

        return $rows;
    }

    /**
     * Published version of each paper, for the papers having one.
     *
     * @param array<int, int> $paperIds
     * @return array<int, int> PAPERID => DOCID
     */
    public function getPublishedDocIds(int $rvid, array $paperIds): array
    {
        $paperIds = array_unique(array_filter(array_map('intval', $paperIds)));
        if ($paperIds === []) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT PAPERID, MAX(DOCID) AS DOCID FROM `' . T_PAPERS . '` WHERE RVID = :rvid AND STATUS = :status AND PAPERID IN (' . implode(',', $paperIds) . ') GROUP BY PAPERID',
            ['rvid' => $rvid, 'status' => \Episciences_Paper::STATUS_PUBLISHED]
        );

        $published = [];
        foreach ($rows as $row) {
            $published[(int)$row['PAPERID']] = (int)$row['DOCID'];
        }

        return $published;
    }

    /**
     * Counts reminder emails actually sent (Episciences_Paper_Logger::CODE_REMINDER_SENT
     * entries in the paper activity log) for each reviewer, on their own papers only: a
     * page lists several reviewers, and a paper of one can have been another one's.
     * Replaces free-text matching over mail subjects/recipients, which is both unreliable
     * (localized subjects, substring false positives) and duplicates a mechanism that
     * already exists: scripts/reminders.php logs every reminder it sends.
     *
     * @param int $rvid Current journal ID (RVID)
     * @param array<string, array<int, int>> $docIdsByEmail Reviewer email => DOCIDs they are assigned to
     * @param int|null $periodMonths Rolling history limit in months, or null for no limit
     * @return array<string, int> Map of lowercased email => total reminders count
     */
    public function getReminderCounts(int $rvid, array $docIdsByEmail, ?int $periodMonths): array
    {
        $results = [];
        $assigned = [];
        foreach ($docIdsByEmail as $email => $docIds) {
            $email = strtolower(trim((string)$email));
            $results[$email] = 0;
            foreach ($docIds as $docId) {
                $assigned[(int)$docId][$email] = true;
            }
        }

        if ($assigned === []) {
            return $results;
        }

        $sql = '
            SELECT DOCID, DETAIL
            FROM `' . T_LOGS . '`
            WHERE RVID = :rvid
              AND ACTION = :action
              AND DOCID IN (' . implode(',', array_keys($assigned)) . ')
        ';

        $params = [
            'rvid' => $rvid,
            'action' => self::ACTION_REMINDER_SENT,
        ];

        if ($periodMonths !== null) {
            $sql .= ' AND DATE >= DATE_SUB(NOW(), INTERVAL :period_months MONTH)';
            $params['period_months'] = $periodMonths;
        }

        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $detail = json_decode((string)($row['DETAIL'] ?? ''), true);
            if (!is_array($detail)) {
                continue;
            }

            $recipients = $detail['mail']['To'] ?? [];
            if (!is_array($recipients)) {
                $recipients = [$recipients];
            }

            foreach ($recipients as $recipient) {
                $email = self::extractEmail((string)$recipient);
                if ($email !== null && isset($assigned[(int)$row['DOCID']][$email])) {
                    $results[$email]++;
                }
            }
        }

        return $results;
    }

    /**
     * Extracts a lowercased email address from a "Name <email>" or bare "email" string.
     * Uses an exact match on the extracted address rather than substring matching, to
     * avoid false positives (e.g. "jo@x.com" must not match "majo@x.com").
     */
    private static function extractEmail(string $raw): ?string
    {
        if (preg_match('/<([^>]+)>/', $raw, $matches) === 1) {
            $email = strtolower(trim($matches[1]));
        } else {
            $email = strtolower(trim($raw));
        }

        return $email !== '' ? $email : null;
    }
}
