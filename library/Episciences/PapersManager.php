<?php

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Hal\HalTeiSource;
use Episciences\Mail\RecipientFieldDecorator;
use Episciences\Paper\CoAuthoredPapers;
use Episciences\Paper\PaperConflictChecker;
use Episciences\Paper\Record\TitleNormalizer;
use Episciences\Repositories\OaiAccess;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Mail\HtmlBody;
use Episciences\Mail\TemplateVariantManager;
use GuzzleHttp\Exception\GuzzleException;
use Episciences\Trait\UrlBuilder;
use Psr\Log\LogLevel;

class Episciences_PapersManager
{
    use UrlBuilder;

    public const NONE_FILTER = '0';
    public const WITH_FILTER = '-1';

    /**
     * Tables holding the rows of one paper version (table => DOCID column), purged by deletePaper().
     * In deletion order: a table referencing another one comes first.
     */
    public const VERSION_TABLES = [
        T_PAPER_COMMENTS => 'DOCID',
        T_MAIL_LOG => 'DOCID',
        T_PAPER_VISITS => 'DOCID',
        VISITS_TEMP => 'DOCID',
        T_LOGS => 'DOCID',
        T_REVIEWER_REPORTS => 'DOCID',
        T_PAPER_SETTINGS => 'DOCID',
        T_ALIAS => 'DOCID',
        // paper_citations references PAPERS
        T_PAPER_CITATIONS => 'docid',
        T_PAPERS => 'DOCID',
        T_VOLUME_PAPER => 'DOCID',
        T_PAPER_LICENCES => 'docid',
        T_PAPER_LICENSE_CODE => 'docid',
        // data_descriptor references files
        T_PAPER_DATA_DESCRIPTOR => 'docid',
        T_FILES => 'docid',
        T_PAPER_FILES => 'doc_id',
        T_PAPER_DATASETS => 'doc_id',
        T_PAPER_CLASSIFICATIONS => 'docid',
    ];

    /**
     * Tables holding the rows shared by every version of a paper (table => PAPERID column),
     * purged with the last remaining version only.
     */
    public const PAPER_TABLES = [
        T_VOLUME_PAPER_POSITION => 'PAPERID',
        T_PAPER_PROJECTS => 'paperid',
        T_PAPER_CONFLICTS => 'paper_id',
        T_PAPER_AUTHORS => 'paperid',
        T_DOI_QUEUE => 'paperid',
    ];
    // "suggestion" filter value matching any known decision suggestion type
    public const ANY_SUGGESTION_FILTER = 'any';
    // Only the paper management lists offer the decision-suggestion filter
    public const SUGGESTION_FILTER_CONTROLLER = 'administratepaper';
    public const ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE = 'acceptedAskAuthorsFinalVersion';
    // updateRecordData() updated the record, but one of its steps failed
    public const RECORD_UPDATE_FAILURE_MESSAGE = "La mise à jour des métadonnées de cet article est incomplète : une partie de ses données (fichiers, données liées, auteurs ou enrichissements) n'a pas pu être enregistrée. Veuillez réessayer plus tard.";
    // updateRecordData() read the record from the fallback source: the OAI-PMH server of the repository is unavailable
    public const RECORD_FROM_FALLBACK_MESSAGE = "L'archive ouverte ne répond pas pour le moment : les métadonnées de cet article ont été lues chez DataCite. La prochaine mise à jour les relira dans l'archive ouverte.";
    // updateRecordData() found that the document was withdrawn from the repository: it has no metadata anymore
    public const RECORD_WITHDRAWN_MESSAGE = "Ce document a été retiré de l'archive ouverte : les métadonnées de cet article n'ont pas été modifiées.";
    // updateRecordData() could read the record neither from the repository nor from its fallback source
    public const REPOSITORY_UNAVAILABLE_MESSAGE = "L'archive ouverte ne répond pas pour le moment : les métadonnées de cet article n'ont pas été modifiées. Veuillez réessayer plus tard.";

    /**
     * @return array
     */
    public static function getFiltersParams(): array
    {
        $params = Zend_Controller_Front::getInstance()->getRequest()->getParams();
        Episciences_Tools::filter_multiarray($params);
        return $params;
    }

    /**
     * @param array $settings
     * @param bool $isFilterInfos
     * @param bool $isLimit
     * @param string|array|Zend_Db_Expr $cols // The columns to select
     * @return array
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public static function getList(array $settings = [], bool $isFilterInfos = false, bool $isLimit = true, string|array|Zend_Db_Expr $cols = '*'): array
    {
        $rvId = $settings['is']['RVID'] ?? RVID;

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = self::getListQuery($settings, $isFilterInfos, $isLimit, $cols);

        $list = $db->fetchAssoc($select);

        $result = [];

        $allConflicts = Episciences_Paper_ConflictsManager::all($rvId);

        foreach ($list as $id => $item) {
            $item['withxsl'] = false;
            $paper = new Episciences_Paper($item);
            if (array_key_exists($paper->getPaperid(), $allConflicts)) {
                $paper->setConflicts($allConflicts[$paper->getPaperid()]);
            }
            $result[$id] = $paper;
        }

        return $result;
    }

    /**
     * @param array $settings
     * @param bool $isFilterInfos
     * @param bool $isLimit
     * @param string|array|Zend_Db_Expr $cols // The columns to select
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    public static function getListQuery(array $settings = [], bool $isFilterInfos = false, bool $isLimit = true, string|array|Zend_Db_Expr $cols = '*'): \Zend_Db_Select
    {
        $select = self::getFilterQuery($settings, false, $isFilterInfos, $cols);

        // limit
        if ($isLimit && array_key_exists('limit', $settings)) {
            if (array_key_exists('offset', $settings)) {
                $select->limit($settings['limit'], $settings['offset']);
            } else {
                $select->limit($settings['limit']);
            }
        }

        // order
        if (array_key_exists('order', $settings)) {
            $orders = is_array($settings['order']) ? $settings['order'] : [$settings['order']];
            foreach ($orders as $value) {
                $select = self::applyOrderExpression($select, $value);
            }
        } else {
            $select->order('WHEN DESC');
        }

        return $select;
    }

    private static function applyOrderExpression(Zend_Db_Select $select, string $value): Zend_Db_Select
    {
        $parts = preg_split('/\s+/', trim($value), 2);
        $col = strtoupper($parts[0]);
        $dir = isset($parts[1]) && strtoupper($parts[1]) === 'DESC' ? 'DESC' : 'ASC';

        $fromParts = $select->getPart(Zend_Db_Select::FROM);

        return match ($col) {
            'CONTRIBUTOR_SORT' => isset($fromParts['sort_contributor'])
                ? $select->order("sort_contributor.SCREEN_NAME $dir")
                : $select
                    ->joinLeft(['sort_contributor' => T_USERS], 'papers.UID = sort_contributor.UID', [])
                    ->order("sort_contributor.SCREEN_NAME $dir"),
            'REVIEWER_SORT'   => self::applyAssignmentSortJoin($select, 'reviewer', $dir),
            'EDITOR_SORT'     => self::applyAssignmentSortJoin($select, 'editor', $dir),
            'COPYEDITOR_SORT' => self::applyAssignmentSortJoin($select, 'copyeditor', $dir),
            'SIMILARITY_SORT' => self::applySimilaritySortJoin($select, $dir),
            default           => $select->order("$col $dir"),
        };
    }

    /**
     * Sort by the overall score of the current (latest) Turnitin check of each version; versions never checked, and
     * checks without a score, have none (first in ascending order, last in descending order). The user's own
     * submissions have none either: their score is hidden to them, and so is its rank; nor the versions they are a
     * co-author of, nor the papers they are in conflict of interest with.
     */
    private static function applySimilaritySortJoin(Zend_Db_Select $select, string $dir): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $table = \Episciences\Tca\Repository\SubmissionRepository::TABLE;

        $latest = $db->select()
            ->from(['tca_latest' => $table], ['docid', 'id' => new Zend_Db_Expr('MAX(tca_latest.id)')])
            ->where('tca_latest.rvid = ?', RVID)
            ->group('tca_latest.docid');
        $scores = $db->select()
            // Named sort_docid, not docid: the list filters write DOCID without a table prefix, which would be ambiguous
            ->from(['tca_check' => $table], ['sort_docid' => 'docid', 'sort_score' => 'overall_match_percentage'])
            ->join(['tca_latest' => $latest], 'tca_latest.id = tca_check.id', [])
            ->where('tca_check.owner_uid IS NULL OR tca_check.owner_uid <> ?', (int)Episciences_Auth::getUid());
        $coAuthored = \Episciences\Tca\Ui\SimilarityAccess::coAuthoredQuery();
        if ($coAuthored instanceof Zend_Db_Select) {
            // Nor the versions the user is a co-author of: their badge shows no score either
            $scores->where('tca_check.docid NOT IN (?)', $coAuthored);
        }

        $fromParts = $select->getPart(Zend_Db_Select::FROM);
        if (!isset($fromParts['sort_similarity'])) {
            $select->joinLeft(['sort_similarity' => $scores], self::similaritySortCondition($db, PaperConflictChecker::conflictingAnswersForLoggedUser()), []);
        }

        return $select->order("sort_similarity.sort_score $dir");
    }

    /**
     * Join condition of the score sort: the papers the user is in conflict of interest with get no score, as their
     * badge shows none (same rules as PaperConflictChecker::isDetected(), no answer counting as "later").
     *
     * @param array<int, list<string>> $conflictingAnswers see PaperConflictChecker::conflictingAnswers()
     */
    public static function similaritySortCondition(Zend_Db_Adapter_Abstract $db, array $conflictingAnswers): string
    {
        $condition = 'papers.DOCID = sort_similarity.sort_docid';

        foreach ($conflictingAnswers as $uid => $answers) {
            $answer = $db->quoteInto(
                'SELECT pc.answer FROM ' . T_PAPER_CONFLICTS . ' pc WHERE pc.paper_id = papers.PAPERID AND pc.`by` = ?',
                $uid
            );
            $condition .= $db->quoteInto(" AND COALESCE(($answer), 'later') NOT IN (?)", $answers);
        }

        return $condition;
    }

    private static function applyAssignmentSortJoin(Zend_Db_Select $select, string $role, string $dir): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $alias = 'sort_' . $role;

        $subQuery = $db->select()
            ->from(
                ['ua' => T_ASSIGNMENTS],
                ['ITEMID', 'sort_name' => new Zend_Db_Expr('MIN(u.SCREEN_NAME)')]
            )
            ->join(['u' => T_USERS], 'ua.UID = u.UID', [])
            ->where('ua.ITEM = ?', 'paper')
            ->where('ua.ROLEID = ?', $role)
            ->where('ua.RVID = ?', RVID)
            ->where('ua.STATUS != ?', Episciences_User_Assignment::STATUS_INACTIVE)
            ->group('ua.ITEMID');

        $fromParts = $select->getPart(Zend_Db_Select::FROM);
        if (!isset($fromParts[$alias])) {
            $select->joinLeft([$alias => $subQuery], "papers.DOCID = {$alias}.ITEMID", []);
        }
        return $select->order("{$alias}.sort_name $dir");
    }

    /**
     * @param array $settings
     * @param bool $isCount
     * @param bool $isFilterInfos
     * @param string|array|Zend_Db_Expr $cols // The columns to select
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    private static function getFilterQuery(array $settings = [], bool $isCount = false, bool $isFilterInfos = false, string|array|Zend_Db_Expr $cols = '*'): \Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $papersQuery = $db->select()->from(['papers' => T_PAPERS], $cols);

        $countQuery = $db->select()->from($papersQuery, [new Zend_Db_Expr("COUNT('DOCID')")]);

        $select = (!$isCount) ? $papersQuery : $countQuery;

        //Filters
        $select = self::applyFilters($select, $settings, $isFilterInfos);

        // DataTable search
        if ($isFilterInfos && array_key_exists('list_search', $settings)) {
            $word = $settings['list_search'];
            $volumes = (array_key_exists('volumes', $settings)) ? $settings['volumes'] : [];
            $sections = (array_key_exists('sections', $settings)) ? $settings['sections'] : [];

            $select = self::dataTableSearchQuery($select, $word, $volumes, $sections, self::extractFilteredRvid($settings));
        }
        return $select;
    }

    /**
     * @param array $settings
     * @return int|null Journal to scope the query to, or null to fall back to the global RVID constant
     */
    private static function extractFilteredRvid(array $settings): ?int
    {
        $rvid = $settings['is']['rvid'] ?? $settings['is']['RVID'] ?? null;
        return is_numeric($rvid) ? (int)$rvid : null;
    }

    /**
     * @param Zend_Db_Select $select
     * @param array $settings
     * @param bool $isFilterInfos
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    private static function applyFilters(Zend_Db_Select $select, array $settings, bool $isFilterInfos = false): Zend_Db_Select
    {
        $validFilters = ['rvid', 'repoid', 'uid', 'docid', 'vid', 'sid', 'status'];
        if (array_key_exists('is', $settings)) {
            $filteredRvid = self::extractFilteredRvid($settings);
            foreach ($settings['is'] as $setting => $value) {
                if (in_array(strtolower($setting), $validFilters)) {
                    $setting = strtoupper($setting);
                    if ($setting !== 'VID') {
                        if (is_array($value)) {
                            $select->where("$setting IN (?)", $value);
                        } else {
                            $select->where("$setting = ?", $value);
                        }

                    } else {
                        $select = self::volumesFilter($select, (array)$value, $isFilterInfos, $filteredRvid);
                    }

                }

                if ($setting === 'editors') {
                    $select = self::filterByRole($select, $value, 'editor');
                }

                if ($setting === 'reviewers') {
                    $select = self::filterByRole($select, $value, 'reviewer');
                }

                if ($setting === 'doi') {
                    $select = self::applyDOIFilter($select, $value);
                }

                if ($setting === 'repositories') {
                    $select = self::applyRepositoriesFilter($select, $value);
                }

                if ($setting === 'suggestion' && self::isSuggestionFilterAllowed()) {
                    $select = self::applySuggestionFilter($select, $value);
                }
            }
        }

        if (array_key_exists('isNot', $settings)) {
            foreach ($settings['isNot'] as $setting => $value) {
                if (in_array(strtolower($setting), $validFilters)) {
                    $setting = strtoupper($setting);
                    if (is_array($value)) {
                        $select->where("$setting NOT IN (?)", $value);
                    } else {
                        $select->where("$setting != ?", $value);
                    }
                }
            }
        }
        return $select;
    }

    /**
     * @param Zend_Db_Select $select
     * @param array $value
     * @param bool $includeSecondaryVolume
     * @param int|null $rvid Journal to scope the volume lookup to; falls back to the global RVID constant when null
     * @return Zend_Db_Select
     */
    private static function volumesFilter(Zend_Db_Select $select, array $value, bool $includeSecondaryVolume = false, ?int $rvid = null): \Zend_Db_Select
    {
        // Filtrage par volume secondaire : inclure l'article s'il appartient à un volume primaire(git#72)
        $select1 = self::getVolumesQuery(['DOCID'], $rvid);

        $select1->where(" st.VID IN (?)", $value);

        if ($includeSecondaryVolume) {
            $select1->orWhere("vpt.VID IN (?)", $value);
        }

        $select->where("DOCID IN (?)", $select1);

        return $select;
    }

    /**
     * @param array $fields
     * @param int|null $rvid Journal to scope the query to; falls back to the global RVID constant when null
     * @return Zend_Db_Select
     */
    public static function getVolumesQuery(array $fields = ['DOCID'], ?int $rvid = null): \Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db
            ->select()
            ->from(['st' => T_PAPERS], $fields)
            ->joinLeft(['vpt' => T_VOLUME_PAPER], 'st.DOCID = vpt.DOCID', [])
            ->where('st.RVID = ?', $rvid ?? RVID);
    }

    /**
     * Retourne les articles assignés à un rôle
     * @param Zend_Db_Select $select
     * @param array $values
     * @param string $roleId : default : editor
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    private static function
    filterByRole(Zend_Db_Select $select, array $values, string $roleId = Episciences_User_Assignment::ROLE_EDITOR): Zend_Db_Select
    {

        // fetch last paper assignment for each selected roleId
        $subQuery = self::fetchLastPaperAssignmentForSelectedRoleQuery($values, $roleId);

        $select
            ->where("DOCID IN (?)", $subQuery)
            ->where("DOCID NOT IN (?)", Episciences_UserManager::getSubmittedPapersQuery(Episciences_Auth::getUid())); //git #148 : L'auteur peut deviner les rédcateurs en charge de son article

        $coAuthoredPapers = CoAuthoredPapers::docIdsQuery($select->getAdapter());

        if ($coAuthoredPapers !== null) {
            $select->where('DOCID NOT IN (?)', $coAuthoredPapers); // nor a co-author
        }

        if ($roleId === Episciences_User_Assignment::ROLE_REVIEWER) {

            $result = self::fetchPapersWithNoConflictsConfirmation();

            if (!empty($result)) {
                $select->where('DOCID IN (?)', $result);
            }
        }


        return $select;

    }

    /**
     * @param array $uid
     * @param string | array $roleId
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    private static function fetchLastPaperAssignmentForSelectedRoleQuery(array $uid = [], $roleId = 'editor'): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $isNoneRolesFilterActive = false;

        $columns = (!empty($uid)) ? ['DOCID' => 'ITEMID'] : ['DOCID' => 'ITEMID', 'UID_ROLE' => 'UID'];

        $select = $db->select()
            ->from(['a' => T_ASSIGNMENTS], $columns)
            ->join(['b' => self::getAssignedPapersForSelectedRoleQuery($uid, $roleId)], 'a.ID = b.LAST_ID', [])
            ->where('ITEM = ?', 'paper');

        if (is_array($roleId)) {
            $select->where('ROLEID IN (?)', $roleId);
        } else {
            $select->where('ROLEID = ?', $roleId);
        }

        $select->where('RVID = ?', RVID);

        if (!empty($uid)) { //Le filtre "Aucun" est-il selectionné
            foreach ($uid as $key => $val) {
                if ($val === self::NONE_FILTER) {
                    $isNoneRolesFilterActive = true;
                    unset($uid[$key]);
                    break 1;
                }
            }
        }

        if (!empty($uid)) {
            $select->where('UID IN (?)', $uid);
        }

        $select->where('STATUS = ?', 'active');

        if ($isNoneRolesFilterActive) {
            $noneSelect = null;
            if ($roleId === 'editor') {
                $noneSelect = self::getPapersWithoutAssignedEditorsQuery();
            } elseif ($roleId === 'reviewer') {
                $noneSelect = self::getPapersWithoutAssignedReviewersQuery();
            }
            if ($noneSelect !== null) {
                $select = $db
                    ->select()
                    ->union([$select, $noneSelect]);
            }
        }

        return $select;
    }

    /**
     * The latest assignment of each selected user, for each role and each paper (highest ID: two assignments can have the
     * same date). Not the latest assignment of the paper: an editor assigned before another one is still an editor of it.
     * Temporary users are left out; fetchLastPaperAssignmentForSelectedRoleQuery() only keeps the rows found here.
     * @param array $uid
     * @param string | string[] $roleId
     * @return Zend_Db_Select
     */
    private static function getAssignedPapersForSelectedRoleQuery(array $uid, $roleId = 'editor'): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_ASSIGNMENTS, ['LAST_ID' => new Zend_Db_Expr('MAX(ID)')])
            ->where('ITEM = ?', 'paper');

        if (is_array($roleId)) {
            $select->where("ROLEID IN (?)", $roleId);
        } else {
            $select->where("ROLEID = ?", $roleId);
        }

        $select->where('RVID = ?', RVID);

        if (!empty($uid)) {
            $select->where('UID IN (?)', $uid);
        }

        // Accounts only (the selected users and the search by name are accounts): the UID of a temporary user is the ID
        // of its T_TMP_USER row, which can be the UID of an account.
        $select->where('TMP_USER = ?', 0);

        $select->group(['ITEMID', 'UID', 'ROLEID']);
        return $select;
    }

    /**
     * Retourne les papiers qui n'ont pas encore été assignés à un rédacteur
     * @param bool $excludeChiefEditors = true : un article asigné seulement à un "rédcateur en chef" est considéré comme un article sans rédacteur.
     * @return Zend_Db_Select
     */
    private static function getPapersWithoutAssignedEditorsQuery(bool $excludeChiefEditors = false): Zend_Db_Select
    {
        $query = self::allPapersAssignedToRole();

        if ($excludeChiefEditors) {
            $subQuery = Episciences_UsersManager::getUsersWithRolesQuery(Episciences_Acl::ROLE_CHIEF_EDITOR);
            //Exclure les rédacteurs en chefs
            $query->where('UID NOT IN (?)', $subQuery);
        }

        return self::allPapers()->where('DOCID NOT IN (?)', $query);
    }

    /**
     * retourne tous les papiers assignés à un rôle
     * @param string $roleId
     * @return Zend_Db_Select
     */
    private static function allPapersAssignedToRole(string $roleId = 'editor'): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        // the latest assignment of each user to each paper (highest ID: two assignments can have the same date);
        // a temporary user's ID can be equal to a user's UID: TMP_USER keeps them apart
        $subQuery = $db->select()
            ->from(T_ASSIGNMENTS, ['LAST_ID' => new Zend_Db_Expr('MAX(ID)')])
            ->where('ITEM = ?', 'paper')
            ->where('ROLEID = ?', $roleId)
            ->where('RVID = ?', RVID)
            ->group(['ITEMID', 'UID', 'TMP_USER']);

        return $db->select()
            ->distinct()
            ->from(['a' => T_ASSIGNMENTS], ['DOCID' => 'ITEMID'])
            ->join(['b' => $subQuery], 'a.ID = b.LAST_ID', [])
            ->where('ITEM = ?', 'paper')
            ->where('ROLEID = ?', $roleId)
            ->where('RVID = ?', RVID)
            ->where('STATUS = ?', Episciences_User_Assignment::STATUS_ACTIVE);
    }

    /**
     * @param array $excludeStatus
     * @return Zend_Db_Select
     */
    private static function allPapers(array $excludeStatus = Episciences_Paper::NOT_LISTED_STATUS): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        return $db
            ->select()
            ->from(T_PAPERS, 'DOCID')
            ->where('STATUS NOT IN (?)', $excludeStatus)
            ->where('RVID = ?', RVID);
    }

    /**
     * Retourne les articles qui n'ont pas encore de relecteurs
     * @return Zend_Db_Select
     */
    private static function getPapersWithoutAssignedReviewersQuery(): Zend_Db_Select
    {
        $query = self::allPapersAssignedToRole('reviewer');
        return self::allPapers()->where('DOCID NOT IN (?)', $query);
    }

    /**
     * @param Zend_Db_Select $select
     * @param array $values
     * @return Zend_Db_Select
     */
    private static function applyDOIFilter(Zend_Db_Select $select, array $values): \Zend_Db_Select
    {

        foreach ($values as $value) {
            if ($value === self::NONE_FILTER) {
                $select = $select->where('DOCID IN (?)', self::getPapersWithoutDOIQuery());

            } elseif ($value === self::WITH_FILTER) {
                $select = $select->where('DOCID IN (?)', self::getPapersWithDOIQuery());
            }

        }

        return $select;
    }

    /**
     * @return Zend_Db_Select
     */
    private static function getPapersWithoutDOIQuery(): Zend_Db_Select
    {
        return
            self::allPapers()
                ->where("DOI IS NULL OR DOI LIKE '' ");
    }

    /**
     * @return Zend_Db_Select
     */
    private static function getPapersWithDOIQuery(): Zend_Db_Select
    {
        return
            self::allPapers()
                ->where("DOI IS NOT NULL AND DOI NOT LIKE '' ");
    }

    /**
     * @param Zend_Db_Select $select
     * @param String $word
     * @param array $volumes
     * @param array $sections
     * @param int|null $rvid Journal to scope the secondary-volume lookup to; falls back to the global RVID constant when null
     * @return Zend_Db_Select
     * @throws Zend_Db_Select_Exception
     */
    private static function dataTableSearchQuery(Zend_Db_Select $select, string $word = '', array $volumes = [], array $sections = [], ?int $rvid = null): \Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // The word is searched as typed: % and _ are not wildcards
        $pattern = '%' . addcslashes($word, '%_\\') . '%';

        // Conditions of each column, joined with OR
        $conditions = [];

        if ((int)$word !== 0) {

            // Colonnes Id permanent, Id document, Date de proposition et Date de publication
            foreach (['PAPERID', 'DOCID', 'SUBMISSION_DATE', 'PUBLICATION_DATE'] as $column) {
                $conditions[] = $db->quoteInto("CONVERT($column, CHAR) LIKE ?", $pattern);
            }
        }

        // An id or a date alone is only searched above; a text starting with a digit (e.g. 3D printing) is also searched below
        if ((int)$word === 0 || preg_match('/^[\d\s:.\/-]*$/D', $word) !== 1) {

            // The titles and the names are stored in utf8mb3: they have no 4-byte character (e.g. emoji) to find
            $isStorable = preg_match('/[\x{10000}-\x{10FFFF}]/u', $word) !== 1;

            // Colonne titre
            if ($isStorable) {
                // RECORD is XML: & < > are stored as entities, quotes are not
                $titlePattern = '%' . addcslashes(htmlspecialchars($word, ENT_NOQUOTES, 'UTF-8'), '%_\\') . '%';
                $conditions[] = $db->quoteInto('RECORD LIKE ?', '%<dc:title' . $titlePattern . '</dc:title>%');
            }

            // Colonne statut
            $paperStatus = [];

            foreach (Episciences_Paper::STATUS_CODES as $code) {
                $paperStatus[$code] = strtolower(
                    Ccsd_Tools::translate(Episciences_PapersManager::getStatusLabel($code)));
            }

            $statusCondition = self::makeCondition($paperStatus, $word);

            if ($statusCondition !== '') {
                $conditions[] = "STATUS IN ($statusCondition)";
            }

            // Colonne Volume
            $volumeCondition = self::makeCondition($volumes, $word, 'getNameKey');
            if ($volumeCondition !== '') {
                //Volume primaire
                $conditions[] = "VID IN ($volumeCondition)";
                //Inclure les documents qui ont un volume secondaire
                $papersWithSecondaryVolume = self::getVolumesQuery(['DOCID'], $rvid)->where("vpt.VID IN ($volumeCondition) ");
                $conditions[] = "DOCID IN ($papersWithSecondaryVolume)";
            }

            // Colonne Section
            $sectionCondition = self::makeCondition($sections, $word, 'getNameKey');
            if ($sectionCondition !== '') {
                $conditions[] = "SID IN ($sectionCondition)";
            }


            //Colonnes Contributeurs, Relecteurs et Rédacteurs
            if ($isStorable) {
                $conditions[] = self::contributorsCondition($pattern);
            }

        }

        $select->where($conditions === [] ? '0 = 1' : implode(' OR ', $conditions));

        return $select;
    }

    /**
     * Papers whose contributor, editors or reviewers have a name matching the pattern
     *
     * @throws Zend_Db_Select_Exception
     */
    private static function contributorsCondition(string $pattern): string
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $assignedTo = ['editor'];

        if (!Zend_Registry::get('isCoiEnabled')) {
            $assignedTo[] = 'reviewer';
        }


        $query1 = $db
            ->select()
            ->from(['u' => T_USERS], ['USER_ID' => 'UID', 'SCREEN_NAME'])
            ->joinLeft(['p' => T_PAPERS], 'u.UID = p.UID')
            ->joinLeft(
                ['a' => self::fetchLastPaperAssignmentForSelectedRoleQuery([], $assignedTo)],
                'u.UID = a.UID_ROLE',
                ['ITEMID' => 'DOCID']
            );

        $query2 = $db
            ->select()
            ->from(['q2' => $query1], ['DOCID'])
            ->where('SCREEN_NAME LIKE ?', $pattern);

        $query3 = $db
            ->select()
            ->from(['q2' => $query1], ['ITEMID'])
            ->where('SCREEN_NAME LIKE ?', $pattern)
            ->where('ITEMID NOT IN (?)', Episciences_UserManager::getSubmittedPapersQuery(Episciences_Auth::getUid()));

        $query4 = $db->select()->union([$query2, $query3]);

        return "DOCID IN ($query4)";
    }

    /**
     * @param $status
     * @return mixed
     */
    public static function getStatusLabel($status)
    {
        return array_key_exists($status, Episciences_Paper::$_statusLabel) ? Episciences_Paper::$_statusLabel[$status] : $status;
    }

    /**
     * prépare la condition à ajouter à la requête SQL
     * @param array $array
     * @param string $word
     * @param string $method_name
     * @return string
     */
    private static function makeCondition(array $array, string $word = '', string $method_name = ''): string
    {
        //Echapper les métacaractères dans les Expressions Régulières
        $word = preg_quote($word, '/');
        if (!empty($array)) {

            $valuesName = [];
            $arrayValues = [];

            foreach ($array as $key => $value) {
                if (!is_object($value)) {
                    $valuesName[$key] = $value;

                } else if (method_exists($value, $method_name)) {
                    $valuesName[$key] = $value instanceof Episciences_Volume ? $value->$method_name() : Ccsd_Tools::translate($value->$method_name());
                }

                if (preg_match("/$word/i", $valuesName[$key])) {
                    $arrayValues[] = $key;
                }
            }
        }
        return (!empty($arrayValues)) ? implode(',', $arrayValues) : '';

    }

    /**
     * @param array $settings
     * @param bool $isFilterInfos = true : Filtrage additionnel depuis le champ de recherche "rechercher". voir /administratepaper/list
     * @return int
     * @throws Zend_Db_Select_Exception
     */
    public static function getCount(array $settings = [], bool $isFilterInfos = false): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        /** @var Zend_Controller_Front $controller */
        $controller = Zend_Controller_Front::getInstance();

        /** @var Zend_Controller_Request_Http $request */
        $request = $controller->getRequest();
        $params = ($request->isPost()) ? $request->getPost('filters') : $request->getParams();
        unset ($params['controller'], $params['action'], $params['module'], $params['submit']);

        $select = self::getFilterQuery($settings, true, $isFilterInfos);

        return (int)$db->fetchOne($select);
    }

    /**
     * Compte le nombre d'articles d'une liste qui correspondent au(x) statut(s) en paramètre
     * @param $list
     * @param $status
     * @return int
     */
    public static function countByStatus($list, $status): int
    {
        $count = 0;

        if (!is_array($list) || empty($list)) {
            return $count;
        }

        foreach ($list as $oPaper) {
            if (is_array($status)) {
                if (in_array($oPaper->getStatus(), $status, false)) {
                    $count++;
                }
            } else if ($oPaper->getStatus() === (int)$status) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Counts the papers of a review with a pending decision suggestion, per suggestion type.
     * Single grouped query: the dashboard needs all three counts at once.
     *
     * @param int $rvId Review id
     * @return array<int, int> [Episciences_CommentsManager::TYPE_SUGGESTION_* => count], every known
     *                         type present, missing types counted as 0
     */
    public static function countPendingSuggestionsByType(int $rvId): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $types = Episciences_CommentsManager::$suggestionTypes;

        $select = $db->select()
            ->from(['c' => T_PAPER_COMMENTS], ['TYPE', 'nb' => new Zend_Db_Expr('COUNT(DISTINCT c.DOCID)')])
            ->join(['p' => T_PAPERS], 'c.DOCID = p.DOCID', [])
            ->where('p.RVID = ?', $rvId)
            ->where('p.STATUS NOT IN (?)', self::getFinalizedStatusForSuggestions())
            ->where(self::getPendingSuggestionCondition($types))
            ->group('c.TYPE');

        $counts = array_fill_keys($types, 0);

        foreach ($db->fetchAll($select) as $row) {
            $counts[(int)$row['TYPE']] = (int)$row['nb'];
        }

        return $counts;
    }

    /**
     * Counts the papers of a review with a pending decision suggestion of the given type
     *
     * @param int $rvId Review id
     * @param int $type Suggestion type (Episciences_CommentsManager::TYPE_SUGGESTION_*)
     * @return int
     */
    public static function countPapersWithPendingSuggestions(int $rvId, int $type): int
    {
        return self::countPendingSuggestionsByType($rvId)[$type] ?? 0;
    }

    /**
     * Regroupe les papiers par statut (pour affichage pour le déposant)
     * @param $list
     * @return array
     */
    public static function sortByStatus($list): array
    {
        $result = [];

        if (empty($list)) {
            return $result;
        }

        /* @var  Episciences_Paper $item */
        foreach ($list as $id => $item) {
            $itemStatus = $item->getStatus();
            if ($itemStatus === Episciences_Paper::STATUS_SUBMITTED ||
                $itemStatus === Episciences_Paper::STATUS_OK_FOR_REVIEWING ||
                $itemStatus === Episciences_Paper::STATUS_BEING_REVIEWED ||
                $itemStatus === Episciences_Paper::STATUS_REVIEWED
            ) {
                $status = Episciences_Paper::STATUS_SUBMITTED;
            } else {
                $status = $itemStatus;
            }
            $result[$status][$id] = $item;
        }

        Episciences_Tools::multi_ksort($result);
        return $result;
    }

    /**
     * @param int $docId
     * @param int $rvid
     * @return bool
     */
    public static function paperExists(int $docId, int $rvid = 0): bool
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()->from(T_PAPERS, [new Zend_Db_Expr("COUNT('DOCID')")])
            ->where('DOCID = ?', $docId);

        if ($rvid !== 0) {
            $select->where('RVID = ?', $rvid);
        }
        return ((int)$select->query()->fetchColumn() > 0);

    }

    /**
     * Retourne l'identifiant de l'article si ce dernier est dèjà publié
     * @param int $paperId
     * @return int
     * @throws Zend_Db_Statement_Exception
     */
    public static function getPublishedPaperId(int $paperId): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db
            ->select()
            ->from(T_PAPERS)
            ->where('PAPERID = ?', $paperId)
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);
        $data = $select->query()->fetch();

        if (!$data) {
            return 0;
        }

        return (int)$data['DOCID'];
    }

    /**
     * @param $docId
     * @param null $uid
     * @param null $typeId
     * @return array
     */
    public static function getLogs($docId, $uid = null, $typeId = null): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()
            ->from(T_LOGS)
            ->where('DOCID = ?', $docId)
            ->order('DATE DESC');

        if ($uid) {
            $select->where('UID = ?', $uid);
        }

        if ($typeId) {
            if (is_array($typeId) && !empty($typeId)) {
                $select->where('ACTION IN (?)', $typeId);
            } elseif (is_numeric($typeId)) {
                $select->where('ACTION = ?', $typeId);
            }
        }

        return $select->query()->fetchAll();
    }

    /**
     * fetch rating invitations for a given docid
     * @param $docId
     * @param null $status
     * @param bool $sorted
     * @param int $rvId
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public static function getInvitations($docId, $status = null, bool $sorted = true, int $rvId = RVID): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // fetch assignments (invitations don't have a docid, and are linked to an assignment)
        $select = self::getLatestInvitationByDocIdQuery($docId);

        $data = $db?->fetchAll($select);

        // Reviewer cache, shared by every invitation of this paper.
        // Regular users are stored under their UID, temporary ones under $reviewers['tmp'][UID],
        // because the two identity spaces use independent auto-increment sequences.
        $reviewers = ['tmp' => []];

        // Group the assignment history rows by invitation.
        // USER_ASSIGNMENT is insert-only: a single invitation accumulates one row per status
        // transition ('pending' -> 'active' -> 'inactive' ...), and all of them carry the same
        // INVITATION_AID.
        $source = [];
        foreach ($data as $row) {

            // WARNING -- this test does not do what its original comment ("remove duplicated
            // invitations") claimed: it compares an ASSIGNMENT_ID against the *first-level* keys
            // of $source, which are INVITATION_AIDs. Since the row that created the invitation
            // always has ASSIGNMENT_ID === INVITATION_AID (Episciences_User_Invitation::setAid()
            // stores the id of the 'pending' assignment), what it actually does is drop that
            // original row as soon as the invitation has more than one row.
            //
            // It is deliberately left untouched here: removing it is a behaviour change, not a
            // clean-up. The original row would come back, the $assignmentId === $invitationAid
            // branch of mergeAssignmentHistory() would start firing, and ASSIGNMENT_DATE would
            // switch from "date of the last status change" to "date of the invitation".
            // Episciences_Mail_Reminder::getLatestInvitationDate() reads exactly that field to
            // schedule reviewer reminders, so reminders would suddenly be computed from the
            // invitation date instead of the acceptance date. That deserves its own pull request.
            //
            // Note that the guard is redundant for actual duplicates anyway: the assignment
            // below is keyed by ASSIGNMENT_ID, so a repeated row would simply overwrite itself.
            if (array_key_exists($row['ASSIGNMENT_ID'], $source)) {
                continue;
            }

            self::addAnswersDate($row);
            $source[$row['INVITATION_AID']][$row['ASSIGNMENT_ID']] = $row;
        }

        $invitations = [];

        foreach ($source as $aid => $historyRows) {

            // One entry per invitation, whatever the number of history rows it holds.
            // This push used to sit inside the loop over the history rows, which appended the
            // very same invitation once per row: reviewers were then listed several times by
            // sortInvitations().
            $invitation = self::mergeAssignmentHistory($historyRows, (int)$aid);

            if ($invitation === []) {
                continue;
            }

            $isTmpUser = (bool)$invitation['TMP_USER'];
            $uid = (int)$invitation['UID'];
            $reviewer = self::findInvitationReviewer($uid, $isTmpUser, $reviewers);

            if ($reviewer === null) {
                // No CAS identity: there is nothing to display for this invitation.
                trigger_error('CAS USER UID = ' . $uid . ' NOT FOUND', E_USER_WARNING);
                continue;
            }

            $invitation['reviewer'] = self::reviewerProcess($reviewer, $docId, $rvId, $isTmpUser);

            $key = $isTmpUser ? 'tmp_' . $uid : $uid;
            $invitations[$key][] = $invitation;
        }

        if ($sorted) {
            $result = self::sortInvitations($status, $invitations);
        } else {
            $result = $invitations;
        }

        return $result;
    }

    /**
     * Collapses the assignment history of a single invitation into the one row to display.
     *
     * USER_ASSIGNMENT is insert-only, so an invitation is represented by as many rows as it went
     * through status transitions. Only one of them is meaningful to the caller: the most recent
     * state of the invitation.
     *
     * @param array<int, array<string, mixed>> $historyRows rows of one invitation, keyed by
     *                                                      ASSIGNMENT_ID and ordered by
     *                                                      ASSIGNMENT_DATE DESC (most recent first)
     * @param int $invitationAid ASSIGNMENT_ID of the row that created the invitation
     * @return array<string, mixed> empty when $historyRows is empty
     */
    private static function mergeAssignmentHistory(array $historyRows, int $invitationAid): array
    {
        $merged = [];

        foreach ($historyRows as $assignmentId => $row) {

            // The query orders by ASSIGNMENT_DATE DESC: the first row is the latest known state.
            if ($merged === []) {
                $merged = $row;
            }

            // ... but the date of the original assignment (when the reviewer was invited) is the
            // one worth showing once the invitation has been answered.
            //
            // In practice this branch only fires for invitations that still have a single row:
            // the guard in getInvitations() drops the original row from any longer history. See
            // the comment there before relying on this.
            if ($assignmentId === $invitationAid) {
                $merged['ASSIGNMENT_DATE'] = $row['ASSIGNMENT_DATE'];
            }
        }

        return $merged;
    }

    /**
     * Resolves, and caches, the user an invitation was sent to.
     *
     * @param int $uid
     * @param bool $isTmpUser
     * @param array<int|string, mixed> $reviewers cache shared across the invitations of a paper,
     *                                            updated in place
     * @return Episciences_User|null null only when the CAS lookup of a regular user fails, which
     *                               makes the invitation undisplayable
     */
    private static function findInvitationReviewer(int $uid, bool $isTmpUser, array &$reviewers): ?Episciences_User
    {
        if ($isTmpUser) {

            if (!array_key_exists($uid, $reviewers['tmp'])) {
                $tmpReviewer = new Episciences_User_Tmp();

                // find() legitimately fails when the temporary account has been removed, typically
                // after the reviewer created a real one. The invitation is still returned rather
                // than hidden from the editors, which is the pre-existing behaviour.
                if (!empty($tmpReviewer->find($uid))) {
                    $tmpReviewer->generateScreen_name();
                }

                $reviewers['tmp'][$uid] = $tmpReviewer;
            }

            return $reviewers['tmp'][$uid];
        }

        if (!array_key_exists($uid, $reviewers)) {
            $reviewer = new Episciences_Reviewer();

            if (!$reviewer->findWithCAS($uid)) {
                return null;
            }

            $reviewers[$uid] = $reviewer;
        }

        return $reviewers[$uid];
    }

    /**
     * @deprecated to use getLatestInvitationByDocIdQuery(), see https://github.com/CCSDForge/episciences/issues/886
     * @param $docId
     * @return Zend_Db_Select
     */
    public static function getInvitationQuery($docId): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        // fetch assignments (invitations don't have a docid, and are linked to an assignment)
        return $db->select()
            ->from(['a' => T_ASSIGNMENTS],
                ['ASSIGNMENT_ID' => 'ID', 'INVITATION_ID', 'RVID', 'DOCID' => 'ITEMID', 'TMP_USER', 'UID', 'ASSIGNMENT_STATUS' => 'STATUS', 'ASSIGNMENT_DATE' => 'WHEN', 'ASSIGNMENT_DEADLINE' => 'DEADLINE']
            )
            ->join(['i' => T_USER_INVITATIONS],
                'a.INVITATION_ID = i.ID',
                ['INVITATION_AID' => 'AID', 'INVITATION_STATUS' => 'STATUS', 'SENDER_UID', 'INVITATION_DATE' => 'SENDING_DATE', 'EXPIRATION_DATE']
            )
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('ITEMID = ?', $docId)
            ->where('ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            //->where('TMP_USER != 1')
            ->order(['ASSIGNMENT_DATE DESC', 'ASSIGNMENT_STATUS ASC']);
    }


    /**
     * Generates a query to retrieve the latest invitation associated with a specific docId
     * @param $docId
     * @return Zend_Db_Select
     */
    public static function getLatestInvitationByDocIdQuery($docId): Zend_Db_Select
    {
        $db = Zend_Db_Table::getDefaultAdapter();

        // the latest row of each invitation: an answer or a cancellation inserts a row with the same AID, possibly
        // in the same second as the previous one, so the latest row is the one with the highest ID, not the latest date
        $subLatest = $db?->select()
            ->from(
                T_USER_INVITATIONS,
                [
                    'latest_id' => new Zend_Db_Expr('MAX(ID)')
                ]
            )
            ->group('AID');

        $subInvitations = $db?->select()
            ->from(
                ['t1' => 'USER_INVITATION'],
                ['ID', 'AID', 'STATUS', 'SENDING_DATE', 'SENDER_UID', 'EXPIRATION_DATE']
            )
            ->join(
                ['t2' => $subLatest],
                't1.ID = t2.latest_id',
                []
            );

        return $db?->select()
            ->from(
                ['a' => 'USER_ASSIGNMENT'],
                [
                    'ASSIGNMENT_ID' => 'a.ID',
                    'INVITATION_ID' => 'a.INVITATION_ID',
                    'RVID' => 'a.RVID',
                    'DOCID' => 'a.ITEMID',
                    'TMP_USER' => 'a.TMP_USER',
                    'UID' => 'a.UID',
                    'ASSIGNMENT_STATUS' => 'a.STATUS',
                    'ASSIGNMENT_DATE' => 'a.WHEN',
                    'ASSIGNMENT_DEADLINE' => 'a.DEADLINE'
                ]
            )
            ->join(
                ['i' => $subInvitations],
                'a.INVITATION_ID = i.ID',
                [
                    'INVITATION_AID' => 'i.AID',
                    'INVITATION_STATUS' => 'i.STATUS',
                    'SENDER_UID' => 'i.SENDER_UID',
                    'INVITATION_DATE' => 'i.SENDING_DATE',
                    'EXPIRATION_DATE' => 'i.EXPIRATION_DATE'
                ]
            )
            ->where('a.ITEM = ?', 'paper')
            ->where('a.ITEMID = ?', $docId)
            ->where('a.ROLEID = ?', 'reviewer')
            ->order('ASSIGNMENT_DATE DESC');
    }

    /**
     * fetch paper reviewers (default: only fetch active reviewers)
     * @param $docId
     * @param null $status
     * @param bool $getCASdata
     * @param int|null $vid
     * @return Episciences_Reviewer[]
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public static function getReviewers($docId, $status = null, bool $getCASdata = false, int $vid = null): array
    {
        $reviewers = [];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        //recuperation des relecteurs classiques
        // the latest assignment of each reviewer (highest ID: two assignments can have the same date)
        $subquery = $db->select()
            ->from(['z' => T_ASSIGNMENTS], ['z.UID', 'LAST_ID' => new Zend_Db_Expr('MAX(z.ID)')])
            ->where('ITEM = ?', 'paper')
            ->where('ITEMID = ?', $docId)
            ->where('ROLEID = ?', 'reviewer')
            ->where('TMP_USER = ?', 0)
            ->group('z.UID');

        if (is_numeric($vid)) {
            $subquery->joinLeft(['rp' => T_REVIEWER_POOL], 'z.UID = rp.UID AND rp.VID = ' . $vid, []);
        }

        $select = $db->select()
            ->from(['a' => T_ASSIGNMENTS], ['UID', 'STATUS', 'WHEN'])
            ->joinLeft(['u' => T_USERS], 'a.UID = u.UID', ['LANGUEID', 'SCREEN_NAME'])
            //->joinUsing(T_USERS, 'UID', array('LANGUEID', 'SCREEN_NAME'))
            ->join(['b' => $subquery], 'a.ID = b.LAST_ID', [])
            ->where('ITEM = ?', 'paper')
            ->where('ITEMID = ?', $docId)
            ->where('TMP_USER = ?', 0)
            ->where('ROLEID = ?', 'reviewer');

        $result = $db->fetchAssoc($select);

        //recuperation des relecteurs qui n'ont pas encore de compte
        if ($status === Episciences_User_Assignment::STATUS_PENDING || (is_array($status) && in_array(Episciences_User_Assignment::STATUS_PENDING, $status, true))) {
            // the latest row of each invitation (highest ID: two rows can have the same date)
            $subquery2 = $db->select()
                ->from(T_USER_INVITATIONS, ['latest_id' => new Zend_Db_Expr('MAX(ID)')])
                ->group('AID');

            $subquery1 = $db->select()
                ->from(['answer' => $subquery2], ['i.AID'])
                ->joinInner(['i' => T_USER_INVITATIONS], 'i.ID = answer.latest_id', [])
                ->where('STATUS = ?', 'pending');

            $select = $db->select()
                ->from(['a' => T_ASSIGNMENTS], ['a.UID', 'STATUS', 'WHEN'])
                ->where('ID IN ?', $subquery1)
                ->where('ITEMID = ?', $docId)
                ->where('TMP_USER = ?', 1);

            $tmp_reviewers = $db->fetchAssoc($select);
        }

        if ($result) {

            // Filtrage des relecteurs en fonction de leur statut **************************************************
            if (!$status) {
                // Par défaut, on ne renvoie que les relecteurs actifs
                $status = [Episciences_User_Assignment::STATUS_ACTIVE];
            }

            if (!empty($status)) {
                $result = array_filter($result, static function ($user) use ($status) {
                    return in_array($user['STATUS'], $status, true);
                });
            }

        }

        // Récupération d'un tableau d'objets "Reviewer"
        if ($result || (isset($tmp_reviewers) && !empty($tmp_reviewers))) {

            foreach ($result as $uid => $user) {
                $reviewer = new Episciences_Reviewer();
                if ($getCASdata) {
                    $reviewer->findWithCAS($uid);
                } else {
                    $reviewer->find($uid);
                }

                $reviewer->setWhen($user['WHEN']);
                $reviewer->setStatus($user['STATUS']);
                $reviewers[$uid] = $reviewer;
            }

            if (isset($tmp_reviewers) && !empty($tmp_reviewers)) {
                foreach ($tmp_reviewers as $tmp_reviewer) {
                    $reviewer = new Episciences_User_Tmp;
                    if (!empty($reviewer->find($tmp_reviewer['UID']))) {
                        $reviewer->generateScreen_name();
                        $reviewers['tmp_' . $tmp_reviewer['UID']] = $reviewer;
                    }
                }
            }
        }

        return $reviewers;
    }

    /**
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getTmpReviewerForm(): \Ccsd_Form
    {
        $form = new Ccsd_Form();
        $form->setAttrib('id', 'tmp-user-form');
        $form->setAttrib('style', 'width: 500px');
        $form->getDecorator('FormRequired')->setOption('id', 'required_tmp_user');

        $form->addElement('text', 'email', [
            'label' => 'Courriel',
            'class' => 'form-control',
            'placeholder' => Zend_Registry::get('Zend_Translate')->translate("prenom.nom@example.org"),
            'required' => true
        ]);

        $form->addElement('text', 'lastname', [
            'label' => 'Nom',
            'class' => 'form-control',
            'required' => true,
        ]);

        /*  $form->addElement('text', 'firstname', [
              'label' => 'Prénom',
              'class' => 'form-control',
          ]);*/

        $form->addElement('select', 'user_lang', [
            'label' => 'Langue par défaut',
            'class' => 'form-control',
            'style' => 'width:auto;',
            'multiOptions' => ['en' => 'Anglais', 'fr' => 'Français'],
        ]);

        $form->addElement('button', 'next', [
            'label' => 'Inviter ce relecteur...' . '',
            'class' => 'btn btn-default btn-sm',
        ]);
        /**
         * decorators.0.decorator = "InputIcon"
         * elements.USERNAME.options.decorators.0.options.icon = "glyphicon-user"
         * elements.USERNAME.options.decorators.0.options.class = "form-control"
         */

        return $form;

    }

    /**
     * Renvoie le formulaire d'invitation d'un relecteur
     * @param $docId
     * @param $page
     * @param $referer
     * @param array<string, mixed>|null $params
     * @return Ccsd_Form
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Form_Exception
     */
    public static function getReviewerInvitationForm($docId, $page, $referer, $params = null): \Ccsd_Form
    {
        // Every value is encoded: the page and the volume come from the request
        $query = ['docid' => $docId, 'page' => $page];
        if (is_array($params)) {
            $query['vid'] = $params['vid'] ?? null;
            $query['special_issue'] = $params['special_issue'] ?? null;
        }
        $query = array_filter($query, static fn($value): bool => is_scalar($value) && (string)$value !== '');
        $action = (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'savereviewerinvitation'])
            . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        $form = new Ccsd_Form();
        // Session token: an invitation opened in another tab does not invalidate this one; a reviewer
        // is not invited twice (see AdministratepaperController::hasOngoingReviewerInvitation())
        Episciences_Csrf_Helper::addSessionTokenElement($form);
        $form->setAction($action);
        $form->setAttrib('class', 'form-horizontal');
        $form->setAttrib('id', 'invitation-form');


        $form->setDecorators([[
            'ViewScript', [
                'viewScript' => '/administratemail/form.phtml'
            ]],
            'FormActions',
            'Form',
            'FormCss',
            'FormJavascript',
            'FormRequired'
        ]);

        if (!empty($referer)) {
            $form->addElement('hidden', 'referer', [
                'value' => $referer
            ]);
        }

        $form->addElement('hidden', 'reviewer');

        $form->addElement('text', 'sender', [
            'label' => 'Expéditeur',
            'class' => 'form-control',
            'disabled' => 'disabled',
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>'
        ]);


        $form->addElement('text', 'recipient', [
            'label' => 'Destinataire',
            'class' => 'form-control',
            'disabled' => 'disabled'
        ]);

        $form->addElement('text', 'cc', [
            'label' => 'CC',
            'class' => 'form-control',
        ]);

        $form->addElement('text', 'bcc', [
            'label' => 'BCC',
            'value' => Episciences_Review::forYourInformation($docId, null, true),
            'class' => 'form-control'
        ]);

        $form->addElement('date', 'deadline', [
            'label' => 'Date limite de rendu de la relecture',
            'class' => 'form-control',
            'pattern' => '[A-Za-z]{3}'
        ]);
        if (is_array($params) && array_key_exists('rating_deadline_min', $params)) {
            $form->getElement('deadline')->setAttrib('attr-mindate', $params['rating_deadline_min']);
        }

        if (is_array($params) && array_key_exists('rating_deadline_max', $params)) {
            $form->getElement('deadline')->setAttrib('attr-maxdate', $params['rating_deadline_max']);
        }
        // Sujet du message
        $form->addElement('text', 'subject', [
            'label' => 'Sujet',
            'class' => 'form-control'
        ]);

        // Corps du message
        $form->addElement('textarea', 'body', [
            'label' => 'Message',
            'class' => 'form-control',
            'tiny' => true,
            'rows' => 15
        ]);

        self::addHiddenDocIdElement($form, 'invite-reviewer', $docId);

        return $form;
    }

    /**
     * Renvoie le formulaire d'assignation d'un rédacteur à un papier
     * @param $docId
     * @param $editors
     * @return bool|Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getEditorsForm($docId, $editors)
    {
        return self::getAssignUsersForm($editors, (int)$docId, 'editors');
    }

    /**
     * Retourne le formulaire d'assignation des editeurs / préparateurs de copie
     * @param array $users
     * @param int $docId
     * @param string $name
     * @return bool|Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private static function getAssignUsersForm(array $users, int $docId, string $name = '')
    {

        if (empty($users)) {
            return false;
        }
        $currentUsers = [];

        $options = []; // editors options
        $formAttribs['class'] = 'form-horizontal';

        if (!empty($name)) {
            $formAttribs['id'] = 'assign-' . $name;
        }

        $plh = 'Rechercher ';
        if ($name === 'editors') {
            $currentUsers = self::getEditors($docId);
            $plh .= 'des rédacteurs';

        } elseif ($name === 'copyeditors') {
            $currentUsers = self::getCopyEditors($docId);
            $plh .= 'des préparateurs de copie';

        }

        $form = new Ccsd_Form();
        $form->setAttribs($formAttribs);

        // Filtrer les résultats
        $form->addElement('text', 'filter', [
            'class' => 'form-control',
            'style' => 'margin-bottom: 10px',
            'placeholder' => Zend_Registry::get('Zend_Translate')->translate($plh)
        ]);

        // Checkbox
        /** @var Episciences_User $user */

        $translator = Zend_Registry::get('Zend_Translate');
        $unavailableEditors = [];
        foreach ($users as $user) {
            $userName = '';

            // Add icon for editors (guest editor = star, editor = user icon)
            if ($name === 'editors') {
                $class = ($user->isGuestEditor()) ? 'grey glyphicon glyphicon-star' : 'lightergrey glyphicon glyphicon-user';
                $type = ($user->isGuestEditor()) ? ucfirst($translator->translate(Episciences_Acl::ROLE_GUEST_EDITOR)) : ucfirst($translator->translate(Episciences_Acl::ROLE_EDITOR));
                $icon = '<span class="' . $class . '" style="margin-right:10px"></span>';
                $icon = '<span style="cursor: pointer" data-toggle="tooltip" title="' . $type . '">' . $icon . '</span>';
                $userName .= $icon;
            }

            $userName .= $user->getFullname();

            // Track unavailable editors for JavaScript handling
            if ($name === 'editors' && !Episciences_UsersManager::isEditorAvailable($user->getUid(), RVID)) {
                $unavailableEditors[] = $user->getUid();
                $userName .= ' <span class="unavailable-badge">' . $translator->translate('unavailable') . '</span>';
            }

            $options[$user->getUid()] = $userName;
        }

        $form->addElement('multiCheckbox', $name, [
            'multiOptions' => $options,
            'separator' => '<br/>',
            'escape' => false,
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'class' => $name . '-list', 'style' => 'margin-left: 15px', 'data-unavailable-editors' => json_encode($unavailableEditors)]]]
        ]);

        if (is_array($currentUsers)) {
            $form->populate([$name => array_keys($currentUsers)]);
        }

        $form->addElement('hidden', 'docid', ['id' => $name . '-docid', 'value' => $docId]);
        $form->addElement('hidden', 'type', ['id' => $name . '-type', 'value' => $name]);

        // Bouton de validation
        $form->addElement(new Zend_Form_Element_Button([
            'name' => 'submit_' . $name,
            'type' => 'submit',
            'class' => 'btn btn-default',
            'label' => 'Valider',
            'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'control-group']], 'ViewHelper']
        ]));

        // Bouton d'annulation
        $form->addElement(new Zend_Form_Element_Button([
            'name' => 'cancel',
            'class' => 'btn btn-default',
            'label' => 'Annuler',
            'onclick' => 'closeResult()',
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]
        ]));

        return $form;
    }

    /**
     * fetch an array of paper editors
     * @param $docId
     * @param bool $active
     * @param bool $getCASdata
     * @return array|bool
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public static function getEditors($docId, $active = true, $getCASdata = false)
    {
        $editors = [];
        if (!$docId || !is_numeric($docId)) {
            return false;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = self::getAssignmentRoleQuery($docId, Episciences_Acl::ROLE_EDITOR);

        $result = $db->fetchAssoc($select);

        if ($active && !empty($result)) {
            $result = array_filter($result, static function ($user) {
                return ($user['STATUS']) === Episciences_User_Assignment::STATUS_ACTIVE;
            });
        }

        if ($result) {

            foreach ($result as $uid => $user) {
                $editor = new Episciences_Editor();
                if ($getCASdata) {
                    $editor->findWithCAS($uid);
                } else {
                    $editor->find($uid);
                }
                $editor->setWhen($user['WHEN']);
                $editor->setStatus($user['STATUS']);
                $editors[$uid] = $editor;
            }
        }

        return $editors;
    }

    /**
     * @param int $docId
     * @param string $role
     * @return Zend_Db_Select
     */
    private static function getAssignmentRoleQuery(int $docId, string $role): \Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // the latest assignment of each user (highest ID: two assignments can have the same date)
        $subQuery = $db->select()
            ->from(T_ASSIGNMENTS, ['LAST_ID' => new Zend_Db_Expr('MAX(ID)')])
            ->where('ITEM = ?', 'paper')
            ->where('ITEMID = ?', $docId)
            ->where('ROLEID = ?', $role)
            ->group('UID');

        return $db->select()
            ->from(['a' => T_ASSIGNMENTS], ['UID', 'STATUS', 'WHEN'])
            ->joinUsing(T_USERS, 'UID', ['LANGUEID', 'SCREEN_NAME'])
            ->join(['b' => $subQuery], 'a.ID = b.LAST_ID', [])
            ->where('ITEM = ?', 'paper')
            ->where('ITEMID = ?', $docId)
            ->where('STATUS != ?', Episciences_User_Assignment::STATUS_INACTIVE)
            ->where('ROLEID = ?', $role);
    }

    /**
     * @param int $docId
     * @param bool $active
     * @param bool $getCasData
     * @return Episciences_CopyEditor[]
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public static function getCopyEditors(int $docId, bool $active = true, bool $getCasData = false): array
    {

        $copyEditors = [];

        if (!$docId || !is_numeric($docId)) {
            return $copyEditors;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        /** @var Zend_Db_Select $select */

        $select = self::getAssignmentRoleQuery($docId, Episciences_Acl::ROLE_COPY_EDITOR);

        $result = $db->fetchAssoc($select);

        if ($active && !empty($result)) {
            $result = array_filter($result, function ($user) {
                return ($user['STATUS']) == Episciences_User_Assignment::STATUS_ACTIVE;
            });
        }

        if ($result) {

            foreach ($result as $uid => $user) {
                $ce = new Episciences_CopyEditor();
                if ($getCasData) {
                    $ce->findWithCAS($uid);
                } else {
                    $ce->find($uid);
                }
                $ce->setWhen($user['WHEN']);
                $ce->setStatus($user['STATUS']);
                $copyEditors[$uid] = $ce;
            }
        }

        return $copyEditors;
    }

    /**
     * @param $docId
     * @param $copyEditors
     * @return bool|Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getCopyEditorsForm($docId, $copyEditors)
    {
        return self::getAssignUsersForm($copyEditors, (int)$docId, 'copyeditors');
    }

    /**
     * Renvoie le formulaire de suggestion de changement de statut d'un papier (Rédacteur)
     * @param $docId
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getSuggestStatusForm($docId): \Ccsd_Form
    {
        $form = new Ccsd_Form();
        $form->setAttrib('class', 'form-horizontal');
        $form->setName('suggeststatus');
        $form->setMethod(Zend_Form::METHOD_POST);
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'suggeststatus', 'id' => $docId]));
        $csrfHashName = 'csrf_suggeststatus';
        $form->addElement('hash', $csrfHashName, array('salt' => 'unique'));
        $form->getElement($csrfHashName)->setTimeout(3600);

        // Les boutons de choix de suggestion sont dans la vue
        // Seuls les formulaires commentaire + validation sont générés ici


        // Modifier les décorateurs pour masquer les différents champs au chargement
        // Formulaire de suggestion d'acceptation de l'article
        $form->addElement('textarea', 'comment_accept', [
            'label' => "Commentaire",
            'description' => 'Veuillez détailler les raisons de votre recommandation :',
            'rows' => 5]);

        $form->addElement('submit', 'confirm_accept', [
            'label' => "Recommander d'accepter l'article",
            'class' => 'btn btn-primary',
            'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'form-actions text-center']], 'ViewHelper']]);

        $form->addElement('button', 'cancel_accept', [
            'label' => 'Annuler',
            'class' => 'btn btn-default',
            'data-dismiss' => 'modal',
            'onclick' => "cancel()",
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]]);

        $form->addDisplayGroup(['comment_accept', 'confirm_accept', 'cancel_accept'], 'accept');
        $form->getDisplayGroup('accept')->setDecorators(['FormElements', ['HtmlTag', ['tag' => 'div', 'style' => 'display: none', 'id' => 'accept-form']]]);

        // Formulaire de suggestion du refus de l'article
        $form->addElement('textarea', 'comment_refuse', [
            'label' => "Commentaire",
            'description' => 'Veuillez détailler les raisons de votre recommandation :',
            'rows' => 5]);

        $form->addElement('submit', 'confirm_refuse', [
            'label' => "Recommander de refuser l'article",
            'class' => 'btn btn-primary',
            'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'form-actions text-center']], 'ViewHelper']]);

        $form->addElement('button', 'cancel_refuse', [
            'label' => 'Annuler',
            'class' => 'btn btn-default',
            'data-dismiss' => 'modal',
            'onclick' => "cancel()",
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]]);

        $form->addDisplayGroup(['comment_refuse', 'confirm_refuse', 'cancel_refuse'], 'refuse');
        $form->getDisplayGroup('refuse')->setDecorators(['FormElements', ['HtmlTag', ['tag' => 'div', 'style' => 'display: none', 'id' => 'refuse-form']]]);

        // Formulaire de suggestion de demande de modifications
        $form->addElement('textarea', 'comment_newversion', [
            'label' => "Commentaire",
            'description' => 'Veuillez détailler les raisons de votre recommandation :',
            'rows' => 5]);

        $form->addElement('submit', 'confirm_newversion', [
            'label' => "Suggérer de demander une nouvelle version",
            'class' => 'btn btn-primary',
            'decorators' => [['HtmlTag', ['tag' => 'div', 'openOnly' => true, 'class' => 'form-actions text-center']], 'ViewHelper']]);

        $form->addElement('button', 'cancel_newversion', [
            'label' => 'Annuler',
            'class' => 'btn btn-default',
            'data-dismiss' => 'modal',
            'onclick' => "cancel()",
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]]);

        $form->addDisplayGroup(['comment_newversion', 'confirm_newversion', 'cancel_newversion'], 'newversion');
        $form->getDisplayGroup('newversion')->setDecorators(['FormElements', ['HtmlTag', ['tag' => 'div', 'style' => 'display: none', 'id' => 'newversion-form']]]);

        return $form;
    }

    /**
     * Retourne le formulaire de sélection de volume
     * @param $volumes
     * @param null $default
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getVolumeForm($volumes, $default = null): \Ccsd_Form
    {
        $form = new Ccsd_Form;
        $form->setAttrib('class', 'form-horizontal');
        $form->setDecorators([['ViewScript', ['viewScript' => 'paper/volume_form.phtml']]]);

        // Statut du volume
        $options = ['Hors volume'];
        foreach ($volumes as $volume) {
            $options[$volume->getVid()] = $volume->getNameKey();
        }

        $form->addElement('select', 'vid', [
            'label' => 'Volume',
            'multioptions' => $options,
            'value' => 0
        ]);

        // Boutons : Valider et Annuler
        $form->addElement('submit', 'submit', [
            'label' => 'Valider',
            'class' => 'btn btn-primary',
            'decorators' => ['ViewHelper']
        ]);

        $form->addElement('button', 'cancel', [
            'label' => 'Annuler',
            'class' => 'btn btn-default',
            'decorators' => ['ViewHelper']
        ]);

        if ($default) {
            $form->setDefaults($default);
        }

        return $form;
    }
    /**
     * Build JSON for hidden_cc / hidden_bcc (same shape as public/js/library/es.mail.js addUser).
     */
    private static function recipientHiddenJsonFromSemicolonString(string $semicolonMails): string
    {
        $semicolonMails = trim($semicolonMails);
        if ($semicolonMails === '') {
            return '[]';
        }
        $parts = array_values(array_filter(array_map('trim', explode(';', $semicolonMails))));
        $out = [];
        foreach ($parts as $i => $p) {
            $out[] = [
                'key' => 'paper-modal-init-' . $i,
                'value' => $p,
                'uid' => null,
            ];
        }

        return json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Tag containers + JSON hiddens for CC/BCC (aligned with administrate mail UI).
     *
     * @param Ccsd_Form|Zend_Form_SubForm $form Form or SubForm containing cc/bcc elements
     * @param Ccsd_Form|null $hiddenFieldsForm Form to add hidden fields to (defaults to $form)
     * @throws Zend_Form_Exception
     */
    private static function addMailModalCcBccWithTags(
        $form,
        string $formId,
        string $ccDefaults,
        string $bccDefaults,
        ?Ccsd_Form $hiddenFieldsForm = null
    ): void {
        $targetForm = $hiddenFieldsForm ?? $form;

        // The main recipient of these paper modals, when there is one, is the author: tells the recipients
        // script that a reviewer must not be added in Cc (es.mail.js, anonymity warning)
        $form->getElement('to')?->setAttrib('data-paper-role', Episciences_Acl::ROLE_AUTHOR);

        foreach (['cc' => $ccDefaults, 'bcc' => $bccDefaults] as $field => $defaults) {
            $el = $form->getElement($field);
            if (!$el) {
                continue;
            }
            RecipientFieldDecorator::apply($el, $field, $formId . '-' . $field . '-tags', $formId . '-hidden_' . $field);
            $targetForm->addElement('hidden', 'hidden_' . $field, [
                'id' => $formId . '-hidden_' . $field,
                'value' => self::recipientHiddenJsonFromSemicolonString($defaults),
            ]);
            $el->setValue('');
        }
    }

    /**
     * @param array<string, mixed> $default mail template and paper data (see getStatusFormsTemplates())
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getAcceptanceForm(array $default): \Ccsd_Form
    {
        return self::getDecisionForm($default, 'accept', 'acceptance-form', 'acceptance');
    }

    /**
     * @param array<string, mixed> $default mail template and paper data (see getStatusFormsTemplates())
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getPublicationForm(array $default): \Ccsd_Form
    {
        return self::getDecisionForm($default, 'publish', 'publish-form', 'publication');
    }

    /**
     * @param array<string, mixed> $default mail template and paper data (see getStatusFormsTemplates())
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getRefusalForm(array $default): \Ccsd_Form
    {
        $isCopiedToReviewers = (int)($default[Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS] ?? 0) === 1;
        $bcc = $isCopiedToReviewers
            ? (string)Episciences_Review::forYourInformation($default['id'], Episciences_Acl::ROLE_REVIEWER)
            : '';

        return self::getDecisionForm($default, 'refuse', 'refusal-form', 'refusal', $bcc, self::refusalTemplateElement($default));
    }

    /**
     * Choice between the refusal template and its variants. Null when the journal has no variant.
     *
     * The texts are given to refusal-template-selector.js, which fills in the subject and the message. The posted id
     * only tells which template was chosen, for the history of the paper (see AdministratepaperController::refuseAction()).
     *
     * @param array<string, mixed> $default
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private static function refusalTemplateElement(array $default): ?Ccsd_Form_Element_Select
    {
        $variants = $default['variants'] ?? [];

        if ($variants === []) {
            return null;
        }

        $translator = Zend_Registry::get('Zend_Translate');
        $options = ['' => $translator->translate('Modèle principal')];
        $texts = ['' => ['subject' => (string)$default['subject'], 'body' => (string)$default['body']]];
        $disabled = [];

        foreach ($variants as $variant) {
            $id = $variant['id'];
            $options[$id] = $variant['label'];
            if ($variant['isTranslated']) {
                $texts[$id] = ['subject' => $variant['subject'], 'body' => $variant['body']];
            } else {
                $options[$id] .= ' - ' . $translator->translate('non traduite');
                $disabled[] = $id;
            }
        }

        $element = new Ccsd_Form_Element_Select('refusal_template_id');
        $element->setDisableTranslator(true)
            ->setLabel($translator->translate('Modèle de refus'))
            ->setDescription($translator->translate("Remplace le sujet et le message ci-dessous. Le type de refus du modèle est enregistré dans l'historique de l'article."))
            ->setMultiOptions($options)
            ->setAttribs([
                'aria-describedby' => 'refusal_template_id-help',
                // Otherwise a reloaded page could show a choice that is not the one of the displayed message
                'autocomplete' => 'off',
                'data-templates' => json_encode($texts, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT),
            ]);

        if ($disabled !== []) {
            $element->setAttrib('disable', $disabled);
        }

        $element->getDecorator('Description')->setOption('id', 'refusal_template_id-help');

        return $element;
    }

    /**
     * Form of an editorial decision (acceptance, publication, refusal): the mail sent to the author.
     *
     * @param array<string, mixed> $default mail template and paper data (see getStatusFormsTemplates())
     * @param string $action action of the administratepaper controller; also names the form token
     * @param string $fieldPrefix prefix of the subject and message fields
     * @param string $bcc default Bcc recipients, separated by semicolons
     * @param Zend_Form_Element|null $templateElement choice of the mail template, shown before the subject
     * @throws Zend_Form_Exception
     */
    private static function getDecisionForm(array $default, string $action, string $formId, string $fieldPrefix, string $bcc = '', ?Zend_Form_Element $templateElement = null): \Ccsd_Form
    {
        $docId = (int)$default['id'];
        $form = new Ccsd_Form([
            'class' => 'form-horizontal',
            'action' => (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => $action, 'id' => $docId]),
            'id' => $formId
        ]);

        $csrfName = 'csrf_' . $action . '_' . $docId;
        $form->addElement('hash', $csrfName, ['salt' => 'unique', 'timeout' => 3600]);

        $form->setDecorators([[
            'ViewScript', [
                'viewScript' => '/administratemail/form.phtml'
            ]],
            'FormActions',
            'Form',
            'FormCss',
            'FormJavascript',
            'FormRequired'
        ]);

        $form->addElement('text', 'to', [
            'id' => $formId . '-to',
            'label' => 'À',
            'disabled' => true,
            'value' => $default['author']->getFullName() . ' <' . $default['author']->getEmail() . '>'
        ]);

        $form->addElement('text', 'cc', ['label' => 'Cc', 'id' => $formId . '-cc']);
        $form->addElement('text', 'bcc', ['label' => 'Bcc', 'id' => $formId . '-bcc']);
        self::addMailModalCcBccWithTags($form, $formId, '', $bcc);

        foreach (['from' => 'De', 'reply-to' => 'Répondre à'] as $field => $label) {
            $form->addElement('text', $field, [
                'id' => $formId . '-' . $field,
                'label' => $label,
                'disabled' => true,
                'placeholder' => RVCODE . '@' . DOMAIN,
                'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>'
            ]);
        }

        if ($templateElement !== null) {
            $form->addElement($templateElement);
        }

        $form->addElement(new Ccsd_Form_Element_Text([
            'name' => $fieldPrefix . '-subject',
            'label' => 'Sujet',
            'value' => $default['subject']
        ]));

        $form->addElement(new Ccsd_Form_Element_Textarea([
            'name' => $fieldPrefix . '-message',
            'class' => 'full_mce',
            'label' => 'Message',
            'value' => $default['body']
        ]));

        self::addHiddenDocIdElement($form, $formId, $docId);

        if (!empty($default['coAuthor'])) {
            self::getCoAuthorsForm($default['coAuthor'], $form);
        }

        return $form;
    }

    /**
     * @param $default
     * @param $editors
     * @param $paper
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getAskOtherEditorsForm($default, $editors, $paper): \Ccsd_Form
    {
        $formId = 'ask-other-editors-form';
        $form = new Ccsd_Form([
            'id' => $formId,
            'class' => 'form-horizontal',
            'action' => (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'askothereditors', 'id' => $default['id']])
        ]);

        $askeditors_subform = new Ccsd_Form_SubForm();
        $attachment_subform = new Ccsd_Form_SubForm();

        $attachment_subform->setDecorators([[
            'ViewScript', [
                'viewScript' => '/administratemail/form.phtml',
                'name' => 'attachment',
            ]],
            'FormActions',
            'Form',
            'FormCss',
            'FormJavascript',
            'FormRequired'
        ]);

        $askeditors_subform->setDecorators([
            ['ViewScript', [
                'viewScript' => '/administratepaper/askothereditors_form.phtml',
                'name' => 'askEditors',
                'editors' => $editors,
                'paper' => $paper,
            ]],
            'FormTinymce',
            'FormCss',
            'FormJavascript'
        ]);

        // cc
        $askeditors_subform->addElement('text', 'cc', [
            'label' => 'Cc',
            'id' => $formId . '-cc',
        ]);

        // bcc
        $askeditors_subform->addElement('text', 'bcc', [
            'label' => 'Bcc',
            'id' => $formId . '-bcc',
        ]);

        // Tags + hidden_cc/bcc on parent form (same form id as modal — required by es.mail.js)
        self::addMailModalCcBccWithTags($askeditors_subform, $formId, '', '', $form);

        // from
        $askeditors_subform->addElement('text', 'from', [
            'id' => $formId . '-from',
            'label' => 'De',
            'disabled' => true,
            'placeholder' => RVCODE . '@' . DOMAIN,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        // reply-to
        $askeditors_subform->addElement('text', 'reply-to', [
            'id' => $formId . 'reply-to',
            'label' => 'Répondre à',
            'disabled' => true,
            'placeholder' => RVCODE . '@' . DOMAIN,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        $askeditors_subform->addElement(new Ccsd_Form_Element_Text([
            'name' => 'ask-other-editors-subject',
            'label' => 'Sujet',
            'value' => $default['subject']
        ]));

        $askeditors_subform->addElement(new Ccsd_Form_Element_Textarea([
            'name' => 'ask-other-editors-message',
            'label' => "Message",
            'class' => 'full_mce',
            'value' => $default['body']
        ]));

        $form->addSubForms(['askEditors' => $askeditors_subform, 'attachment' => $attachment_subform]);

        self::addHiddenDocIdElement($form, $formId, $default['id']);
        Episciences_Csrf_Helper::addSessionTokenElement($form);

        return $form;
    }

    /**
     * @param $default
     * @param string $type
     * @param Episciences_Review|null $review
     * @param bool $withAutoReassignment
     * @param int|null $docId
     * @return Ccsd_Form
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getRevisionForm($default, string $type = 'minor', Episciences_Review $review = null, bool $withAutoReassignment = true, int $docId = null): \Ccsd_Form
    {
        $formId = $withAutoReassignment ? $type . '_revision-form' : 'accepted-ask-final-version-form';
        $isRequiredRevisionDeadline = false;

        $minDate = date('Y-m-d');
        $maxDate = Episciences_Tools::addDateInterval($minDate, Episciences_Review::DEFAULT_REVISION_DEADLINE_MAX);

        $isChecked = ($type === 'major') ? 1 : 0;

        if (null !== $review) { // git #123 : Ne jamais réassigner automatiquement les relecteurs, que ce soit pour des demandes de modif mineures ou majeures
            $automaticallyReassignSameReviewers = $review->getSetting(Episciences_Review::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION);
            $isRequiredRevisionDeadline = (bool)$review->getSetting(Episciences_Review::SETTING_TO_REQUIRE_REVISION_DEADLINE);
            if ($type === 'minor') {
                $isChecked = !empty($automaticallyReassignSameReviewers) && in_array(Episciences_Review::MINOR_REVISION_ASSIGN_REVIEWERS, $automaticallyReassignSameReviewers, true);
            } elseif ($type === 'major') {
                $isChecked = !empty($automaticallyReassignSameReviewers) && in_array(Episciences_Review::MAJOR_REVISION_ASSIGN_REVIEWERS, $automaticallyReassignSameReviewers, true);
            }
        }

        $form = new Ccsd_Form([
            'class' => 'form-horizontal',
            'action' => (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'revision', 'id' => $default['id'], 'type' => $type]),
            'id' => $formId
        ]);

        $csrfName = 'csrf_revision_' . $type . '_' . (int)$default['id'];
        $form->addElement('hash', $csrfName, ['salt' => 'unique']);
        $form->getElement($csrfName)->setTimeout(3600);

        $form->setDecorators([[
            'ViewScript', [
                'id' => $formId,
                'viewScript' => '/administratemail/form.phtml'
            ]],
            'FormActions',
            'Form',
            'FormCss',
            'FormJavascript',
            'FormRequired'
        ]);

        // to
        $form->addElement('text', 'to', [
            'id' => $formId . '-to',
            'label' => 'À',
            'disabled' => true,
            'value' => $default['author']->getFullName() . ' <' . $default['author']->getEmail() . '>']);

        // cc
        $form->addElement('text', 'cc', [
            'label' => 'Cc',
            'id' => $formId . '-cc',
        ]);

        // bcc
        $bccDefault = Episciences_Review::forYourInformation($docId);
        $form->addElement('text', 'bcc', [
            'label' => 'Bcc',
            'id' => $formId . '-bcc',
            'value' => $bccDefault,
        ]);

        self::addMailModalCcBccWithTags($form, $formId, '', $bccDefault);

        // from
        $form->addElement('text', 'from', [
            'id' => $formId . '-from',
            'label' => 'De',
            'placeholder' => RVCODE . '@' . DOMAIN,
            'disabled' => true,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        // reply-to
        $form->addElement('text', 'reply-to', [
            'id' => $formId . '-reply-to',
            'label' => 'Répondre à',
            'placeholder' => RVCODE . '@' . DOMAIN,
            'disabled' => true,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        // revision deadline (optional ?)
        $deadlineOptions = [
            'id' => $formId . '-revision-deadline',
            'label' => 'Date limite de réponse',
            'class' => 'form-control',
            'pattern' => '[A-Za-z]{3}',
            'placeholder' => !$isRequiredRevisionDeadline ? Zend_Registry::get('Zend_Translate')->translate('Optionnelle') : Zend_Registry::get('Zend_Translate')->translate('Veuillez préciser une date limite'),
            'attr-mindate' => $minDate,
            'attr-maxdate' => $maxDate
        ];

        if ($isRequiredRevisionDeadline) {
            $deadlineOptions['required'] = true;
        }


        $form->addElement('date', $type . '-revision-deadline', $deadlineOptions);

        $form->addElement('text', $type . '-revision-subject', [
            'id' => $formId . '-revision-subject',
            'label' => 'Sujet',
            'value' => $default['subject']]);

        $form->addElement('textarea', $type . '-revision-message', [
            'id' => $formId . '-revision-message',
            'label' => 'Message',
            'class' => 'full_mce',
            'value' => $default['body']]);

        if ($withAutoReassignment) {
            $checkboxDecorators = [
                'ViewHelper',
                'Description',
                ['Label', ['placement' => 'APPEND', 'class' => $isChecked ? "alert-danger" : "alert-info"]],
                ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9 col-md-offset-3']],
                ['Errors', ['placement' => 'APPEND']]
            ];
            $form->addElement('checkbox', 'auto_reassign', [
                'id' => 'auto_reassign' . $type,
                'label' => "Réassigner les relecteurs à la nouvelle version de l'article",
                'value' => $isChecked,
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]);

        }

        self::addHiddenDocIdElement($form, $formId, $default['id']);

        if (!empty($default['coAuthor'])) {
            self::getCoAuthorsForm($default['coAuthor'], $form);
        }

        return $form;
    }

    /**
     *  assign users (reviewers or editors) to a paper
     * @param $ids
     * @param array $params
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     */
    public static function assign($ids, array $params): bool
    {
        if (empty($ids)) {
            return false;
        }

        // prepare assignment
        if (!array_key_exists('status', $params)) {
            $params['status'] = Episciences_User_Assignment::STATUS_ACTIVE;
        }

        // if there is only one id, insert it into an array for processing
        if (!is_array($ids)) {
            $ids = [$ids];
        }

        foreach ($ids as $uid) {
            $params['uid'] = $uid;
            $oAssignment = new Episciences_User_Assignment($params);
            $oAssignment->save();
        }

        return true;
    }

    /**
     * remove users from a paper (editors or reviewers)
     * @param $ids
     * @param array $params
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     */
    public static function unassign($ids, array $params): bool
    {
        if (empty($ids)) {
            return false;
        }

        // prepare unassignment
        $params['status'] = Episciences_User_Assignment::STATUS_INACTIVE;

        // if there is only one id, insert it into an array for processing
        if (!is_array($ids)) {
            $ids = [$ids];
        }

        foreach ($ids as $uid) {
            $params['uid'] = $uid;
            $oAssignment = new Episciences_User_Assignment($params);
            $oAssignment->save();
        }

        return true;
    }

    /**
     * Delete a paper version from the database, with its files.
     * @param $docid
     * @return bool false when the paper does not exist or the deletion failed
     */
    public static function delete($docid): bool
    {
        $paper = self::get($docid, false);

        if (!$paper instanceof Episciences_Paper) {
            return false;
        }

        try {
            self::deletePaper($paper);
        } catch (Throwable $e) {
            trigger_error(sprintf('Failed to delete paper #%s: %s', $docid, $e->getMessage()));
            return false;
        }

        return true;
    }

    /**
     * Delete a paper version: every row belonging to it (VERSION_TABLES, assignments), the rows shared
     * by every version (PAPER_TABLES) with the last version only, then its files.
     * @throws Throwable when the database purge fails: it is rolled back, nothing is deleted
     */
    public static function deletePaper(Episciences_Paper $paper): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $docId = (int)$paper->getDocid();
        $paperId = (int)$paper->getPaperid();

        // Capture rvcode before deletion for Next.js cache revalidation
        $rvcode = null;
        $journal = Episciences_ReviewsManager::find($paper->getRvid());
        if ($journal !== false) {
            $rvcode = $journal->getCode();
        }

        // Purge every table atomically: a failure mid-way must not leave the paper
        // half-deleted with dangling rows in the remaining tables.
        $db->beginTransaction();
        try {
            $datasetsMetaIds = $db->fetchCol(
                $db->select()
                    ->distinct()
                    ->from(T_PAPER_DATASETS, ['id_paper_datasets_meta'])
                    ->where('doc_id = ?', $docId)
                    ->where('id_paper_datasets_meta IS NOT NULL')
            );

            foreach (self::VERSION_TABLES as $table => $column) {
                $db->delete($table, ["$column = ?" => $docId]);
            }
            self::deleteOrphanDatasetsMeta($db, $datasetsMetaIds);
            self::deleteAssignments($db, $docId);

            if (!self::hasOtherVersions($db, $paperId)) {
                foreach (self::PAPER_TABLES as $table => $column) {
                    $db->delete($table, ["$column = ?" => $paperId]);
                }
            }

            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        Episciences_CommentsManager::getCachePool()->clear();

        // Filesystem and index cleanup happen only after the DB purge is committed
        // (they cannot participate in the transaction).
        if (defined('RVCODE') && defined('REVIEW_FILES_PATH')) {
            Episciences_Tools::deleteDir(self::buildDocumentPath($docId));
        }

        // remove from index
        try {
            SolrIndexing::enqueueDelete($docId);
        } catch (Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage(), LogLevel::CRITICAL);
        }

        // TODO: if published paper, update HAL metadata

        // Enqueue Next.js cache revalidation for deleted article
        if ($rvcode !== null) {
            \Episciences\Next\RevalidationService::enqueueTags($rvcode, [
                "article-{$docId}",
                "articles-{$rvcode}",
            ]);
        }
    }

    /**
     * Delete the dataset metadata no dataset refers to anymore.
     * @param array<int|string> $metaIds metadata of the deleted datasets
     */
    private static function deleteOrphanDatasetsMeta(Zend_Db_Adapter_Abstract $db, array $metaIds): void
    {
        if ($metaIds === []) {
            return;
        }

        $stillUsed = $db->select()
            ->from(T_PAPER_DATASETS, ['id_paper_datasets_meta'])
            ->where('id_paper_datasets_meta IS NOT NULL');

        $db->delete(T_PAPER_DATASETS_META, ['id IN (?)' => $metaIds, "id NOT IN ($stillUsed)"]);
    }

    /**
     * Delete the assignments of a paper version (reviewers, editors, copy editors...),
     * with the invitations hanging off them and their answers,
     * and the temporary reviewers (without an account) no other assignment refers to.
     */
    private static function deleteAssignments(Zend_Db_Adapter_Abstract $db, int $docId): void
    {
        $assignments = $db->fetchAll(
            $db->select()
                ->from(T_ASSIGNMENTS, ['ID', 'UID', 'TMP_USER'])
                ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
                ->where('ITEMID = ?', $docId)
        );

        if ($assignments === []) {
            return;
        }

        $assignmentIds = array_column($assignments, 'ID');
        $tmpUserIds = array_unique(array_column(
            array_filter($assignments, static fn(array $assignment): bool => (int)$assignment['TMP_USER'] === 1),
            'UID'
        ));

        $invitationIds = $db->fetchCol(
            $db->select()->from(T_USER_INVITATIONS, ['ID'])->where('AID IN (?)', $assignmentIds)
        );

        if ($invitationIds !== []) {
            $db->delete(T_USER_INVITATION_ANSWER_DETAIL, ['ID IN (?)' => $invitationIds]);
            $db->delete(T_USER_INVITATION_ANSWER, ['ID IN (?)' => $invitationIds]);
            $db->delete(T_USER_INVITATIONS, ['ID IN (?)' => $invitationIds]);
        }
        $db->delete(T_ASSIGNMENTS, ['ID IN (?)' => $assignmentIds]);

        if ($tmpUserIds !== []) {
            $stillAssigned = $db->select()->from(T_ASSIGNMENTS, ['UID'])->where('TMP_USER = 1');
            $db->delete(T_TMP_USER, ['ID IN (?)' => $tmpUserIds, "ID NOT IN ($stillAssigned)"]);
        }
    }

    /**
     * Whether another version of the paper is still in the database (to be called once the deleted version is gone).
     */
    private static function hasOtherVersions(Zend_Db_Adapter_Abstract $db, int $paperId): bool
    {
        return (bool)$db->fetchOne(
            $db->select()->from(T_PAPERS, [new Zend_Db_Expr('1')])->where('PAPERID = ?', $paperId)->limit(1)
        );
    }

    /**
     * without field DOCUMENT and RECORD
     * @param int $docId
     * @param array|string $cols
     * @return Zend_Db_Select|null
     */


    public static function partialGetQuery(int $docId, array|string $cols = [
        'DOCID',
        'PAPERID',
        'DOI',
        'RVID',
        'VID',
        'SID',
        'UID',
        'STATUS',
        'IDENTIFIER',
        'VERSION',
        'REPOID',
        'TYPE',
        'RECORD',
        'CONCEPT_IDENTIFIER',
        'FLAG',
        'WHEN',
        'PASSWORD',
        'SUBMISSION_DATE',
        'MODIFICATION_DATE',
        'PUBLICATION_DATE',
    ]): ?Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        return $db?->select()
            ->from(['papers' => T_PAPERS], $cols)
            ->where('DOCID = ?', $docId);
    }


    /**
     * fetch a paper object (or false if not found)
     * @param $docId
     * @param bool $withxsl
     * @param int | null $rvId
     * @return bool|Episciences_Paper
     * @throws Zend_Db_Statement_Exception
     */
    public static function get($docId, bool $withxsl = true, int $rvId = null): Episciences_Paper|bool
    {

        $select = self::partialGetQuery((int)$docId, '*');

        if (defined('RVID') && !Ccsd_Tools::isFromCli()) {
            $rvId = RVID;
        }

        if ($rvId) {
            $select?->where('RVID = ?', $rvId);
        }

        $data = $select?->query()->fetch();

        if (!$data) {
            return false;
        }

        $paper = new Episciences_Paper(array_merge($data, ['withxsl' => $withxsl]));
        $paper->loadDataDescriptors();
        $paper->setRevisionDeadline();
        $paper->setConflicts(Episciences_Paper_ConflictsManager::findByPaperId($paper->getPaperid(), $rvId));
        return $paper;
    }

    /**
     * Batch-loads multiple papers by their Solr document IDs in a single DB query,
     * avoiding the N+1 problem that arises when listing papers one by one.
     *
     * Revision deadlines and conflicts are intentionally omitted: they are
     * editorial-workflow data not required during metadata export (e.g. OAI-PMH).
     *
     * @param  int[] $docIds
     * @return array<int, Episciences_Paper> map keyed by docId; absent IDs are omitted
     */
    public static function getByDocIds(array $docIds, bool $withxsl = false): array
    {
        if (empty($docIds)) {
            return [];
        }

        $db   = Zend_Db_Table_Abstract::getDefaultAdapter();
        $rows = $db->select()
            ->from(T_PAPERS)
            ->where('DOCID IN (?)', $docIds)
            ->query()
            ->fetchAll();

        $papers = [];
        foreach ($rows as $data) {
            $paper = new Episciences_Paper(array_merge($data, ['withxsl' => $withxsl]));
            $paper->loadDataDescriptors();
            $papers[(int) $data['DOCID']] = $paper;
        }

        return $papers;
    }

    /**
     * @param $aid
     * @param array $params
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getDeadlineForm($aid, $params = []): \Ccsd_Form
    {
        $form = new Ccsd_Form([
            'action' => (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'savenewdeadline', 'aid' => $aid]),
            'class' => 'form-horizontal',
            'id' => 'deadline-form']);

        $form->addElement('text', 'sender', [
            'label' => 'Expéditeur',
            'class' => 'form-control',
            'disabled' => 'disabled',
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>'
        ]);

        $form->addElement('text', 'recipient', [
            'label' => 'Destinataire',
            'class' => 'form-control',
            'disabled' => 'disabled'
        ]);

        // cc
        $form->addElement('text', 'cc', ['label' => 'CC']);

        // bcc
        $form->addElement('text', 'bcc', ['label' => 'BCC']);

        $form->addElement('date', 'deadline', [
            'label' => 'Date limite de rendu de la relecture',
            'class' => 'form-control',
            'pattern' => '[A-Za-z]{3}'
        ]);
        if (is_array($params) && array_key_exists('rating_deadline_min', $params)) {
            $form->getElement('deadline')->setAttrib('attr-mindate', $params['rating_deadline_min']);
        }
        if (is_array($params) && array_key_exists('rating_deadline_max', $params)) {
            $form->getElement('deadline')->setAttrib('attr-maxdate', $params['rating_deadline_max']);
        }

        // Sujet du message
        $form->addElement('text', 'subject', [
            'label' => 'Sujet',
            'class' => 'form-control'
        ]);

        // Corps du message
        $form->addElement('textarea', 'body', [
            'label' => 'Message',
            'class' => 'form-control',
            'tiny' => true,
            'rows' => 15
        ]);

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        return $form;
    }

    /**
     * @param $aid
     * @param $docId
     * Une invitation est à l'origine de la relecture ? true : oui, false: non
     * @param bool $isUninvited
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getReviewerRemovalForm($aid, $docId, bool $isUninvited = false): \Ccsd_Form
    {
        $action = (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'savereviewerremoval', 'aid' => $aid, 'docid' => $docId]);

        if ($isUninvited) {
            $action .= '&status=' . Episciences_Reviewer::STATUS_UNINVITED;
        }

        $form = new Ccsd_Form([
            'action' => $action,
            'class' => 'form-horizontal',
            'id' => 'reviewer-removal-form'
        ]);

        if (!$isUninvited) {
            $form->addElement('text', 'sender', [
                'label' => 'Expéditeur',
                'class' => 'form-control',
                'disabled' => 'disabled',
                'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>'
            ]);

            $form->addElement('text', 'recipient', [
                'label' => 'Destinataire',
                'class' => 'form-control',
                'disabled' => 'disabled'
            ]);

            // cc
            $form->addElement('text', 'cc', ['label' => 'CC']);

            // bcc
            $form->addElement('text', 'bcc', ['label' => 'BCC']);

            // Sujet du message
            $form->addElement('text', 'subject', [
                'label' => 'Sujet',
                'class' => 'form-control'
            ]);

            // Corps du message
            $form->addElement('textarea', 'body', [
                'label' => 'Message',
                'class' => 'form-control',
                'tiny' => true,
                'rows' => 15
            ]);

        } else {
            $form->addElement('note', 'note', [
                'value' => ''
            ]);

        }

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        return $form;
    }

    /**
     * @param $docid
     * @param $editors
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getReassignmentForm($docid, $editors): \Ccsd_Form
    {
        $form = new Ccsd_Form([
            'action' => (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'savereassignment', 'docid' => $docid]),
            'class' => 'form-horizontal',
            'id' => 'paper-reassignment-form'
        ]);

        $form->addElement('select', 'editor', [
            'label' => 'Rédacteur',
            'multiOptions' => $editors
        ]);

        $form->addElement('text', 'sender', [
            'label' => 'Expéditeur',
            'class' => 'form-control',
            'disabled' => 'disabled',
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>'
        ]);

        $form->addElement('text', 'recipient', [
            'label' => 'Destinataire',
            'class' => 'form-control',
            'disabled' => 'disabled'
        ]);

        // Sujet du message
        $form->addElement('text', 'subject', [
            'label' => 'Sujet',
            'class' => 'form-control'
        ]);

        // Corps du message
        $form->addElement('textarea', 'body', [
            'label' => 'Message',
            'class' => 'form-control',
            'tiny' => true,
            'rows' => 15
        ]);

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        return $form;

    }

    /**
     * fetch an array of mail templates for paper status forms
     * (
     * accept, publish, decline, revision request, ask other editors,
     * waiting for author sources, waitingAuthorFormatting, reviewFormattingDeposed, ceAcceptFinalVersion
     * )
     * @param Episciences_Paper $paper
     * @param Episciences_User $contributor
     * @param $other_editors
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Exception
     */
    public static function getStatusFormsTemplates(Episciences_Paper $paper, Episciences_User $contributor, $other_editors, array $options = []): array
    {
        $templates = [];

        $languages = Episciences_Tools::getLanguages();

        $contributorLocale = $contributor->getLangueid(true);

        // see gitlab #402
        $locale = (Episciences_Tools::getLocale() !== $contributorLocale) ? Episciences_Review::getDefaultLanguage() : $contributorLocale;

        if (!array_key_exists($locale, $languages)) {
            $locale = key($languages);
        }

        $mail = new Episciences_Mail('UTF-8');
        $mail->setDocid($paper->getDocid());
        $translator = Zend_Registry::get('Zend_Translate');

        // mail is going to be sent to contributor:
        // only show completed ratings, and remove criteria contributor is not allowed to see
        $ratings = $paper->getRatings(null, Episciences_Rating_Report::STATUS_COMPLETED, $contributor);
        $ratings_string = '';

        // prepare ratings string tag for template inclusion
        if ($ratings) {
            foreach ($ratings as $rating) {
                $reviewer = $paper->getReviewer($rating->getUid());
                if (!$reviewer) {
                    continue;
                }
                $ratings_string .= '<p style="border-bottom: 1px solid #999">';
                $ratings_string .= ucfirst($translator->translate('reviewer', $locale));
                $ratings_string .= ' ' . $reviewer->getAlias($paper->getDocid());
                $ratings_string .= '</p>';

                $partial = new Zend_View();
                $partial->locale = $locale;
                $partial->report = $rating;
                $partial->docid = $paper->getDocid();
                $partial->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
                $ratings_string .= $partial->render('partials/paper_report_mail_version.phtml');
                $ratings_string = str_replace(array(chr(13), chr(10)), '', $ratings_string);
            }
        }

        // templates keys
        $template_keys = [
            'publish' => Episciences_Mail_TemplatesManager::TYPE_PAPER_PUBLISHED_AUTHOR_COPY,
            'refuse' => Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED,
            'minorRevision' => Episciences_Mail_TemplatesManager::TYPE_PAPER_MINOR_REVISION_REQUEST,
            'majorRevision' => Episciences_Mail_TemplatesManager::TYPE_PAPER_MAJOR_REVISION_REQUEST,
        ];

        // accept paper (or request final version)
        $template_keys['accept'] = (!$paper->isTmp())
            ? Episciences_Mail_TemplatesManager::TYPE_PAPER_ACCEPTED
            : Episciences_Mail_TemplatesManager::TYPE_PAPER_ACCEPTED_TMP_VERSION;

        // ask other editors
        if (!empty($other_editors)) {
            $template_keys['askOtherEditors'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_ASK_OTHER_EDITORS;
        }

        // waiting for sources author template key
        $template_keys['waitingAuthorSources'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_SOURCES_AUTHOR_COPY;
        // waiting for author formatting template key
        $template_keys['waitingAuthorFormatting'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_FORMATTING_AUTHOR_COPY;
        // review formatting deposed key
        $template_keys['reviewFormattingDeposed'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_REVIEW_FORMATTING_DEPOSED_AUTHOR_COPY;
        // ready to publish
        $template_keys['ceAcceptFinalVersion'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_ACCEPTED_FINAL_VERSION_AUTHOR_COPY;
        $template_keys['acceptedAskAuthorFinalVersion'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_ACCEPTED_ASK_FINAL_AUTHORS_VERSION;
        // accepted - waiting for authors validation
        $template_keys['acceptedAskAuthorValidation'] = Episciences_Mail_TemplatesManager::TYPE_PAPER_FORMATTED_BY_JOURNAL_WAITING_AUTHOR_VALIDATION;

        $loadedTemplates = Episciences_Mail_TemplatesManager::findManyByKeys(
            array_values($template_keys),
            RVCODE
        );

        foreach ($template_keys as $template_name => $template_key) {
            $oTemplate = $loadedTemplates[$template_key] ?? new Episciences_Mail_Template();
            $oTemplate->setLocale($locale);
            $oTemplate->loadTranslations();

            $templates[$template_name] = [
                'id' => $paper->getDocid(),
                'subject' => $oTemplate->getSubject(),
                'body' => $oTemplate->getBody(),
                'author' => $contributor,
                'coAuthor' => $paper->getCoAuthors()
            ];

            if ($template_name === 'refuse') {
                $templates[$template_name]['variants'] = self::getRefusalVariants($locale);
            }

            if (
                $template_name === 'refuse' &&
                isset($options[Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS])
            ) {
                $templates[$template_name][Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS] = $options[Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS];
            }
        }

        $lostLoginLink = self::buildLostLoginUrl();

        $lostLoginTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ];

        $defaultTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $contributor->getScreenName(),
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $contributor->getUsername(),
            Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $contributor->getFullName(),
        ];

        $tags = array_merge($mail->getTags(), [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
            Episciences_Mail_Tags::TAG_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paper->getSubmission_date(), $locale),
            Episciences_Mail_Tags::TAG_PAPER_URL => self::buildPublicPaperUrl($paper->getDocid()),
            Episciences_Mail_Tags::TAG_PAPER_RATINGS => $ratings_string,
            Episciences_Mail_Tags::TAG_PAPER_REPO_URL => $paper->getDocUrl()
        ]);


        foreach ($templates as $name => &$template) {

            if ($name === 'waitingAuthorFormatting') {

                $site = self::buildBaseUrl();
                $ceRessourcesUrl = sprintf('%s%spublic/', $site, PREFIX_URL);
                $ceRessourcesUrl .= sprintf('%s_episciences.zip',RVCODE);

                $paperSubmissionDate = date('Y-m-d', strtotime($paper->getSubmission_date())); // Current version
                $doi = $paper->getDoi();

                $volumeId = $paper->getVid();
                $sectionId = $paper->getSid();
                $volume = null;
                $section = null;
                $sectionName = '';
                $volumeName = '';
                $volBiblioRef = '';

                if ($volumeId) {
                    $volume = Episciences_VolumesManager::find($volumeId);
                    if ($volume) {
                        $volBiblioRef = !$volume->getBib_reference() ? $translator->translate('Aucune', $locale) : $volume->getBib_reference();
                        $volumeName = $volume->getName($locale);
                    }
                } else {
                    $volumeName = $translator->translate('Hors volume', $locale);
                    $volBiblioRef = $translator->translate('Aucune', $locale);
                }


                if ($sectionId) {
                    $section = Episciences_SectionsManager::find($sectionId);
                    if ($section) {
                        $sectionName = $section->getNameKey($locale);
                    }
                } else {
                    $sectionName = $translator->translate('Hors rubrique', $locale);
                }

                $lastRevisionDateIso = date('Y-m-d', strtotime($paper->getWhen())); // latest version
                $revisionsDate = $paper->buildRevisionDates($locale); // all versions
                $revisionsDateIso = $paper->buildRevisionDates(); // all versions in ISO format
                $paperPosition = $paper->getPaperPositionInVolume(); // position of paper in volume
                $acceptanceDate = $paper->getAcceptanceDate();

                $addTags = array_merge($defaultTags, [
                    Episciences_Mail_Tags::TAG_PAPER_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paperSubmissionDate, $locale),
                    Episciences_Mail_Tags::TAG_PAPER_SUBMISSION_DATE_ISO => $paperSubmissionDate,
                    Episciences_Mail_Tags::TAG_LAST_REVISION_DATE_ISO => $lastRevisionDateIso,
                    Episciences_Mail_Tags::TAG_LAST_REVISION_DATE => Episciences_View_Helper_Date::Date($lastRevisionDateIso, $locale),
                    Episciences_Mail_Tags::TAG_REVISION_DATES => !empty($revisionsDate) ? $revisionsDate : $translator->translate('Aucune', $locale),
                    Episciences_Mail_Tags::TAG_REVISION_DATES_ISO => !empty($revisionsDate) ? $revisionsDateIso : $translator->translate('Aucune', $locale),
                    Episciences_Mail_Tags::TAG_ACCEPTANCE_DATE => $acceptanceDate ? Episciences_View_Helper_Date::Date($acceptanceDate, $locale) : $translator->translate('Aucune', $locale),
                    Episciences_Mail_Tags::TAG_ACCEPTANCE_DATE_ISO => $acceptanceDate ? date('Y-m-d', strtotime($acceptanceDate)) : $translator->translate('Aucune', $locale),
                    Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                    Episciences_Mail_Tags::TAG_DOI => $doi ?: $translator->translate('Aucun', $locale),
                    Episciences_Mail_Tags::TAG_VOLUME_ID => $volumeId,
                    Episciences_Mail_Tags::TAG_VOLUME_NAME => $volumeName,
                    Episciences_Mail_Tags::TAG_VOLUME_NUMBER => $volume?->getVol_num() ?: $translator->translate('Aucun', $locale),
                    Episciences_Mail_Tags::TAG_VOLUME_YEAR => $volume?->getVol_year() ?: $translator->translate('Aucune', $locale),
                    Episciences_Mail_Tags::TAG_VOLUME_TYPE => $volume?->getVol_type() ?: $translator->translate('Aucun', $locale),
                    Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF => $volBiblioRef,
                    Episciences_Mail_Tags::TAG_SECTION_ID => $paper->getSid(),
                    Episciences_Mail_Tags::TAG_SECTION_NAME => $sectionName,
                    Episciences_Mail_Tags::TAG_PAPER_POSITION_IN_VOLUME => !empty($paperPosition) ? $paperPosition : $translator->translate('Aucun', $locale),
                    Episciences_Mail_Tags::TAG_CURRENT_YEAR => date('Y'),
                    Episciences_Mail_Tags::TAG_REVIEW_CE_RESOURCES_URL =>$ceRessourcesUrl,
                    Episciences_Mail_Tags::TAG_VOLUME_EDITORS => ($volume && $volume->formatEditors()) ? $volume->formatEditors() : $translator->translate('Aucun', $locale)
                ]);

            } elseif ($name === 'askOtherEditors') { // SCREEN_NAME and FULL_NAME tags can't have a default value for Ask Other Editors template, since there are multiple recipients
                $addTags = [
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME,
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME,
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME
                ];

            } else {
                $addTags = $defaultTags;
            }

            $tags = [...$tags, ...$addTags, ...$lostLoginTags];


            $template = self::replaceTemplateTags($template, $tags);

            if ($name === 'refuse') {
                // Here, as $tags changes with the next templates
                $template['variants'] = array_map(static fn(array $variant): array => self::replaceTemplateTags($variant, $tags), $template['variants']);
            }
        }

        return $templates;
    }

    /**
     * Subject and body of a template, with the values of the tags
     *
     * @param array<string, mixed> $template
     * @param array<string, mixed> $tags
     * @return array<string, mixed>
     */
    private static function replaceTemplateTags(array $template, array $tags): array
    {
        if ($template['subject']) {
            $template['subject'] = Ccsd_Tools::clear_nl(str_replace(array_keys($tags), array_values($tags), $template['subject']));
        }

        if ($template['body']) {
            // a template customised by the journal is already HTML: its line breaks are not converted
            // HTML of the mail editor: the names and the title are shown as text
            $template['body'] = HtmlBody::render($template['body'], HtmlBody::escapeTextTagsForEditor($tags));
        }

        return $template;
    }

    /**
     * Variants of the refusal template of the current journal
     *
     * @param string $locale language of the mail
     * @return list<array{id: int, label: string, subject: string, body: string, isTranslated: bool}>
     * @throws Zend_Exception
     */
    private static function getRefusalVariants(string $locale): array
    {
        $manager = new TemplateVariantManager(Zend_Db_Table_Abstract::getDefaultAdapter());
        $translator = Zend_Registry::get('Zend_Translate');
        $variants = [];

        foreach ($manager->findForJournal(Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED, (int)RVID) as $template) {
            $template->setLocale($locale);
            $template->loadTranslations();

            $label = (string)($template->getName(Episciences_Tools::getLocale()) ?: $template->getName());
            $refusalType = $template->getRefusalType();
            if ($refusalType !== null) {
                $label .= ' (' . $translator->translate($refusalType->labelKey()) . ')';
            }

            $subject = (string)$template->getSubject();
            $body = (string)$template->getBody();
            $variants[] = [
                'id' => (int)$template->getId(),
                'label' => $label,
                'subject' => $subject,
                'body' => $body,
                // A language can be added to the journal after the variant
                'isTranslated' => $subject !== '' && $body !== '',
            ];
        }

        return $variants;
    }

    /**
     * Met à jour l'UID de l'utilisateur
     * @param int $oldUid : l'UID à supprimer
     * @param int $newUid : Nouvel UID
     * @return int : le nombre de lignes affectées
     * @throws Zend_Db_Adapter_Exception
     */
    public static function updateUid(int $oldUid = 0, int $newUid = 0): int
    {

        if ($oldUid === 0 || $newUid === 0) {
            return 0;
        }
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $data['UID'] = (int)$newUid;
        $where['UID = ?'] = (int)$oldUid;
        return $db->update(T_PAPERS, $data, $where);

    }

    /**
     * Update the contributor (owner) of a paper across all versions.
     *
     * @param int $paperId The PAPERID (applies to all versions of the article)
     * @param int $newUid  The UID of the new contributor
     * @return bool True if at least one row was updated
     */
    public static function updateContributor(int $paperId, int $newUid): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $affectedRows = $db->update(
            T_PAPERS,
            [
                'UID' => $newUid,
                'MODIFICATION_DATE' => new Zend_Db_Expr('NOW()')
            ],
            ['PAPERID = ?' => $paperId]
        );
        return $affectedRows > 0;
    }

    /**
     * Rename the identifier of the versions of a paper, in its journal only.
     * The same document can be submitted to several journals, or as another paper: those are left untouched.
     *
     * @param string $old
     * @param string $new
     * @param int $paperId the paper whose versions are renamed
     * @param int $rvId the journal of the paper
     * @return bool|int the number of renamed rows, false on error
     */
    public static function renameIdentifier($old, $new, int $paperId, int $rvId)
    {
        try {
            if (!is_string($old) || !is_string($new) || $paperId <= 0 || $rvId <= 0) {
                return false;
            }
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $data['IDENTIFIER'] = $new;
            $where['IDENTIFIER = ?'] = $old;
            $where['PAPERID = ?'] = $paperId;
            $where['RVID = ?'] = $rvId;
            return $db->update(T_PAPERS, $data, $where);
        } catch (Exception $e) {
            return false;
        }

    }

    /**
     * Number of versions of a paper in its journal that renameIdentifier() would rename (dry run)
     *
     * @param string $identifier
     * @param int $paperId
     * @param int $rvId
     * @return int 0 without a paper or a journal, or on error
     */
    public static function countIdentifier(string $identifier, int $paperId, int $rvId): int
    {
        if ($paperId <= 0 || $rvId <= 0) {
            return 0;
        }

        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $select = $db->select()
                ->from(T_PAPERS, [new Zend_Db_Expr('COUNT(*)')])
                ->where('IDENTIFIER = ?', $identifier)
                ->where('PAPERID = ?', $paperId)
                ->where('RVID = ?', $rvId);
            return (int)$db->fetchOne($select);
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * Updates a paper from its repository: its record and version, then its files, linked data, enrichment,
     * authors, licence and HAL / OpenAIRE data.
     * PAPERS.DOCUMENT is then rebuilt (step "jsonDocument"), even when nothing changed: a previous update may
     * have saved the data but failed to rebuild it.
     * Once the record is loaded, each step runs on its own: a failure is reported as a warning
     * (Episciences_Submit::runPostSaveStep()) and does not stop the following steps, nor the update of the record.
     *
     * @param Episciences_Paper $paper
     * @param list<string>|null $failedSteps receives the names of the steps that failed
     * @param-out list<string> $failedSteps
     * @param bool $refreshHalTei HAL papers: read the TEI from HAL again instead of the cached one,
     *                            so that metadata edited on HAL without a new version (fundings, affiliations) are seen;
     *                            when HAL does not return it, the step "halData" fails
     * @param bool $refreshJsonDocument rebuild PAPERS.DOCUMENT; false for the callers
     *                                  that rebuild it themselves right after
     * @param bool $syncAuthors latest version: update the stored authors from the contributors of the repository,
     *                          otherwise from the new record (ORCID and affiliations kept, see
     *                          Episciences_Paper_Authors_Repository::syncFromPaper()); false for the batch scripts,
     *                          which only insert the authors of the record when the paper has none
     * @param string|null $recordSource receives the fallback source the record was read from (DataCite for arXiv)
     *                                  when the OAI-PMH server of the repository is unavailable, null otherwise
     * @param-out string|null $recordSource
     * @return int number of affected rows
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Exception the record could not be loaded from the repository nor from its fallback source, or not saved
     */

    public static function updateRecordData(
        Episciences_Paper $paper,
        ?array &$failedSteps = null,
        bool $refreshHalTei = false,
        bool $refreshJsonDocument = true,
        bool $syncAuthors = true,
        ?string &$recordSource = null
    ): int
    {
        $failedSteps = [];
        $recordSource = null;
        $docId = $paper->getDocId();

        if (!$docId) {
            return 0;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $params = self::getPaperParams($docId);

        if (!$params) {
            return 0;
        }

        $context = self::initializeContext($params);
        $recordData = self::fetchRecordData($context); // as well as updating the version from the original archive
        $recordSource = $recordData['source'] ?? null;

        // before the linked data, licence, authors and funding steps, which all read the TEI of this version
        $halTeiRefreshFailed = $refreshHalTei
            && Episciences_Repositories::isFromHalRepository((int)$context['repoId'])
            && !Episciences_Hal_TeiCacheManager::refresh(self::halTeiSourceOf($context));
        $record = self::cleanRecord($recordData['record'], $context['repoId']);
        $enrichment = $recordData['enrichment'];
        // The record already loaded, if any: the files and the linked data hooks do not load it again
        $response = $recordData['response'] ?? [];
        $hasContributors = isset($enrichment[Episciences_Repositories_Common::CONTRIB_ENRICHMENT]);

        if (!$syncAuthors) {
            unset($enrichment[Episciences_Repositories_Common::CONTRIB_ENRICHMENT]);
        }

        $affectedRows = Episciences_Submit::runPostSaveSteps($paper, [
            'hookFilesProcessing' => static fn(): int => self::updateRecordDataProcessFilesHook($context, $enrichment, $response),
            // HAL linked data: the TEI read again from HAL, unless it was just refreshed above
            'linkedData' => static fn(): int => self::processLinkedDataOrDatasets($paper, $context, $response, !$refreshHalTei),
            'enrichmentProcess' => static fn(): int => Episciences_Submit::storeEnrichmentOrFail($paper, $enrichment),
        ], $failedSteps);

        // Before the authors step, which reads the authors from the new record
        $affectedRows += $db?->update(T_PAPERS, ['RECORD' => $record, 'VERSION' => $context['version']], ['DOCID = ?' => $context['docId']]);

        $affectedRows += Episciences_Submit::runPostSaveSteps($paper, [
            // before the HAL step, which completes the stored authors from the TEI
            // The contributors of the repository, synchronized by the enrichment step, win over the record
            'authors' => static fn(): int => self::processAuthors($context, $syncAuthors && !$hasContributors),
            'licence' => static fn(): int => self::processLicence($context, 0),
            'halData' => static fn(): int => self::processHalData($context, $halTeiRefreshFailed),
            'openAireData' => static fn(): int => self::processOpenAireData($context),
        ], $failedSteps);

        if ($refreshJsonDocument) {
            self::refreshJsonDocumentAfterRecordUpdate((int)$context['docId'], $failedSteps);
        }

        if ($affectedRows > 0) {
            // After the record and its satellite tables are saved: the worker reads them at sending time.
            // A no-op unless automatic updates are on and the DOI of the paper is registered at Crossref.
            CrossrefDeposit::enqueueUpdate((int)$context['paperId']);
        }

        return $affectedRows;
    }

    /**
     * PAPERS.DOCUMENT is built from the record and from its satellite tables (authors, fundings, licence, ...)
     * that updateRecordData() has just written: rebuild it, so that the API does not keep serving the former data.
     * A failure is reported like the other steps: the record itself is updated.
     *
     * @param list<string> $failedSteps
     * @param-out list<string> $failedSteps
     */
    private static function refreshJsonDocumentAfterRecordUpdate(int $docId, array &$failedSteps): void
    {
        try {
            $refreshed = self::updateJsonDocumentData($docId);
        } catch (Throwable $e) {
            trigger_error(sprintf('DOCUMENT refresh failed for docid %d: %s: %s', $docId, $e::class, $e->getMessage()), E_USER_WARNING);
            $refreshed = false;
        }

        if (!$refreshed) {
            $failedSteps[] = 'jsonDocument';
        }
    }

    private static function initializeContext(array $params): array
    {
        return [
            'docId' => $params['DOCID'],
            'identifier' => Episciences_Paper::stripRefusedSuffix((string)$params['IDENTIFIER']),
            'repoId' => (int)$params['REPOID'],
            'version' => (float)$params['VERSION'],
            'paperId' => (int)$params['PAPERID'],
            'doi' => trim($params['DOI'] ?? ''),
            'status' => (int)$params['STATUS'],
        ];
    }

    /**
     * @param array $context
     * @return array
     * @throws Exception
     */

    private static function fetchRecordData(array &$context): array
    {
        $repoIdentifier = Episciences_Repositories::getIdentifier(
            $context['repoId'], $context['identifier'], $context['version']
        );

        $response = Episciences_Repositories::callHook('hookApiRecords', [
            'identifier' => $context['identifier'],
            'repoId' => $context['repoId'],
            'version' => $context['version']
        ]);

        if (!empty($response['record'])) {

            // version form repository
            $hookedVersion = Episciences_Repositories::callHook('hookVersion', [
                'identifier' => $context['identifier'],
                'repoId' => $context['repoId'],
                'response' => $response
            ]);

            if (isset($hookedVersion['version'])) {
                $context['version'] = (float)$hookedVersion['version'];
            }

            // The files hook reuses the loaded record instead of requesting it again
            return ['record' => $response['record'], 'enrichment' => $response['enrichment'] ?? [], 'response' => $response];
        }

        $baseUrl = Episciences_Repositories::getBaseUrl($context['repoId']);
        if ($baseUrl) {
            $oai = OaiAccess::createClient($baseUrl, (int)$context['repoId']);
            $source = null;

            try {
                $record = $oai->getRecord($repoIdentifier);
            } catch (Ccsd_Error $oaiError) {
                // Same fallback as the submission: the record of the fallback source (DataCite for arXiv) has the
                // shape of the OAI-PMH one; the next update reads the repository again once it answers
                $fallback = OaiAccess::loadFallback($oaiError, (int)$context['repoId'], (string)$context['identifier']);
                if ($fallback === null) {
                    throw $oaiError;
                }
                $record = $fallback['record'];
                $source = $fallback['source'];
            }

            $type = Episciences_Tools::xpath($record, '//dc:type');

            $enrichment = [];
            if (!empty($type)) {
                $enrichment[Episciences_Repositories_Common::RESOURCE_TYPE_ENRICHMENT] = $type;
            }

            return ['record' => $record, 'enrichment' => $enrichment, 'source' => $source];
        }

        return ['record' => '', 'enrichment' => []];
    }

    /**
     * @param string $record
     * @param int $repoId
     * @return string
     */

    private static function cleanRecord(string $record, int $repoId): string
    {
        if ($record === '') {
            return $record;
        }

        // Before the default namespace is stripped below, while the record is still well-formed XML:
        // some repositories (e.g. arXiv, HAL) accept line breaks in titles, stored on a single line
        $record = TitleNormalizer::normalize($record);

        $record = preg_replace('#xmlns="(.*)"#', '', $record);

        if ($repoId === (int)Episciences_Repositories::CWI_REPO_ID) {
            $record = Episciences_Repositories_Common::checkAndCleanRecord($record);
        }

        $result = Episciences_Repositories::callHook('hookCleanXMLRecordInput', [
            'record' => $record,
            'repoId' => $repoId
        ]);

        return $result['record'] ?? $record;
    }

    /**
     * @param Episciences_Paper $paper
     * @param array<string, mixed> $context
     * @param array<string, mixed> $response repository record already loaded by fetchRecordData(), if any
     * @param bool $refreshHalTei HAL papers: read the TEI from HAL again (see Episciences_Submit::datasetsProcessing())
     * @return int number of rows affected by this step
     * @throws Exception the linked data could not be loaded or stored
     */

    private static function processLinkedDataOrDatasets(
        Episciences_Paper $paper, array $context, array $response = [], bool $refreshHalTei = false
    ): int
    {
        if (Episciences_Repositories::handlesOwnEnrichment((int)$context['repoId'])) {
            $hookParams = [
                'repoId' => $context['repoId'],
                'identifier' => $context['identifier'],
                'docId' => $context['docId']
            ];

            if ($response !== []) {
                $hookParams['response'] = $response;
            }

            $hookData = Episciences_Repositories::callHook('hookLinkedDataProcessing', $hookParams);
            return (int)($hookData['affectedRows'] ?? 0);
        }

        // the version the record is updated to, which may be newer than the paper version (fetchRecordData())
        return Episciences_Submit::datasetsProcessing($paper, $refreshHalTei, self::halTeiSourceOf($context));
    }

    /**
     * HAL document version the record is updated to: the TEI refreshed and read by updateRecordData()
     *
     * @param array<string, mixed> $context
     */
    private static function halTeiSourceOf(array $context): HalTeiSource
    {
        return new HalTeiSource((int)$context['repoId'], (string)$context['identifier'], (int)$context['version']);
    }

    /**
     * @param array $context
     * @param int $affectedRows
     * @return int
     */

    private static function processLicence(array $context, int $affectedRows): int
    {
        // The license of the other repositories comes from the enrichment (enrichmentProcess step)
        if (!Episciences_Paper_LicenceManager::hasLicenceApi($context['repoId'])) {
            return $affectedRows;
        }

        return self::updateRecordDataProcessLicence(
            $context['repoId'], $context['identifier'], $context['version'], $context['docId'], $affectedRows
        );
    }

    /**
     * HAL papers: authors from the HAL TEI and HAL funding
     *
     * @param array<string, mixed> $context
     * @param bool $teiRefreshFailed the TEI was to be read again from HAL, which did not return it
     * @return int number of rows affected by this step
     */

    /**
     * Stored authors: updated from the record just saved (latest version only), or only inserted when missing
     *
     * @param array<string, mixed> $context
     * @return int number of rows affected by this step
     * @throws Zend_Db_Exception
     * @throws JsonException
     */
    private static function processAuthors(array $context, bool $syncAuthors): int
    {
        if (!$syncAuthors) {
            return Episciences_Paper_Authors_Repository::verifyExistOrInsertOrFail((int)$context['docId'], $context['paperId']);
        }

        $paper = self::get((int)$context['docId'], false);

        if (!$paper instanceof Episciences_Paper) {
            return 0;
        }

        // A former version does not change the authors of the latest one, but a paper without authors gets them
        return $paper->isLatestVersion()
            ? Episciences_Paper_Authors_Repository::syncFromPaperOrFail($paper)
            : Episciences_Paper_Authors_Repository::verifyExistOrInsertOrFail((int)$context['docId'], $context['paperId']);
    }

    private static function processHalData(array $context, bool $teiRefreshFailed = false): int
    {
        if ((string)$context['repoId'] !== Episciences_Repositories::HAL_REPO_ID) {
            return 0;
        }

        if ($teiRefreshFailed) {
            // the cached TEI, if any, may hide the metadata edited on HAL: the user is asked to try again
            throw new RuntimeException(sprintf('HAL TEI of %s (version %s) could not be read again from HAL', $context['identifier'], $context['version']));
        }

        // Not caught: the step reports an unexpected payload or a cache failure
        return self::updateRecordDataHal($context['paperId'], $context['identifier'], $context['version'], 0);
    }

    /**
     * Published papers with a DOI: ORCID and funding from OpenAIRE
     *
     * @param array<string, mixed> $context
     * @return int number of rows affected by this step
     */

    private static function processOpenAireData(array $context): int
    {
        $isEligibleRepo = in_array((string)$context['repoId'], [
            Episciences_Repositories::ARXIV_REPO_ID,
            Episciences_Repositories::ZENODO_REPO_ID,
            Episciences_Repositories::HAL_REPO_ID,
            Episciences_Repositories::BIO_RXIV_ID,
            Episciences_Repositories::MED_RXIV_ID,
        ], true);

        if (empty($context['doi']) || $context['status'] !== Episciences_Paper::STATUS_PUBLISHED || !$isEligibleRepo) {
            return 0;
        }

        // Not caught: the step reports an unexpected payload or a cache failure
        return self::updateRecordDataCallOpenAireTools($context['doi'], $context['paperId'], 0);
    }

    /**
     * @param int $docId
     * @return mixed
     */
    private static function getPaperParams(int $docId): mixed
    {
        if (!$docId) {
            return null;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_PAPERS, ['DOCID', 'IDENTIFIER', 'REPOID', 'VERSION', 'PAPERID', 'STATUS', 'DOI'])
            ->where('DOCID = ?', $docId);
        return $db->fetchRow($select);
    }

    /**
     * met à jour la version d'un article
     * @param Episciences_Paper $paper
     * @param int $newVersion
     * @return int|string
     */
    public static function updateVersion(Episciences_Paper $paper, int $newVersion)
    {
        try {
            if ((int)$newVersion <= 0) {
                return false;
            }
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $data['VERSION'] = (int)$newVersion;
            $where['IDENTIFIER = ?'] = $paper->getIdentifier();
            $where['VERSION = ?'] = (int)$paper->getVersion();
            $where['REPOID = ?'] = $paper->getRepoid();
            return $db->update(T_PAPERS, $data, $where);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Return latest article version
     * Same journal scope as get(): the current journal outside the command line, else $rvId when given.
     * @param $paperId
     * @param bool $withTmpVersions
     * @param int|null $rvId journal of the paper (command line only)
     * @return Episciences_Paper | null
     * @throws Zend_Db_Statement_Exception
     */
    public static function getLastPaper($paperId, bool $withTmpVersions = false, ?int $rvId = null): ?Episciences_Paper
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_PAPERS)
            ->where('PAPERID = ?', $paperId);

        if (defined('RVID') && !Ccsd_Tools::isFromCli()) {
            $rvId = RVID;
        }

        if ($rvId) {
            $select->where('RVID = ?', $rvId);
        }

        if (!$withTmpVersions) {
            $select
                ->where('REPOID != ?', 0);
        }

        $select
            ->order('WHEN DESC');
        $result = $select->query()->fetch();

        if (!$result) {
            return null;
        }

        return new Episciences_Paper($result);
    }

    /**
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getReviewFormattingDeposedForm(array $default): \Zend_Form
    {
        $form = self::getModalPaperStatusCommonForm(
            $default,
            'reviewFormattingDeposed',
            'review-formatting-deposed-form'
        );
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'reviewformattingdeposed', 'id' => $default['id']]));
        return $form;
    }

    /**
     * @param array $default
     * @param string $prefix element id prefix (e.g. authorSourcesRequest-to)
     * @param string $formElementId HTML id on &lt;form&gt; (used for CC/BCC tag containers and hidden_* fields)
     * @param bool $displayDeadlineElement
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private static function getModalPaperStatusCommonForm(
        array $default,
        string $prefix,
        string $formElementId,
        bool $displayDeadlineElement = false
    ): \Zend_Form {
        $form = new Ccsd_Form([
            'class' => 'form-horizontal',
            'id' => $formElementId,
        ]);

        $id = $default['id'] ?? 0;
        $csrfName = sprintf('csrf_%s_%s', $prefix,(int)$id);
        $form->addElement('hash', $csrfName, ['salt' => 'unique']);
        $form->getElement($csrfName)->setTimeout(3600);
        Episciences_Csrf_Helper::addSessionTokenElement($form);


        $subjectStr = 'Subject';
        $messageStr = 'Message';

        $form->setDecorators([[
            'ViewScript', [
                'viewScript' => '/administratemail/form.phtml'
            ]],
            'FormActions',
            'Form',
            'FormCss',
            'FormJavascript',
            'FormRequired'
        ]);

        // to
        $form->addElement('text', 'to', [
            'id' => $prefix . '-to',
            'label' => 'À',
            'disabled' => true,
            'value' => $default['author']->getFullName() . ' <' . $default['author']->getEmail() . '>']);

        // cc
        $form->addElement('text', 'cc', [
            'label' => 'Cc',
            'id' => $prefix . '-cc',
        ]);

        // bcc
        $form->addElement('text', 'bcc', [
            'label' => 'Bcc',
            'id' => $prefix . '-bcc',
        ]);

        self::addMailModalCcBccWithTags($form, $formElementId, '', '');

        // from
        $form->addElement('text', 'from', [
            'id' => $prefix . '-from',
            'label' => 'De',
            'disabled' => true,
            'placeholder' => RVCODE . '@' . DOMAIN,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        // reply-to
        $form->addElement('text', 'reply-to', [
            'id' => $prefix . '-reply-to',
            'label' => 'Répondre à',
            'disabled' => true,
            'placeholder' => RVCODE . '@' . DOMAIN,
            'value' => Episciences_Auth::getFullName() . ' <' . Episciences_Auth::getEmail() . '>']);

        if ($displayDeadlineElement) {

            $review = Episciences_ReviewsManager::find(RVID);
            $isRequiredRevisionDeadline = (bool)$review->getSetting(Episciences_Review::SETTING_TO_REQUIRE_REVISION_DEADLINE);

            $subjectStr = '-revision-subject'; // see /public/js/administratepaper/view.js
            $messageStr = '-revision-message';
            $minDate = date('Y-m-d');
            $maxDate = Episciences_Tools::addDateInterval($minDate, Episciences_Review::DEFAULT_REVISION_DEADLINE_MAX);

            $deadlineFieldOptions = [
                    'id' => $prefix . '-revision-deadline',
                    'label' => 'Date limite de réponse',
                    'class' => 'form-control',
                    'pattern' => '[A-Za-z]{3}',
                    'placeholder' => !$isRequiredRevisionDeadline ? Zend_Registry::get('Zend_Translate')->translate('Optionnelle') : Zend_Registry::get('Zend_Translate')->translate('Veuillez préciser une date limite'),
                    'attr-mindate' => $minDate,
                    'attr-maxdate' => $maxDate
            ];

            if ($isRequiredRevisionDeadline) {
                $deadlineFieldOptions['required'] = true;
            }

            $form->addElement('date', $prefix . '-revision-deadline', $deadlineFieldOptions );

        }

        $form->addElement(new Ccsd_Form_Element_Text([
            'name' => $prefix . $subjectStr,
            'id' => $prefix . $subjectStr,
            'label' => 'Sujet',
            'value' => $default['subject']
        ]));

        $form->addElement(new Ccsd_Form_Element_Textarea([
            'name' => $prefix . $messageStr,
            'id' => $prefix . $messageStr,
            'class' => 'full_mce',
            'label' => 'Message',
            'value' => $default['body']
        ]));

        return self::addHiddenDocIdElement($form, $prefix, $default['id']);
    }

    /**
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getCeAcceptFinalVersionForm(array $default): \Zend_Form
    {
        $form = self::getModalPaperStatusCommonForm(
            $default,
            'ceAcceptFinalVersionRequest',
            'ready-to-publish-form'
        );
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'copyeditingacceptfinalversion', 'id' => $default['id']]));
        return $form;
    }

    /**
     * retourne le formulaire de demande des sources auteur
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getWaitingForAuthorSourcesForm(array $default): \Zend_Form
    {

        $form = self::getModalPaperStatusCommonForm(
            $default,
            'authorSourcesRequest',
            'waiting-for-author-sources-form'
        );
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'waitingforauthorsources', 'id' => $default['id']]));

        return $form;
    }

    /**
     * retourne le formulaire de demande de la mise en forme de l'auteur (version finale)
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public static function getWaitingForAuthorFormatting(array $default): \Zend_Form
    {

        $form = self::getModalPaperStatusCommonForm(
            $default,
            'authorFormattingRequest',
            'waiting-for-author-formatting-form'
        );
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'waitingforauthorformatting', 'id' => $default['id']]));
        return $form;
    }

    /**
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Form_Exception
     * @throws Zend_Exception
     */
    public static function getAcceptedAskAuthorFinalVersionForm(array $default): \Zend_Form
    {
        $type = self::ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE;
        $formId = $type . '-form';
        $formAction = (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper' , 'action' => 'acceptedaskauhorfinalversion', 'id' => $default['id'], 'type' => $type ]);
        $form = self::getModalPaperStatusCommonForm($default, $type, $formId, true);
        $form->setAction($formAction);
        return $form;
    }

    /**
     * @param array $default
     * @return Zend_Form
     * @throws Zend_Form_Exception
     * @throws Zend_Exception
     */
    public static function getAcceptedAskAuthorValidationForm(array $default): \Zend_Form
    {
        $formId = 'accepted-ask-author-validation-form';
        $formAction = (new Episciences_View_Helper_Url())->url(['controller' => 'administratepaper', 'action' => 'acceptedaskauthorvalidation', 'id' => $default['id']]);
        $form = self::getModalPaperStatusCommonForm($default, 'acceptedAskAuthorValidation', $formId);
        $form->setAction($formAction);
        return $form;
    }

    /**
     * Move every version of a paper, in its journal, to a section
     * @param int $paperId
     * @param int $rvId
     * @param int $sid 0 = no section
     * @return int the number of updated rows
     */
    public static function updateSection(int $paperId, int $rvId, int $sid): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        return $db->update(T_PAPERS, ['SID' => $sid], ['PAPERID = ?' => $paperId, 'RVID = ?' => $rvId]);
    }

    /**
     * @param string $doi
     * @param int $paperId
     * @return int
     */
    public static function updateDoi(string $doi, int $paperId): int
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $where['PAPERID = ?'] = $paperId;
        $values = ['DOI' => $doi];

        try {
            $resUpdate = $db->update(T_PAPERS, $values, $where);
        } catch (Zend_Db_Adapter_Exception $exception) {
            error_log($exception->getMessage());
            error_log('Error updating DOI ' . $doi . ' for paperId ' . $paperId);
            $resUpdate = 0;
        }
        return $resUpdate;
    }

    /** OpenAire Metrics
     * @param string $limitDateTime empty for current year
     * @param string $registrationDateTime empty for current year
     * @return false|int
     * @throws Zend_Db_Statement_Exception
     */
    public static function getSubmittedPapersCountAfterDate(string $limitDateTime = '', string $registrationDateTime = '')
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if ($limitDateTime === '') {
            $limitDateTime = date('Y') . '-01-01 00:00:00';
        }

        if ($registrationDateTime === '') {
            $registrationDateTime = date('Y') . '-01-01 00:00:00';
        }

        $select = $db->select()
            ->from(T_PAPERS, [new Zend_Db_Expr("COUNT('DOCID') AS NbSubmissions")])
            ->from(T_USERS, null)
            ->where(T_PAPERS . '.SUBMISSION_DATE >= ?', $limitDateTime)
            ->where(T_PAPERS . '.UID = ' . T_USERS . '.UID');

        $select->where('REGISTRATION_DATE >= ?', $registrationDateTime);

        $result = $select->query()->fetch();

        if (!$result) {
            return false;
        }

        return (int)$result['NbSubmissions'];
    }

    /**
     * @return false|int
     * @throws Zend_Db_Statement_Exception
     */
    public static function getPublishedPapersCount()
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_PAPERS, [new Zend_Db_Expr("COUNT('DOCID') AS NbPublished")])
            ->where(T_PAPERS . '.STATUS = ' . Episciences_Paper::STATUS_PUBLISHED);

        $result = $select->query()->fetch();

        if (!$result) {
            return false;
        }

        return (int)$result['NbPublished'];
    }

    /**
     * @param array $coAuthors
     * @param Ccsd_Form $form
     * @return void
     * @throws Zend_Form_Exception
     */
    public static function getCoAuthorsForm(array $coAuthors, Ccsd_Form $form): void
    {
        // Get co-authors emails for the hidden field
        $strMail = self::getCoAuthorsMails($coAuthors);
        $strMail = substr($strMail, 0, -1);

        // Use IDs that match the JavaScript in view.js (copycoauthor, coauthormail)
        $form->addElement('hidden', 'coauthormail', [
            'id' => 'coauthormail',
            'value' => $strMail
        ]);
        // Label uses original French key - Zend_Form translates automatically
        $form->addElement('checkbox', 'copycoauthor', [
            'id' => 'copycoauthor',
            'label' => "Envoyer une copie de ce message aux co-auteur",
            'decorators' => [
                'ViewHelper',
                ['Label', ['placement' => 'APPEND']],
                ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9 col-md-offset-3']]
            ],
            'value' => '1'  // Checked by default - co-authors receive a copy
        ]);
    }

    /**
     * @param array $coAuthors
     * @return string
     */
    public static function getCoAuthorsMails(array $coAuthors): string
    {
        $strMail = '';
        foreach ($coAuthors as $coAuthor) {
            /** @var Episciences_User $coAuthor */
            $strMail .= "<" . $coAuthor->getEmail() . '>';
            $strMail .= ";";
        }
        return $strMail;
    }

    /**
     * @param string $date
     * @return bool
     */
    private static function compareToCurrentTime(string $date): bool
    {
        return strtotime($date) < time();
    }

    /**
     * @return string
     */
    public static function getEarliestPublicationDate(): string
    {
        define('EPD', 'earliestPublicationDate');

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()
            ->from(T_PAPERS, [new Zend_Db_Expr("MIN(PUBLICATION_DATE) AS " . EPD)])
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);

        try {
            $result = $select->query()->fetch();
        } catch (Zend_Db_Statement_Exception $exception) {
            $result = '';
        }

        if (!$result) {
            $result[EPD] = '';
        }

        return $result[EPD];
    }

    /**
     * @param array $array
     * @return array
     * @deprecated
     */
    private static function fromSequentialArrayToAssoc(array $array): array
    {

        $list = [];
        $currentDocId = null;
        $allConflicts = [];

        foreach ($array as $arrayVals) {

            if ($currentDocId !== $arrayVals['DOCID']) {
                $currentDocId = $arrayVals['DOCID'];
                $allConflicts = []; // Collect all conflicts by docId
            }

            $currentOtherVals = [];
            $currentConflictVals = [];
            foreach ($arrayVals as $key => $val) {

                if (in_array($key, Episciences_Paper_Conflict::TABLE_COLONES, true)) {
                    $currentConflictVals[$key] = $val;
                } else {
                    $currentOtherVals[$key] = $val;
                }

            }

            $allConflicts[] = $currentConflictVals;

            $list[$currentDocId] = $currentOtherVals;
            $list[$currentDocId]['conflicts'] = $allConflicts;

        }

        return $list;
    }


    public static function getAllStatus(int $byRvId = null, string $order = null, array $without = Episciences_Paper::OTHER_STATUS_CODE): array
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $statusQuery = $db
            ->select()
            ->distinct()
            ->from(T_PAPERS, ['STATUS'])
            ->where('STATUS NOT IN (?)', $without);

        if ($byRvId) {
            $statusQuery->where('RVID = ? ', $byRvId);
        }

        if ($order) {
            // ZF1 Zend_Db_Select::order() ignores a second argument; the direction must
            // be part of the column expression, otherwise the sort is silently dropped.
            $direction = (strtoupper((string)$order) === 'DESC') ? 'DESC' : 'ASC';
            $statusQuery->order('STATUS ' . $direction);
        }

        return $db->fetchCol($statusQuery);

    }

    /**
     * @param array $option
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    public static function getAffiliationsForm(array $option = []): \Ccsd_Form
    {

        $form = new Ccsd_Form;

        $form->setAttrib('id', 'form-affi-authors');
        $form->setAction((new Episciences_View_Helper_Url())->url(['controller' => 'paper', 'action' => 'addaffiliationsauthor']));
        $affiliationInfo = [
            'id' => 'affiliations',
            'label' => 'Affiliation(s)',
            'description' => Ccsd_Tools::translate('Affiliation en texte libre ou issue du ') . "<a target='_blank' rel='noopener' href='https://ror.org/'>ROR</a>",
            'display' => 'advanced',
        ];
        $affiliationInfo['value'] = [];
        if (isset($option['affiliations'])) {
            foreach ($option['affiliations'] as $value) {
                $affiliationInfo['value'][] = $value;
            }
        }
        $form->addElement('multiTextSimple', 'affiliations', $affiliationInfo);
        if (isset($option['acronymList'])) {
            $form->addElement('hidden', 'affiliationAcronym', ['value' => $option['acronymList']]);
        } else {
            $form->addElement('hidden', 'affiliationAcronym');
        }
        // Button : validate
        $form->addElement('submit', 'submit-affiliation-author', [
            'label' => 'Valider',
            'class' => 'btn btn-primary',
            'decorators' => ['ViewHelper']
        ]);

        // index of the author in the json author from db -> they're sorted same way
        if (isset($option['idAuthor'])) {
            $form->addElement('hidden', 'id-author-in-json', ['id' => 'id-edited-affi-author', 'name' => 'id-edited-affi-author', 'value' => $option['idAuthor']]);
        } else {
            $form->addElement('hidden', 'id-author-in-json', ['id' => 'id-edited-affi-author', 'name' => 'id-edited-affi-author']);
        }


        $form->addElement('hidden', 'paperid', ['id' => 'paper-id-authors', 'name' => 'paper-id-authors', 'value' => $option['paperid']]);
        // name of the edited author: the list may change before the form is saved
        $form->addElement('hidden', 'authorfullname', ['id' => 'author-fullname', 'value' => $option['authorFullname'] ?? '']);
        $form->addElement('hidden', 'authororcid', ['id' => 'author-orcid', 'value' => $option['authorOrcid'] ?? '']);
        Episciences_Csrf_Helper::addSessionTokenElement($form);


        foreach ($form->getElements() as $element) {

            if ($element->getDecorator('HtmlTag')) {
                $element->getDecorator('HtmlTag')->setOption("class", "col-md-12");
                break; // found
            }

        }

        return $form;

    }

    /**
     * @param Episciences_Paper $paper
     * @return array
     */
    public static function getAuthorsData(Episciences_Paper $paper): array
    {
        $enrichedAuthor = $paper->getAuthors();
        $language = $paper->getMetadata('language') ?? 'en';
        $abstract = $paper->getAbstract($language, true);
        $googleScholarData = [];
        if (!empty($enrichedAuthor)) {
            foreach ($enrichedAuthor as $author) {
                $googleScholarData[]['citation_author'] = $author['fullname'];
                if (array_key_exists('orcid', $author)) {
                    $googleScholarData[array_key_last($googleScholarData)]['citation_author_orcid'] = $author['orcid'];
                }
                if (array_key_exists('affiliation', $author)) {
                    foreach ($author['affiliation'] as $affiliation) {
                        $googleScholarData[array_key_last($googleScholarData)]['citation_author_institution'][] = $affiliation['name'];
                    }
                }
            }
        } else {
            $authors = $paper->getMetadata('authors');
            if ($authors) {
                if (is_array($authors)) {
                    foreach ($authors as $author) {
                        $googleScholarData[]['citation_author'] = $author;
                    }
                } else {
                    $googleScholarData[]['citation_author'] = $authors;
                }
            }
        }

        return $googleScholarData;
    }

    public static function headMetaData(Episciences_Paper $paper): array
    {
        $language = $paper->getMetadata('language') ?? 'en';
        $title = $paper->getTitle($language, true);
        $id = $paper->getDocid();
        $url = APPLICATION_URL . '/' . $id;
        $pdf = $url . '/pdf';
        $abstract = $paper->getAbstract($language, true);
        $allTitles = $paper->getAllTitles();
        $listLang = [];
        foreach ($allTitles as $lang => $title) {
            if (Zend_Locale::isLocale($lang)) {
                if ($lang === $language) {
                    (!empty($listLang)) ? array_unshift($listLang, Episciences_Tools::translateToICU($lang)) : $listLang[] = Episciences_Tools::translateToICU($lang);
                } else {
                    $listLang[] = Episciences_Tools::translateToICU($lang);
                }
            }
        }
        $keywords = $paper->getMetadata('subjects');
        $allKeywords = [];
        $journal = RVNAME;
        $doi = $paper->getDoi();
        if (is_array($keywords) && !empty($keywords)) {
            foreach ($keywords as $word) {
                if (is_array($word)) {
                    foreach ($word as $wordLang => $itemWord) {
                        $allKeywords[] = $itemWord;
                    }
                } else {
                    $allKeywords[] = $word;
                }

            }
        } elseif ($keywords) {
            $allKeywords[] = $keywords;
        }

        $volume = '';

        if ($paper->getVid()) {
            $key = 'volume_' . $paper->getVid() . '_title';
            $volume = Episciences_VolumesManager::translateVolumeKey($key, $language);
        }

        $section = "";
        if ($paper->getSid()) {
            /* @var $oSection Episciences_Section */
            $oSection = Episciences_SectionsManager::find($paper->getSid());
            if ($oSection) {
                $section = $oSection->getName('en', true);
            }
        }
        $journalSettings = Zend_Registry::get('reviewSettings');
        $eissn = "";
        $issn = "";
        if (isset($journalSettings[Episciences_Review::SETTING_ISSN]) && $journalSettings[Episciences_Review::SETTING_ISSN] !== '') {
            $eissn = $journalSettings[Episciences_Review::SETTING_ISSN];
        }
        if (isset($journalSettings[Episciences_Review::SETTING_ISSN_PRINT]) && $journalSettings[Episciences_Review::SETTING_ISSN_PRINT] !== '') {
            $issn = $journalSettings[Episciences_Review::SETTING_ISSN_PRINT];
        }
        $arxivId = '';
        if ($paper->getRepoid() === (int)Episciences_Repositories::ARXIV_REPO_ID) {
            $arxivId = $paper->getIdentifier();
        }
        $authors = self::getAuthorsData($paper);

        $contributor = new Episciences_User();
        $contributor->findWithCAS($paper->getUid());
        return [
            'dc' => [
                'creator' => $authors,
                'language' => $language,
                'title' => $title,
                'type' => 'journal',
                'identifier' => ['id' => $id, 'url' => $url, 'pdf' => $pdf, 'doi' => $doi],
                'abstract' => $abstract,
                'keywords' => $allKeywords,
                'date' => $paper->getPublication_date(),
                'relation' => $journal,
                'volume' => $volume,
                'publisher' => 'Episciences.org'
            ],
            'og' => [
                'title' => $title,
                'type' => "article",
                'article' => [
                    "published_time" => $paper->getPublication_date(),
                    "modified_time" => $paper->getModification_date(),
                    "author" => $authors,
                    "tag" => $allKeywords
                ],
                'locale' => $listLang,
                'url' => $url,
                'image' => APPLICATION_URL . '/img/episciences_logo_1081x1081.jpg',
                'description' => $abstract,
                'site_name' => "Episciences"

            ],
            'header' => [
                'description' => $abstract,
                'keywords' => $allKeywords,
            ],
            'citation' => [
                'journal_title' => $journal,
                'author' => $authors,
                'title' => $title,
                'publication_date' => $paper->getPublication_date(),
                'volume' => $volume,
                'issue' => $section,
                'doi' => $doi,
                'fulltext_world_readable' => "",
                'pdf_url' => $pdf,
                'issn' => ["eissn" => $eissn, 'issn' => $issn],
                'arxiv_id' => $arxivId,
                'language' => $language,
                'article_type' => "Research Article",
                'keywords' => $allKeywords,
                // contents of the citation_funder_source meta tags, one per funding naming its funder
                'fundings' => array_map(
                    static fn(\Episciences\Paper\Funding\FundingReference $reference): string => (string)$reference->toCitationFunderSource(),
                    \Episciences\Paper\Funding\FundingReferenceFactory::withFunder($paper->getFundingReferences())
                ),
//                'abstract' => $abstract,

            ],
            "socialMedia" =>
                [
                    "twitter" =>
                        [
                            "card" => "summary_large_image",
                            "site" => "@episciences",
                            "creator" => [
                                $contributor->getSocialMedias()
                            ],
                            "title" => $title,
                            "description" => $abstract,
                            "image" => APPLICATION_URL . '/img/episciences_logo_1081x1081.jpg',
                            "image:alt" => 'Episciences Logo'
                        ]
                ]
        ];
    }

    public static function getOnlyActivatedRepositoriesLabels(int $byRvId = RVID): array
    {

        $without = [Episciences_Paper::STATUS_DELETED, Episciences_Paper::STATUS_REMOVED];

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $result = [];

        $statusQuery = $db
            ->select()
            ->distinct()
            ->where('STATUS NOT IN (?)', $without)
            ->from(T_PAPERS, ['REPOID']);

        if ($byRvId) {
            $statusQuery->where('RVID = ? ', $byRvId);
        }


        foreach ($db->fetchCol($statusQuery) as $repoId) {

            $label = Episciences_Repositories::getLabel($repoId);

            $result['repo-' . $repoId] = $label;
        }

        natcasesort($result);

        return $result;

    }

    /**
     * @param Zend_Db_Select $select
     * @param array $values
     * @return Zend_Db_Select
     */
    private static function applyRepositoriesFilter(Zend_Db_Select $select, array $values = []): Zend_Db_Select
    {

        $repoIds = [];

        foreach ($values as $value) {
            $repoIds[] = str_replace('repo-', '', $value);
        }

        $select->where('REPOID in (?)', $repoIds);

        return $select;

    }

    /**
     * Is the decision-suggestion filter available in the current context?
     *
     * Editors' decision suggestions are confidential and only meaningful on the paper management
     * lists. The other lists that share the filter form show the current user's own papers
     * ("paper/submitted") or the papers they review ("paper/ratings"), where exposing the pending
     * suggestion would be both pointless and a disclosure.
     *
     * Single source of truth for showing the form element (Episciences_View_Helper_PaperFilter)
     * and for applying it to the query, so the two cannot drift apart.
     *
     * @return bool
     */
    public static function isSuggestionFilterAllowed(): bool
    {
        $request = Zend_Controller_Front::getInstance()->getRequest();

        return $request !== null
            && $request->getControllerName() === self::SUGGESTION_FILTER_CONTROLLER
            && Episciences_Auth::isAllowedToManagePaper();
    }

    /**
     * @param Zend_Db_Select $select
     * @param array<int, int|string>|string $values
     * @return Zend_Db_Select
     */
    private static function applySuggestionFilter(Zend_Db_Select $select, array|string $values): Zend_Db_Select
    {
        return $select->where(
            'DOCID IN (?)',
            self::getPapersWithPendingSuggestionQuery(self::sanitizeSuggestionTypes($values))
        );
    }

    /**
     * Turns raw filter input into a list of known suggestion types.
     * Anything unknown is dropped, so an arbitrary PAPER_COMMENTS.TYPE cannot be filtered on.
     *
     * @param array<int, int|string>|string $values
     * @return int[]
     */
    private static function sanitizeSuggestionTypes(array|string $values): array
    {
        $values = is_array($values) ? $values : [$values];

        if (in_array(self::ANY_SUGGESTION_FILTER, $values, true)) {
            return Episciences_CommentsManager::$suggestionTypes;
        }

        return array_values(
            array_intersect(array_map('intval', $values), Episciences_CommentsManager::$suggestionTypes)
        );
    }

    /**
     * Papers of the current review with a pending decision suggestion (among $types)
     *
     * @param int[] $types
     * @return Zend_Db_Select
     */
    private static function getPapersWithPendingSuggestionQuery(array $types): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        return $db->select()
            ->from(['c' => T_PAPER_COMMENTS], ['DOCID'])
            ->join(['p' => T_PAPERS], 'c.DOCID = p.DOCID', [])
            ->where('p.RVID = ?', RVID)
            ->where('p.STATUS NOT IN (?)', self::getFinalizedStatusForSuggestions())
            ->where(self::getPendingSuggestionCondition($types));
    }

    /**
     * SQL condition matching a pending suggestion of one of $types, each type carrying its own
     * "already acted upon" status exclusions. Matches nothing when no known type is given.
     *
     * @param int[] $types
     * @return string
     */
    private static function getPendingSuggestionCondition(array $types): string
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $conditions = [];
        foreach ($types as $type) {
            $condition = $db->quoteInto('c.TYPE = ?', $type);

            $actedUponStatus = self::getActedUponStatusForSuggestionType($type);
            if (!empty($actedUponStatus)) {
                $condition .= ' AND ' . $db->quoteInto('p.STATUS NOT IN (?)', $actedUponStatus);
            }

            $conditions[] = "($condition)";
        }

        // No known suggestion type left: the filter must exclude everything, not match everything.
        return empty($conditions) ? '1 = 0' : implode(' OR ', $conditions);
    }

    /**
     * Statuses for which a decision suggestion is no longer "pending" (paper already finalized)
     * @return int[]
     */
    private static function getFinalizedStatusForSuggestions(): array
    {
        return [
            Episciences_Paper::STATUS_PUBLISHED,
            Episciences_Paper::STATUS_REFUSED,
            Episciences_Paper::STATUS_DELETED,
            Episciences_Paper::STATUS_REMOVED,
            Episciences_Paper::STATUS_OBSOLETE,
            Episciences_Paper::STATUS_ABANDONED
        ];
    }

    /**
     * Statuses of a paper that has received an acceptance decision (Episciences_Paper::ACCEPTED_SUBMISSIONS
     * plus the downstream validation/publication statuses it doesn't include)
     * @return int[]
     */
    private static function getPostAcceptanceStatuses(): array
    {
        return array_merge(
            Episciences_Paper::ACCEPTED_SUBMISSIONS,
            [
                Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
                Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION
            ]
        );
    }

    /**
     * Statuses indicating that a decision suggestion of the given type has already been acted upon.
     *
     * A suggestion stops being pending as soon as the editor in chief has taken a decision, whether
     * that decision follows the suggestion or not: moving the paper past acceptance, or asking the
     * author for revisions, settles all three suggestion types.
     *
     * @param int $type
     * @return int[]
     */
    private static function getActedUponStatusForSuggestionType(int $type): array
    {
        return match ($type) {
            Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION,
            Episciences_CommentsManager::TYPE_SUGGESTION_REFUS,
            Episciences_CommentsManager::TYPE_SUGGESTION_NEW_VERSION => array_merge(
                [Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION, Episciences_Paper::STATUS_WAITING_FOR_MAJOR_REVISION],
                self::getPostAcceptanceStatuses()
            ),
            default => [],
        };
    }

    /**
     * @param int $rvId
     * @param int $limit
     * @return array
     */
    public static function getAcceptedPapersByRvid(int $rvId, int $limit = 200): array
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $select = $db->select()
            ->from(T_PAPERS)->where('STATUS IN (?)', Episciences_Paper::ACCEPTED_SUBMISSIONS)
            ->where('RVID = ?', $rvId)
            ->order('MODIFICATION_DATE DESC')
            ->limit($limit);

        return $db->fetchAssoc($select);
    }

    /**
     * @param array $row
     * @return void
     */
    private static function addAnswersDate(array &$row): void
    {
        $invitationAid = Episciences_User_AssignmentsManager::findById($row['INVITATION_AID']);
        $answer = Episciences_User_InvitationAnswersManager::findById($invitationAid->getInvitation_id());
        // this date is overwritten by the last action
        $row['INVITATION_DATE'] = $invitationAid->getWhen();
        $row['ANSWER_DATE'] = $answer ? $answer->getAnswer_date() : null;
    }

    /**
     * @param $docId
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    public static function getCoAuthors($docId): array
    {
        //get coauthors
        $coAuthors = Episciences_User_AssignmentsManager::findAll(['ITEMID' => $docId, 'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR]);
        $coAuthorsList = [];
        foreach ($coAuthors as $coAuthor) {
            $coAuthorUser = new Episciences_User();
            $coAuthorUser->findWithCAS($coAuthor->getUid());
            $coAuthorsList[$coAuthorUser->getUid()] = $coAuthorUser;
        }
        return $coAuthorsList;
    }

    /**
     * Dispatches invitations into one bucket per assignment status.
     *
     * Every entry received is classified: this method neither deduplicates nor merges anything.
     * getInvitations() is responsible for handing over a single entry per invitation -- a reviewer
     * invited twice on the same paper legitimately yields two entries here.
     *
     * @param string|string[]|null $status status(es) to keep, null keeps everything
     * @param array<int|string, array<int, array<string, mixed>>> $invitations invitations per reviewer key
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function sortInvitations($status, array $invitations = []): array
    {

        $result = [
            Episciences_User_Assignment::STATUS_ACTIVE => [],
            Episciences_User_Assignment::STATUS_PENDING => [],
            Episciences_User_Assignment::STATUS_INACTIVE => [],
            Episciences_User_Assignment::STATUS_EXPIRED => [],
            Episciences_User_Assignment::STATUS_CANCELLED => []
        ];

        foreach ($invitations as $invitation_list) {
            foreach ($invitation_list as $invitation) {

                $assignmentStatus = $invitation['ASSIGNMENT_STATUS'];

                // If the invitation has expired, its status changes to "expired."
                $effectiveStatus = (
                        $assignmentStatus === Episciences_User_Assignment::STATUS_PENDING &&
                        self::compareToCurrentTime($invitation['EXPIRATION_DATE'])
                )
                        ? Episciences_User_Assignment::STATUS_EXPIRED
                        : $assignmentStatus;

                // Filter by status: if statuses are passed as parameters
                // and the current status is not among them, move on to the next one
                if (!self::matchesStatusFilter($effectiveStatus, $status)) {
                    continue;
                }

                $result[$effectiveStatus][] = $invitation;
            }
        }

        return $result;

    }

    /**
     * @param Episciences_user $reviewer
     * @param $docId
     * @param $rvId
     * @param $isTmpUser
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private static function reviewerProcess(Episciences_user $reviewer, $docId, $rvId, $isTmpUser): array
    {

        return [
            'alias' => ($reviewer instanceof \Episciences_Reviewer) ? $reviewer->getAlias($docId) : null,
            'fullname' => $reviewer->getFullName(),
            'screenname' => $reviewer->getScreenName(),
            'username' => $reviewer->getUsername(),
            'email' => $reviewer->getEmail(),
            'hasRoles' => !$isTmpUser && $reviewer->hasRoles($reviewer->getUid(), $rvId),
            'isCasUserValid' => (bool)$reviewer->getValid(),
            // Public identifier of the profile link; a temporary reviewer has no account
            'uuid' => $isTmpUser ? null : $reviewer->getUuid(),
        ];

    }

    /**
     * @param Zend_Form $currentForm
     * @param string $formPrefix
     * @param int $docId
     * @return Zend_Form
     * @throws Zend_Form_Exception
     */

    private static function addHiddenDocIdElement(Zend_Form $currentForm, string $formPrefix, int $docId): \Zend_Form
    {

        $currentForm->addElement('hidden', 'docid', [
            'id' => $formPrefix . '-hdocid-' . $docId,
            'value' => $docId
        ]);

        return $currentForm;

    }

    /**
     * @return array
     * @throws JsonException
     */
    private static function fetchPapersWithNoConflictsConfirmation(): array
    {

        if (!Zend_Registry::get('isCoiEnabled')) {
            return [];
        }

        $result = [0]; // The obligation to confirm the absence of a conflict

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $paperIds = Episciences_Paper_ConflictsManager::fetchSelectedCol('paper_id', [
            'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'],
            'by' => Episciences_Auth::getUid()
        ]);


        if (!empty($paperIds)) {

            $sql = $db->select()
                ->from(T_PAPERS, ['DOCID'])
                ->where('PAPERID IN (?)', $paperIds)
                ->where('RVID = ?', RVID);


            $result = $db->fetchCol($sql);


        }

        return $result;

    }

    /**
     * @param int $paperId
     * @param array $recipients
     * @param int|null $rvId journal used for role checks; required in CLI where the RVID constant is not defined
     * @param array|null $journalSettings settings of the journal; read from the registry ('reviewSettings') when null
     * @return void
     */
    public static function keepOnlyUsersWithoutConflict(int $paperId, array &$recipients = [], ?int $rvId = null, ?array $journalSettings = null): void
    {

        $isCoiEnabled = false;


        try {
            $journalSettings ??= Zend_Registry::get('reviewSettings');
            $isCoiEnabled = isset($journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED]) && (int)$journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED] === 1;
        } catch (Zend_Exception $e) {
            trigger_error($e->getMessage());
        }


        if ($isCoiEnabled) {

            $cUidS = Episciences_Paper_ConflictsManager::fetchSelectedCol('by', ['answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'], 'paper_id' => $paperId]);
            /** @var Episciences_User $recipient */

            foreach ($recipients as $recipient) {

                if ($recipient->hasOnlyAdministratorRole($rvId)) {
                    continue;
                }

                $rUid = $recipient->getUid();

                if (!in_array($rUid, $cUidS, false)) {
                    unset($recipients[$rUid]);
                }
            }

        }


    }


    /**
     * @param $docId
     * @return string
     */
    public static function buildDocumentPath(int $docId): string
    {
        return REVIEW_FILES_PATH . $docId;
    }


    public static function getJsonDocumentByDocId(int $docid)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()->from(T_PAPERS, ['DOCUMENT'])->where('DOCID = ?', $docid);
        return $db->fetchOne($select);
    }

    public static function updateJsonDocumentData(int $docId): bool
    {
        $paper = self::get($docId, false);

        if (!$paper) {
            return false;
        }

        try {
            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $toJson = $paper->toJson();

            // Keep the stored document rather than wiping it when generation fails
            if ($toJson === null) {
                return false;
            }

            $str = sprintf('UPDATE `PAPERS` set `DOCUMENT` = %s  WHERE DOCID = %s;', $db->quote($toJson), $docId);
            $db->query($str)->closeCursor();
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
            return false;
        }

        // invalidate the getJsonV2 metadata cache entry (up to CACHE_EXPIRE_METADATA_PUBLISHED = 31 days)
        // so callers going through Episciences_Paper::get('json', 2) don't keep serving the stale DOCUMENT
        Episciences_Paper::deleteMetadataCache((int)$paper->getPaperid(), 'getJsonV2');

        return true;
    }

    /**
     * @param int $paperId
     * @param array|string $identifier
     * @param float $version
     * @param int $affectedRows
     * @return int
     * @throws JsonException
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private static function updateRecordDataHal(int $paperId, array|string $identifier, float $version, int $affectedRows): int
    {
        $affectedRows += Episciences_Paper_AuthorsManager::enrichAffiOrcidFromTeiHalInDB(Episciences_Repositories::HAL_REPO_ID, $paperId, $identifier, $version);
        //FUNDING, from the TEI the author enrichment above has just fetched and cached
        $affectedRows += Episciences_Paper_ProjectsManager::enrichHalFundingFromTei($paperId, (string) $identifier, (int) $version);
        return $affectedRows;
    }

    /**
     * @param array|string $doiTrim
     * @param int $paperId
     * @param int $affectedRows
     * @return int
     */
    private static function updateRecordDataCallOpenAireTools(array|string $doiTrim, int $paperId, int $affectedRows): int
    {
        $oaClient = \Episciences\Api\OpenAireApiClient::create();
        $response = $oaClient->fetchPublication($doiTrim, $paperId);

        if ($response === null) {
            // Network or API error — nothing was cached; skip enrichment for this paper.
            return $affectedRows;
        }

        // --- Creator / ORCID enrichment ---
        [, , $creatorItem] = $oaClient->getCreatorCacheItem($doiTrim);
        if (!$creatorItem->isHit()) {
            $oaClient->putCreatorInCache($response, $doiTrim);
            [, , $creatorItem] = $oaClient->getCreatorCacheItem($doiTrim);
        }
        $affectedRows += $oaClient->insertOrcidAuthorFromCache($creatorItem, $paperId);

        // --- Funding enrichment ---
        [, , $fundingItem] = $oaClient->getFundingCacheItem($doiTrim);
        if (!$fundingItem->isHit()) {
            $oaClient->putFundingInCache($response, $doiTrim);
            [, , $fundingItem] = $oaClient->getFundingCacheItem($doiTrim);
        }

        try {
            $fileFound = $fundingItem->get()
                ? json_decode(
                    $fundingItem->get(),
                    true,
                    512,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                )
                : null;
        } catch (JsonException $e) {
            error_log(sprintf(
                'OpenAIRE funding JSON decode error for paper %d: %s',
                $paperId,
                $e->getMessage()
            ));
            return $affectedRows;
        }

        if (!empty($fileFound[0])) {
            $globalfundingArray = [];
            $globalfundingArray = Episciences_Paper_ProjectsManager::formatFundingOAForDB(
                $fileFound,
                $globalfundingArray
            );
            $rowInDBGraph = Episciences_Paper_ProjectsManager::getProjectsByPaperIdAndSourceId(
                $paperId,
                (int) Episciences_Repositories::GRAPH_OPENAIRE_ID
            );
            $affectedRows += Episciences_Paper_ProjectsManager::insertOrUpdateFundingOA(
                $globalfundingArray,
                $rowInDBGraph,
                $paperId
            );
        }

        return $affectedRows;
    }

    /**
     * @param array<string, mixed> $context see initializeContext()
     * @param array<string, mixed> $enrichment enrichment of the record loaded from the repository
     * @param array<string, mixed> $response repository record already loaded by fetchRecordData(), if any
     * @return int number of rows affected by this step
     * @throws Exception the files could not be loaded or stored
     */
    private static function updateRecordDataProcessFilesHook(array $context, array $enrichment, array $response = []): int
    {
        // version: the Dataverse hook requests the record of this version when it has to load it
        $hookParams = [
            'repoId' => $context['repoId'],
            'identifier' => $context['identifier'],
            'docId' => $context['docId'],
            'version' => $context['version']
        ];

        if ($response !== []) {
            $hookParams['response'] = $response;
        }

        // The files of the record loaded from the repository
        if (isset($enrichment['files'])) {
            $hookParams['files'] = $enrichment['files'];
        }

        $hookFiles = Episciences_Repositories::callHook('hookFilesProcessing', $hookParams);

        return (int)($hookFiles['affectedRows'] ?? 0);
    }

    /**
     * Not caught: the licence step of updateRecordData() reports a failure (database, unexpected payload)
     *
     * @throws GuzzleException|JsonException|\Psr\Cache\InvalidArgumentException|Zend_Db_Exception
     */
    private static function updateRecordDataProcessLicence(mixed $repoId, string $identifier, float $version, mixed $docId, int $affectedRows): int
    {
        $callArrayResp = Episciences_Paper_LicenceManager::getApiResponseByRepoId($repoId, $identifier, $version);
        return $affectedRows + Episciences_Paper_LicenceManager::insertLicenceFromApiByRepoIdOrFail((string)$repoId, $callArrayResp, (int)$docId, $identifier);
    }

    /**
     * Get All the DocIds associated to a PaperId
     */
    public static function getDocIdsFromPaperId(int $paperId): array
    {
        $result = [];
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db
            ->select()
            ->from(T_PAPERS, ['DOCID'])
            ->where('PAPERID = ?', $paperId);
        try {
            $query = $select->query();
            $result = $query->fetchAll();
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }
        return $result;

    }

    /**
     * DocIds of the versions of a paper in a journal, the latest first (see Episciences_Paper::getLatestVersionId()).
     * Unlike getDocIdsFromPaperId(), a database error is not mistaken for a paper without version: for access
     * checks, which must not decide on an incomplete list.
     *
     * @return int[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getDocIdsByPaperIdInJournal(int $paperId, int $rvid): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db
            ->select()
            ->from(T_PAPERS, ['DOCID'])
            ->where('PAPERID = ?', $paperId)
            ->where('RVID = ?', $rvid)
            ->order('WHEN DESC');

        return array_map('intval', $db->fetchCol($select));
    }

    /**
     * DocIds of every version, in a journal, of the paper with this permanent id or having this document.
     * The permanent id is looked up too: it is no longer a document id once the first version is deleted.
     *
     * @return list<int>
     */
    public static function getDocIdsOfSamePaperInJournal(int $id, int $rvid): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter() ?? throw new RuntimeException('No database adapter');
        $select = $db->select()
            ->distinct()
            ->from(['p' => T_PAPERS], [])
            ->join(['v' => T_PAPERS], 'v.PAPERID = p.PAPERID', ['DOCID'])
            ->where('p.DOCID = ? OR p.PAPERID = ?', $id)
            ->where('v.RVID = ?', $rvid);

        return array_values(array_map('intval', $db->fetchCol($select)));
    }

    /**
     * @param int $docId
     * @param int|null $rvId
     * @return Episciences_Paper|null
     * @throws Zend_Db_Statement_Exception
     */
    public static function partialGet(int $docId, int $rvId = null): ?Episciences_Paper
    {
        $sql = self::partialGetQuery($docId);

        if (defined('RVID') && !Ccsd_Tools::isFromCli()) {
            $rvId = RVID;
        }

        if ($rvId) {
            $sql?->where('RVID = ?', $rvId);
        }

        $data = $sql?->query()->fetch();
        return !empty($data) ? new Episciences_Paper($data) : null;

    }

    /**
     * Tells whether a status passes the requested filter.
     *
     * A null filter means "no filtering": it keeps everything. Before this method existed the
     * null case fell through a condition that rejected every status, so getInvitations() -- whose
     * $status parameter defaults to null -- silently returned empty buckets.
     *
     * @param string $effectiveStatus
     * @param string|string[]|null $status
     * @return bool
     */
    private static function matchesStatusFilter(string $effectiveStatus, $status): bool
    {
        if ($status === null) {
            return true;
        }

        if (is_array($status)) {
            return in_array($effectiveStatus, $status, true);
        }

        return $effectiveStatus === $status;
    }

}
