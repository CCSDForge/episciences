<?php

use Episciences\AppRegistry;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Paper\Spdx\LicenseCode;
use Episciences\Reviewer\InvitationToken;
use Episciences\Paper\Spdx\LicenseCodeManager;
use Episciences\Paper\Spdx\LicenseManager;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;
use Psr\Log\LogLevel;
use Episciences\Mail\HtmlBody;

require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

use Episciences\Http\MutationRequestGuard;
use Episciences\Http\LocalPath;
use Episciences\Http\PositiveId;
use Episciences\Http\MutationRequestRefusal;
use Episciences\Paper\ReassignmentRefusal;
use Episciences\Paper\AssignmentCandidate;
use Episciences\Paper\AssignmentEligibilityPolicy;
use Episciences\Paper\AssignmentEligibilityService;
use Episciences\Paper\AssignmentIneligibility;
use Episciences\Paper\Review\EmptyCandidateListReason;
use Episciences\Paper\Review\ReviewerCandidateSearch;
use Episciences\Paper\Review\ReviewerCandidateSearchResult;
use Episciences\Security\AccessLog;
use Episciences\Mail\RecipientSuggestions;
use Episciences\Paper\CoAuthoredPapers;
use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\Paper\ReassignmentPolicy;
use Episciences\Paper\EditorialDecisionPolicy;
use Episciences\Paper\RevisionRequests;
use Episciences\Paper\RepositoryVersionsService;
use Episciences\Paper\VolumePositionsViewer;
use Episciences\Paper\VolumePositionsVisibilityPolicy;
use Episciences\Mail\RecipientSearchService;
use Episciences\Mail\TemplateVariantManager;
use Episciences\User\AccountSuggestions;
use Episciences\User\EditorialScope;
use Episciences\User\EmailPolicy;
use Episciences\User\InvalidPersonNameException;
use Episciences\User\Validate\PersonName;
use Episciences\Solr\Indexing\Enqueue\SolrIndexing;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Ui\PaperSimilarity;
use Episciences\Tca\Ui\SimilarityAccess;
use Episciences\Tca\Ui\SimilarityPanel;

/**
 * Class AdministratepaperController
 */
class AdministratepaperController extends PaperDefaultController
{
    use Episciences_Paper_AuthorEditorCommunicationControllerTrait;
    use Episciences_Paper_AccessControlControllerTrait;
    /** Invitation types posted by the reviewer invitation page: known reviewer, known account, new temporary account */
    private const REVIEWER_INVITATION_TYPES = [1, 2, self::INVITATION_TYPE_NEW_USER];
    /** Untranslated message of an acceptance on behalf of a temporary reviewer whose names are refused for a new account */
    private const string REVIEWER_NAME_REFUSED_MESSAGE = "Le nom ou le prénom de ce relecteur contient des caractères non autorisés : son compte ne peut pas être créé à sa place. Le relecteur peut accepter lui-même l'invitation avec le lien reçu par e-mail.";
    /** Names of a posted reviewer */
    private const array REVIEWER_NAME_FIELDS = ['firstname', 'lastname', 'full_name'];
    private const INVITATION_TYPE_NEW_USER = 3;
    /** Longest e-mail address or last name searched in the directory by the reviewer invitation */
    private const int MAX_SEARCHED_ACCOUNT_LENGTH = 254;
    /** Shortest text searched by the account suggestions of the reviewer invitation */
    private const int MIN_SUGGESTED_TERM_LENGTH = 2;
    /** Untranslated message of a reviewer invitation rejected for its expired token, displayed with the invitation kept */
    private const string INVITATION_EXPIRED_TOKEN_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, l'invitation n'a pas été envoyée. Votre message a été conservé : merci de le vérifier, de joindre à nouveau vos fichiers, le cas échéant, puis de l'envoyer à nouveau.";
    /** Untranslated message of a reviewer invitation rejected for its expired token, displayed without the invitation */
    private const string INVITATION_EXPIRED_TOKEN_NOT_KEPT_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, l'invitation n'a pas été envoyée. Merci de recommencer.";
    /** Reviewer fields given back to the invitation page when the form expired */
    private const array INVITATION_DRAFT_REVIEWER_KEYS = ['id', 'invitation_type', 'type', 'email', 'full_name', 'firstname', 'lastname', 'locale', 'user_name', 'screen_name'];
    /** Untranslated message of a paper status form (author sources, final version...) rejected for its request token */
    private const STATUS_FORM_EXPIRED_TOKEN_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre demande n'a pas été enregistrée et aucun courriel n'a été envoyé. Merci de recommencer.";
    /** The reviewer of an expired invitation was invited again: removing them would cancel the new invitation */
    private const string REVIEWER_REINVITED_MESSAGE = "Ce relecteur a été invité de nouveau depuis cette invitation : la retirer annulerait sa nouvelle invitation ou sa relecture.";
    /** The reviewer of an expired invitation was invited again: accepting the old invitation would bypass the new one */
    private const string REVIEWER_REINVITED_ACCEPTANCE_MESSAGE = "Ce relecteur a été invité de nouveau depuis cette invitation : acceptez plutôt sa nouvelle invitation.";
    public const ACTION_ASSIGNED = 'assigned';
    /** Whether the paper list shows the similarity column, read once per request (similarityColumnShown()). */
    private ?bool $similarityColumn = null;
    public const DATATABLE_COLUMNS = [
        '0' => 'paperid',
        '1' => 'docid',
        '2' => 'status',
        '3' => '',
        '4' => 'vid',
        '5' => 'sid',
        '6' => 'reviewer_sort',
        '7' => 'editor_sort',
        '8' => 'copyeditor_sort',
        '9' => 'contributor_sort',
        '10' => 'when',
        '11' => 'publication_date',
        // Turnitin similarity check: last column, shown when the journal uses it (similarityColumn())
        '12' => PaperSimilarity::LIST_SORT,
    ];


    /**
     * @throws Zend_Exception
     */
    public function indexAction(): void
    {
        $this->listAction();
    }

    /**
     * Liste tous les articles
     * @throws Zend_Exception
     */
    public function listAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $review = $this->findReview();

        // if editors encapsulation is on, redirect editors to "assigned papers" page
        if (!EditorialScope::managesEveryPaper($review)) {
            if ($request->isXmlHttpRequest()) {
                $this->_helper->layout()->disableLayout();
                $this->_helper->viewRenderer->setNoRender();
                AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'encapsulated_list_access');
                $this->getResponse()->setHttpResponseCode(403);
                return;
            }
            AccessLog::denied(AccessLog::ACCESS_REDIRECTED, 'encapsulated_list_access');
            $this->_helper->redirector->gotoUrl($this->_helper->url(self::ACTION_ASSIGNED, self::ADMINISTRATE_PAPER_CONTROLLER));
            return;
        }

        // Ajax dataTable
        if ($request->isXmlHttpRequest()) {

            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $post = $request->getParams();
            $dataTableParams = self::parseDataTableParams($post);
            if ($dataTableParams === null) {
                $this->getResponse()->setHttpResponseCode(400);
                return;
            }

            $this->view->review = $review;

            $volumes = $review->getVolumes();
            // load volumes settings
            Episciences_VolumesManager::loadSettingsForVolumes($volumes);

            $sections = $review->getSections();

            //load  sections settings
            Episciences_SectionsManager::loadSettingsForSections($sections);

            $draw = Episciences_Tools::dataTableDraw($post['draw'] ?? null);

            $limit = $dataTableParams['limit'];
            $offset = $dataTableParams['offset'];
            $list_search = $dataTableParams['search'];
            $requestOrder = $dataTableParams['order'];

            $is = Episciences_PapersManager::getFiltersParams();
            unset($is['controller'], $is['action'], $is['module']);

            $settings = [
                'is' => $is,
                'isNot' => ['status' => Episciences_Paper::NOT_LISTED_STATUS],
                'limit' => $limit,
                'offset' => $offset,
            ];

            // An order left empty (similarity sort refused) keeps the default order of the list
            $listOrder = empty($requestOrder) ? [] : $this->allowedListOrder(Episciences_Tools::dataTableOrder($requestOrder, self::DATATABLE_COLUMNS));
            if ($listOrder !== []) {
                $settings['order'] = $listOrder;
            }

            // Pour limiter le nombre de requêtes SQL

            if (!empty($volumes)) {
                $settings['volumes'] = $volumes;
            }

            if (!empty($sections)) {
                $settings['sections'] = $sections;
            }

            $list_search = trim($list_search);

            if ($list_search !== '') {
                $settings['list_search'] = $list_search;
            }

            // Le nombre total d'enregistrements, avant filtrage
            $papersCount = $review->getPapersCount($settings);
            // Le nombre total d'eregistrements, après filtrage
            $papersFiltredCount = $review->getPapersCount($settings, true);
            // La liste des articles, après filtrage
            $papers = $review->getPapers($settings, true);

            $isCoiEnabled = $review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);

            // Prime the Episciences_User static request-level memory cache (Eager Loading)
            $uidsToPreload = [];
            foreach ($papers as $paper) {
                if ($paper->getUid()) {
                    $uidsToPreload[] = (int)$paper->getUid();
                }
            }

            $paperIds = array_map(static function ($p) {
                return (int)$p->getDocid();
            }, $papers);

            if (!empty($paperIds)) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                $assignSelect = $db->select()
                    ->from(T_ASSIGNMENTS, ['UID'])
                    ->where('ITEM = ?', 'paper')
                    ->where('ITEMID IN (?)', $paperIds);
                $assignedUids = $db->fetchCol($assignSelect);
                if (!empty($assignedUids)) {
                    foreach ($assignedUids as $uid) {
                        $uidsToPreload[] = (int)$uid;
                    }
                }
            }

            $uidsToPreload = array_unique(array_filter($uidsToPreload));

            if (!empty($uidsToPreload)) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                foreach (array_chunk($uidsToPreload, 1000) as $chunk) {
                    $preloadSelect = $db->select()
                        ->from(T_USERS)
                        ->where('UID IN (?)', $chunk);
                    foreach ($db->fetchAll($preloadSelect) as $row) {
                        Episciences_User::setStaticCache((int)$row['UID'], $row);
                    }
                }
            }

            foreach ($papers as &$paper) {
                $paper->loadSubmitter(false);
                $paper->getEditors();
                $paper->getCopyEditors();
                $paper->getRatings();
                $paper->getReviewers(
                    [
                        Episciences_User_Assignment::STATUS_ACTIVE,
                        Episciences_User_Assignment::STATUS_PENDING,
                        Episciences_User_Assignment::STATUS_DECLINED
                    ]
                ); // environ 1s

                $paper->setRevisionDeadline();

                if ($isCoiEnabled) {
                    $paper->getConflicts();
                }

            }

            unset($paper);

            $tbody = ($papersFiltredCount > 0) ?
                $this->view->partial('administratepaper/datatable_list.phtml', [
                    'list' => $papers,
                    'volumes' => $volumes,
                    'sections' => $sections,
                    'coAuthoredDocIds' => CoAuthoredPapers::among(array_map(static fn(Episciences_Paper $listed): int => (int)$listed->getDocid(), array_values($papers))),
                    'isCoiEnabled' => $review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED),
                    'similarityBadges' => $this->similarityBadges($papers, $review),
                ]) :
                '';

            echo Episciences_Tools::getDataTableData($tbody, $draw, $papersCount, $papersFiltredCount);
            return;
        }

        $this->showSimilarityColumn();
    }

    /**
     * AJAX endpoint to request a new DOI assignment for a paper.
     *
     * Returns a JSON object:
     *   - doi:           DOI link HTML, or the string 'Error'
     *   - doi_status:    Status badge HTML, or the string 'Error'
     *   - feedback:      Success message (trimmed, may be empty)
     *   - error_message: Error detail  (trimmed, may be empty)
     *
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function ajaxrequestnewdoiAction(): void
    {
        // Disable layout and view rendering unconditionally so that every
        // early-return path (auth failure, bad input…) sends clean JSON only.
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // Require both an XHR and a POST to prevent cross-site form submissions
        // and direct browser navigation to this endpoint.
        if (!$request->isPost() || !$request->isXmlHttpRequest()) {
            return;
        }

        // 200 + JSON error (not 403) so request-doi.js displays the message and a reload button.
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            echo json_encode([
                'doi' => 'Error',
                'doi_status' => 'Error',
                'feedback' => '',
                'error_message' => $this->getExpiredDoiRequestMessage(),
                'reload' => true,
            ]);
            return;
        }

        if (!Episciences_Auth::isLogged() || !Episciences_Auth::isAllowedToManageDoi()) {
            trigger_error(
                sprintf('Unauthorized access to requestNewDoi by uid=%s', Episciences_Auth::getUid()),
                E_USER_WARNING
            );
            echo json_encode([
                'doi' => 'Error',
                'doi_status' => 'Error',
                'feedback' => '',
                'error_message' => 'Unauthorized access',
            ]);
            return;
        }

        $paper = $this->resolveDoiPaper($request, 'docid', null, true);
        if ($paper === null) {
            return;
        }

        if (!$paper->canBeAssignedDOI()) {
            echo json_encode([
                'doi' => 'Error',
                'doi_status' => 'Error',
                'feedback' => '',
                'error_message' => $this->view->translate('Le statut du document ne permet pas de lui assigner un DOI'),
            ]);
            return;
        }

        $resCreateDoi = Episciences_Paper::createPaperDoi(RVID, $paper);

        $doi = 'Error';
        $doiStatus = 'Error';
        $feedback = '';
        $errorMessage = '';
        $doiStr = '';

        if ($resCreateDoi['resUpdateDoi'] > 0) {
            $doiStr = trim($resCreateDoi['doi'] ?? '');
            $doi = Episciences_View_Helper_DoiAsLink::DoiAsLink($resCreateDoi['doi']);
            $feedback .= ' ' . $this->view->translate('DOI créé.');
        } else {
            $errorMessage .= ' ' . $this->view->translate('Erreur lors de la creation du DOI.');
            trigger_error(
                sprintf('Error updating DOI "%s" for paperId=%d', $resCreateDoi['doi'], $paper->getPaperid()),
                E_USER_WARNING
            );
        }

        if ($resCreateDoi['resUpdateDoiQueue'] > 0) {
            $doiStatus = sprintf(
                Episciences_Paper_DoiQueue::getStatusHtmlTemplate(Episciences_Paper_DoiQueue::STATUS_ASSIGNED),
                $this->view->translate(Episciences_Paper_DoiQueue::STATUS_ASSIGNED)
            );
            $feedback .= ' ' . $this->view->translate('Statut du DOI modifié.');
        } else {
            $errorMessage .= ' ' . $this->view->translate('Erreur lors de la sauvegarde du statut du DOI.');
            trigger_error(
                sprintf('Error updating Queue "%s" for paperId=%d', $resCreateDoi['doi'], $paper->getPaperid()),
                E_USER_WARNING
            );
        }

        echo json_encode([
            'doi' => trim($doi),
            'doiStr' => $doiStr,
            'doi_status' => trim($doiStatus),
            'feedback' => trim($feedback),
            'error_message' => trim($errorMessage),
        ]);
    }


    /**
     * list papers assigned to user
     * @throws Zend_Exception
     */
    public function assignedAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isXmlHttpRequest()) {

            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $post = $request->getParams();
            $dataTableParams = self::parseDataTableParams($post);
            if ($dataTableParams === null) {
                $this->getResponse()->setHttpResponseCode(400);
                return;
            }

            $review = Episciences_ReviewsManager::find(RVID);
            $review->loadSettings();
            $volumes = $review->getVolumes();
            $sections = $review->getSections();

            $limit = $dataTableParams['limit'];
            $offset = $dataTableParams['offset'];
            $list_search = $dataTableParams['search'];
            $requestOrder = $dataTableParams['order'];

            $is = Episciences_PapersManager::getFiltersParams();

            if (array_key_exists('ce', $is) && filter_var($is['ce'], FILTER_VALIDATE_BOOLEAN)) {
                $user = new Episciences_CopyEditor(Episciences_Auth::getUser()->toArray());
            } else {
                $user = new Episciences_Editor(Episciences_Auth::getUser()->toArray());
            }

            if (RVID !== 0) {
                // only get papers submitted to this review
                $is['rvid'] = RVID;
            }

            $settings = [
                'is' => $is,
                'isNot' => ['status' => Episciences_Paper::NOT_LISTED_STATUS],
                'limit' => $limit,
                'offset' => $offset
            ];

            // Pour limiter le nombre de requêtes SQL
            if (!empty($volumes)) {
                $settings['volumes'] = $volumes;
            }

            if (!empty($sections)) {
                $settings['sections'] = $sections;
            }

            // An order left empty (similarity sort refused) keeps the default order of the list
            $listOrder = empty($requestOrder) ? [] : $this->allowedListOrder(Episciences_Tools::dataTableOrder($requestOrder, self::DATATABLE_COLUMNS));
            if ($listOrder !== []) {
                $settings['order'] = $listOrder;
            }

            $list_search = trim($list_search);

            if ($list_search !== '') {
                $settings['list_search'] = $list_search;
            }

            // Total des articles assignés
            $allPapersCount = count($user->loadAssignedPapers());

            // Total des articles assignés, après filtrage
            $allPapersFiltredCount = count($user->loadAssignedPapers($settings, true, false));

            // liste des articles à afficher
            $papers = $user->loadAssignedPapers($settings, true);

            $isCoiEnabled = $review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);

            // Prime the Episciences_User static request-level memory cache (Eager Loading)
            $uidsToPreload = [];
            foreach ($papers as $paper) {
                if ($paper->getUid()) {
                    $uidsToPreload[] = (int)$paper->getUid();
                }
            }

            $paperIds = array_map(static function ($p) {
                return (int)$p->getDocid();
            }, $papers);

            if (!empty($paperIds)) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                $assignSelect = $db->select()
                    ->from(T_ASSIGNMENTS, ['UID'])
                    ->where('ITEM = ?', 'paper')
                    ->where('ITEMID IN (?)', $paperIds);
                $assignedUids = $db->fetchCol($assignSelect);
                if (!empty($assignedUids)) {
                    foreach ($assignedUids as $uid) {
                        $uidsToPreload[] = (int)$uid;
                    }
                }
            }

            $uidsToPreload = array_unique(array_filter($uidsToPreload));

            if (!empty($uidsToPreload)) {
                $db = Zend_Db_Table_Abstract::getDefaultAdapter();
                foreach (array_chunk($uidsToPreload, 1000) as $chunk) {
                    $preloadSelect = $db->select()
                        ->from(T_USERS)
                        ->where('UID IN (?)', $chunk);
                    foreach ($db->fetchAll($preloadSelect) as $row) {
                        Episciences_User::setStaticCache((int)$row['UID'], $row);
                    }
                }
            }

            /** @var Episciences_Paper $paper */
            foreach ($papers as &$paper) {
                $paper->loadSubmitter(false);
                $paper->getEditors(true, true);
                $paper->getRatings();
                $paper->getReviewers([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_PENDING], true);
                $paper->setRevisionDeadline();

                if ($isCoiEnabled) {
                    $paper->getConflicts();
                }
            }
            unset($paper);
            $tbody = (count($papers) > 0) ?
                $this->view->partial('administratepaper/datatable_list.phtml', [
                    'list' => $papers,
                    'volumes' => $volumes,
                    'sections' => $sections,
                    'coAuthoredDocIds' => CoAuthoredPapers::among(array_map(static fn(Episciences_Paper $listed): int => (int)$listed->getDocid(), array_values($papers))),
                    'isCoiEnabled' => $review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED),
                    'similarityBadges' => $this->similarityBadges($papers, $review),
                ]) :
                '';

            echo Episciences_Tools::getDataTableData($tbody, Episciences_Tools::dataTableDraw($post['draw'] ?? null), $allPapersCount, $allPapersFiltredCount);
            return;

        }

        $this->view->pageDescription = "Gestion des articles qui m'ont été assignés.";
        $this->showSimilarityColumn();

        $this->render('list');
    }

    /**
     * Validated DataTables pagination, search, and ordering parameters, or null when any parameter has an invalid type.
     *
     * @param array<string, mixed> $post
     * @return array{limit: string, offset: string, search: string, order: array<mixed>}|null
     */
    private static function parseDataTableParams(array $post): ?array
    {
        $limit = PositiveId::from($post['length'] ?? '10');
        $rawStart = $post['start'] ?? '0';
        $offset = in_array($rawStart, [0, '0'], true) ? 0 : PositiveId::from($rawStart);
        if ($limit === null || $offset === null) {
            return null;
        }

        $searchValue = '';
        if (array_key_exists('search', $post)) {
            if (!is_array($post['search'])) {
                return null;
            }
            $rawValue = $post['search']['value'] ?? '';
            if (!is_string($rawValue)) {
                return null;
            }
            $searchValue = $rawValue;
        }

        $order = $post['order'] ?? [];
        if (!is_array($order)) {
            return null;
        }

        return [
            'limit' => (string)$limit,
            'offset' => (string)$offset,
            'search' => $searchValue,
            'order' => $order,
        ];
    }

    /**
     * fetch master volume selection form (popover)
     */
    public function volumeformAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }
        $docId = (int)$paper->getDocid();

        $review = Episciences_ReviewsManager::find(RVID);
        $volumes = $review->getVolumes();

        $this->_helper->layout()->disableLayout();
        $this->view->docid = $docId;
        $this->view->volumes = $volumes;
        $this->view->vid = $paper->getVid();
        $this->view->paperPosition = $paper->getPosition();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/master_volume_form.phtml');
    }

    /**
     * fetch secondary volumes selection form (popover)
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function othervolumesformAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }
        $docId = (int)$paper->getDocid();
        $paper->loadOtherVolumes();

        // fetch paper secondary volumes
        $vids = [];
        /** @var Episciences_Volume $paper_volume */
        foreach ($paper->getOtherVolumes() as $paper_volume) {
            $vids[] = $paper_volume->getVid();
        }

        // fetch volumes list
        $review = Episciences_ReviewsManager::find(RVID);
        $volumes = [];
        /** @var Episciences_Volume $volume */
        foreach ($review->getVolumes() as $volume) {
            // remove article master volume from the list, if there is one
            if ($volume->getVid() === $paper->getVid()) {
                continue;
            }
            $volumes[] = [
                'vid' => $volume->getVid(),
                'name' => $volume->getName(),
                'checked' => in_array($volume->getVid(), $vids, true)
            ];
        }
        //alphabetic sort
        usort($volumes, static function ($a, $b) {
            return strcmp($a["name"], $b["name"]);
        });

        $this->_helper->layout()->disableLayout();
        $this->view->docid = $docId;
        $this->view->volumes = $volumes;
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/other_volumes_form.phtml');
    }

    /**
     * fetch section selection form (popover)
     */
    public function sectionformAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }
        $docId = (int)$paper->getDocid();

        $review = Episciences_ReviewsManager::find(RVID);
        $sections = $review->getSections();

        $this->_helper->layout()->disableLayout();
        $this->view->docid = $docId;
        $this->view->sections = $sections;
        $this->view->sid = $paper->getSid();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/section_form.phtml');
    }

    /**
     * paper administration page
     * TODO: split this into smaller functions
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     */
    public function viewAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $docId = PositiveId::from($request->getParam('id'));
        // get journal details
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $this->view->review = $review;

        // get paper details
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, true, RVID);

        // check if paper exists
        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $actionName = Episciences_Auth::isAllowedToManagePaper() ? 'list' : self::ACTION_ASSIGNED;
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($this->view->translate(self::MSG_PAPER_DOES_NOT_EXIST));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => $actionName ]));
            return;
        }
        $docId = $paper->getDocid();

        $this->redirectWithFlashMessageIfPaperIsRemovedOrDeleted($paper, false);

        $loggedUid = Episciences_Auth::getUid();

        $isCoiEnabled = (boolean)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);

        $this->redirectWithFlashMessageIfConflictDetected($paper, $review);

        // get contributor details
        $contributor = new Episciences_User();
        $contributor->findWithCAS($paper->getUid());
        $contributorSocialMedia = $contributor->getSocialMedias();
        $this->view->contributorSocialMedia = $contributorSocialMedia;
        $this->view->coAuthorsList = $paper->getCoAuthors();
        // redirect if not allowed (previous versions included)
        if (!$this->checkPermissions($review, $paper)) {
            return;
        }

        // check if paper is obsolete; if so, display a warning
        if ($paper->isObsolete()) {
            $latestDocId = $paper->getLatestVersionId();
            $this->view->latestDocId = $latestDocId;
            $this->view->linkToLatestDocId = $this->adminPaperUrl($latestDocId);
        }

        // Only secretaries can save a licence (see savespdxlicenseAction)
        $paper->setXslt($paper->getXml(), 'admin_paper', ['canEditLicense' => Episciences_Auth::isSecretary() ? '1' : '0']);

        // load all volumes
        $volumes = $review->getVolumes();
        Episciences_VolumesManager::loadSettingsForVolumes($volumes);
        $this->view->volumes = $volumes;

        // get paper/volumes relations (secondary volumes)f
        $paper->loadOtherVolumes();

        $sections = $review->getSections();

        // load sections settings
        Episciences_SectionsManager::loadSettingsForSections($sections);
        $this->view->sections = $sections;


        $doiQueue = Episciences_Paper_DoiQueueManager::findByPaperId($paper->getPaperid());

        $doi_status = $doiQueue->getDoi_status();

        if ($doi_status === Episciences_Paper_DoiQueue::STATUS_NOT_ASSIGNED && $paper->getDoi()) {
            // already has one DOI but not auto assigned
            $doi_status = Episciences_Paper_DoiQueue::STATUS_MANUAL;
        }

        // A DOI whose metadata update is pending or was rejected is still registered: shown as public
        $doi_status = Episciences_Paper_DoiQueue::getJournalDisplayStatus($doi_status);

        try {
            $journalSetting = Zend_Registry::get('reviewSettingsDoi');
            $this->view->doiAssignMode = $journalSetting->getDoiAssignMode();
        } catch (Exception $exception) {
            $this->view->doiAssignMode = '';
            trigger_error($exception->getMessage(), E_USER_WARNING);
        }

        $this->view->canBeAssignedDOI = $paper->canBeAssignedDOI();
        $this->view->doiQueueStatus = $doi_status;
        $this->view->doiQueueStatusHtml = Episciences_Paper_DoiQueue::getStatusHtmlTemplate($doi_status) . '&nbsp;';


        // get rating invitations
        $invitations = Episciences_Auth::isAllowedToManagePaper() ? $paper->getRatingInvitations() : [];

        #git 323: Lister les relecteurs non invités
        $this->listUninvitedReviewers($paper, $invitations);

        $this->view->invitations = $invitations;

        // load editors
        $paperEditors = $paper->getEditors(true, true);
        $this->view->editors = $paperEditors;


        if (!$paper->isDeleted() && !$paper->isRemoved() && (Episciences_Auth::isGuestEditor() || Episciences_Auth::isEditor())) {

            // get editor comments ******************************************************
            $editor_comment_form = Episciences_CommentsManager::getForm('editor_comment_form_' . $paper->getDocid());
            $this->view->editor_comment_form = $editor_comment_form;

            // Only process editor comment form if it's not a reply form (reply forms have reply_to_pcid)
            if (($request->getPost('postComment') !== null) &&
                empty($request->getPost('reply_to_pcid')) &&
                $editor_comment_form->isValid($request->getPost())) {
                if ($this->save_editor_comment($paper)) {
                    $message = $this->view->translate("Votre commentaire a bien été envoyé.");
                    $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
                    $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER , 'action' => 'view', 'id' => $paper->getDocid()]));
                    return;
                } else {
                    $message = $this->view->translate("Une erreur s'est produite lors de l'envoi du formulaire. Veuillez vérifier le formulaire et le soumettre à nouveau.");
                    $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                }

                $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER , 'action' => 'view', 'id' => $paper->getDocid()]));
            }
        }

        // Préparation de copie
        $this->view->copyEditors = $paper->getCopyEditors();
        $copyEditingCommentTypes = [
            'types' => [
                Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST,
                Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER,
                Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_FORMATTING_REQUEST,
                Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER,
                Episciences_CommentsManager::TYPE_REVIEW_FORMATTING_DEPOSED_REQUEST,
                Episciences_CommentsManager::TYPE_CE_AUTHOR_FINAL_VERSION_SUBMITTED,
                Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_VALIDATED_REQUEST,
                Episciences_CommentsManager::TYPE_ACCEPTED_ASK_AUTHOR_VALIDATION
            ]];

        $allCopyEditingDemands = Episciences_CommentsManager::getList($paper->getDocid(), $copyEditingCommentTypes);

        $this->view->copyEditingDemands = $allCopyEditingDemands;

        // Editor comment
        $settings = ['types' => [Episciences_CommentsManager::TYPE_EDITOR_COMMENT]];
        $editor_comments = Episciences_CommentsManager::getList($paper->getDocid(), $settings);
        $this->view->editor_comments = $editor_comments;

        // get reviewer comments ******************************************************
        $settings = ['types' => [
            Episciences_CommentsManager::TYPE_INFO_REQUEST,
            Episciences_CommentsManager::TYPE_INFO_ANSWER]];
        $reviewer_comments = Episciences_CommentsManager::getList($paper->getDocid(), $settings);
        $this->view->reviewer_comments = $reviewer_comments;

        // Get author comments

        $author_comments = Episciences_CommentsManager::getList(
            $paper->getDocid(),
            [
                'type' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT
            ]);

        $this->view->author_comments = $author_comments;


        // get revision requests ******************************************************
        $demands = Episciences_CommentsManager::getRevisionRequests($paper->getDocid(), RevisionRequests::commentSettings());

        // fetch previous version revision requests
        // TODO: optimize this (don't need to get the full paper object)
        $previousVersions = $paper->getPreviousVersions();
        if ($previousVersions) {
            $this->view->previousVersions = $previousVersions;
            $this->view->previousVersionsDemands = RevisionRequests::ofPreviousVersions($previousVersions);
        }

        // latest revision request, and its deadline while it is not answered
        $currentDemand = array_shift($demands);
        $paper->_revisionDeadline = $currentDemand === null ? null : RevisionRequests::pendingDeadline($currentDemand);

        $this->view->demands = $demands;
        $this->view->currentDemand = $currentDemand;

        // load all paper rating reports
        $this->view->grid = $paper->getGrid();
        $paper->loadRatings(null, Episciences_Rating_Report::STATUS_COMPLETED);

        $isRequiredReviewersOk = (int)$review->getSetting('requiredReviewers') <= count($paper->getRatings(null, Episciences_Rating_Report::STATUS_COMPLETED));
        $this->view->isRequiredReviewersOk = $isRequiredReviewersOk;
        $this->view->isAllowedToSeeReportDetails = !$paper->isOwnerOrCoAuthorOfAnyVersion() && (
                Episciences_Auth::isSecretary() ||
                Episciences_Auth::isEditor() ||
                Episciences_Auth::isGuestEditor() ||
                Episciences_Auth::isCopyEditor()
            );

        // #37430 Demande d'avis des autres rédacteurs, pas uniquement les redacteurs qui sont assignés a l'article.
        // Include both editors and chief editors
        $roles = [
            Episciences_Acl::ROLE_EDITOR,
            Episciences_Acl::ROLE_CHIEF_EDITOR
        ];
        $all_editors = Episciences_UsersManager::getUsersWithRoles($roles);

        // Echapper l'éditeur en cours
        if (array_key_exists($loggedUid, $all_editors)) {
            unset($all_editors[$loggedUid]);
        }

        // Echapper les éditeurs assignés à l'article

        foreach ($paperEditors as $uid => $editor) {
            if (array_key_exists($uid, $all_editors)) {
                unset($all_editors[$uid]);
            }
        }

        // Exclude contributors, co-authors, and editors with a declared conflict of interest
        $allEditorUids = array_map('intval', array_keys($all_editors));
        foreach ($this->findIneligibleUids($paper, $allEditorUids, $allEditorUids, Episciences_User_Assignment::ROLE_REVIEWER) as $ineligibleUid) {
            unset($all_editors[$ineligibleUid]);
        }

        // Allow post - acceptance revisions of articles
        $isPostAcceptanceEnabled = (int)$review->getSetting(Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION) === 1;

        $templates = Episciences_PapersManager::getStatusFormsTemplates($paper, $contributor, $all_editors, $review->getSettings());


        if ($isPostAcceptanceEnabled && (Episciences_Auth::isSecretary() || Episciences_Auth::isCopyEditor())) {
            $this->view->acceptedAskAuthorFinalVersionForm = Episciences_PapersManager::getAcceptedAskAuthorFinalVersionForm($templates['acceptedAskAuthorFinalVersion']);
            $this->view->acceptedAskAuthorValidationForm = Episciences_PapersManager::getAcceptedAskAuthorValidationForm($templates['acceptedAskAuthorValidation']);
        }

        // paper status change form
        if (Episciences_Auth::isAllowedToManagePaper()) {
            $this->view->other_editors = $all_editors;
            $this->view->acceptanceForm = Episciences_PapersManager::getAcceptanceForm($templates['accept']);
            $this->view->publicationForm = Episciences_PapersManager::getPublicationForm($templates['publish']);
            $this->view->refusalForm = Episciences_PapersManager::getRefusalForm($templates['refuse']);
            $this->view->minorRevisionForm = Episciences_PapersManager::getRevisionForm($templates['minorRevision'], 'minor', $review, true, $docId);
            $this->view->majorRevisionForm = Episciences_PapersManager::getRevisionForm($templates['majorRevision'], 'major', $review, true, $docId);
            // waiting for author resources form request
            $this->view->authorSourcesRequestForm = Episciences_PapersManager::getWaitingForAuthorSourcesForm($templates['waitingAuthorSources']);
            // waiting for author formatting
            $this->view->authorFormattingRequestForm = Episciences_PapersManager::getWaitingForAuthorFormatting($templates['waitingAuthorFormatting']);
            $this->view->reviewFormattingDeposedForm = Episciences_PapersManager::getReviewFormattingDeposedForm($templates['reviewFormattingDeposed']);
            $this->view->ceAcceptFinalVersionForm = Episciences_PapersManager::getCeAcceptFinalVersionForm($templates['ceAcceptFinalVersion']);

            if (!empty($all_editors)) {
                $this->view->askOtherEditorsForm = Episciences_PapersManager::getAskOtherEditorsForm($templates['askOtherEditors'], $all_editors, $paper);
            }

        } elseif (Episciences_Auth::isCopyEditor()) { // copy editor role only
            // waiting for author resources form request (review formatting)
            $this->view->authorSourcesRequestForm = Episciences_PapersManager::getWaitingForAuthorSourcesForm($templates['waitingAuthorSources']);
            // Author formatting
            $this->view->authorFormattingRequestForm = Episciences_PapersManager::getWaitingForAuthorFormatting($templates['waitingAuthorFormatting']);
            $this->view->reviewFormattingDeposedForm = Episciences_PapersManager::getReviewFormattingDeposedForm($templates['reviewFormattingDeposed']);
            $this->view->ceAcceptFinalVersionForm = Episciences_PapersManager::getCeAcceptFinalVersionForm($templates['ceAcceptFinalVersion']);


            if ($paper->isApprovedByAuthor()) {
                $this->view->publicationForm = Episciences_PapersManager::getPublicationForm($templates['publish']);

            }
        }

        $suggestionsStatusForm = $this->getSuggestStatusForm($docId);
        $this->view->suggestionsStatusForm = $suggestionsStatusForm;


        $this->view->suggestions = Episciences_EditorsManager::getEditorsSuggestionsByPaper($paper->getDocid());
        // ne plus gérer l'article
        $rejections = Episciences_EditorsManager::getRejectionComments($paper->getDocid());
        $this->view->rejections = $rejections;
        $this->view->isMonitoringRefused = Episciences_EditorsManager::isMonitoringRefused($loggedUid, $paper->getDocid());

        // other versions block
        $versions = [];

        foreach ($paper->getVersionsIds() as $version => $docId) {
            $versions[$version] = Episciences_PapersManager::get($docId, false);
        }

        $this->view->versions = array_reverse($versions, true);

        // history block
        $this->view->logs = $paper->getHistory();

        // js tags
        $this->view->js_review = Zend_Json::encode(['rvid' => RVID, 'code' => $review->getMailDisplayCode(), 'name' => $review->getName()]);
        $this->view->js_paper = Zend_Json::encode(['id' => $paper->getDocid(),
            'title' => $paper->getAllTitles(),
            'repository' => (int)$paper->getRepoid()]);
        $this->view->js_contributor = Zend_Json::encode($contributor->toArray());
        $this->view->js_sender = RecipientSuggestions::senderJson();
        $this->view->available_languages = Zend_Json::encode(Episciences_Tools::getLanguages());

        $this->view->paper = $paper;
        $this->view->similarityPanel = $this->similarityPanel($paper);
        $this->view->paperUrl = $this->publicPaperUrl($paper->getDocid());
        $this->view->metadata = $paper->getDatasetsFromEnrichment();
        $this->view->siteLocale = Episciences_Tools::getLocale();
        $this->view->defaultLocale = Episciences_Review::getDefaultLanguage();

        $affiForm = Episciences_PapersManager::getAffiliationsForm(['paperid' => $paper->getPaperid()]);


        $this->view->affiliationsForm = $affiForm;

        $getterCiting = Episciences_Paper_CitationsManager::formatCitationsForViewPaper($paper->getDocid());
        $this->view->citations = $getterCiting['template'];
        $this->view->counterCitations = $getterCiting['counterCitations'];

        if ($isCoiEnabled) {
            //conflict management section
            $this->view->paperConflicts = $paper->getConflicts(false, true);
        }

        // paper password bloc

        $displayPaperPasswordBloc = (
            $review->acceptsRepository(Episciences_Repositories::ARXIV_REPO_ID) &&
            $review->getSetting($review::SETTING_ARXIV_PAPER_PASSWORD) &&
            $paper->getRepoid() === (int)Episciences_Repositories::ARXIV_REPO_ID &&
            !in_array($paper->getStatus(), $paper::$_noEditableStatus, true) &&
            (
                Episciences_Auth::isSecretary() ||
                $paper->getEditor($loggedUid) ||
                $paper->getCopyEditor($loggedUid)
            )
        );

        if ($displayPaperPasswordBloc) {
            $plainPaperPassword = $this->getPlainPaperPassword($paper);
            $this->view->paperPassword = $plainPaperPassword;
        }

        $this->view->displayPaperPasswordBloc = $displayPaperPasswordBloc;

        $isEditableVersion = $paper->isEditableVersion() &&
            (Episciences_Auth::isSecretary() || $paper->getEditor($loggedUid) || $paper->getCopyEditor($loggedUid));
        $this->view->isEditableVersion = $isEditableVersion;

        /**
         * Bibliographical References
         */
        $enabledBib = false;
        if (EPISCIENCES_BIBLIOREF['ENABLE']) {
            $this->view->urlcallapibib = APPLICATION_URL . '/' . $docId . '/pdf';
            $this->view->apiEpiBibCitation = EPISCIENCES_BIBLIOREF['URL'];
            $enabledBib = true;
        }
        $this->view->enabledBib = $enabledBib;

        // Author to editor communication ******************************************************
        $authorToEditorComments = [];
        $editorReplyForms = [];
        $editorToAuthorForm = null;

        // Use shared service for author-editor communication
        $commService = new Episciences_Paper_AuthorEditorCommunicationService(
            $paper,
            $review,
            Episciences_Paper_AuthorEditorCommunicationService::CONTROLLER_ADMINISTRATEPAPER
        );

        if ($commService->canAuthorContactEditors()) {
            // Load existing author-to-editor comments
            $authorToEditorComments = $commService->loadComments();

            // Only assigned editors can send messages and respond on an active paper
            if (!$paper->isDeleted() && !$paper->isRemoved() && $paper->getEditor(Episciences_Auth::getUid())) {
                $authCallback = fn() => (bool)$paper->getEditor(Episciences_Auth::getUid());

                //Handle form submissions (main message or reply) via trait
                $this->handleCommunicationSubmission($paper, $commService, $authCallback, self::ADMINISTRATE_PAPER_CONTROLLER);

                // Create main form for editor to initiate contact with author (if not a POST)
               $postData = $request->getPost();
               if (!isset($postData['postComment'])) {
                    $editorToAuthorForm = $commService->createMainForm('editorToAuthorForm');
                }

                // Create reply forms for reding
                if (!empty($authorToEditorComments)) {
                    $editorReplyForms = $commService->createEditorReplyForms($authorToEditorComments);
                }
            }
        }

        $this->view->editorReplyForms = $editorReplyForms;
        $this->view->editorToAuthorForm = $editorToAuthorForm;
        $this->view->authorToEditorComments = $authorToEditorComments;
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $invitations
     * @throws Zend_Db_Statement_Exception
     */
    private function listUninvitedReviewers(Episciences_Paper $paper, array &$invitations): void
    {
        $docId = $paper->getDocid();
        // Invitations déjà acceptées
        $activatedInvitations = array_key_exists(Episciences_User_Assignment::STATUS_ACTIVE, $invitations) ? $invitations[Episciences_User_Assignment::STATUS_ACTIVE] : [];

        $paper->loadRatings();
        $ratings = $paper->getRatings();

        /**
         * @var  $uid
         * @var  $rating Episciences_Rating_Report
         */
        foreach ($ratings as $uid => $rating) {
            $isFound = false;

            foreach ($activatedInvitations as $aInvitation) {
                if ((int)$aInvitation['UID'] === $uid) {
                    $isFound = true;
                    break;
                }
            }

            if ($isFound) {
                continue;
            }

            if (!array_key_exists($uid, $paper->getReviewers()) || !$reviewer = $paper->getReviewers()[$uid]) { // fix Notice: Undefined offset: UID
                continue;
            }

            $reviewer->loadAssignments();

            if (!array_key_exists($docId, $reviewer->getAssignments())) {
                continue;
            }

            /** @var  $assignment Episciences_User_Assignment */
            $assignment = $reviewer->getAssignment($docId);

            $invitations [Episciences_Reviewer::STATUS_UNINVITED][] = [
                'ASSIGNMENT_ID' => $assignment->getId(),
                'ASSIGNMENT_STATUS' => $assignment->getStatus(),
                'UID' => $uid,
                'TMP_USER' => 0,
                'DOCID' => $docId,
                Episciences_Reviewer::STATUS_UNINVITED => true,
                'reviewer' =>
                    [
                        'alias' => $reviewer->getAlias($paper->getDocid()),
                        'fullname' => $reviewer->getFullName(),
                        'screenname' => $reviewer->getScreenName(),
                        'email' => $reviewer->getEmail(),
                        'rating' => [
                            'status' => $rating->getStatus(), 'last_update' => $rating->getUpdate_date()
                        ]
                    ]
            ];
        }

    }

    /**
     * @param Episciences_Paper $paper
     * @return bool
     */
    private function save_editor_comment(Episciences_Paper $paper): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();
        $docId = $paper->getDocid();

        // save comment to database ******************************************
        $oComment = new Episciences_Comment();
        $oComment->setFilePath(Episciences_PapersManager::buildDocumentPath($docId) . '/comments/');
        $oComment->setType(Episciences_CommentsManager::TYPE_EDITOR_COMMENT);
        $oComment->setDocid($docId);
        $oComment->setMessage($post['comment']);
        if (!$oComment->save()) {
            return false;
        }

        //Notifications
        return $this->newCommentNotifyManager($paper, $oComment);
    }


    /**
     * @param int $docId
     * @return Ccsd_Form|null
     * @throws Zend_Form_Exception
     */
    private function getSuggestStatusForm(int $docId): ?Ccsd_Form
    {

        if (Episciences_Auth::isRoot() || Episciences_Auth::isSecretary()) {
            return null;
        }

        return Episciences_PapersManager::getSuggestStatusForm($docId);
    }

    /**
     * reviewer invitation form
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function invitereviewerAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isPost()) {

            // get paper parameter (the docid is not posted again when the language is changed during the invitation)
            $oPaper = $this->resolvePaper(($request->getPost('docid')) ?: $request->getParam('docid'), PaperAccess::MANAGE, false);
            if ($oPaper instanceof ManagementRefusal) {
                $this->denyPaperAccess($oPaper, PaperAccess::MANAGE);
                return;
            }

            $docId = (int)$oPaper->getDocid();

            // Page the invitation was opened from: a page of this site only, the papers list otherwise
            $referer = LocalPath::from($request->getPost('referer'))
                ?? $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'list']);
            $this->view->referer = $referer;
            $this->view->isExistingCriterionGrid = Episciences_Rating_Manager::isExistingCriterion();

            $vid = $request->getPost('vid');
            $special_issue = $request->getPost('special_issue');

            $oPaper->loadSettings();
            $this->view->js_paper = Zend_Json::encode(array_merge($oPaper->getAllMetadata(), ['paperId' => $oPaper->getPaperid()])); // due to the addition of a new tag %%PERMANENT_ARTICLE_ID%%
            $this->view->paper = $oPaper;
            // Reviewer invited again after an expired invitation: written in a script of the page, an id only
            $this->view->js_uid = PositiveId::from($request->getPost('reinvite_uid'));

            // get contributor detail
            $contributor = new Episciences_User;
            $contributor->findWithCAS($oPaper->getUid());
            $this->view->js_contributor = ($contributor instanceof \Episciences_User) ? Zend_Json::encode($contributor->toArray()) : null;

            // load journal detail
            $oReview = Episciences_ReviewsManager::find(RVID);
            $oReview->loadSettings();
            // load reviewers array
            $reviewers = [];
            $allJsReviewers = [];

            $oReviewers = Episciences_Review::getReviewers();
            $allReviewers = Episciences_PapersManager::getReviewers($docId, ['pending'], true);

            // get active or pending invitations
            $invitations = $oPaper->getInvitations([
                Episciences_User_Assignment::STATUS_ACTIVE,
                Episciences_User_Assignment::STATUS_PENDING], true);
            // reviewers with an accepted or pending invitation for this paper, left out of the known reviewers
            $ignore_list = AssignmentEligibilityService::ongoingInvitationUids($invitations);

            if ($oReviewers) {
                // On ne peut pas inviter un relecteur à relire son article.
                if (array_key_exists($oPaper->getUid(), $oReviewers)) {
                    unset($oReviewers[$oPaper->getUid()]);
                }

                if (array_key_exists(Episciences_Auth::getUid(), $oReviewers)) {
                    unset($oReviewers[Episciences_Auth::getUid()]);
                }

                //[COI] When inviting an reviewer; do not propose user that have confirmed (answer = yes) a COI in the user list

                foreach ($this->usersWithReportedCoiProcessing($oPaper) as $uid => $user) {
                    unset($oReviewers[$uid]);
                }

                // Nor the reviewers who may not be invited to review the paper (its contributor, its co-authors...)
                $offeredUids = array_map('intval', array_keys($oReviewers));
                foreach ($this->findIneligibleUids($oPaper, $offeredUids, $offeredUids, Episciences_User_Assignment::ROLE_REVIEWER) as $uid) {
                    unset($oReviewers[$uid]);
                }

                // **** filter reviewers list

                // TODO: get this code out of the controller: move this to a model
                // TODO: write a reviewers collection class ?

                // remove reviewers who already have an accepted or pending invitation for this paper
                foreach ($ignore_list as $uid) {
                    unset($oReviewers[$uid]);
                }

                // prepare js array
                /** @var Episciences_Reviewer $reviewer */
                foreach ($oReviewers as $uid => $reviewer) {
                    $reviewers[$uid]['locale'] = $reviewer->getLangueid();
                    $reviewers[$uid]['screen_name'] = $reviewer->getScreenName();
                    $reviewers[$uid]['full_name'] = $reviewer->getFullname();
                    $reviewers[$uid]['user_name'] = $reviewer->getUsername();
                    $reviewers[$uid]['email'] = $reviewer->getEMail();
                }

                $this->view->js_reviewers = Zend_Json::encode($reviewers);
                $this->view->js_invitations = Zend_Json::encode(array_keys($invitations));

                $this->view->reviewers = $oReviewers;
            }

            // Tous les relecteurs (utilisateurs temp. compris)
            foreach ($allReviewers as $uid => $reviewer) {
                // pour les comptes temporaires
                if (!is_numeric($uid)) {
                    $uid = substr($uid, 4); // UID === tmp_id
                    $allJsReviewers[$uid]['type'] = 3; // Utilisateur temporaire
                } elseif (!array_key_exists((int)$uid, $reviewers)) {
                    $allJsReviewers[$uid]['type'] = 2; // Utilisateur connu par le CAS
                } else {
                    $allJsReviewers[$uid]['type'] = 1; // Relecteur connu par Episciences.
                }

                $allJsReviewers[$uid]['locale'] = $reviewer->getLangueid();
                $allJsReviewers[$uid]['screen_name'] = $reviewer->getScreenName();
                $allJsReviewers[$uid]['full_name'] = $reviewer->getFullname();
                $allJsReviewers[$uid]['user_name'] = $reviewer->getUsername();
                $allJsReviewers[$uid]['email'] = $reviewer->getEMail();
            }

            // A reviewer who may not review the paper is not invited again: the editor is told before writing the mail
            $reinvitedUid = $this->view->js_uid;
            if (is_int($reinvitedUid) && isset($allJsReviewers[$reinvitedUid]) && !$this->mayBeInvitedAgain($oPaper, $reinvitedUid, $allJsReviewers[$reinvitedUid])) {
                $this->view->js_uid = null;
                $this->view->reinvitationRefusal = 'Cette personne ne peut pas être invitée à relire cet article.';
            }

            $this->view->allJsReviewers = Zend_Json::encode($allJsReviewers);
            // load templates
            for ($i = 1; $i <= 3; $i++) {
                $oTemplate = new Episciences_Mail_Template();
                switch ($i) {
                    case 1:
                        $template_key = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_KNOWN_REVIEWER;
                        break;
                    case 2:
                        $template_key = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_KNOWN_USER;
                        break;
                    case 3:
                        $template_key = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_INVITATION_NEW_USER;
                        break;
                    default:
                        $template_key = '';
                }

                $oTemplate->findByKey($template_key);
                $oTemplate->loadTranslations();

                $template = $oTemplate->toArray();
                $template['subject'] = $oTemplate->loadSubject(Episciences_Tools::getLanguages());
                unset($template['id'], $template['parentId'], $template['rvid'], $template['key'], $template['type']);

                $oTemplates[$i] = $oTemplate;
                $templates[$i] = $template;
            }

            // review js array init
            $review['id'] = $oReview->getRvid();
            $review['code'] = $oReview->getMailDisplayCode();
            $review['name'] = $oReview->getName();
            $review['invitation_deadline'] = $oReview->getSetting('invitation_deadline');
            $review['rating_deadline'] = Episciences_Tools::addDateInterval(date('Y-m-d'), $oReview->getSetting('rating_deadline'));

            $this->view->js_review = Zend_Json::encode($review);
            $this->view->js_templates = Zend_Json::encode($templates);
            $this->view->templates = $oTemplates;
            $this->view->available_languages = Zend_Json::encode(Episciences_Tools::getLanguages());
            $this->view->siteLocale = Episciences_Tools::getLocale();
            $this->view->defaultLocale = Episciences_Review::DEFAULT_LANG;
            $this->view->suggestedReviewers = Episciences_ReviewersManager::getSuggestedReviewers($docId);
            $this->view->unwantedReviewers = Episciences_ReviewersManager::getUnwantedReviewers($docId);

            // reviewer invitation form
            // Page the invitation was opened from: a page of this site only
            $page = LocalPath::from($request->getPost('page'));
            $params = ['vid' => $vid, 'special_issue' => $special_issue];
            if ($oReview->getSetting('rating_deadline_min')) {
                $params['rating_deadline_min'] = Episciences_Tools::addDateInterval(date('Y-m-d'), $oReview->getSetting('rating_deadline_min'));
            }
            if ($oReview->getSetting('rating_deadline_max')) {
                $params['rating_deadline_max'] = Episciences_Tools::addDateInterval(date('Y-m-d'), $oReview->getSetting('rating_deadline_max'));
            }
            $invitationForm = Episciences_PapersManager::getReviewerInvitationForm($docId, $page, $referer, $params);
            $invitationForm->setDefault('deadline', $review['rating_deadline']);
            $this->view->invitation_form = $invitationForm;
            $this->view->user_form = Episciences_PapersManager::getTmpReviewerForm();
            $this->view->js_allAuthors = json_encode($oPaper->formatAuthorsMetadata());

        } else {
            Episciences_Tools::header('HTTP/1.1 405 Method Not Allowed');
            $this->renderScript('index/notfound.phtml');
        }
    }

    /**
     * @return bool
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function updatedeadlineAction(): bool
    {
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $resolved = $this->resolveAssignmentWithPaper($request->getParam('aid'), PaperAccess::MANAGE, Episciences_User_Assignment::ROLE_REVIEWER);
        if ($resolved instanceof ManagementRefusal) {
            $this->denyPaperAccess($resolved, PaperAccess::MANAGE);
            return false;
        }

        ['assignment' => $oAssignment, 'paper' => $oPaper] = $resolved;
        $aid = (int)$oAssignment->getId();

        //get user object
        if ($oAssignment->isTmp_user()) {
            $oReviewer = Episciences_TmpUsersManager::findById($oAssignment->getUid());
            $oReviewer->generateScreen_name();
            if (!$oReviewer->getScreenName()) {
                return false;
            }
        } else {
            $oReviewer = new Episciences_Reviewer;
            if (!$oReviewer->findWithCAS($oAssignment->getUid())) {
                return false;
            }
        }
        $locale = $oReviewer->getLangueid(true);
        $reviewer = [
            'locale' => $locale,
            'full_name' => $oReviewer->getFullName(),
            'user_name' => ($oAssignment->isTmp_user()) ? $oReviewer->getUsername() : null,
            'email' => $oReviewer->getEmail()
        ];

        //get review object
        $oReview = Episciences_ReviewsManager::find(RVID);
        $review = ['rvid' => RVID, 'code' => $oReview->getMailDisplayCode(), 'name' => $oReview->getName()];

        //init template
        $template = new Episciences_Mail_Template;
        $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_UPDATED_RATING_DEADLINE);
        $template->loadTranslations();
        $template->setLocale($locale);

        //prepare tags
        $tags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $oReviewer->getScreenName(),
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => (!$oAssignment->isTmp_user()) ? $oReviewer->getUsername() : '',
            Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $oReviewer->getFullName(),
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $oPaper->getDocid(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $oPaper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $oPaper->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $oPaper->formatAuthorsMetadata(),
            Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
            Episciences_Mail_Tags::TAG_UPDATED_DEADLINE => $this->view->Date($oAssignment->getDeadline()),
            Episciences_Mail_Tags::TAG_REVIEW_CODE => $oReview->getMailDisplayCode(),
        ];
        $subject = str_replace(array_keys($tags), array_values($tags), $template->getSubject());
        // HTML of the mail editor: the names and the title are shown as text
        $bodyTags = HtmlBody::escapeTextTagsForEditor($tags);
        $body = str_replace(array_keys($bodyTags), array_values($bodyTags), $template->getBody());
        if ($oAssignment->isTmp_user()) {
            $body = Episciences_Tools::cleanBody($body);
        }

        $deadline = date('Y-m-d', strtotime($oAssignment->getDeadline()));

        //init invitation form
        try {
            $params = [
                    'rating_deadline_min' => Episciences_Tools::subDateInterval($deadline, $oReview->getSetting('rating_deadline_min')),
                    'rating_deadline_max' => Episciences_Tools::addDateInterval($deadline, $oReview->getSetting('rating_deadline_max'))
            ];
        } catch (Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
            return false;
        }

        $form = Episciences_PapersManager::getDeadlineForm($aid, $params);
        $defaults = [
            'recipient' => $oReviewer->getFullName() . ' <' . $oReviewer->getEmail() . '>',
            'deadline' => date('Y-m-d', strtotime($oAssignment->getDeadline())),
            'subject' => $subject,
            'body' => HtmlBody::toHtml($body)
        ];
        $form->setDefaults($defaults);

        $this->view->form = $form;
        $this->view->js_reviewer = Zend_Json::encode($reviewer);
        $this->view->js_paper = Zend_Json::encode(['id' => $oPaper->getDocid(), 'title' => $oPaper->getTitle()]);
        $this->view->js_review = Zend_Json::encode($review);
        $this->view->js_editor = Zend_Json::encode(['full_name' => Episciences_Auth::getFullName(), 'email' => Episciences_Auth::getEmail()]);
        $this->view->available_languages = Zend_Json::encode(Episciences_Tools::getLanguages());
        return true;
    }

    /**
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function savenewdeadlineAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $translator = Zend_Registry::get('Zend_Translate');
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost(); //subject, body, deadline

        if (!$request->isPost()) {
            $this->answerDeadlineRefusal('Invalid request', 405);
            return;
        }

        // a failure is logged by the helper; retrying from the same page would send the same token again
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->answerDeadlineRefusal(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE, 403);
            return;
        }

        $resolved = $this->resolveAssignmentWithPaper($request->getParam('aid'), PaperAccess::MANAGE, Episciences_User_Assignment::ROLE_REVIEWER);
        if ($resolved instanceof ManagementRefusal) {
            $this->answerDeadlineRefusal($this->paperRefusalMessage($resolved, PaperAccess::MANAGE), $resolved->httpStatus());
            return;
        }

        ['assignment' => $assignment, 'paper' => $paper] = $resolved;

        $userDeadline = $post['deadline'] ?? '';
        $subject = $post['subject'] ?? null;
        $body = $post['body'] ?? null;
        // The deadline, the subject and the body of the message are text fields
        if (!is_string($userDeadline) || !is_string($subject) || !is_string($body)) {
            $this->answerDeadlineRefusal('Invalid request', 400);
            return;
        }

        $result = ['status' => 0];

        //user
        if ($assignment->isTmp_user()) {
            $reviewer = Episciences_TmpUsersManager::findById($assignment->getUid());
            if ($reviewer) {
                $reviewer->generateScreen_name();
            }
        } else {
            $reviewer = new Episciences_Reviewer;
            $reviewer->findWithCAS($assignment->getUid());
        }
        if (!$reviewer) {
            $result['message'] = $translator->translate("Impossible de trouver le relecteur");
            echo Zend_Json::encode($result);
            return;
        }

        if (
            $userDeadline === '' ||
            !Episciences_Tools::isValidSQLDate($userDeadline)
        ) {
            $result['message'] = $translator->translate("La date limite saisie est invalide.");
            echo Zend_Json::encode($result);
            return;
        }


        $journal = Episciences_ReviewsManager::find(RVCODE);

        // Retrieving time stamps from today's date
        $deadline = date('Y-m-d', strtotime($assignment->getDeadline()));

        try {
            $minDeadline = Episciences_Tools::subDateInterval($deadline, $journal->getSetting('rating_deadline_min'));
        } catch (Exception $e) {
            Episciences_View_Helper_Log::log($e->getMessage());
            $result['message'] = $e->getMessage();
            echo Zend_Json::encode($result);
            return;
        }
        $maxDeadline = Episciences_Tools::addDateInterval($deadline, $journal->getSetting('rating_deadline_max'));

        $minTimestamp = strtotime($minDeadline);
        $maxTimestamp = strtotime($maxDeadline);
        $userDeadlineTimestamp = strtotime($userDeadline);

        if ($userDeadlineTimestamp < $minTimestamp) {
            $result['message'] = sprintf(
                $translator->translate("La nouvelle date limite de rendu de relecture doit être postérieure au %s."),
                $this->view->Date($minDeadline, Episciences_Tools::getLocale())
            );
        } elseif ($userDeadlineTimestamp > $maxTimestamp) {
            $result['message'] = sprintf(
                $translator->translate("La nouvelle date limite de rendu de relecture doit être antérieure au %s."),
                $this->view->Date($maxDeadline, Episciences_Tools::getLocale())
            );
        }

        if (!empty($result['message'])) {
            echo Zend_Json::encode($result);
            return;
        }


        $oldDeadline = $assignment->getDeadline();

        //assignment update
        // The assignment keeps its deadline as an SQL date (its setter documents a DateTime)
        $assignment->setDeadline($userDeadline); // @phpstan-ignore argument.type
        $assignment->save();

        $paper->log(
            Episciences_Paper_Logger::CODE_NEW_REVIEWING_DEADLINE,
            Episciences_Auth::getUid(),
            ['oldDeadline' => $oldDeadline,
                'newDeadline' => $assignment->getDeadline(),
                'screenName' => Episciences_Auth::getScreenName()
            ]
        );

        //mail to the reviewer
        $this->sendMailFromModal($reviewer, $paper, $subject, $body, $post);

        //ajax response
        $result = [
            'status' => 1,
            'id' => (int)$assignment->getId(),
            'deadline' => $this->view->Date($userDeadline, Episciences_Tools::getLocale()),
            'docId' => $paper->getDocid()
        ];
        echo Zend_Json::encode($result);
    }

    /**
     * Whether the reviewer has a pending (not expired) or accepted invitation for the paper:
     * the same invitations as the ones left out of the lists of invitereviewerAction().
     * A new temporary account (no id yet) is matched by its e-mail address.
     */
    private function hasOngoingReviewerInvitation(Episciences_Paper $paper, int $uid, bool $isTmpUser, string $email = ''): bool
    {
        if ($uid <= 0 && (!$isTmpUser || trim($email) === '')) {
            return false;
        }

        $statuses = [Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_PENDING];
        $invitations = $paper->getInvitations($statuses, true);

        foreach ($statuses as $status) {
            foreach ($invitations[$status] ?? [] as $invitation) {
                if (self::isInvitationOf($invitation, $uid, $isTmpUser, $email)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $invitation
     */
    private static function isInvitationOf(array $invitation, int $uid, bool $isTmpUser, string $email): bool
    {
        if ($uid > 0) {
            return (int)$invitation['UID'] === $uid && (bool)$invitation['TMP_USER'] === $isTmpUser;
        }

        $invitedEmail = (string)($invitation['reviewer']['email'] ?? '');

        return $invitedEmail !== '' && strcasecmp(trim($invitedEmail), trim($email)) === 0;
    }

    /**
     * save reviewer invitation sent to a user
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws Exception
     */
    public function savereviewerinvitationAction(): bool
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();

        $target = $this->findInvitationTarget($request);
        if ($target === null) {
            return false;
        }
        ['paper' => $paper, 'volume' => $volume] = $target;
        // Reviewer pools: the volume of the current journal the invitation comes from, and whether it is a special issue
        $vid = $volume?->getVid();
        $special_issue = $volume !== null && (bool)$volume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE);
        $referer = $this->invitationReferer($request, (int)$paper->getDocid());

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->redisplayExpiredInvitation($request, $paper, $volume);
            return false;
        }

        $docId = (int)$paper->getDocid();

        $errors = [];

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $reviewer = $request->getPost('reviewer');
        if (!is_string($reviewer)) {
            $this->getResponse()->setHttpResponseCode(400);
            return false;
        }
        $reviewer = json_decode($reviewer, true);

        if (!is_array($reviewer)) {
            $this->refuseInvitation(400, 'Pour des raisons de sécurité le formulaire a expiré. Merci de soumettre à nouveau  le formulaire.', $referer);
            return false;
        }

        if (!isset($reviewer['firstname'])) {
            $reviewer['firstname'] = '';
        }
        $reviewer = self::trimNames($reviewer);

        // One reading of the posted reviewer for every step below: a value that is not an id nor an invitation type
        // is refused, not converted
        $reviewerId = self::postedReviewerId($reviewer['id'] ?? null);
        $invitationType = PositiveId::from($reviewer['invitation_type'] ?? null);
        if ($reviewerId === null || !in_array($invitationType, self::REVIEWER_INVITATION_TYPES, true)) {
            $this->refuseReviewerInvitation($referer);
            return false;
        }
        $isTmpReviewer = $invitationType === self::INVITATION_TYPE_NEW_USER;

        // A reviewer whose invitation for this paper is pending or accepted is not invited again
        // (a new temporary account, without id yet, by its e-mail address)
        if ($this->hasOngoingReviewerInvitation($paper, $reviewerId, $isTmpReviewer, is_string($reviewer['email'] ?? null) ? $reviewer['email'] : '')) {
            $this->refuseInvitedReviewer($paper, $reviewerId, $isTmpReviewer, 'reviewer_already_invited', 'Ce relecteur a déjà une invitation en attente ou acceptée pour cet article.', $referer);
            return false;
        }

        // An account is neither the contributor nor a co-author of the paper, nor a user who declared a conflict of
        // interest with it; a temporary account has its own ids
        if (
            !$isTmpReviewer && $reviewerId > 0 &&
            $this->findIneligibleUids($paper, [$reviewerId], [$reviewerId], Episciences_User_Assignment::ROLE_REVIEWER) !== []
        ) {
            $this->refuseInvitedReviewer($paper, $reviewerId, $isTmpReviewer, 'reviewer_not_eligible', 'Cette personne ne peut pas être invitée à relire cet article.', $referer);
            return false;
        }

        $recipient = $this->invitationRecipient($reviewerId, $reviewer, $isTmpReviewer);
        if ($recipient === null) {
            $this->refuseReviewerInvitation($referer);
            return false;
        }

        // the names of an existing account are not checked: they are not typed here
        if ($reviewerId === 0 && !self::hasValidNames($reviewer)) {
            $this->refuseInvitation(400, PersonName::MESSAGE, $referer);
            return false;
        }

        // The address of an account that may not review the paper, activated or not, is not invited either, with a new
        // temporary account or an existing one
        if ($isTmpReviewer && (new ReviewerCandidateSearch())->isAddressOfIneligibleAccount($paper, $recipient['email'], $this->conflictsOfInterestEnabled())) {
            $this->refuseInvitedReviewer($paper, $reviewerId, $isTmpReviewer, 'reviewer_not_eligible', 'Cette personne ne peut pas être invitée à relire cet article.', $referer);
            return false;
        }

        // No new temporary account for the address of an active account: this account is to be invited. An account not
        // activated yet does not count: the invitation page offers its owner a new activation link
        if ($reviewerId === 0 && Episciences_Reviewer_AccountResolver::findValidAccountUidByEmail(EmailPolicy::normalize($recipient['email'])) !== null) {
            $this->refuseInvitedReviewer($paper, $reviewerId, $isTmpReviewer, 'reviewer_has_account', 'Un compte existe déjà avec cette adresse de courriel : veuillez choisir ce compte pour inviter cette personne.', $referer);
            return false;
        }

        // save temporary user in USER_TMP table
        if ($reviewerId === 0 && $isTmpReviewer) {
            $tmp_user = new Episciences_User_Tmp([
                'email' => $reviewer['email'],
                'firstname' => $reviewer['firstname'],
                'lastname' => $reviewer['lastname'],
                'lang' => $reviewer['locale']]);
            $tmp_user->save();
            $uid = $tmp_user->getId();
        } else {
            $uid = $reviewerId;
        }

        // save assignment to db
        $params = [
            'rvid' => RVID,
            'itemid' => $docId,
            'tmp_user' => $isTmpReviewer ? 1 : 0,
            'item' => Episciences_User_Assignment::ITEM_PAPER,
            'roleid' => Episciences_User_Assignment::ROLE_REVIEWER,
            'status' => Episciences_User_Assignment::STATUS_PENDING,
            'deadline' => $request->getPost('deadline')
        ];
        $assignments = Episciences_UsersManager::assign($uid, $params);
        /** @var Episciences_User_Assignment $oAssignment */
        $oAssignment = array_shift($assignments);


        // save invitation to db
        $invitation = new Episciences_User_Invitation;
        $invitation->setAid($oAssignment->getId());
        $invitation->setSender_uid(Episciences_Auth::getUid());
        $invitation->save();

        // save invitation id
        $oAssignment->setInvitation_id($invitation->getId());
        $oAssignment->save();

        // save reviewer in a pool
        // if this is not a special volume, or reviewers are not encapsulated, save reviewer to global pool (journal)
        if (!$special_issue || !$review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_REVIEWERS)) {
            Episciences_ReviewersManager::addReviewerToPool($uid);
        }
        // then, if paper is attached to a volume, add the volume
        if ($vid) {
            Episciences_ReviewersManager::addReviewerToPool($uid, $vid);
        }

        // invitation answer url
        $url_params = [
            'controller' => 'reviewer',
            'action' => 'invitation',
            'id' => $invitation->getId()];
        if (array_key_exists('locale', $reviewer)) {
            $url_params['lang'] = $reviewer['locale'];
        }
        $linkToken = (new InvitationToken())->forInvitation($invitation);
        if ($linkToken !== null) {
            $url_params[InvitationToken::URL_PARAM] = $linkToken;
        } elseif ($isTmpReviewer) {
            // legacy invitation (no link token)
            $url_params['tmp'] = md5($recipient['email']);
        }

        $invitationUrl = self::buildBaseUrl() . $this->view->url($url_params);

        // la page de l'article sur l'archive ouverte
        $paperRepoUrl = $paper->getDocUrl();

        // get contributor details
        $contributor = new Episciences_User();
        $contributor->findWithCAS($paper->getUid());

        // reviewer invitation e-mail
        $mail = new Episciences_Mail('UTF-8');
        $mail->setDocid($docId, $paper->getPaperid());
        $mail->setSubject($post['subject']);
        $mail->setRawBody(HtmlBody::fromEditor((string)($post['body'] ?? '')));
        $mail->addTag(Episciences_Mail_Tags::TAG_INVITATION_URL, $invitationUrl);
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, self::buildPublicPaperUrl($paper->getDocid()));
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_REPO_URL, $paperRepoUrl); // La page de l'article sur Episciences
        $mail->addTag(Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME, $contributor->getFullName());
        $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN, sprintf('%s://%s%s',SERVER_PROTOCOL,$this->getRequest()->getHttpHost(), $this->url(['controller' => 'user', 'action' => 'lostlogin'])));
        $mail->addTag(Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN, sprintf('%s://%s%s',SERVER_PROTOCOL,$this->getRequest()->getHttpHost(), $this->url(['controller' => 'user', 'action' => 'lostlogin'])));
        $mail->addTo($recipient['email'], $recipient['full_name']);

        // Other reciptients
        $cc = (!empty($post['cc'])) ? explode(';', $post['cc']) : [];
        $bcc = (!empty($post['bcc'])) ? explode(';', $post['bcc']) : [];

        $this->addOtherRecipients($mail, $cc, $bcc);

        if (isset($post[Episciences_Mail_Send::ATTACHMENTS])) {
            $path = Episciences_Tools::getAttachmentsPath($paper->getDocid());
            foreach ((array)$post[Episciences_Mail_Send::ATTACHMENTS] as $attachment) {
                $filepath = Episciences_Tools::resolveAttachmentPath($path, $attachment);
                if ($filepath !== null) {
                    $mail->addAttachedFile($filepath);
                }
            }
        }
        $mail->writeMail();

        // invitation log
        $log = $paper->log(
            Episciences_Paper_Logger::CODE_REVIEWER_INVITATION,
            Episciences_Auth::getUid(),
            [
                'aid' => $oAssignment->getId(),
                'invitation_id' => $invitation->getId(),
                'tmp_user' => $oAssignment->isTmp_user(),
                'uid' => $uid,
                'pool' => ($vid) ? $vid : null,
                'user' => ['fullname' => $recipient['full_name']]]);
        if (!$log) {
            $errors[] = "Le log de l'invitation de relecteur n'a pas pu être enregistré";
        }

        // mail log
        $log = $paper->log(
            Episciences_Paper_Logger::CODE_MAIL_SENT,
            Episciences_Auth::getUid(),
            ['id' => $mail->getId(), 'mail' => $mail->toArray()]);
        if (!$log) {
            $errors[] = "Le log de l'e-mail n'a pas pu être enregistré";
        }

        if (empty($errors)) {
            $message = $translator->translate('Votre invitation a bien été envoyée.');
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
        } else {
            // premier message d'erreur
            $message = $translator->translate('Erreur') . ' : ' . $translator->translate($errors[0]);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        }

        $this->_helper->redirector->gotoUrl($referer);
        return true;
    }

    /**
     * Address and name the reviewer invitation is sent to. An existing account, temporary or not, is read again:
     * the posted values may be stale or forged. A new temporary account is created from the posted values.
     * An existing temporary account must already be a reviewer of this journal.
     * @param int $uid id of the account, 0 for a new temporary account
     * @param array<string, mixed> $reviewer posted reviewer
     * @return array{email: string, full_name: string, locale?: string|null, user_name?: string|null, screen_name?: string}|null
     *     null for an unknown account; an existing account also gives its language and names
     * @throws Zend_Db_Statement_Exception
     */
    private function invitationRecipient(int $uid, array $reviewer, bool $isTmpReviewer): ?array
    {
        if ($uid === 0) {
            $email = $reviewer['email'] ?? null;
            return $isTmpReviewer && is_string($email) && $email !== ''
                ? ['email' => $email, 'full_name' => is_string($reviewer['full_name'] ?? null) ? $reviewer['full_name'] : '']
                : null;
        }

        if ($isTmpReviewer) {
            $account = self::isTmpReviewerOfJournal($uid) ? Episciences_TmpUsersManager::findById($uid) : false;
        } else {
            $account = new Episciences_User();
            $account = $account->findWithCAS($uid) ? $account : false;
        }

        if (!$account instanceof Episciences_User) {
            return null;
        }
        $locale = $account->getLangueid();
        $userName = (string)$account->getUsername();

        return [
            'email' => (string)$account->getEmail(),
            'full_name' => $account->getFullName(),
            'locale' => is_string($locale) && $locale !== '' ? $locale : null,
            'user_name' => $userName !== '' ? $userName : null,
            'screen_name' => $account->getScreenName(),
        ];
    }

    /**
     * Posted reviewer without the spaces, tabs and line breaks around the names (pasted with them)
     *
     * @param array<string, mixed> $reviewer posted reviewer
     * @return array<string, mixed>
     */
    private static function trimNames(array $reviewer): array
    {
        foreach (self::REVIEWER_NAME_FIELDS as $field) {
            if (is_string($reviewer[$field] ?? null)) {
                $reviewer[$field] = trim($reviewer[$field]);
            }
        }

        return $reviewer;
    }

    /**
     * Whether the posted names of a new temporary account are plain text; a missing name is not an error here
     *
     * @param array<string, mixed> $reviewer posted reviewer
     */
    private static function hasValidNames(array $reviewer): bool
    {
        $validator = new PersonName();
        foreach (self::REVIEWER_NAME_FIELDS as $field) {
            if (isset($reviewer[$field]) && !$validator->isValid($reviewer[$field])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Posted id of the invited reviewer: 0 when there is none (new temporary account), null when it is not an id
     */
    private static function postedReviewerId(mixed $raw): ?int
    {
        if (in_array($raw, [null, 0, '0', ''], true)) {
            return 0;
        }

        return PositiveId::from($raw);
    }

    /**
     * Whether the temporary account has already been invited as a reviewer by this journal
     * @throws Zend_Db_Statement_Exception
     */
    private static function isTmpReviewerOfJournal(int $uid): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_ASSIGNMENTS, [new Zend_Db_Expr('1')])
            ->where('RVID = ?', RVID)
            ->where('UID = ?', $uid)
            ->where('TMP_USER = 1')
            ->where('ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            ->limit(1);

        return (bool)$db->fetchOne($select);
    }

    /**
     * Refuses a reviewer invitation whose reviewer is unknown: back to the page the invitation was opened from
     */
    private function refuseReviewerInvitation(string $referer): void
    {
        $this->refuseInvitation(400, "Ce compte n'existe pas.", $referer);
    }

    /**
     * Refuses a reviewer invitation. An Ajax request gets the HTTP status only; a form goes back to the page the
     * invitation was opened from, with the message.
     */
    private function refuseInvitation(int $status, string $message, string $referer): void
    {
        if ($this->getRequest()->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode($status);
            return;
        }

        $translated = Zend_Registry::get('Zend_Translate')->translate($message);
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($translated);
        $this->_helper->redirector->gotoUrl($referer);
    }

    /**
     * The invitation form expired (its token is not the one of the session): the invitation is not sent, and the
     * invitation page is displayed again with what the editor wrote and a new token, so that nothing is lost.
     *
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function redisplayExpiredInvitation(Zend_Controller_Request_Http $request, Episciences_Paper $paper, ?Episciences_Volume $volume): void
    {
        if ($request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        // The invitation page reads them from its POST: the paper and the volume already checked, not the values
        // sent in the URL of the form ('' for none)
        $page = $request->getQuery('page');
        $request->setPost([
            'docid' => (string)$paper->getDocid(),
            'vid' => $volume !== null ? (string)$volume->getVid() : '',
            'special_issue' => $volume !== null && $volume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE) ? 'true' : '',
            'page' => is_string($page) ? $page : '',
            // A reviewer invited again is given back by the draft only
            'reinvite_uid' => '',
        ]);

        $this->_helper->layout()->enableLayout();
        $this->_helper->viewRenderer->setNoRender(false);
        $this->_helper->viewRenderer->setScriptAction('invitereviewer');
        $this->invitereviewerAction();

        $form = $this->view->invitation_form;
        if (!$form instanceof Zend_Form) {
            // The invitation page was refused: nothing to give back
            return;
        }

        // Given back only when sent by the invitation page of this site: a page of another site (or of another
        // subdomain, the session cookie being sent to same-site requests) must not prefill an invitation
        $draft = self::isSameOriginRequest($request) ? $this->invitationDraft($request) : null;
        $this->view->js_draft = $draft;
        if ($draft !== null) {
            foreach (['cc', 'bcc', 'deadline'] as $name) {
                $value = $request->getPost($name);
                if (is_string($value)) {
                    $form->setDefault($name, $value);
                }
            }
        }

        $message = Zend_Registry::get('Zend_Translate')->translate(
            $draft !== null ? self::INVITATION_EXPIRED_TOKEN_MESSAGE : self::INVITATION_EXPIRED_TOKEN_NOT_KEPT_MESSAGE
        );
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
    }

    /**
     * Whether the request was sent by a page of this site (same origin): Sec-Fetch-Site, the Origin header otherwise;
     * false when the browser sends neither
     */
    private static function isSameOriginRequest(Zend_Controller_Request_Http $request): bool
    {
        $fetchSite = $request->getHeader('Sec-Fetch-Site');
        if (is_string($fetchSite) && $fetchSite !== '') {
            return $fetchSite === 'same-origin';
        }

        $origin = $request->getHeader('Origin');
        if (!is_string($origin) || $origin === '') {
            return false;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }
        $port = parse_url($origin, PHP_URL_PORT);

        return strcasecmp(is_int($port) ? $host . ':' . $port : $host, (string)$request->getHttpHost()) === 0;
    }

    /**
     * Reviewer, subject and body of an invitation that was not sent, as a JSON object written in a script of the
     * invitation page; null when no valid reviewer was chosen (the page starts again from the reviewer choice).
     * The reviewer is read as the invitation would read it: an account is given back with its current names, language
     * and e-mail address, not the posted ones.
     *
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    private function invitationDraft(Zend_Controller_Request_Http $request): ?string
    {
        $reviewer = json_decode((string)$request->getPost('reviewer'), true);
        if (!is_array($reviewer)) {
            return null;
        }

        $reviewerId = self::postedReviewerId($reviewer['id'] ?? null);
        $invitationType = PositiveId::from($reviewer['invitation_type'] ?? null);
        if ($reviewerId === null || !in_array($invitationType, self::REVIEWER_INVITATION_TYPES, true)) {
            return null;
        }

        $recipient = $this->invitationRecipient($reviewerId, $reviewer, $invitationType === self::INVITATION_TYPE_NEW_USER);
        if ($recipient === null) {
            return null;
        }

        $kept = array_merge(self::draftReviewerFields($reviewer), $recipient, [
            'id' => $reviewerId > 0 ? $reviewerId : null,
            'invitation_type' => $invitationType,
        ]);

        return json_encode([
            'reviewer' => $kept,
            'subject' => (string)$request->getPost('subject'),
            'body' => (string)$request->getPost('body'),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /**
     * Posted reviewer fields given back to the invitation page: the known keys with a scalar value only
     *
     * @param array<mixed> $reviewer
     * @return array<string, string|int|null>
     */
    private static function draftReviewerFields(array $reviewer): array
    {
        $kept = [];
        foreach (self::INVITATION_DRAFT_REVIEWER_KEYS as $key) {
            if (!array_key_exists($key, $reviewer)) {
                continue;
            }
            $value = $reviewer[$key];
            if ($value === null || is_string($value) || is_int($value)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /**
     * Whether a reviewer of the paper may be invited again; same checks as when the invitation is saved
     * @param array<string, mixed> $reviewer type of invitation and e-mail address of the reviewer
     * @throws Zend_Db_Statement_Exception
     */
    private function mayBeInvitedAgain(Episciences_Paper $paper, int $uid, array $reviewer): bool
    {
        // a temporary account has its own ids: only its address tells whose it is
        if ($reviewer['type'] === self::INVITATION_TYPE_NEW_USER) {
            $email = is_string($reviewer['email']) ? $reviewer['email'] : '';

            return !(new ReviewerCandidateSearch())->isAddressOfIneligibleAccount($paper, $email, $this->conflictsOfInterestEnabled());
        }

        return $this->findIneligibleUids($paper, [$uid], [$uid], Episciences_User_Assignment::ROLE_REVIEWER) === [];
    }

    /**
     * Refuses the invitation of a reviewer who may not review the paper; the refusal is recorded in the access log
     */
    private function refuseInvitedReviewer(Episciences_Paper $paper, int $reviewerId, bool $isTmpReviewer, string $reason, string $message, string $referer): void
    {
        AccessLog::denied(
            $this->getRequest()->isXmlHttpRequest() ? AccessLog::HTTP_FORBIDDEN : AccessLog::ACCESS_REDIRECTED,
            $reason,
            ['docid' => $paper->getDocid(), 'target_uid' => $reviewerId, 'tmp_user' => $isTmpReviewer]
        );
        $this->refuseInvitation(403, $message, $referer);
    }

    /**
     * Paper and volume of a reviewer invitation: a POST request for a paper the logged user manages, with text
     * fields, and a volume of the current journal when one is given.
     * @return array{paper: Episciences_Paper, volume: Episciences_Volume|null}|null null when the request has been answered
     * @throws Zend_Db_Statement_Exception
     */
    private function findInvitationTarget(Zend_Controller_Request_Http $request): ?array
    {
        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return null;
        }

        // Access first: a user who may not manage the paper is refused, not told that the form expired
        $paper = $this->resolvePaper($request->getParam('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return null;
        }

        foreach (['reviewer', 'subject', 'body', 'cc', 'bcc', 'deadline', 'referer'] as $field) {
            $value = $request->getPost($field);
            if ($value !== null && !is_string($value)) {
                $this->getResponse()->setHttpResponseCode(400);
                return null;
            }
        }

        $volume = $this->findInvitationVolume($request->getParam('vid'));
        if ($volume === false) {
            // Answered as an unknown paper
            $this->denyPaperAccess(ManagementRefusal::OTHER_JOURNAL, PaperAccess::MANAGE);
            return null;
        }

        return ['paper' => $paper, 'volume' => $volume];
    }

    /**
     * Volume of the current journal a reviewer invitation comes from: null when none is given, false when the
     * given one is not a volume of the current journal
     * @throws Zend_Db_Statement_Exception
     */
    private function findInvitationVolume(mixed $rawVid): Episciences_Volume|false|null
    {
        if (in_array($rawVid, [null, '', '0'], true)) {
            return null;
        }

        $vid = PositiveId::from($rawVid);
        $volume = $vid === null ? false : Episciences_VolumesManager::find($vid, RVID);
        if (!$volume instanceof Episciences_Volume) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal', ['vid' => $vid]);
            return false;
        }

        return $volume;
    }

    /**
     * Page to go back to after a reviewer invitation: the posted referer when it is a page of this site,
     * the management page of the paper otherwise
     */
    private function invitationReferer(Zend_Controller_Request_Http $request, int $docId): string
    {
        return LocalPath::from($request->getPost('referer'))
            ?? $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]);
    }

    /**
     * Accept paper
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function acceptAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getParam('id'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }
        $docId = $paper->getDocid();

        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        if ($request->isPost()) {

            $csrfName = 'csrf_accept_' . $docId;
            $post = $request->getPost();
            if (!Episciences_Csrf_Helper::validateFormToken($csrfName, $post, 'unique')) {
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;
            }

            $doneByUid = Episciences_Auth::getUid();

            $data = $request->getPost();

            // get contributor detail
            $contributor = new Episciences_User;
            $contributor->findWithCAS($paper->getUid());

            // define new status
            if ($paper->getRepoid()) {
                // repository version
                $status = Episciences_Paper::STATUS_ACCEPTED;
            } else { // tmp version
                $status = Episciences_Paper::STATUS_TMP_VERSION_ACCEPTED;
                // save comment
                $subject = $data['acceptancesubject'];
                $message = $data['acceptancemessage'];

                $deadline = $data['minor-revisiondeadline'] ?? null;

                // prepare comment options
                $options = [];

                if ($deadline) {
                    $options['deadline'] = $deadline;
                }

                $options['isAlreadyAccepted'] = true;

                $comment = new Episciences_Comment([
                    'docid' => $docId,
                    'uid' => $doneByUid,
                    'message' => $message,
                    'type' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
                    'deadline' => $deadline,
                    'options' => $options
                ]);

                $comment->save();

                // log minor revision request
                $paper->log(
                    Episciences_Paper_Logger::CODE_MINOR_REVISION_REQUEST,
                    $doneByUid,
                    [
                        'id' => $comment->getPcid(),
                        'deadline' => $deadline,
                        'subject' => $subject,
                        'message' => $message,
                        'isAlreadyAccepted' => true
                    ]);
            }

            // update paper status
            $paper->setStatus($status);
            if ($paper->save()) {

                // log new status
                $paper->log(Episciences_Paper_Logger::CODE_STATUS, $doneByUid, ['status' => $paper->getStatus()]);

                // send mail to contributor
                $this->sendMailFromModal($contributor, $paper, $data['acceptancesubject'], $data['acceptancemessage'], $data);

                // Une fois la version acceptée, les relecteurs devraient être notifiés (leurs éviter de poursuivre un travail inutile).
                $this->paperStatusChangedNotifyReviewer($paper, Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_ACCEPTED_STOP_PENDING_REVIEWING);

                //delete unanswered rating invitations

                $this->deleteUnansweredInvitations($paper);

                //Notification de rédcateurs + autres, si le bon paramétrage a été choisi

                if (!$paper->isTmp()) {
                    $managersNotificationTemplate = Episciences_Mail_TemplatesManager::TYPE_PAPER_ACCEPTED_EDITORS_COPY;

                    $additionalTags = [
                        Episciences_Mail_Tags::TAG_REVIEW_CE_RESOURCES_NAME => RVCODE . '_' . CE_RESOURCES_NAME,
                        Episciences_Mail_Tags::TAG_ALL_REVIEW_RESOURCES_LINK => sprintf('%s://%s%s', SERVER_PROTOCOL, $this->getRequest()->getHttpHost(), $this->url(['controller' => 'website', 'action' => 'public']))
                    ];

                    if ($journal->getDoiSettings()->getDoiAssignMode() === Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_AUTO) {
                        Episciences_Paper::createPaperDoi(RVID, $paper);
                    }


                } else {
                    $managersNotificationTemplate = Episciences_Mail_TemplatesManager::TYPE_PAPER_ACCEPTED_TMP_VERSION_MANAGERS_COPY;

                    $additionalTags = [
                        Episciences_Mail_Tags::TAG_REQUESTER_SCREEN_NAME => Episciences_Auth::getScreenName(),
                        Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME => $contributor->getFullName()
                    ];

                }

                $this->paperStatusChangedNotifyManagers($paper, $managersNotificationTemplate, Episciences_Auth::getUser(), $additionalTags);

                $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');

            } else {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti !");
            }

        }

        $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
    }

    /**
     * send a mail to other editors for asking their opinion
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function askothereditorsAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $rawId = $request->getParam('id');
        $parsedDocId = PositiveId::from($rawId);
        $paperUrl = $parsedDocId !== null
            ? $this->_helper->url('view', self::ADMINISTRATE_PAPER_CONTROLLER, null, ['id' => $parsedDocId])
            : $this->buildPapersListUrl();

        if (!$request->isPost()) {
            $this->_helper->redirector->gotoUrl($paperUrl);
            return;
        }

        // a failure is logged by the helper; the redirection reloads the page, but the typed message is lost
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->rejectInvalidFormRequestToken($paperUrl);
            return;
        }

        $paper = $this->resolvePaper($rawId, PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $post = $request->getPost();
        $subject = $post['askothereditorssubject'] ?? '';
        $message = $post['askothereditorsmessage'] ?? '';
        if (!is_string($subject) || !is_string($message)) {
            $this->addErrorFlashMessage('Une erreur est survenue.');
            $this->_helper->redirector->gotoUrl($paperUrl);
            return;
        }

        foreach ($this->findAskedEditors($post, $paper) as $editor) {
            $this->sendMailFromModal($editor, $paper, $subject, $message, $post);
        }

        $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');
        $this->_helper->redirector->gotoUrl($paperUrl);
    }

    /**
     * Editors checked in the "ask other editors" form ("editor_<uid>" fields): only eligible editors
     * and chief editors of the journal, other than the sender, may be asked; any other user is left out and logged.
     * @param array<string, mixed> $post
     * @return list<Episciences_Editor>
     * @throws Zend_Db_Statement_Exception
     */
    private function findAskedEditors(array $post, Episciences_Paper $paper): array
    {
        $journalEditors = Episciences_UsersManager::getUsersWithRoles([Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_CHIEF_EDITOR]);
        unset($journalEditors[(int)Episciences_Auth::getUid()]);

        $candidateUids = [];
        foreach (array_keys($post) as $name) {
            if (!preg_match('/^editor_(\d+)$/', (string)$name, $matches)) {
                continue;
            }
            $uid = PositiveId::from($matches[1]);
            if ($uid === null) {
                continue;
            }
            if (!array_key_exists($uid, $journalEditors)) {
                AccessLog::denied(AccessLog::MAIL_RECIPIENTS_REFUSED, 'not_journal_editor', static::paperLogContext($paper) + ['recipient_uid' => $uid]);
                continue;
            }
            $candidateUids[] = $uid;
        }

        // Exclude the contributor, co-authors and editors with a declared conflict of interest
        $ineligible = $this->findIneligibleUids($paper, $candidateUids, $candidateUids, Episciences_User_Assignment::ROLE_REVIEWER);
        foreach ($ineligible as $uid) {
            AccessLog::denied(AccessLog::MAIL_RECIPIENTS_REFUSED, 'recipient_not_eligible', static::paperLogContext($paper) + ['recipient_uid' => $uid]);
        }

        $editors = [];
        foreach (array_diff($candidateUids, $ineligible) as $uid) {
            $editor = new Episciences_Editor();
            if ($editor->findWithCAS($uid)) {
                $editors[] = $editor;
            }
        }

        return $editors;
    }

    /**
     * publish paper
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function publishAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getParam('id'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        if (!EditorialDecisionPolicy::mayPublish(
            Episciences_Auth::isAllowedToManagePaper(),
            $paper->isApprovedByAuthor(),
            $paper->getCopyEditor(Episciences_Auth::getUid())
        )) {
            $this->refuseManagement(ManagementRefusal::PERMISSIONS, $paper, !$request->isXmlHttpRequest());
            $this->denyPaperAccess(ManagementRefusal::PERMISSIONS, PaperAccess::MANAGE);
            return;
        }
        $docId = $paper->getDocid();

        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        if ($request->isPost()) {

            $csrfName = 'csrf_publish_' . $docId;
            $post = $request->getPost();
            if (!Episciences_Csrf_Helper::validateFormToken($csrfName, $post, 'unique')) {
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;
            }

            $data = $request->getPost();

            // get contributor detail
            $contributor = new Episciences_User;
            $contributor->findWithCAS($paper->getUid());

            $paper->setPublication_date(date("Y-m-d H:i:s"));


            // update paper status
            $paper->setStatus(Episciences_Paper::STATUS_PUBLISHED);
            //delete paper password
            $paper->setPassword();

            if ($paper->isPreprint()) { // force article's type tor 'article'
                $currentType = $paper->getType();
                $currentType[Episciences_Paper::TITLE_TYPE] = Episciences_Paper::ARTICLE_TYPE_TITLE;
                $paper->setType($currentType);
            }

            if ($paper->save()) {
                // log new status
                $paper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()]);

                // send mail to contributor
                $this->sendMailFromModal($contributor, $paper, $data['publicationsubject'], $data['publicationmessage'], $data);

                //Notifier les relecteurs
                $this->paperStatusChangedNotifyReviewer($paper, Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_PUBLISHED_REQUEST_STOP_PENDING_REVIEWING);

                // Notifier les rédacteurs + préparateurs de copie de l'article + selon les pramètres de la revue: red. en chef, admins et secrétaires de red.
                $this->paperStatusChangedNotifyManagers($paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_PUBLISHED_EDITOR_COPY, Episciences_Auth::getUser());
                $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');

                $this->_helper->FlashMessenger->setNamespace('success')->addMessage(
                    $this->view->translate("Vous pouvez partager cette publication")
                    . '&nbsp;<a class="btn btn-default" href="'
                    . self::buildBaseUrl() . $this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]) . '#share">'
                    . $this->view->translate('Partager')
                    . '</a>');

                $this->indexAndCOARNotify($paper, $journal);

            } else {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti !");
            }

        }

        $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
    }

    /**
     * decline a paper
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function refuseAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getParam('id'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }
        $docId = $paper->getDocid();

        if ($request->isPost()) {

            $csrfName = 'csrf_refuse_' . $docId;
            $post = $request->getPost();
            if (!Episciences_Csrf_Helper::validateFormToken($csrfName, $post, 'unique')) {
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;
            }

            $data = $request->getPost();

            // get contributor detail
            $submitter = new Episciences_User;
            $submitter->findWithCAS($paper->getUid());

            $refusalDetail = $this->refusalLogDetail($data['refusal_template_id'] ?? null);

            // update status
            $paper->setStatus(Episciences_Paper::STATUS_REFUSED);

            // reset paper password
            $paper->setPassword();

            if ($paper->save()) {

                // log new status
                $paper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()] + $refusalDetail);

                // send mail to contributor
                $this->sendMailFromModal($submitter, $paper, $data['refusalsubject'], $data['refusalmessage'], $data);

                //Notifier les relecteurs
                $this->paperStatusChangedNotifyReviewer($paper, Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_REFUSED_REQUEST_STOP_PENDING_REVIEWING);

                // Selon les paramètres de la revue, notifier les administrateurs, rédacteurs en chefs et secrétaires de rédaction.
                $this->paperStatusChangedNotifyManagers($paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED_EDITORS_COPY, Episciences_Auth::getUser());

                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Vos modifications ont bien été prises en compte');
            } else {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti !");
            }
        }

        $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
    }

    /**
     * Type of refusal and mail template kept in the history of a refused paper.
     *
     * The mail was written by the user: a template that is not one of the journal, or no longer, does not prevent the
     * refusal. No type is kept then: that of the main template would be wrong.
     *
     * @param mixed $postedTemplateId variant chosen in the refusal form; none for the main template of the journal
     * @return array{refusal_type: ?string, template_key: ?string, template_id: ?int, template_name: ?array<string, string>}
     * @throws Zend_Exception
     */
    private function refusalLogDetail(mixed $postedTemplateId): array
    {
        $template = null;

        if ($postedTemplateId === null || $postedTemplateId === '') {
            $mainTemplate = new Episciences_Mail_Template();
            $mainTemplate->setRvcode(RVCODE);
            $template = $mainTemplate->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED) ? $mainTemplate : null;
        } else {
            $id = PositiveId::from($postedTemplateId);
            $template = $id === null
                ? null
                : (new TemplateVariantManager(Zend_Db_Table_Abstract::getDefaultAdapter()))->findOneForJournal($id, Episciences_Mail_TemplatesManager::TYPE_PAPER_REFUSED, (int)RVID);

            if ($template === null) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal', ['template_id' => is_scalar($postedTemplateId) ? (string)$postedTemplateId : '']);
            }
        }

        return [
            'refusal_type' => $template?->getRefusalType()?->value,
            'template_key' => $template === null ? null : (string)$template->getKey(),
            'template_id' => $template === null ? null : (int)$template->getId(),
            // The main template has the same name in every journal
            'template_name' => $template?->isVariant() ? self::templateNames($template) : null,
        ];
    }

    /**
     * Name of a template in every language of the journal: the reader of the history may use another one than its author,
     * and the template may have been deleted since.
     *
     * @return array<string, string>|null null without any name
     */
    private static function templateNames(Episciences_Mail_Template $template): ?array
    {
        $template->loadTranslations();
        $names = array_filter(
            (array)$template->getNameTranslations(),
            static fn(mixed $name): bool => is_string($name) && trim($name) !== ''
        );

        return $names === [] ? null : $names;
    }

    /**
     * suggest status change from an editor
     * (can suggest: accept, decline, ask for a revision)
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     */
    public function suggeststatusAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost()) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        $paper = $this->resolvePaper($request->getQuery('id'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $docId = (int)$paper->getDocid();
        $viewUrl = $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]);
        $post = $request->getPost();

        if (!Episciences_PapersManager::getSuggestStatusForm($docId)->isValid($post)) {
            $this->addErrorFlashMessage('Pour des raisons de sécurité le formulaire a expiré. Merci de soumettre à nouveau  le formulaire.');
            $this->_helper->redirector->gotoUrl($viewUrl);
            return;
        }

        $suggestion = self::findPostedSuggestion($post);
        if ($suggestion === null) {
            $this->addErrorFlashMessage("Une erreur s'est produite pendant l'enregistrement de vos modifications.");
            $this->_helper->redirector->gotoUrl($viewUrl);
            return;
        }

        // load paper metadata
        $paper->getAllMetadata();

        $oComment = new Episciences_Comment();
        $oComment->setType($suggestion['type']);
        $oComment->setDocid($docId);
        $oComment->setMessage((string)$post[$suggestion['input']]);
        $oComment->save();

        // sent to chief editors, secretaries and administrators, depending on the journal settings
        $this->newCommentNotifyManager($paper, $oComment);

        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Vos modifications ont bien été prises en compte');
        $this->_helper->redirector->gotoUrl($viewUrl);
    }

    /**
     * Comment type and comment field of the suggestion posted by the editor, null when none was posted
     * @param array<mixed> $post
     * @return array{type: int, input: string}|null
     */
    private static function findPostedSuggestion(array $post): ?array
    {
        $suggestions = [
            'confirm_accept' => ['type' => Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION, 'input' => 'comment_accept'],
            'confirm_refuse' => ['type' => Episciences_CommentsManager::TYPE_SUGGESTION_REFUS, 'input' => 'comment_refuse'],
            'confirm_newversion' => ['type' => Episciences_CommentsManager::TYPE_SUGGESTION_NEW_VERSION, 'input' => 'comment_newversion'],
        ];

        foreach ($suggestions as $button => $suggestion) {
            if (array_key_exists($button, $post) && is_string($post[$suggestion['input']] ?? null)) {
                return $suggestion;
            }
        }

        return null;
    }

    /**
     * display paper master volume (ajax display refresh)
     * @throws Zend_Exception
     */
    public function refreshmastervolumeAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docId'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }

        $from = $request->getPost('from');
        $vid = PositiveId::from($request->getPost('vid'));
        $volume = $vid === null ? false : Episciences_VolumesManager::find($vid, RVID);

        $htmlPosition = '';

        if ($volume) {
            $htmlPosition = $this->view->partial('partials/paper_volume_position.phtml', [
                'docId' => $paper->getDocid(),
                'vid' => $volume->getVid(),
                'position' => $paper->getPosition(),
                'from' => $from
            ]);
        }

        echo ($volume) ? ($this->view->escape($volume->getName()) . $htmlPosition) : Zend_Registry::get('Zend_Translate')->translate('aucun');
    }

    /**
     * display paper secondary volumes (ajax display refresh)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function refreshothervolumesAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $paper->loadOtherVolumes();
        $review = Episciences_ReviewsManager::find(RVID);
        $volumes = $review->getVolumes();

        echo $this->view->partial('partials/paper_other_volumes.phtml', ['article' => $paper, 'volumes' => $volumes]);
        return true;
    }

    /**
     * display paper section (ajax display refresh)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function displaysectionAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $partial = filter_var($request->getPost('partial'), FILTER_VALIDATE_BOOLEAN);

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $isAllowed = (
            (Episciences_Auth::isSecretary() || $paper->getEditor(Episciences_Auth::getUid())) &&
            (Episciences_Auth::getUid() !== $paper->getUid())
        );

        $review = Episciences_ReviewsManager::find(RVID);
        $sections = $review->getSections();

        echo $this->view->partial('partials/paper_section.phtml', [
            'article' => $paper,
            'sections' => $sections,
            'isPartial' => $partial,
            'isAllowed' => $isAllowed
        ]);
        return true;
    }

    /**
     * editor assignment form
     * @return bool
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function editorsformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        $docId = (int)$paper->getDocid();
        $volume = $this->resolveOptionalVolumeForAssignmentForm($request->getPost('vid'), $docId);
        if ($volume === false) {
            return false;
        }

        $editors = $this->getEditors($paper);
        if ($volume instanceof Episciences_Volume) {
            // An editor of the volume already assigned stays in the form, whatever the account: saving it without
            // them would remove their assignment
            $assigned = array_intersect_key($volume->getEditors(), $paper->getEditors());
            $editors = array_replace($editors, $volume->getAssignableEditors(), $assigned);
        }

        // Exclure l'auteur de l'article
        unset($editors[$paper->getUid()]);

        $editors = $this->withoutIneligibleUsers($paper, $editors, $paper->getEditors(), Episciences_User_Assignment::ROLE_EDITOR);

        //Exclure les rédacteurs qui ont déjà refusés la supervision de l'article
        foreach ($editors as $uid => $editor) {
            if (!$paper->getEditor($uid) && Episciences_EditorsManager::isMonitoringRefused($uid, $docId)) {
                unset($editors[$uid]);
            }
        }

        $this->view->suggestedEditors = Episciences_EditorsManager::getSuggestedEditors($docId);

        if ($editors) {
            try {
                $this->view->editors = $editors;
                $this->view->editorsForm = Episciences_PapersManager::getEditorsForm($docId, $editors);

                // Get unavailable editors
                $unavailableEditors = [];
                foreach ($editors as $editor) {
                    if (!Episciences_UsersManager::isEditorAvailable($editor->getUid(), RVID)) {
                        $unavailableEditors[] = $editor->getUid();
                    }
                }
                $this->view->unavailableEditors = $unavailableEditors;
            } catch (Exception $e) {
                trigger_error('EDITORS_FORM_ACTION : ' . $e, E_USER_WARNING);
            }
        }

        $this->_helper->layout->disableLayout();
        return true;

    }

    /**
     * formulaire d'assigantion des CE
     * @return bool
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function copyeditorsformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        $docId = (int)$paper->getDocid();
        $volume = $this->resolveOptionalVolumeForAssignmentForm($request->getPost('vid'), $docId);
        if ($volume === false) {
            return false;
        }

        $copyEditors = $this->getCopyEditors($paper);
        if ($volume instanceof Episciences_Volume) {
            $copyEditors = array_replace($copyEditors, $volume->getCopyEditors());
        }

        // Exclure l'auteur de l'article
        unset($copyEditors[$paper->getUid()]);

        $copyEditors = $this->withoutIneligibleUsers($paper, $copyEditors, $paper->getCopyEditors(), Episciences_User_Assignment::ROLE_COPY_EDITOR);

        if (!empty($copyEditors)) {
            $this->view->copyEditors = $copyEditors;
            try {
                $this->view->copyEditorsForm = Episciences_PapersManager::getCopyEditorsForm($docId, $copyEditors);

            } catch (Exception $e) {
                trigger_error('COPY_EDITORS_FORM_ACTION : ' . $e, E_USER_WARNING);
            }

        }

        $this->_helper->layout->disableLayout();
        return true;
    }

    /**
     * Optional positive identifier from request input: null when omitted/empty/zero,
     * positive int when valid, false when malformed.
     */
    private static function parseOptionalPositiveId(mixed $raw): int|false|null
    {
        if (in_array($raw, [null, '', 0, '0'], true)) {
            return null;
        }

        return PositiveId::from($raw) ?? false;
    }

    /**
     * Volume of the current journal for an assignment form: null when none is selected,
     * false when the parameter is invalid (400) or the volume does not belong to the journal (404).
     */
    private function resolveOptionalVolumeForAssignmentForm(mixed $rawVid, int $docId): Episciences_Volume|false|null
    {
        $vid = self::parseOptionalPositiveId($rawVid);
        if ($vid === null) {
            return null;
        }

        if ($vid === false) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(400);
            return false;
        }

        $volume = Episciences_VolumesManager::find($vid, RVID);
        if (!$volume instanceof Episciences_Volume) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal', ['docid' => $docId, 'vid' => $vid]);
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(404);
            return false;
        }

        return $volume;
    }

    /**
     * save paper copy editors
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function savecopyeditorsAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->findPaperForAssignment($request);
        if ($paper === null) {
            return;
        }

        if ($request->isPost() && $request->get('type') === 'copyeditors') {

            // added and removed copy editors
            $changes = $this->findAssignmentChanges($request, $paper, 'copyeditors', $paper->getCopyEditors(), Episciences_User_Assignment::ROLE_COPY_EDITOR);
            if ($changes === null) {
                return;
            }
            ['added' => $added, 'removed' => $removed] = $changes;

            $docId = (int)$paper->getDocid();

            // Rédacteurs assignés à l'article
            /** @var Episciences_Editor $assignedEditors */
            $recipients = $this->getAllEditors($paper);
            // Selon les paramètres de la revue, notifier les rédacteurs en chef, secrétaires de rédaction + administrateurs
            Episciences_Review::checkReviewNotifications($recipients);

            Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);

            $CC = $paper->extractCCRecipients($recipients);

            if (empty($recipients)) {
                $recipients = $CC;
                $CC = [];
            }

            //admin paper URL
            $adminPaperUrl = $this->adminPaperUrl($docId);

            // public paperURL
            $paperUrl = $this->publicPaperUrl($docId);

            if (!empty($removed)) {
                $this->unssignUser($paper, $removed, $paperUrl, Episciences_User_Assignment::ROLE_COPY_EDITOR, Episciences_Auth::getUid());
            }

            if (!empty($added)) {

                $author = new Episciences_User();
                $author->findWithCAS($paper->getUid());
                $aLocale = $author->getLangueid();

                $added = $this->assignUser($paper, $added, $adminPaperUrl, Episciences_User_Assignment::ROLE_COPY_EDITOR);

                // Envoi de mails a l'auteur
                $commonTags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
                    Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid()
                ];

                $authorTags = array_merge(
                    [
                        Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl,
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($aLocale, true),
                        Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($aLocale),
                        Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $aLocale)
                    ], $commonTags);

                Episciences_Mail_Send::sendMailFromReview($author, Episciences_Mail_TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN_AUTHOR_COPY, $authorTags, $paper);

                // informer les rédacteurs, autres corrceteurs, administrateurs, secrétaires de rédaction et rédcateurs en chefs
                Episciences_Submit::addIfNotExists($this->getAllCopyEditors($paper), $recipients);
                /** @var Episciences_User $recipient */
                foreach ($recipients as $recipient) {
                    $rLocale = $recipient->getLangueid();

                    if (in_array($recipient->getUid(), $added)) { // empilement des rôles , ne pas renvoyer le mail
                        continue;
                    }

                    $recipientTags = array_merge(
                        [
                            Episciences_Mail_Tags::TAG_PAPER_URL => $adminPaperUrl,
                            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($rLocale, true),
                            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($rLocale),
                        ], $commonTags);

                    Episciences_Mail_Send::sendMailFromReview(
                        $recipient, Episciences_Mail_TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN_EDITOR_COPY, $recipientTags,
                        $paper, null, [], false, $CC
                    );
                    //reset $CC
                    $CC = [];
                }
            }

            echo Zend_Json_Encoder::encode(['result' => true]);
        }
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $added
     * @param string $paper_url
     * @param string $userAssignment
     * @return array
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function assignUser(Episciences_Paper $paper, array $added, string $paper_url = '', string $userAssignment = Episciences_User_Assignment::ROLE_EDITOR): array
    {
        $loggerType = Episciences_Paper_Logger::CODE_EDITOR_ASSIGNMENT;
        $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_ASSIGN;

        if ($userAssignment === Episciences_Acl::ROLE_COPY_EDITOR) {
            $loggerType = Episciences_Paper_Logger::CODE_COPY_EDITOR_ASSIGNMENT;
            $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COPY_EDITOR_ASSIGN;
        }

        foreach ($added as $uid) {

            // fetch user data
            $assignedUser = new Episciences_User;
            $assignedUser->findWithCAS($uid);
            $locale = $assignedUser->getLangueid();

            // save new user assignment
            try {
                $aid = $paper->assign($uid, $userAssignment);
            } catch (Exception $e) {
                trigger_error($e . ' : ASSIGN_USER_UID : ' . $assignedUser->getUid() . ' Paper ID : ' . $paper->getDocid());
                continue;
            }

            // log assignment
            if (
                !$paper->log($loggerType, Episciences_Auth::getUid(), ["aid" => $aid, "user" => $assignedUser->toArray()])
            ) {
                trigger_error('Error: failed to log ' . $loggerType . ' AID : ' . $aid . ' UID : ' . $assignedUser->getUid());
            }

            $tags = [

                Episciences_Mail_Tags::TAG_SENDER_EMAIL => Episciences_Auth::getEmail(),
                Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $assignedUser->getUsername(),
                Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $assignedUser->getFullName(),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata(),
                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
                Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url

            ];

            Episciences_Mail_Send::sendMailFromReview($assignedUser, $templateType, $tags, $paper);
        }
        return $added;
    }

    /**
     * Paper whose volumes or section the logged user may change, null when the request is already answered
     * (request without its token, paper the user may not manage)
     * @throws Zend_Db_Statement_Exception
     */
    private function findTaxonomyPaper(Zend_Controller_Request_Http $request, bool $withXsl): ?Episciences_Paper
    {
        // Check the request and its token before loading anything
        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return null;
        }

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, $withXsl);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return null;
        }

        return $paper;
    }

    /**
     * Volume or section posted for a paper: 0 for none ('' or '0'), null when the value is not an id
     */
    private static function optionalTaxonomyId(mixed $raw): ?int
    {
        return in_array($raw, ['', '0'], true) ? 0 : PositiveId::from($raw);
    }

    /**
     * Secondary volume ids posted for a paper, null when the value is not a list of ids
     * @return list<int>|null
     */
    private static function postedVolumeIds(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $vids = [];
        foreach ($raw as $rawVid) {
            $vid = PositiveId::from($rawVid);
            if ($vid === null) {
                return null;
            }
            $vids[] = $vid;
        }

        return $vids;
    }

    /**
     * Answer a volume or a section that is not one of the current journal as an unknown paper
     * @param array<string, int> $context
     */
    private function denyTaxonomyTarget(string $reason, array $context): void
    {
        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, $reason, $context);
        $this->denyPaperAccess(ManagementRefusal::OTHER_JOURNAL, PaperAccess::MANAGE);
    }

    /**
     * save paper master volume
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function savemastervolumeAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // loaded with its metadata: save() rebuilds the stored JSON document from them
        $paper = $this->findTaxonomyPaper($request, true);
        if ($paper === null) {
            return;
        }

        $vid = self::optionalTaxonomyId($request->getPost('vid'));
        if ($vid === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        // the target volume must belong to the current journal (0 = no volume)
        if ($vid > 0 && !Episciences_VolumesManager::find($vid, RVID)) {
            $this->denyTaxonomyTarget('volume_not_in_journal', ['vid' => $vid]);
            return;
        }

        $docId = (int)$paper->getDocid();
        $oldVid = $paper->getVid();

        if ($vid !== $oldVid) {

            if (
                $oldVid &&
                !$paper->deletePosition() //deletion of the old position
            ) {
                $logMsg = 'Moving a paper (docId = . ' . $docId . ') from (vid = ' . $oldVid . ') ' . 'to (vid = ' . $vid . '): failed to delete position in old volume';
                $logMsg .= ' or the paper has not been positioned';
                trigger_error($logMsg);
            }

            $paper->setVid($vid); // new volume
            $paper->save();
            $paper->log(
                Episciences_Paper_Logger::CODE_VOLUME_SELECTION,
                Episciences_Auth::getUid(),
                ['vid' => $vid]
            );

            // deleting the volume from T_VOLUME_PAPER
            Episciences_Volume_PapersManager::deletePaperVolume($docId, $vid);

            if ($paper->isPublished()) {
                try {
                    SolrIndexing::enqueueIndex($paper->getDocid());
                } catch (Exception $e) {
                    trigger_error($e->getMessage());
                }
            }

            // the volume (and its editors) are part of the Crossref metadata
            $this->enqueueCrossrefUpdate($paper);

            if (defined('RVCODE') && RVCODE !== '') {
                $tagsToInvalidate = ["volume-{$vid}", 'volumes-' . RVCODE];
                if ($oldVid > 0) {
                    $tagsToInvalidate[] = "volume-{$oldVid}";
                }
                \Episciences\Next\RevalidationService::enqueueTags(RVCODE, $tagsToInvalidate);
            }

        }

        echo true;
    }

    /**
     * Queues a Crossref metadata update of a published paper after a change of data sent to Crossref
     * (volume, section, publication date, license).
     * A no-op unless automatic updates are on and the DOI of the paper is registered at Crossref.
     */
    private function enqueueCrossrefUpdate(Episciences_Paper $paper): void
    {
        if ($paper->isPublished()) {
            CrossrefDeposit::enqueueUpdate((int)$paper->getPaperid());
        }
    }

    /**
     * save paper secondary volumes
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function saveothervolumesAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // save() is not called: the stored JSON document is rebuilt below from a fresh copy of the paper
        $paper = $this->findTaxonomyPaper($request, false);
        if ($paper === null) {
            return;
        }

        // volume ids, submitted as vids[]=1&vids[]=3 by Tom Select (none when no volume is selected)
        $vids = self::postedVolumeIds($request->getPost('vids', []));
        if ($vids === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $docid = (int)$paper->getDocid();
        $paper_volumes = [];
        foreach ($vids as $vid) {
            // the master volume is not one of the secondary volumes
            if ($vid === (int)$paper->getVid()) {
                continue;
            }
            if (!Episciences_VolumesManager::find($vid, RVID)) {
                $this->denyTaxonomyTarget('volume_not_in_journal', ['vid' => $vid]);
                return;
            }
            $paper_volumes[] = new Episciences_Volume_Paper(['vid' => $vid, 'docid' => $docid]);
        }

        $paper->setOtherVolumes($paper_volumes);
        $paper->saveOtherVolumes();
        // VOLUME_PAPER is a satellite table: refresh PAPERS.DOCUMENT so API consumers,
        // which read the stored JSON, do not keep serving stale secondary volumes.
        // The volumes are saved either way: a failed refresh is logged, not reported to the user.
        if (!Episciences_PapersManager::updateJsonDocumentData($docid)) {
            AppRegistry::getMonoLogger()?->warning('Stored document of the paper not refreshed after saving its secondary volumes', ['docid' => $docid]);
        }
        $oOVolumes = $paper->getOtherVolumes(true);
        $oVolumes = [];

        /** @var Episciences_Volume_Paper $oOVolume */

        foreach ($oOVolumes as $oOVolume) {
            $oVolumes [] = $oOVolume->toArray();
        }

        $paper->log(Episciences_Paper_Logger::CODE_OTHER_VOLUMES_SELECTION, Episciences_Auth::getUid(), ['vids' => $oVolumes]);

        if ($paper->isPublished()) {
            try {
                SolrIndexing::enqueueIndex($paper->getDocid());
            } catch (Exception $e) {
                trigger_error($e->getMessage());
            }
        }

        echo true;
    }

    /**
     * save paper section
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function savesectionAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // loaded with its metadata: save() rebuilds the stored JSON document from them
        $paper = $this->findTaxonomyPaper($request, true);
        if ($paper === null) {
            return;
        }

        $sid = self::optionalTaxonomyId($request->getPost('sid'));
        if ($sid === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $oldSid = $paper->getSid();

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->beginTransaction();

        try {
            // the target section must belong to the current journal (0 = no section);
            // it stays locked until commit, so that it cannot be deleted meanwhile
            if ($sid > 0 && !Episciences_SectionsManager::lockForPapers($sid, RVID)) {
                $db->rollBack();
                $this->denyTaxonomyTarget('section_not_in_journal', ['sid' => $sid]);
                return;
            }

            $paper->setSid($sid);
            $paper->save();
            // the other versions follow, so that none of them keeps the paper in its old section
            Episciences_PapersManager::updateSection((int)$paper->getPaperid(), (int)$paper->getRvid(), $sid);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $paper->log(
            Episciences_Paper_Logger::CODE_SECTION_SELECTION,
            Episciences_Auth::getUid(),
            ['sid' => $sid]);

        if ($paper->isPublished()) {
            try {
                SolrIndexing::enqueueIndex($paper->getDocid());
            } catch (Exception $e) {
                trigger_error($e->getMessage());
            }
        }

        // the section is sent to Crossref as the issue
        if ($sid !== $oldSid) {
            $this->enqueueCrossrefUpdate($paper);
        }

        if (defined('RVCODE')) {
            $tagsToInvalidate = [];
            if ($sid > 0) {
                $tagsToInvalidate[] = "section-articles-{$sid}-" . RVCODE;
            }
            if ($oldSid > 0 && $oldSid !== $sid) {
                $tagsToInvalidate[] = "section-articles-{$oldSid}-" . RVCODE;
            }
            if (!empty($tagsToInvalidate)) {
                \Episciences\Next\RevalidationService::enqueueTags(RVCODE, $tagsToInvalidate);
            }
        }

        // if checkbox is checked,
        if ($request->getPost('assignEditors')) {

            // assign section editors to this article
            $section = Episciences_SectionsManager::find($sid, RVID);
            $sectionEditors = $section ? $section->getEditors() : [];
            $paperEditors = $paper->getEditors(true, true);

            // filter editors already assigned to this article (avoid reassignment)
            $editors = array_diff_key($sectionEditors, $paperEditors);

            if (!empty($editors)) {

                // prepare link to article management page
                $paper_url = self::buildAdminPaperUrl($paper->getDocid());

                foreach ($editors as $uid => $editor) {

                    // save editor assignment to paper
                    try {
                        $aid = $paper->assign($uid, Episciences_User_Assignment::ROLE_EDITOR);
                    } catch (Exception $e) {
                        continue;
                    }

                    // log editor assignment to paper
                    $paper->log(
                        Episciences_Paper_Logger::CODE_EDITOR_ASSIGNMENT,
                        Episciences_Auth::getUid(),
                        ["aid" => $aid, "user" => $editor->toArray()]);

                    // send mail
                    $locale = $editor->getLangueid();
                    $template = new Episciences_Mail_Template();
                    $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_ASSIGN);
                    $template->loadTranslations();
                    $template->setLocale($locale);

                    $mail = new Episciences_Mail('UTF-8');
                    $mail->setDocid($paper->getDocid());
                    $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_EMAIL, Episciences_Auth::getEmail());
                    $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, Episciences_Auth::getFullName());
                    $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME, $editor->getUsername());
                    $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME, $editor->getFullName());
                    $mail->addTag(Episciences_Mail_Tags::TAG_ARTICLE_ID, $paper->getDocid());
                    $mail->addTag(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID, $paper->getPaperid());
                    $mail->addTag(Episciences_Mail_Tags::TAG_ARTICLE_TITLE, $paper->getTitle($locale, true));
                    $mail->addTag(Episciences_Mail_Tags::TAG_AUTHORS_NAMES, $paper->formatAuthorsMetadata());
                    $mail->addTag(Episciences_Mail_Tags::TAG_SUBMISSION_DATE, $this->view->Date($paper->getSubmission_date(), $locale));
                    $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, $paper_url);
                    $mail->setFromReview();
                    $mail->setTo($editor);
                    $mail->setSubject($template->getSubject());
                    $mail->setTemplate($template->getPath(), $template->getKey() . '.phtml');
                    $mail->writeMail();

                    // log mail sending
                    $paper->log(
                        Episciences_Paper_Logger::CODE_MAIL_SENT,
                        Episciences_Auth::getUid(),
                        ['id' => $mail->getId(), 'mail' => $mail->toArray()]);
                }
            }
        }
        echo json_encode(true);
    }

    /**
     * save paper editors
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function saveeditorsAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->findPaperForAssignment($request);
        if ($paper === null) {
            return;
        }

        if ($request->isPost() && $request->get('type') === 'editors') {

            // added and removed editors
            $changes = $this->findAssignmentChanges($request, $paper, 'editors', $paper->getEditors(), Episciences_User_Assignment::ROLE_EDITOR);
            if ($changes === null) {
                return;
            }
            ['added' => $added, 'removed' => $removed] = $changes;

            $paper_url = self::buildAdminPaperUrl($paper->getDocid());

            if (!empty($added)) {
                $this->assignUser($paper, $added, $paper_url);
            }

            if (!empty($removed)) {
                $this->unssignUser($paper, $removed, $paper_url, Episciences_User_Assignment::ROLE_EDITOR, Episciences_Auth::getUid());
            }

            echo Zend_Json_Encoder::encode(['result' => true]);
        }
    }

    /**
     * POST, request token and paper checks of the editors and copy editors assignment forms.
     * A refusal is answered with {result: false, message}, a refused paper is logged in the security log.
     * @return Episciences_Paper|null null when the request has been rejected
     * @throws Zend_Db_Statement_Exception
     */
    private function findPaperForAssignment(Zend_Controller_Request_Http $request): ?Episciences_Paper
    {
        if (!$request->isPost()) {
            $this->answerAssignment(false, 'Invalid request', 403);
            return null;
        }

        // a failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->answerAssignment(false, Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE, 403);
            return null;
        }

        $docId = PositiveId::from(($request->getPost('docid')) ?: $request->getParam('docid'));
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, true, RVID);

        if (!$paper instanceof Episciences_Paper) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->answerAssignment(false, 'Le document demandé n’existe pas.', 404);
            return null;
        }

        $refusal = $this->findManagementRefusal($this->findReview(), $paper);
        if ($refusal !== null) {
            $message = $this->refuseManagement($refusal, $paper, false);
            $this->answerAssignment(false, $message, $refusal === ManagementRefusal::OTHER_JOURNAL ? 404 : 403);
            return null;
        }

        return $paper;
    }

    /**
     * Users added to and removed from the editors (or copy editors) of the paper by its assignment form.
     * Every added user must be eligible; removals are always accepted.
     * @param array<int|string, mixed> $current users currently assigned, by uid
     * @return array{added: list<int>, removed: list<int>}|null null when the form has been refused and answered
     * @throws Zend_Db_Statement_Exception
     */
    private function findAssignmentChanges(Zend_Controller_Request_Http $request, Episciences_Paper $paper, string $field, array $current, string $role): ?array
    {
        $posted = self::findPostedAssignees($request, $field);
        if ($posted === null) {
            $this->answerAssignment(false, 'Invalid request', 400);
            return null;
        }

        $currentUids = array_map('intval', array_keys($current));
        $added = array_values(array_diff($posted, $currentUids));

        if ($this->refuseIneligibleAssignee($paper, $added, $role)) {
            return null;
        }

        return ['added' => $added, 'removed' => array_values(array_diff($currentUids, $posted))];
    }

    /**
     * Users checked in an editors or copy editors assignment form; an unchecked form posts no list
     * @return list<int>|null null when the list holds anything else than user ids
     */
    private static function findPostedAssignees(Zend_Controller_Request_Http $request, string $field): ?array
    {
        $posted = $request->getPost($field);
        if ($posted === null || $posted === '') {
            return [];
        }

        if (!is_array($posted)) {
            return null;
        }

        $uids = [];
        foreach ($posted as $value) {
            $uid = PositiveId::from($value);
            if ($uid === null) {
                return null;
            }
            $uids[] = $uid;
        }

        return array_values(array_unique($uids));
    }

    /**
     * Each new editor or copy editor must be eligible: otherwise nothing is saved, and the form is answered with a 403.
     * @param list<int> $added
     * @return bool true when the request has been refused
     * @throws Zend_Db_Statement_Exception
     */
    private function refuseIneligibleAssignee(Episciences_Paper $paper, array $added, string $role): bool
    {
        $uid = $this->findIneligibleAssignee($paper, $added, $role);
        if ($uid === null) {
            return false;
        }

        AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'assignment_target_not_eligible', [
            'docid' => $paper->getDocid(),
            'target_uid' => $uid,
        ]);
        $this->answerAssignment(false, 'Cette personne ne peut pas être assignée à cet article.', 403);
        return true;
    }

    /**
     * The first new assignee who may not be assigned to the paper with $role, null when all of them may.
     * The offered roles are those of the assignment forms: chief editors, editors and editors of the paper volume
     * for editors; copy editors and copy editors of the paper volume for copy editors.
     * @param list<int> $added
     * @throws Zend_Db_Statement_Exception
     */
    private function findIneligibleAssignee(Episciences_Paper $paper, array $added, string $role): ?int
    {
        if ($added === []) {
            return null;
        }

        $roleHolders = $this->findAssignmentRoleHolders($paper, $role === Episciences_User_Assignment::ROLE_EDITOR);

        return $this->findIneligibleUids($paper, $added, $roleHolders, $role)[0] ?? null;
    }

    /**
     * Users of $uids who may not be assigned to the paper with $role
     * @param list<int> $uids
     * @param list<int> $roleHolders users holding a role offered for the assignment
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    private function findIneligibleUids(Episciences_Paper $paper, array $uids, array $roleHolders, string $role): array
    {
        if ($uids === []) {
            return [];
        }

        return AssignmentEligibilityService::ineligibleUids($paper, $uids, $roleHolders, $role, $this->conflictsOfInterestEnabled());
    }

    private function conflictsOfInterestEnabled(): bool
    {
        return (bool)$this->findReview()->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED);
    }

    /**
     * Users offered by an assignment form, without the users who may not be assigned to the paper.
     * The users already assigned are kept.
     * @param array<int|string, mixed> $offered offered users, by uid
     * @param array<int|string, mixed> $current users currently assigned, by uid
     * @return array<int|string, mixed>
     * @throws Zend_Db_Statement_Exception
     */
    private function withoutIneligibleUsers(Episciences_Paper $paper, array $offered, array $current, string $role): array
    {
        $offeredUids = array_map('intval', array_keys($offered));
        $candidates = array_values(array_diff($offeredUids, array_map('intval', array_keys($current))));

        foreach ($this->findIneligibleUids($paper, $candidates, $offeredUids, $role) as $uid) {
            unset($offered[$uid]);
        }

        return $offered;
    }

    /**
     * Users of the journal offered by the editors (or copy editors) assignment form of the paper
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    private function findAssignmentRoleHolders(Episciences_Paper $paper, bool $isEditorAssignment): array
    {
        $journalUsers = $isEditorAssignment ? Episciences_Review::getEditors(false) : Episciences_Review::getCopyEditors();
        $uids = array_map('intval', array_keys($journalUsers));

        $vid = (int)$paper->getVid();
        $volume = $vid > 0 ? Episciences_VolumesManager::find($vid, RVID) : false;
        if ($volume instanceof Episciences_Volume) {
            $volumeUsers = $isEditorAssignment ? $volume->getAssignableEditors() : $volume->getCopyEditors();
            $uids = array_merge($uids, array_map('intval', array_keys($volumeUsers)));
        }

        return $uids;
    }

    /**
     * JSON answer of the editors and copy editors assignment forms; the message is translated here
     */
    private function answerAssignment(bool $result, string $message = '', int $httpCode = 200): void
    {
        $answer = ['result' => $result];
        if ($message !== '') {
            $answer['message'] = $this->view->translate($message);
        }
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode($answer);
    }

    /**
     * JSON refusal of the reviewer deadline form ({status: 0, message}); the message is translated here
     */
    private function answerDeadlineRefusal(string $message, int $httpCode): void
    {
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode(['status' => 0, 'message' => $this->view->translate($message)]);
    }

    /**
     * display paper logs (partial render for ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function displaylogsAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getParam('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $this->view->logs = $paper->getHistory();
        $this->view->docid = (int)$paper->getDocid();
        $this->renderScript('/partials/paper_history.phtml');
        return true;
    }

    /**
     * display paper editors (partial)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function displayeditorsAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $partial = filter_var($request->getPost('partial'), FILTER_VALIDATE_BOOLEAN);

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $editors = $paper->getEditors();

        echo !$partial ?
            $this->view->partial('partials/paper_editors.phtml', ['article' => $paper, 'editors' => $editors, 'isPartial' => $partial]) :
            $this->view->partial('partials/partial_paper_editors.phtml', ['paper' => $paper, 'users' => $editors]);
        return true;
    }

    /**
     *
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function displaycopyeditorsAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $partial = filter_var($request->getPost('partial'), FILTER_VALIDATE_BOOLEAN);

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $copyEditors = $paper->getCopyEditors();
        $editors = $paper->getEditors();

        echo $this->view->partial('partials/paper_copy_editors.phtml', ['article' => $paper, 'copyEditors' => $copyEditors, 'editors' => $editors, 'isPartial' => $partial]);
        return true;
    }

    /**
     * display rating invitations (partial)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function displayinvitationsAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $partial = filter_var($request->getPost('partial'), FILTER_VALIDATE_BOOLEAN);

        $paper = $this->resolvePaper($request->getParam('docid'), PaperAccess::READ);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return false;
        }

        $docId = (int)$paper->getDocid();
        if ($paper->isObsolete()) {
            // get paper reviewers, including inactive ones (when a paper is obsolete, reviewers are disabled)
            $paper->getReviewers([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_INACTIVE, Episciences_User_Assignment::STATUS_PENDING], true);
        } else {
            // get active reviewers, and those who have a pending invitation
            $paper->getReviewers([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_PENDING], true);
        }

        $invitations = $paper->getInvitations(
            [
                Episciences_User_Assignment::STATUS_ACTIVE,
                Episciences_User_Assignment::STATUS_INACTIVE,
                Episciences_User_Assignment::STATUS_PENDING,
                Episciences_User_Assignment::STATUS_CANCELLED,
                Episciences_User_Assignment::STATUS_DECLINED
            ], true);

        if (array_key_exists(Episciences_User_Assignment::STATUS_ACTIVE, $invitations)) {
            foreach ($invitations[Episciences_User_Assignment::STATUS_ACTIVE] as &$invitation) {
                $reviewer = $paper->getReviewer($invitation['UID']);
                if (!$reviewer) {
                    continue;
                }
                $reviewing = $reviewer->getReviewing($docId);
                if (!$reviewing) {
                    continue;
                }
                $invitation['reviewer']['rating']['status'] = $reviewing->getStatus();
                $invitation['reviewer']['rating']['last_update'] = $reviewing->getUpdateDate();
            }
            unset($invitation);
        }

        echo $this->view->partial('partials/paper_reviewers.phtml', ['article' => $paper, 'invitations' => $invitations, 'isPartial' => $partial]);
        return true;
    }

    /**
     * DOI edit form (ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function doiformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        $this->view->doi = $paper->getDoi();
        $this->view->docid = $paper->getDocid();

        $this->_helper->layout->disableLayout();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/doiform.phtml');
        return true;
    }

    /**
     * Save paper DOI
     * @throws Zend_Db_Adapter_Exception
     */
    public function savedoiAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !$request->isXmlHttpRequest()) {
            return;
        }

        // 200 + JSON error (not 403) so view.js displays the message and a reload button.
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            echo json_encode(['success' => false, 'doi' => '', 'error' => $this->getExpiredDoiRequestMessage(), 'reload' => true]);
            return;
        }

        if (!Episciences_Auth::isLogged() || !Episciences_Auth::isAllowedToManageDoi()) {
            echo json_encode(['success' => false, 'doi' => '', 'error' => 'Unauthorized access']);
            trigger_error(sprintf('Unauthorized access to savedoi by uid=%s', Episciences_Auth::getUid()), E_USER_WARNING);
            return;
        }

        $paper = $this->resolveDoiPaper($request, 'docid', 'paperid');
        if ($paper === null) {
            return;
        }

        $docId = (int)$paper->getDocid();
        $paperId = (int)$paper->getPaperid();
        $doi = trim((string)$request->getPost('doi'));

        if ($doi === '') {
            echo json_encode(['success' => false, 'doi' => '', 'error' => $this->view->translate('DOI cannot be empty')]);
            return;
        }

        $doiPattern = '/^10\.\d{4,9}\/[-._;()\/:A-Z0-9]+$/i';

        if (!preg_match($doiPattern, $doi)) {
            echo json_encode(['success' => false, 'doi' => '', 'error' => $this->view->translate('Motif de DOI incorrect')]);
            return;
        }

        // updateDoi() returns the number of rows affected by the UPDATE.
        // 0 rows affected is not an error: it means the DOI was already set to this
        // value (MySQL does not update unchanged rows). Treat as an idempotent success.
        Episciences_PapersManager::updateDoi($doi, $paperId);

        // Add or update the DOI queue entry with STATUS_ASSIGNED so the badge
        // and "Cancel the DOI" button are shown in the UI after a manual save.
        $doiQueueEntry = new Episciences_Paper_DoiQueue([
            'paperid' => $paperId,
            'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
        ]);
        $existingQueue = Episciences_Paper_DoiQueueManager::findByPaperId($paperId);
        if ($existingQueue->getId_doi_queue() > 0) {
            $doiQueueEntry->setId_doi_queue($existingQueue->getId_doi_queue());
            $queueSaved = Episciences_Paper_DoiQueueManager::update($doiQueueEntry) > 0
                // 0 rows affected also means "already assigned": read the status again to tell.
                || Episciences_Paper_DoiQueueManager::findByPaperId($paperId)->getDoi_status() === Episciences_Paper_DoiQueue::STATUS_ASSIGNED;
        } else {
            $queueSaved = Episciences_Paper_DoiQueueManager::add($doiQueueEntry) > 0;
        }

        if (!$queueSaved) {
            echo json_encode(['success' => false, 'doi' => $doi, 'error' => $this->view->translate("Le statut du DOI n'a pas pu être enregistré")]);
            return;
        }

        Episciences_Paper_Logger::log($paperId, $docId, Episciences_Paper_Logger::CODE_DOI_UPDATED, Episciences_Auth::getUid(), json_encode(['DOI' => $doi]), null, RVID);

        echo json_encode(['success' => true, 'doi' => $doi, 'error' => '']);
    }

    /**
     * The reviewer of the assignment: their account, or their temporary account (with its screen name);
     * null when they no longer exist
     */
    private static function findRemovedReviewer(Episciences_User_Assignment $assignment): Episciences_Reviewer|Episciences_User_Tmp|null
    {
        if ($assignment->isTmp_user()) {
            $tmpReviewer = Episciences_TmpUsersManager::findById($assignment->getUid());
            if (!$tmpReviewer instanceof Episciences_User_Tmp) {
                return null;
            }
            $tmpReviewer->generateScreen_name();

            return $tmpReviewer;
        }

        $reviewer = new Episciences_Reviewer();

        return $reviewer->findWithCAS($assignment->getUid()) ? $reviewer : null;
    }

    /**
     * unassign a reviewer
     * @return bool
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function removereviewerAction(): bool
    {
        $this->_helper->layout()->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $status = $request->getParam('status');

        $isUninvited = $status && ($status === Episciences_Reviewer::STATUS_UNINVITED);

        $resolved = $this->resolveAssignmentWithPaper($request->getParam('aid'), PaperAccess::MANAGE, Episciences_User_Assignment::ROLE_REVIEWER);
        if ($resolved instanceof ManagementRefusal) {
            $this->denyPaperAccess($resolved, PaperAccess::MANAGE);
            return false;
        }

        ['assignment' => $oAssignment, 'paper' => $oPaper] = $resolved;
        $aid = (int)$oAssignment->getId();

        if (!$isUninvited && Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid)) {
            // Status 200: the modal loader replaces an error response with a generic message.
            // The OK button is hidden (data-modal-hide-submit); savereviewerremoval answers 409.
            $this->_helper->viewRenderer->setNoRender();
            echo '<div class="alert alert-warning" role="alert" data-modal-hide-submit>'
                . $this->view->escape(Zend_Registry::get('Zend_Translate')->translate(self::REVIEWER_REINVITED_MESSAGE))
                . '</div>';
            return false;
        }

        if (!$isUninvited) {
            //invitation object
            $oInvitation = Episciences_User_InvitationsManager::findById($oAssignment->getInvitation_id());
            if (!$oInvitation) {
                return false;
            }

            //review object
            $oReview = Episciences_ReviewsManager::find(RVID);
            $review = ['rvid' => RVID, 'code' => $oReview->getMailDisplayCode(), 'name' => $oReview->getName()];

            //user object
            $oReviewer = self::findRemovedReviewer($oAssignment);
            if ($oReviewer === null) {
                // a reviewer who no longer exists: answer instead of failing on a missing user
                AppRegistry::getMonoLogger()?->warning(sprintf(
                    'Reviewer removal form: reviewer %s%d of assignment #%d not found',
                    $oAssignment->isTmp_user() ? 'tmp_' : '',
                    (int)$oAssignment->getUid(),
                    $aid
                ));
                $this->getResponse()->setHttpResponseCode(404);
                $this->_helper->viewRenderer->setNoRender();
                echo '<div class="alert alert-danger" role="alert">'
                    . $this->view->escape(Zend_Registry::get('Zend_Translate')->translate('Impossible de trouver le relecteur'))
                    . '</div>';
                return false;
            }

            if ($oAssignment->isTmp_user() && '' === $oReviewer->getScreenName()) {
                return false;
            }

            $locale = $oReviewer->getLangueid(true);
            $reviewer = [
                'locale' => $locale,
                'full_name' => $oReviewer->getFullName(),
                'user_name' => ($oAssignment->isTmp_user()) ? $oReviewer->getUsername() : null,
                'email' => $oReviewer->getEmail()
            ];

            //template
            $template = new Episciences_Mail_Template;
            $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_REMOVAL);
            $template->loadTranslations();

            //tags
            $tags = [
                Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => !$oReviewer->getScreenName() ? $reviewer['full_name'] : $oReviewer->getScreenName(),
                Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $oPaper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $oPaper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $oPaper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $oPaper->formatAuthorsMetadata(),
                Episciences_Mail_Tags::TAG_REVIEW_CODE => $oReview->getMailDisplayCode(),
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => (!$oAssignment->isTmp_user()) ? $oReviewer->getUsername() : '',
            ];

            $subject = str_replace(array_keys($tags), array_values($tags), $template->getSubject());
            // HTML of the mail editor: the names and the title are shown as text
            $bodyTags = HtmlBody::escapeTextTagsForEditor($tags);
            $body = str_replace(array_keys($bodyTags), array_values($bodyTags), $template->getBody());
            if ($oAssignment->isTmp_user()) {
                $body = Episciences_Tools::cleanBody($body);
            }

            //invitation form
            $form = Episciences_PapersManager::getReviewerRemovalForm($aid, $oPaper->getDocid());
            $defaults = [
                'recipient' => $oReviewer->getFullName() . ' <' . $oReviewer->getEmail() . '>',
                'subject' => $subject,
                'body' => HtmlBody::toHtml($body)
            ];

            $form->setDefaults($defaults);
            //tags ?
            $this->view->js_reviewer = Zend_Json::encode($reviewer);
            $this->view->js_paper = Zend_Json::encode(['id' => $oPaper->getDocid(), 'title' => $oPaper->getTitle()]);
            $this->view->js_review = Zend_Json::encode($review);
            $this->view->js_editor = Zend_Json::encode(['full_name' => Episciences_Auth::getFullName(), 'email' => Episciences_Auth::getEmail()]);
            $this->view->available_languages = Zend_Json::encode(Episciences_Tools::getLanguages());

        } else {
            $form = Episciences_PapersManager::getReviewerRemovalForm($aid, $oPaper->getDocid(), true);
            $alertMsg = Zend_Registry::get('Zend_Translate')->translate('Vous êtes sur le point de supprimer un rapport de relecture.');
            $form->setDefaults([
                'note' => $this->buildAlertMessage('', $alertMsg)
            ]);
        }

        $this->view->isUninvited = $isUninvited;
        $this->view->form = $form;

        return true;
    }

    /**
     * Passer le status d'un rapport de relecture de l'état "2 : STATUS_COMPLETED"
     * à l'état "1: STATUS_WIP", permettant ainsi au reviewer de modifier sa relecture.
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function refreshratingAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $refusal = MutationRequestGuard::checkPostWithToken($request);
        if ($refusal !== null) {
            $this->getResponse()->setHttpResponseCode($refusal->httpStatusCode());
            return;
        }

        $reviewerUid = PositiveId::from($request->getParam('reviewer_uid'));
        if ($reviewerUid === null) {
            $this->_helper->redirector->goToUrl($this->url(['controller' => 'index']));
            return;
        }

        $paper = $this->resolvePaper($request->getParam('id'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $docId = (int)$paper->getDocid();
        $report = Episciences_Rating_Report::find($docId, $reviewerUid);
        if ($report) {
            if ($report->isCompleted() && ($paper->getEditor(Episciences_Auth::getUid()) || Episciences_Auth::isAllowedToUploadPaperReport())) {
                $report->setStatus(Episciences_Rating_Report::STATUS_WIP);
                if (!$report->save()) {
                    $message = "Une erreur s'est produite pendant l'enregistrement de vos modifications.";
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                } else {
                    $paper->ratingRefreshPaperStatus();
                    // log
                    $paper->log('alter_report_status', Episciences_Auth::getUid(), [
                        'user' => Episciences_Auth::getUser()->toArray()
                    ]);
                    $message = $this->view->translate("Le status de la relecture a été changé avec succès");
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                }
            } else { // Pas autoriser
                $message = $this->view->translate("Vous n'avez pas les droits suffisants pour changer le statut de cette relecture");
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }
        } else {
            return;

        }

        $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]));
    }

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    public function savereviewerremovalAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $translator = Zend_Registry::get('Zend_Translate');
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $result = ['status' => 0];

        $refusal = MutationRequestGuard::checkPostWithToken($request);
        if ($refusal !== null) {
            $this->getResponse()->setHttpResponseCode($refusal->httpStatusCode());
            $result['message'] = $translator->translate(self::mutationRefusalMessage($refusal));
            echo Zend_Json::encode($result);
            return;
        }

        $status = $request->getParam('status');
        $isUninvited = $status && ($status === Episciences_Reviewer::STATUS_UNINVITED);

        $resolved = $this->resolveReviewerAssignment($request->getParam('aid'), 'reviewer_removal_scope');
        if ($resolved instanceof ManagementRefusal) {
            $this->getResponse()->setHttpResponseCode($resolved->httpStatus());
            $result['message'] = $translator->translate($resolved === ManagementRefusal::OTHER_JOURNAL
                ? "Impossible de retrouver l'assignation"
                : "Vous n'avez pas les droits suffisants pour gérer les relecteurs de cet article");
            echo Zend_Json::encode($result);
            return;
        }

        $oAssignment = $resolved['assignment'];
        $paper = $resolved['paper'];
        $id = (int)$oAssignment->getId();

        if (!$isUninvited && Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($id)) {
            $this->getResponse()->setHttpResponseCode(409);
            $result['message'] = $translator->translate(self::REVIEWER_REINVITED_MESSAGE);
            echo Zend_Json::encode($result);
            return;
        }

        if (!$isUninvited) {
            $post = $request->getPost(); //subject, body
            //invitation object
            $oInvitation = Episciences_User_InvitationsManager::findById($oAssignment->getInvitation_id());
            if (!$oInvitation) {
                $result['message'] = $translator->translate("Impossible de retrouver l'invitation");
                echo Zend_Json::encode($result);
                return;
            }
        }

        $docId = $paper->getDocid();
        $errors = [];

        //user
        if ($oAssignment->isTmp_user()) {
            $reviewer = Episciences_TmpUsersManager::findById($oAssignment->getUid());
            if ($reviewer) {
                $reviewer->generateScreen_name();
            }
        } else {
            $reviewer = new Episciences_Reviewer;
            $reviewer->findWithCAS($oAssignment->getUid());
        }

        if (!$reviewer) {
            $result['message'] = $translator->translate("Impossible de trouver le relecteur");
            echo Zend_Json::encode($result);
            return;
        }

        $uid = $reviewer->getUid();

        // cancel the invitation, if any, and the assignment
        Episciences_User_AssignmentsManager::cancelReviewerAssignment($oAssignment, $isUninvited ? null : $oInvitation);

        $logOptions = [
            'aid' => $oAssignment->getId(),
            'invitation_id' => !$isUninvited ? $oInvitation->getId() : null,
            'tmp_user' => $oAssignment->isTmp_user(),
            'uid' => $oAssignment->getUid(),
            'user' => $reviewer->toArray()
        ];

        if ($isUninvited) {
            $logOptions = array_merge($logOptions, [Episciences_Reviewer::STATUS_UNINVITED => Episciences_Reviewer::STATUS_UNINVITED]);
        }

        // log de la suppression
        $log = $paper->log(Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT, Episciences_Auth::getUid(), $logOptions);

        if (!$log) {
            $errors[] = "Le log de suppression du relecteur n'a pas pu être enregistré";
        }

        if ($uid) {
            //remove rating report
            Episciences_Rating_ReportManager::deleteByUidAndDocId($uid, $docId);
            // delete reviewer alias
            Episciences_Reviewer_AliasManager::delete($docId, $uid);

            //delete reviewer grid
            Episciences_Tools::deleteDir(Episciences_PapersManager::buildDocumentPath($docId) . '/reports/' . $uid);
        }

        if (!$isUninvited) { // Seulement si une invitation est à l'origine de la relecture
            //mail to the reviewer
            $mail = new Episciences_Mail('UTF-8');
            $mail->setDocid($oAssignment->getItemid());
            $mail->setTo($reviewer);
            $mail->setSubject($post['subject']);
            $mail->setRawBody(HtmlBody::fromEditor((string)($post['body'] ?? '')));

            // Other reciptients
            $cc = (!empty($post['cc'])) ? explode(';', $post['cc']) : [];
            $bcc = (!empty($post['bcc'])) ? explode(';', $post['bcc']) : [];
            $this->addOtherRecipients($mail, $cc, $bcc);
            $mail->writeMail();

            //log mail
            $log = $paper->log(
                Episciences_Paper_Logger::CODE_MAIL_SENT,
                Episciences_Auth::getUid(),
                ['id' => $mail->getId(), 'mail' => $mail->toArray()]);
            if (!$log) {
                $errors[] = "Le log de l'e-mail n'a pas pu être enregistré";
            }
        }

        //ajax response
        echo Zend_Json::encode([
            'status' => 1,
            'id' => $id,
            'errors' => $errors
        ]);
    }

    /**
     * Displays the confirmation modal for accepting a review invitation on behalf
     * of the reviewer (pending or expired invitation).
     *
     * @return void
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function acceptreviewerinvitationAction(): void
    {
        $this->_helper->layout()->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $aid = PositiveId::from($request->getParam('aid'));
        if ($aid === null) {
            $this->getResponse()->setHttpResponseCode(400);
            $this->view->errorMessage = 'Id invalide';
            return;
        }

        $context = $this->loadAcceptInvitationContext($aid);
        if (!is_array($context)) {
            $this->getResponse()->setHttpResponseCode($context instanceof ManagementRefusal ? $context->httpStatus() : 404);
            $this->view->errorMessage = self::acceptInvitationRefusalMessage($context);
            return;
        }

        $paper = $context['paper'];
        $invitation = $context['invitation'];

        if ($invitation->isAnswered() || $invitation->isCancelled()) {
            $this->view->errorMessage = 'Cette invitation a déjà reçu une réponse ou a été annulée';
            return;
        }

        if (Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid)) {
            // Shown in the modal (status 200), like the other invitation states; the save action answers 409
            $this->view->errorMessage = self::REVIEWER_REINVITED_ACCEPTANCE_MESSAGE;
            return;
        }

        if (!$paper->canBeReviewed()) {
            $this->view->errorMessage = 'Cet article ne peut plus être relu';
            return;
        }

        if ($this->isAcceptanceTargetIneligible($paper, $context['assignment'])) {
            // Shown in the modal like the other invitation states (status 200): the modal loader
            // replaces any error response with a generic message. The save action answers 403.
            $this->view->errorMessage = 'Cette personne ne peut pas être invitée à relire cet article.';
            return;
        }

        $preview = Episciences_Reviewer_AccountResolver::buildAcceptancePreview($context['assignment']);
        if ($preview === null) {
            $this->view->errorMessage = 'Impossible de retrouver ou créer le compte du relecteur';
            return;
        }

        $this->view->aid = $aid;
        $this->view->docId = $paper->getDocid();
        $this->view->reviewerFullName = $preview['fullName'];
        $this->view->reviewerEmail = $preview['email'];
        $this->view->accountMode = $preview['mode']; // 'attach' | 'create'
        $this->view->accountLogin = $preview['login'];
        $this->view->csrfInput = Episciences_Csrf_Helper::getHiddenInput('accept_invitation_' . $aid);
    }

    /**
     * Performs the acceptance of a review invitation on behalf of the reviewer.
     *
     * All guards are re-checked server-side; the resolved/created account is never
     * derived from request parameters. Replicates exactly the side effects of a
     * reviewer self-acceptance (mails, logs, assignment, alias, rating report).
     *
     * @return void
     */
    public function saveacceptreviewerinvitationAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $translator = Zend_Registry::get('Zend_Translate');
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $result = ['status' => 0];

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            $result['message'] = $translator->translate('Méthode non autorisée');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        $aid = PositiveId::from($request->getParam('aid'));
        if ($aid === null) {
            $this->getResponse()->setHttpResponseCode(400);
            $result['message'] = $translator->translate('Id invalide');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        $csrfName = 'accept_invitation_' . $aid;
        $rawCsrf = $request->getPost($csrfName, '');
        $preferredLogin = $request->getPost('preferred_login', '');
        if (!is_string($rawCsrf) || !is_string($preferredLogin)) {
            $this->getResponse()->setHttpResponseCode(400);
            $result['message'] = $translator->translate('Une erreur est survenue.');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        // CSRF protection
        if (!Episciences_Csrf_Helper::validateToken($csrfName, $rawCsrf)) {
            $this->getResponse()->setHttpResponseCode(403);
            $result['message'] = $translator->translate('Jeton de sécurité invalide, veuillez recharger la page.');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        $context = $this->loadAcceptInvitationContext($aid);
        if (!is_array($context)) {
            $this->getResponse()->setHttpResponseCode($context instanceof ManagementRefusal ? $context->httpStatus() : 404);
            $result['message'] = $translator->translate(self::acceptInvitationRefusalMessage($context));
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        $assignment = $context['assignment'];
        $invitation = $context['invitation'];
        $paper = $context['paper'];

        if ($invitation->isAnswered() || $invitation->isCancelled()) {
            $result['message'] = $translator->translate('Cette invitation a déjà reçu une réponse ou a été annulée');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        if (Episciences_User_AssignmentsManager::hasNewerReviewerAssignment($aid)) {
            $this->getResponse()->setHttpResponseCode(409);
            $result['message'] = $translator->translate(self::REVIEWER_REINVITED_ACCEPTANCE_MESSAGE);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        if (!$paper->canBeReviewed()) {
            $result['message'] = $translator->translate('Cet article ne peut plus être relu');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        if ($this->isAcceptanceTargetIneligible($paper, $assignment)) {
            $this->getResponse()->setHttpResponseCode(403);
            $result['message'] = $translator->translate('Cette personne ne peut pas être invitée à relire cet article.');
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        try {
            $resolved = Episciences_Reviewer_AccountResolver::resolveForAcceptance($assignment, $preferredLogin);

            if ($resolved === null) {
                $result['message'] = $translator->translate('Impossible de retrouver ou créer le compte du relecteur');
                echo json_encode($result, JSON_THROW_ON_ERROR);
                return;
            }

            /** @var Episciences_Reviewer $user */
            $user = $resolved['user'];

            $this->performReviewerInvitationAcceptance($invitation, $assignment, $paper, $user, Episciences_Auth::getUid());

            if ($resolved['created']) {
                Episciences_Reviewer_AccountResolver::sendNewAccountPasswordEmail($user);
            }
        } catch (InvalidPersonNameException) {
            $result['message'] = $translator->translate(self::REVIEWER_NAME_REFUSED_MESSAGE);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            $result['message'] = $translator->translate("Une erreur s'est produite lors de l'acceptation de l'invitation");
            echo json_encode($result, JSON_THROW_ON_ERROR);
            return;
        }

        echo json_encode(['status' => 1, 'id' => $aid], JSON_THROW_ON_ERROR);
    }

    /**
     * Existing account UID associated with an invitation assignment (known UID, valid CAS account
     * matching a temporary email, or existing conflicting CAS account), or null for a brand-new reviewer.
     */
    private function resolveTargetAccountUidForAcceptance(Episciences_User_Assignment $assignment): ?int
    {
        if (!$assignment->isTmp_user()) {
            return PositiveId::from($assignment->getUid());
        }

        $identity = Episciences_Reviewer_AccountResolver::getIdentityFromAssignment($assignment);
        if ($identity === null || $identity['email'] === '') {
            return null;
        }

        $existing = Episciences_Reviewer_AccountResolver::findValidAccountByEmail($identity['email']);
        if ($existing !== null) {
            return (int)$existing['uid'];
        }

        return EmailPolicy::findConflictingUid($identity['email'], 0);
    }

    /**
     * Whether the account that would accept the invitation is ineligible to review the paper.
     *
     * @throws Zend_Db_Statement_Exception
     */
    private function isAcceptanceTargetIneligible(Episciences_Paper $paper, Episciences_User_Assignment $assignment): bool
    {
        $targetUid = $this->resolveTargetAccountUidForAcceptance($assignment);
        if ($targetUid === null) {
            return false;
        }

        if ($this->findIneligibleUids($paper, [$targetUid], [$targetUid], Episciences_User_Assignment::ROLE_REVIEWER) === []) {
            return false;
        }

        AccessLog::denied(
            AccessLog::HTTP_FORBIDDEN,
            'reviewer_not_eligible',
            static::paperLogContext($paper) + ['reviewer_uid' => $targetUid]
        );

        return true;
    }

    /**
     * Loads the assignment, invitation and paper objects for a given assignment id,
     * when the logged user may manage the reviewers of the paper.
     *
     * @param int $aid
     * @return array{assignment: Episciences_User_Assignment, invitation: Episciences_User_Invitation, paper: Episciences_Paper}|ManagementRefusal|null
     *         null when the assignment has no invitation
     * @throws Zend_Db_Statement_Exception
     */
    private function loadAcceptInvitationContext(int $aid): array|ManagementRefusal|null
    {
        $resolved = $this->resolveReviewerAssignment($aid, 'reviewer_acceptance_scope');
        if ($resolved instanceof ManagementRefusal) {
            return $resolved;
        }

        $invitation = Episciences_User_InvitationsManager::findById($resolved['assignment']->getInvitation_id());
        if (!$invitation) {
            return null;
        }

        return ['assignment' => $resolved['assignment'], 'invitation' => $invitation, 'paper' => $resolved['paper']];
    }

    /**
     * Untranslated message of a refused invitation acceptance (null: the assignment has no invitation)
     */
    private static function acceptInvitationRefusalMessage(?ManagementRefusal $refusal): string
    {
        return $refusal === null || $refusal === ManagementRefusal::OTHER_JOURNAL
            ? "Impossible de retrouver l'invitation"
            : "Vous n'avez pas les droits suffisants pour effectuer cette action";
    }

    /**
     * Reviewer assignment (not an assignment of another role) of a paper of the current journal, with its paper,
     * when the logged user may manage
     * the reviewers of that paper; otherwise why they may not (the refusal is logged).
     * @param mixed $rawAid assignment id read from the request
     * @param string $refusalReason reason logged when the user may manage the paper, but not its reviewers
     * @return array{assignment: Episciences_User_Assignment, paper: Episciences_Paper}|ManagementRefusal
     * @throws Zend_Db_Statement_Exception
     */
    private function resolveReviewerAssignment(mixed $rawAid, string $refusalReason): array|ManagementRefusal
    {
        $resolved = $this->resolveAssignmentWithPaper($rawAid, PaperAccess::MANAGE, Episciences_User_Assignment::ROLE_REVIEWER);
        if ($resolved instanceof ManagementRefusal) {
            return $resolved;
        }

        ['assignment' => $assignment, 'paper' => $paper] = $resolved;
        if (!$this->isAllowedToManagePaperReviewing($paper)) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusalReason, [
                'docid' => (int)$assignment->getItemid(),
                'aid' => (int)$assignment->getId(),
            ]);
            return ManagementRefusal::PERMISSIONS;
        }

        return ['assignment' => $assignment, 'paper' => $paper];
    }

    /**
     * The acting user must be a secretary (or admin) or an editor assigned to this
     * paper, and must not be the paper's own contributor.
     *
     * @param Episciences_Paper $paper
     * @return bool
     */
    private function isAllowedToManagePaperReviewing(Episciences_Paper $paper): bool
    {
        $uid = Episciences_Auth::getUid();

        return (Episciences_Auth::isSecretary() || (bool)$paper->getEditor($uid))
            && ($uid !== $paper->getUid());
    }

    /**
     * *Formulaire de réassignation du rédacteur d'un article (pour Ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function reassignAction(): bool
    {
        $errors = [];
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $oPaper = $this->resolvePaper($request->getParam('docid'), PaperAccess::READ);
        if ($oPaper instanceof ManagementRefusal) {
            $this->denyPaperAccess($oPaper, PaperAccess::READ);
            return false;
        }
        $docId = (int)$oPaper->getDocid();

        // Récupération de la revue
        $oReview = Episciences_ReviewsManager::find(RVID);
        // Préparation de js_review
        $review = [
            'id' => $oReview->getRvid(),
            'code' => $oReview->getMailDisplayCode(),
            'name' => $oReview->getName()
        ];

        // Récupération du volume
        $oVolume = $oPaper->getVid() ? Episciences_VolumesManager::find($oPaper->getVid(), RVID) : false;
        $isSpecialIssue = false;
        if ($oVolume instanceof Episciences_Volume) {
            $oVolume->loadSettings();
            $isSpecialIssue = (bool)$oVolume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE);
        }

        $actingUid = (int)Episciences_Auth::getUid();
        $accessRefusal = ReassignmentPolicy::canOpenReassignment(
            $isSpecialIssue,
            (bool)$oReview->getSetting(Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES),
            $actingUid,
            Episciences_Auth::isSecretary(),
            (bool)$oPaper->getEditor($actingUid),
            (int)$oPaper->getUid()
        );

        if ($accessRefusal !== null) {
            $errors[] = "Vous n'avez pas les droits nécessaires pour réassigner cet article";
            $this->view->errors = $errors;
            return false;
        }

        // Récupération des rédacteurs du volume
        $volume_editors = $oVolume->getAssignableEditors();
        $paper_editors = $oPaper->getEditors();
        $eligibleUids = ReassignmentPolicy::filterEligibleEditorUids(
            array_keys($volume_editors),
            array_keys($paper_editors),
            $actingUid
        );
        $eligibleLookup = array_flip($eligibleUids);

        $editors = [];
        $js_editors = [];
        foreach ($volume_editors as $editorUid => $editor) {
            $editorUid = (int)$editorUid;
            if (!isset($eligibleLookup[$editorUid])) {
                continue;
            }
            $editors[$editorUid] = $editor->getFullname();
            $js_editors[$editorUid] = [
                'locale' => $editor->getLangueid(),
                'full_name' => $editor->getFullname(),
                'user_name' => $editor->getUsername(),
                'email' => $editor->getEmail()
            ];
        }


        // Chargement du formulaire
        $form = Episciences_PapersManager::getReassignmentForm($docId, $editors);
        $form->setDefault('editor', $editors);

        // Chargement du template
        $oTemplate = new Episciences_Mail_Template();
        $oTemplate->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_ASSIGN);
        $oTemplate->loadTranslations();

        $template = $oTemplate->toArray();
        $template['subject'] = $oTemplate->loadSubject(Episciences_Tools::getLanguages());
        unset($template['id'], $template['parentId'], $template['rvid'], $template['key'], $template['type']);


        $this->view->form = $form;
        $this->view->available_languages = Zend_Json::encode(Episciences_Tools::getLanguages());
        $this->view->template = $oTemplate;
        $paper_url = $this->adminPaperUrl($oPaper->getDocid());
        $this->view->js_paper = Zend_Json::encode(array_merge($oPaper->getAllMetadata(), ['url' => $paper_url]));
        $this->view->js_review = Zend_Json::encode($review);
        $this->view->js_template = Zend_Json::encode($template);
        $this->view->js_editors = Zend_Json::encode($js_editors);
        return true;
    }

    /**
     * reassign an article to another editor
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function savereassignmentAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $refusal = MutationRequestGuard::checkPostWithToken($request);
        if ($refusal !== null) {
            $this->replyJson(0, self::mutationRefusalMessage($refusal), $refusal->httpStatusCode());
            return;
        }

        $post = $request->getPost();

        $oPaper = $this->resolvePaper($request->getParam('docid'), PaperAccess::MANAGE);
        if ($oPaper instanceof ManagementRefusal) {
            $this->replyJson(0, $oPaper === ManagementRefusal::OTHER_JOURNAL
                ? "Impossible de retrouver l'article"
                : self::reassignmentRefusalMessage(ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER), $oPaper->httpStatus());
            return;
        }
        $docId = (int)$oPaper->getDocid();

        $oReview = Episciences_ReviewsManager::find(RVID);
        $oVolume = $oPaper->getVid() ? Episciences_VolumesManager::find($oPaper->getVid(), RVID) : false;
        $isSpecialIssue = false;
        $volumeEditorUids = [];
        if ($oVolume instanceof Episciences_Volume) {
            $oVolume->loadSettings();
            $isSpecialIssue = (bool)$oVolume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE);
            // Editors are keyed by UID, which getUid() only holds once the account is found
            $volumeEditorUids = array_keys($oVolume->getAssignableEditors());
        }

        $actingUid = (int)Episciences_Auth::getUid();
        $targetEditorUid = (int)($post['editor'] ?? 0);
        $reassignmentRefusal = ReassignmentPolicy::checkReassignment(
            $isSpecialIssue,
            $oReview instanceof Episciences_Review && (bool)$oReview->getSetting(Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES),
            $actingUid,
            Episciences_Auth::isSecretary(),
            (bool)$oPaper->getEditor($actingUid),
            (int)$oPaper->getUid(),
            $targetEditorUid,
            $volumeEditorUids,
            array_keys($oPaper->getEditors())
        );

        if ($reassignmentRefusal !== null) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'reassignment_' . strtolower($reassignmentRefusal->name), [
                'docid' => $docId,
                'target_uid' => $targetEditorUid,
            ]);
            $this->replyJson(0, self::reassignmentRefusalMessage($reassignmentRefusal), 403);
            return;
        }

        // Only an editor assigned to the paper hands it over: a secretary, an admin
        // or a chief editor who is not assigned simply adds the target editor.
        if ($oPaper->getEditor($actingUid)) {
            $this->unassignActingEditorAndNotify($oPaper, $docId);
        }

        // load new editor
        $editor = new Episciences_Editor;
        $editor->findWithCAS($targetEditorUid);

        // assign new editor
        $oPaper->assign($targetEditorUid, Episciences_User_Assignment::ROLE_EDITOR);

        // send the mail
        $mail = new Episciences_Mail('UTF-8');
        $mail->setDocid($docId);
        $mail->setFromReview();
        $mail->setTo($editor);
        $mail->setSubject((string)($post['subject'] ?? ''));
        $mail->setRawBody(HtmlBody::fromEditor((string)($post['body'] ?? '')));
        $mail->writeMail();

        $this->replyJson(1);
    }

    /**
     * Untranslated message shown to the user when a state-changing request is rejected
     */
    private static function mutationRefusalMessage(MutationRequestRefusal $refusal): string
    {
        return match ($refusal) {
            MutationRequestRefusal::INVALID_TOKEN => "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre demande n'a pas été enregistrée. Merci de recharger cette page puis de recommencer.",
            MutationRequestRefusal::METHOD_NOT_ALLOWED => 'Invalid request',
        };
    }

    /**
     * Untranslated message shown to the user when a paper reassignment is refused
     */
    private static function reassignmentRefusalMessage(ReassignmentRefusal $refusal): string
    {
        return match ($refusal) {
            ReassignmentRefusal::NOT_ALLOWED_BY_SETTINGS => "Les paramètres de la revue ne permettent pas de réassigner cet article",
            ReassignmentRefusal::NOT_AUTHORIZED_ON_PAPER => "Vous n'avez pas les droits suffisants pour réassigner cet article",
            ReassignmentRefusal::INVALID_TARGET_EDITOR => "La personne sélectionnée ne fait pas partie des rédacteurs pouvant recevoir cet article",
        };
    }

    /**
     * Answer an Ajax action with {status, message}; the message is translated here
     */
    private function replyJson(int $status, string $message = '', int $httpCode = 200): void
    {
        $result = ['status' => $status];
        if ($message !== '') {
            $result['message'] = Zend_Registry::get('Zend_Translate')->translate($message);
        }
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode($result);
    }

    /**
     * Unassign the acting editor from the paper and send them the unassignment mail.
     */
    private function unassignActingEditorAndNotify(Episciences_Paper $oPaper, int $docId): void
    {
        $oPaper->unassign(Episciences_Auth::getUid(), Episciences_User_Assignment::ROLE_EDITOR);

        // load template
        $template = new Episciences_Mail_Template();
        $template->findByKey(Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_UNASSIGN); // TODO: create new template for this
        $template->loadTranslations();

        $locale = Episciences_Auth::getLangueid();
        $template->setLocale($locale);

        // set tags and send the mail
        $mail = new Episciences_Mail('UTF-8');
        $mail->setDocid($docId);
        $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME, Episciences_Auth::getUsername());
        $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME, Episciences_Auth::getScreenName());
        $mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME, Episciences_Auth::getFullName());
        $mail->addTag(Episciences_Mail_Tags::TAG_ARTICLE_ID, $oPaper->getDocid());
        $mail->addTag(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID, $oPaper->getPaperid());
        $mail->addTag(Episciences_Mail_Tags::TAG_ARTICLE_TITLE, $oPaper->getTitle($locale, true));
        $mail->addTag(Episciences_Mail_Tags::TAG_AUTHORS_NAMES, $oPaper->formatAuthorsMetadata());
        $mail->addTag(Episciences_Mail_Tags::TAG_SUBMISSION_DATE, $this->view->Date($oPaper->getSubmission_date(), $locale));
        // The public page: the management page may be closed to an editor who is no longer assigned to the paper
        $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, self::buildPublicPaperUrl($docId));
        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_EMAIL, Episciences_Auth::getEmail());
        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, Episciences_Auth::getFullName());
        $mail->setFromReview();
        $mail->setTo(Episciences_Auth::getUser());
        $mail->setSubject((string)$template->getSubject());
        $mail->setTemplate($template->getPath(), $template->getKey() . '.phtml');
        $mail->writeMail();
    }

    /**
     * display details of a log (modal)
     */
    public function logAction(): void
    {
        $this->_helper->layout->disableLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $oLog = $this->resolvePaperLog($request->getParam('id'));
        if ($oLog instanceof ManagementRefusal) {
            $this->denyPaperAccess($oLog, PaperAccess::READ);
            return;
        }

        $log = $oLog->toArray();

        $oUser = new Episciences_User();
        $oUser->findWithCAS($oLog->getUid());
        $user = $oUser->toArray();

        // Resolve the editor who accepted an invitation on behalf of the reviewer.
        // Newer logs store an array (uid + fullname); older logs stored a bare UID,
        // so the name must be fetched from the UID for display.
        if (isset($log['detail']['accepted_by'])) {
            $acceptedBy = $log['detail']['accepted_by'];

            if (!is_array($acceptedBy)) {
                $acceptedBy = ['uid' => (int)$acceptedBy];
            }

            if (empty($acceptedBy['fullname']) && !empty($acceptedBy['uid'])) {
                $acceptedByUser = new Episciences_User();
                $acceptedByUser->findWithCAS((int)$acceptedBy['uid']);
                $acceptedBy['fullname'] = $acceptedByUser->getFullName();
            }

            $log['detail']['accepted_by'] = $acceptedBy;
        }

        $this->view->log = $log;
        $this->view->user = $user;
    }

    /**
     * Accounts of the directory that may be invited to review the paper, searched by e-mail address (email) or,
     * without one, by last name (lastname). Answers {found, html}: found when an account matches the search,
     * offered or not (no new temporary account is then created for it); html lists the offered accounts.
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public function displayccsdusersAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            return;
        }

        $paper = $this->resolvePaper($request->getPost('paper_id'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $criterion = $this->readCcsdUsersCriterion($request);
        if ($criterion === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }
        [$isSearchWithMail, $searched, $userLang] = $criterion;

        $search = new ReviewerCandidateSearch();
        $result = $isSearchWithMail
            ? $search->byEmail($paper, $searched, $this->conflictsOfInterestEnabled())
            : $search->byLastname($paper, $searched, $this->conflictsOfInterestEnabled());

        $this->getResponse()->setHeader('Content-Type', 'application/json', true);
        echo json_encode([
            'found' => $result->selection->found,
            'html' => $this->renderCcsdUsers($result, $isSearchWithMail, $userLang),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Account suggestions of the reviewer invitation of a paper (paper_id): the accounts of the directory matching
     * the searched text (term) that may be invited to review it, as the account suggestions of the user forms.
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    public function findreviewercandidatesAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            return;
        }

        $paper = $this->resolvePaper($request->getQuery('paper_id'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $term = $request->getQuery('term');
        if (!is_string($term) || mb_strlen(trim($term)) > self::MAX_SEARCHED_ACCOUNT_LENGTH) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $suggestions = [];
        if (mb_strlen(trim($term)) >= self::MIN_SUGGESTED_TERM_LENGTH) {
            // The limit applies before the accounts that cannot be invited are left out: with a very common term,
            // accounts beyond the first ones are only suggested once the term is more specific
            $accounts = (new Ccsd_User_Models_DbTable_User())->search(trim($term), AccountSuggestions::MAX_RESULTS, true);
            $offered = (new ReviewerCandidateSearch())->select($paper, $accounts, $this->conflictsOfInterestEnabled())->accounts;
            $suggestions = AccountSuggestions::fromAccounts($offered);
        }

        $this->getResponse()->setHeader('Content-Type', 'application/json', true);
        echo json_encode($suggestions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The search of displayccsdusersAction(): by e-mail address when one is given, by last name otherwise.
     * Null when a value is not a string, or when neither an e-mail address nor a last name is given.
     * @return array{bool, string, string}|null [search by e-mail address, searched value, language of the new accounts]
     */
    private function readCcsdUsersCriterion(Zend_Controller_Request_Http $request): ?array
    {
        $email = $request->getPost('email');
        $lastname = $request->getPost('lastname');
        $userLang = $request->getPost('user_lang');

        foreach ([$email, $lastname, $userLang] as $value) {
            if ($value !== null && !is_string($value)) {
                return null;
            }
        }

        $email = trim((string)$email);
        if ($email !== '') {
            return str_contains($email, '@') && mb_strlen($email) <= self::MAX_SEARCHED_ACCOUNT_LENGTH
                ? [true, $email, (string)$userLang]
                : null;
        }

        $lastname = trim((string)$lastname);

        return $lastname !== '' && mb_strlen($lastname) <= self::MAX_SEARCHED_ACCOUNT_LENGTH
            ? [false, $lastname, (string)$userLang]
            : null;
    }

    /**
     * @throws Zend_Db_Statement_Exception
     */
    private function renderCcsdUsers(ReviewerCandidateSearchResult $result, bool $isSearchWithMail, string $userLang): string
    {
        $users = [];
        $usersStats = [];
        $localUsers = $result->accounts === [] ? [] : Episciences_UsersManager::getLocalUsers();

        foreach ($result->accounts as $uid => $account) {
            $user = new Episciences_User($account);
            $usersStats[$uid] = $this->ccsdUserStats($uid, $user, $localUsers, $userLang);
            $users[$uid] = $user;
        }

        $trace = [];
        if ($result->selection->found) {
            $trace['ignore_reviewer'] = true;
        }
        if ($users === []) {
            $trace['message'] = $this->buildEmptyCcsdUsersMessage($result->selection->emptyReason, $isSearchWithMail);
        }

        return $this->view->partial('partials/inviteccsdusers.phtml', [
            'users' => $users, 'users_stat' => $usersStats, 'is_search_with_mail' => $isSearchWithMail, 'trace' => $trace
        ]);
    }

    /**
     * Reviewing statistics of an offered account, and its language when it has none
     * @param array<int|string, mixed> $localUsers users of the journal, by uid
     * @return array{is_epi_user: bool, invitations_nbr: int|string, reviewing_complete_nbr: int|string}
     * @throws Zend_Db_Statement_Exception
     */
    private function ccsdUserStats(int $uid, Episciences_User $user, array $localUsers, string $userLang): array
    {
        if (!array_key_exists($uid, $localUsers)) {
            $user->setLangueid($userLang);
            $none = '<span class="glyphicon glyphicon-minus"></span>';
            return ['is_epi_user' => false, 'invitations_nbr' => $none, 'reviewing_complete_nbr' => $none];
        }

        if (!$user->getLangueid()) {
            $user->setLangueid($localUsers[$uid]['langueid'] ?? $userLang);
        }

        return [
            'is_epi_user' => true,
            'invitations_nbr' => Episciences_UserManager::countInvitations($uid)['stats_invitations_nbr'],
            'reviewing_complete_nbr' => Episciences_UserManager::countRatings($uid)['stats_ratings_nbr'],
        ];
    }

    private function buildEmptyCcsdUsersMessage(EmptyCandidateListReason $reason, bool $isSearchWithMail): string
    {
        return match ($reason) {
            EmptyCandidateListReason::None => '',
            EmptyCandidateListReason::PaperOwner => $this->view->translate('Cet article ne peut pas être relu par son auteur'),
            EmptyCandidateListReason::Ineligible => $this->view->translate('Cette personne ne peut pas être invitée à relire cet article.'),
            EmptyCandidateListReason::AlreadyInvited => $this->alreadyInvitedCcsdUsersMessage($isSearchWithMail),
        };
    }

    private function alreadyInvitedCcsdUsersMessage(bool $isSearchWithMail): string
    {
        $message = $this->view->translate('Une invitation de relecture a été envoyée à cet utilisateur');
        if (!$isSearchWithMail) {
            $message .= '(';
            $message .= $this->view->translate('même nom et même prénom');
            $message .= ').';
            $message .= ('<br>');
            $message .= ' ';
            $message .= $this->view->translate("Si votre relecteur n'est pas celui détecté par le système");
            $message .= ', ';
            $message .= $this->view->translate("continuez avec le nouvel utilisateur que vous venez de saisir.");
        } else {
            $message .= ', ';
            $message .= $this->view->translate("ou bien vous n'avez pas les autorisations nécessaires.");
        }

        return $message;
    }

    /**
     * Demande de la mise en forme par la revue
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function waitingforauthorsourcesAction(): void
    {

        $this->checkAction();
    }

    /**
     * @param bool $isCopyEditingAction
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function checkAction(bool $isCopyEditingAction = true): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $rawId = $request->getParam('id');
        $parsedDocId = PositiveId::from($rawId);
        $redirectUrl = $parsedDocId !== null
            ? $this->_helper->url('view', self::ADMINISTRATE_PAPER_CONTROLLER, null, ['id' => $parsedDocId])
            : $this->buildPapersListUrl();

        if (!$request->isPost()) {
            $this->_helper->redirector->gotoUrl($redirectUrl);
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            // the redirection reloads the page, but the message typed in the form is lost
            $this->addErrorFlashMessage(self::STATUS_FORM_EXPIRED_TOKEN_MESSAGE);
            $this->_helper->redirector->gotoUrl($redirectUrl);
            return;
        }

        $paper = $this->resolvePaper($rawId, PaperAccess::MANAGE, true);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $paperUrl = $this->_helper->url('view', self::ADMINISTRATE_PAPER_CONTROLLER, null, ['id' => (int)$paper->getDocid()]);

        if ($this->applyAction($request, $paper, $isCopyEditingAction)) {
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');
        } else {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti !");
        }

        $this->_helper->redirector->gotoUrl($paperUrl);
    }

    /**
     * Configuration of a copy-editing status transition action.
     *
     * @return array{subjectKey: string, messageKey: string, commentType: int, managerTemplateType: string, newStatus: int, withRepoUrlTag: bool}|null
     */
    private static function copyEditingActionConfig(string $actionName): ?array
    {
        return match ($actionName) {
            'waitingforauthorsources' => [
                'subjectKey' => 'authorSourcesRequestSubject',
                'messageKey' => 'authorSourcesRequestMessage',
                'commentType' => Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST,
                'managerTemplateType' => Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_SOURCES_EDITOR_COPY,
                'newStatus' => Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES,
                'withRepoUrlTag' => false,
            ],
            'waitingforauthorformatting' => [
                'subjectKey' => 'authorFormattingRequestSubject',
                'messageKey' => 'authorFormattingRequestMessage',
                'commentType' => Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_FORMATTING_REQUEST,
                'managerTemplateType' => Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_WAITING_FOR_AUTHOR_FORMATTING_EDITOR_AND_COPYEDITOR_COPY,
                'newStatus' => Episciences_Paper::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION,
                'withRepoUrlTag' => false,
            ],
            'reviewformattingdeposed' => [
                'subjectKey' => 'reviewFormattingDeposedSubject',
                'messageKey' => 'reviewFormattingDeposedMessage',
                'commentType' => Episciences_CommentsManager::TYPE_REVIEW_FORMATTING_DEPOSED_REQUEST,
                'managerTemplateType' => Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_REVIEW_FORMATTING_DEPOSED_EDITOR_AND_COPYEDITOR_COPY,
                'newStatus' => Episciences_Paper::STATUS_CE_REVIEW_FORMATTING_DEPOSED,
                'withRepoUrlTag' => true,
            ],
            'copyeditingacceptfinalversion' => [
                'subjectKey' => 'ceAcceptFinalVersionRequestSubject',
                'messageKey' => 'ceAcceptFinalVersionRequestMessage',
                'commentType' => Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_VALIDATED_REQUEST,
                'managerTemplateType' => Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_ACCEPTED_FINAL_VERSION_COPYEDITOR_AND_EDITOR_COPY,
                'newStatus' => Episciences_Paper::STATUS_CE_AUTHOR_FORMATTING_DEPOSED,
                'withRepoUrlTag' => true,
            ],
            'acceptedaskauthorvalidation' => [
                'subjectKey' => 'acceptedAskAuthorValidationSubject',
                'messageKey' => 'acceptedAskAuthorValidationMessage',
                'commentType' => Episciences_CommentsManager::TYPE_ACCEPTED_ASK_AUTHOR_VALIDATION,
                'managerTemplateType' => Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_REVIEW_FORMATTING_DEPOSED_EDITOR_AND_COPYEDITOR_COPY,
                'newStatus' => Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
                'withRepoUrlTag' => true,
            ],
            default => null,
        };
    }

    /**
     * Applique les changements (actions)
     * @param Zend_Controller_Request_Http $request
     * @param Episciences_Paper $paper
     * @param bool $isCopyEditingComment
     * @return bool
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws Exception
     */
    private function applyAction(Zend_Controller_Request_Http $request, Episciences_Paper $paper, bool $isCopyEditingComment = true): bool
    {
        $config = self::copyEditingActionConfig((string)$request->getActionName());
        if ($config === null) {
            return false;
        }

        $post = $request->getPost();
        $subject = $post[$config['subjectKey']] ?? '';
        $message = $post[$config['messageKey']] ?? '';
        if (!is_string($subject) || !is_string($message)) {
            return false;
        }

        $docId = $paper->getDocid();
        $attachments = [];
        $tags = $config['withRepoUrlTag'] ? [Episciences_Mail_Tags::TAG_PAPER_REPO_URL => $paper->getDocUrl()] : [];

        // Récup. des infos sur l'auteur
        $submitter = new Episciences_User;
        $result = $submitter->findWithCAS($paper->getUid());

        if (null === $result) {
            return false;
        }

        $commentType = $config['commentType'];
        $managerTemplateType = $config['managerTemplateType'];
        $newStatus = $config['newStatus'];


        $comment = new Episciences_Comment([
            'docid' => $docId,
            'uid' => Episciences_Auth::getUid(),
            'message' => $message,
            'type' => $commentType
        ]);

        $comment->setCopyEditingComment($isCopyEditingComment);

        if (!empty($post[Episciences_Mail_Send::ATTACHMENTS])) {
            // Errors : si une erreur s'est produite lors de la validation d'un fichier attaché par exemple(voir es.fileupload.js)
            $attachments = Episciences_Tools::filterAttachmentNames(
                Episciences_Tools::getAttachmentsPath(),
                (array)$post[Episciences_Mail_Send::ATTACHMENTS]
            );

            try {

                $comment->setFile(json_encode($attachments, JSON_THROW_ON_ERROR));

            } catch (JsonException $e) {

                trigger_error($e->getMessage());

            }
        }

        // Les mêmes fichiers attachés dans l'email envoyé aux rédacteurs et préparateurs de copie

        $authorAttachments = [];

        $source = Episciences_Tools::getAttachmentsPath();


        foreach ($attachments as $file) {
            $authorAttachments[$file] = $source;
        }


        if ($comment->save()) {

            // Envoi de mail à l'auteur
            $this->sendMailFromModal($submitter, $paper, $subject, $message, $post, $tags);

            if ($comment->isCopyEditingComment()) {

                $comment->logComment();

                $path = Episciences_PapersManager::buildDocumentPath($docId);
                $path .= DIRECTORY_SEPARATOR;
                $path .= Episciences_CommentsManager::COPY_EDITING_SOURCES;
                $path .= DIRECTORY_SEPARATOR;
                $path .= $comment->getPcid();
                $path .= DIRECTORY_SEPARATOR;
                //$source = REVIEW_FILES_PATH . Episciences_Mail_Send::ATTACHMENTS . DIRECTORY_SEPARATOR;
                $comment->setFilePath($path);
                $source = Episciences_Tools::getAttachmentsPath();

                Episciences_Tools::cpFiles($attachments, $source, $path);

            }

        }

        // if needed, set new status
        if ($paper->getStatus() !== $newStatus) {
            $paper->setStatus($newStatus);
            $paper->save();
            // log status change
            $paper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()]);

            // Envoi de mails aux rédacteurs + préparateurs de copie de l'article + notifier les rédacteurs en chef, secrétaires de rédaction et administrateurs, si le bon paramétrage a été choisi.
            $this->paperStatusChangedNotifyManagers($paper, $managerTemplateType, Episciences_Auth::getUser(), $tags, $authorAttachments);
        }

        return true;
    }

    /**
     * Demande de la mise en forme par l'auteur
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws JsonException
     */
    public function waitingforauthorformattingAction(): void
    {
        $this->checkAction();
    }

    /**
     * Depôt de la mise en forme par la revue
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws JsonException
     */
    public function reviewformattingdeposedAction(): void
    {
        $this->checkAction();
    }

    /**
     * Copy editing: Valider la version finale
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws JsonException
     */
    public function copyeditingacceptfinalversionAction(): void
    {
        $this->checkAction();
    }

    /**
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Form_Exception
     */
    public function refusedmonitoringformAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docId'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        // only an editor of the paper may decline to manage it
        if (array_key_exists((int)Episciences_Auth::getUid(), $paper->getEditors())) {
            echo Episciences_EditorsManager::getRefusedMonitoringForm((int)$paper->getDocid());
        }
    }

    /**
     * An assigned editor declines to manage a paper (form of refusedmonitoringformAction)
     * @throws Zend_Db_Statement_Exception
     */
    public function saverefusedmonitoringAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $assignedUrl = $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => self::ACTION_ASSIGNED]);
        $post = $request->getPost();

        if (!$request->isPost() || !array_key_exists('confirm_refused_monitoring', $post)) {
            $this->_helper->redirector->gotoUrl($assignedUrl);
            return;
        }

        // a failure is logged by the helper; the redirection loses the typed comment
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->rejectInvalidFormRequestToken($assignedUrl);
            return;
        }

        $paper = $this->resolvePaper($request->getQuery('id'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $comment = $post['refused_monitoring_comment'] ?? '';
        if (!is_string($comment)) {
            $this->addErrorFlashMessage('Une erreur est survenue.');
            $this->_helper->redirector->gotoUrl($assignedUrl);
            return;
        }

        if (!array_key_exists((int)Episciences_Auth::getUid(), $paper->getEditors())) {
            AccessLog::denied(AccessLog::ACCESS_REDIRECTED, 'not_assigned_editor', static::paperLogContext($paper));
            $this->addErrorFlashMessage("Vous ne pouvez pas refuser de gérer cet article, car vous n'en êtes pas rédacteur.");
            $this->_helper->redirector->gotoUrl($assignedUrl);
            return;
        }

        $this->saveRefusedMonitoring($paper, $comment);
        $this->_helper->redirector->gotoUrl($assignedUrl);
    }

    private function saveRefusedMonitoring(Episciences_Paper $paper, string $comment): void
    {
        try {
            if ($this->applyEditorRefusedMonitoring($paper, $comment)) {
                $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');
                return;
            }
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
        }

        $this->addErrorFlashMessage("Votre refus de gérer cet article n'a pas pu être enregistré. Merci de recommencer.");
    }

    /**
     * @param Episciences_Paper $paper
     * @param string $message
     * @return bool
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     */
    private function applyEditorRefusedMonitoring(Episciences_Paper $paper, string $message): bool
    {
        $docId = $paper->getDocid();
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        // On enregistre le commentaire en base
        $oComment = new Episciences_Comment();
        $oComment->setType(Episciences_CommentsManager::TYPE_EDITOR_MONITORING_REFUSED);
        $oComment->setDocid($docId);
        $oComment->setMessage($message);
        $oComment->save();

        $tags = [
            Episciences_Mail_Tags::TAG_COMMENT => $oComment->getMessage(),
            Episciences_Mail_Tags::TAG_EDITOR_SCREEN_NAME => Episciences_Auth::getScreenName(),
            Episciences_Mail_Tags::TAG_EDITOR_FULL_NAME => Episciences_Auth::getFullName()
        ];

        $uidS = $this->unssignUser($paper, [Episciences_Auth::getUid()], $this->publicPaperUrl($docId));
        $this->notifyManagers($paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_REFUSED_MONITORING, null, $tags, [], false, $uidS);

        return true;
    }

    /**
     * refresh all master volumes and positions
     * @throws Zend_Exception
     */
    public function refreshallmastervolumesAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            return;
        }

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::READ, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }

        $currentVid = self::parseOptionalPositiveId($request->getPost('vid'));
        $oldVid = self::parseOptionalPositiveId($request->getPost('old_vid'));
        $referer = $request->getPost('referer');

        if ($currentVid === false || $oldVid === false || ($referer !== null && !is_string($referer))) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $none = Zend_Registry::get('Zend_Translate')->translate('aucun');
        $currentVolume = $currentVid !== null ? Episciences_VolumesManager::find($currentVid, RVID) : false;
        $oldVolume = $oldVid !== null ? Episciences_VolumesManager::find($oldVid, RVID) : false;
        $currentDocId = (int)$paper->getDocid();

        $oldPositions = $oldVolume instanceof Episciences_Volume ? $oldVolume->getPaperPositions() : [];
        $currentPositions = $currentVolume instanceof Episciences_Volume ? $currentVolume->getPaperPositions() : [];
        $visiblePaperIds = $this->filterVisibleVolumePaperIds(
            $paper,
            array_merge(array_values($oldPositions), array_values($currentPositions))
        );

        $result = []; // [docId => volume name and position (html)]

        if ($oldVolume instanceof Episciences_Volume) {
            $result = $this->appendVisibleVolumePositions($result, $oldVolume, $oldPositions, $visiblePaperIds, $currentDocId, $referer);
        }

        if ($currentVolume instanceof Episciences_Volume) {
            $result = $this->appendVisibleVolumePositions($result, $currentVolume, $currentPositions, $visiblePaperIds, $currentDocId, $referer);
            // Fallback: the paper may have been assigned to the volume without a position
            // entry in T_VOLUME_PAPER_POSITION yet - ensure the cell is always refreshed.
            if (!array_key_exists($currentDocId, $result)) {
                $result[$currentDocId] = $this->view->escape($currentVolume->getName());
            }
        } else {
            $result[$currentDocId] = $none;
        }

        echo json_encode($result);
    }

    /**
     * @param array<int|string, int|string> $positions
     * @param list<int> $visibleIds
     * @param array<int|string, string> $result
     * @return array<int|string, string>
     */
    private function appendVisibleVolumePositions(
        array $result,
        Episciences_Volume $volume,
        array $positions,
        array $visibleIds,
        int $currentDocId,
        ?string $referer
    ): array {
        $vid = (int)$volume->getVid();
        $volumeName = $this->view->escape($volume->getName());

        foreach ($positions as $position => $docId) {
            $paperIntId = (int)$docId;
            if ($paperIntId !== $currentDocId && !in_array($paperIntId, $visibleIds, true)) {
                continue;
            }

            $htmlPosition = $this->view->partial('partials/paper_volume_position.phtml', [
                'docId' => $docId,
                'vid' => $vid,
                'position' => $position,
                'referer' => $referer,
            ]);
            $result[$docId] = $volumeName . $htmlPosition;
        }

        return $result;
    }

    /**
     * Paper identifiers of a volume that the logged user may see in the volume refresh response.
     *
     * @param list<int|string> $candidateIds
     * @return list<int>
     * @throws Zend_Db_Statement_Exception
     */
    private function filterVisibleVolumePaperIds(Episciences_Paper $currentPaper, array $candidateIds): array
    {
        $currentPaperId = (int)$currentPaper->getPaperid();
        $currentDocId = (int)$currentPaper->getDocid();
        $normalized = array_values(array_unique(array_map('intval', $candidateIds)));
        $otherCandidates = array_values(array_diff($normalized, [$currentPaperId, $currentDocId]));

        if ($otherCandidates === []) {
            return [$currentPaperId, $currentDocId];
        }

        $review = $this->findReview();
        $viewer = new VolumePositionsViewer(
            Episciences_Auth::isSecretary(),
            Episciences_Auth::isEditor(),
            Episciences_Auth::isCopyEditor(),
            (bool)$review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS),
            (bool)$review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS)
        );

        $loggedUid = (int)Episciences_Auth::getUid();
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $ownPaperIds = $this->findOwnVolumePaperIds($db, $loggedUid, $otherCandidates);
        $conflictedPaperIds = (bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED)
            ? $this->findConflictedVolumePaperIds($loggedUid)
            : [];
        $assignedPaperIds = VolumePositionsVisibilityPolicy::seesEveryJournalPaper($viewer)
            ? []
            : $this->findAssignedVolumePaperIds($db, $loggedUid);

        $visible = VolumePositionsVisibilityPolicy::filterVisiblePaperIds(
            $viewer,
            $normalized,
            $assignedPaperIds,
            $ownPaperIds,
            $conflictedPaperIds,
            $currentPaperId
        );

        if (!in_array($currentDocId, $visible, true)) {
            $visible[] = $currentDocId;
        }

        return $visible;
    }

    /**
     * @param list<int> $candidateIds
     * @return list<int>
     */
    private function findOwnVolumePaperIds(Zend_Db_Adapter_Abstract $db, int $loggedUid, array $candidateIds): array
    {
        $quotedIds = $db->quote($candidateIds);
        $select = $db->select()
            ->from(T_PAPERS, ['PAPERID', 'DOCID', 'UID'])
            ->where('RVID = ?', RVID)
            ->where('UID = ?', $loggedUid)
            ->where('PAPERID IN (' . $quotedIds . ') OR DOCID IN (' . $quotedIds . ')');

        $ownIds = [];
        foreach ($db->fetchAll($select) as $row) {
            if (!isset($row['UID']) || (int)$row['UID'] !== $loggedUid) {
                continue;
            }
            if (isset($row['PAPERID'])) {
                $ownIds[] = (int)$row['PAPERID'];
            }
            if (isset($row['DOCID'])) {
                $ownIds[] = (int)$row['DOCID'];
            }
        }

        return array_values(array_unique($ownIds));
    }

    /**
     * @return list<int>
     */
    private function findConflictedVolumePaperIds(int $loggedUid): array
    {
        $rows = Episciences_Paper_ConflictsManager::fetchSelectedCol(
            'paper_id',
            ['by' => $loggedUid, 'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']]
        );

        return array_values(array_unique(array_map('intval', $rows)));
    }

    /**
     * @return list<int>
     */
    private function findAssignedVolumePaperIds(Zend_Db_Adapter_Abstract $db, int $loggedUid): array
    {
        $latest = RecipientSearchService::latestPaperAssignmentsQuery(
            $db,
            RVID,
            [Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_COPY_EDITOR]
        )->where('UID = ?', $loggedUid);

        $select = $db->select()
            ->from(['a' => T_ASSIGNMENTS], [])
            ->join(['l' => $latest], 'a.ID = l.LAST_ID', [])
            ->join(['p' => T_PAPERS], 'p.DOCID = a.ITEMID AND p.RVID = a.RVID', ['PAPERID' => 'p.PAPERID', 'DOCID' => 'a.ITEMID'])
            ->where('a.STATUS = ?', Episciences_User_Assignment::STATUS_ACTIVE);

        $assignedIds = [];
        foreach ($db->fetchAll($select) as $row) {
            if (isset($row['PAPERID'])) {
                $assignedIds[] = (int)$row['PAPERID'];
            }
            if (isset($row['DOCID'])) {
                $assignedIds[] = (int)$row['DOCID'];
            }
        }

        return array_values(array_unique($assignedIds));
    }

    /**
     *  edit publication date form (ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function publicationdateformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        if ($paper->isImported()) {
            return false;
        }

        $this->view->docId = $paper->getDocid();
        $this->view->publicationDate = date('Y-m-d', strtotime($paper->getPublication_date()));
        $this->view->acceptanceDate = date('Y-m-d', strtotime($paper->getAcceptanceDate()));

        $this->_helper->layout->disableLayout();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/edit-publication-date-form.phtml');
        return true;

    }

    /**
     * @return void
     * @throws Zend_Controller_Response_Exception
     * @throws Zend_Db_Statement_Exception
     */

    public function getlicenselistformAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $this->_helper->layout->disableLayout();
        $review = $paper->findReview();

        $this->view->docId = $paper->getDocid();
        // the current license of the paper only: the default license of the journal is pre-selected apart,
        // since it is not labelled as the current license
        $this->view->licenseCode = $paper->isNoLicenseChosen()
                ? Episciences_Paper_LicenceManager::NO_LICENSE
                : $paper->getSpdxLicenseCode();
        $this->view->defaultLicenseCode = $review?->getDefaultLicense();
        // null: no restriction, all the recommended licenses are offered
        $this->view->allowedLicenses = $review?->getAllowedLicenses() ?: null;
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/edit-license-form.phtml');
    }


    public function savespdxlicenseAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // Check the request, the role and the CSRF token before loading anything
        if (
                !$request->isPost() ||
                !$request->isXmlHttpRequest() ||
                !Episciences_Auth::isSecretary() ||
                !Episciences_Csrf_Helper::validateRequestToken($request)
        ) {
            $this->getResponse()->setHttpResponseCode(403);
            $this->sendJsonError("Échec de l'enregistrement de la licence : action non autorisée.");
            return;
        }

        $paper = $this->resolvePaper(($request->getPost('docid')) ?: $request->getParam('docid'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->getResponse()->setHttpResponseCode($paper->httpStatus());
            $this->sendJsonError($this->paperRefusalMessage($paper, PaperAccess::MANAGE));
            return;
        }
        $docId = $paper->getDocid();

        // spdx license code
        $currentSpdxCode = $request->getPost('license');

        // The license code is a text field
        if (!is_string($currentSpdxCode) || trim($currentSpdxCode) === '') {
            $this->getResponse()->setHttpResponseCode(400);
            $this->sendJsonError("Échec de l'enregistrement de la licence : aucun code de licence fourni.");
            return;
        }

        // No license, chosen by the journal: not a license, so neither checked against the allowed licenses
        // nor against the SPDX list
        if (Episciences_Paper_LicenceManager::isNoLicense($currentSpdxCode)) {
            $this->saveNoLicense($paper);
            return;
        }

        $oldLicense = LicenseCodeManager::getCode($paper->getDocid());

        // If the license to save is the same as the current one, warn the user
        // (checked first: the current license may predate the journal's allowed licenses)
        if (is_string($oldLicense) && LicenseManager::containsCode($currentSpdxCode, [$oldLicense])) {
            echo json_encode(['warning' => 'La licence actuelle est déjà définie.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        $allowedLicenses = $paper->findReview()?->getAllowedLicenses() ?? [];

        // The paper current license is always accepted, even when it is only resolved from the license URL:
        // the form pre-selects it, even if it is not allowed by the journal
        if (
            $allowedLicenses !== [] &&
            !LicenseManager::containsCode($currentSpdxCode, $allowedLicenses) &&
            !LicenseManager::containsCode($currentSpdxCode, array_filter([$paper->getSpdxLicenseCode()]))
        ) {
            $this->sendJsonError("Échec de l'enregistrement de la licence : cette licence n'est pas autorisée par la revue.");
            return;
        }

        $isCurrentSpdxCodeValid = (new LicenseSpdxResolver())->isValid($currentSpdxCode);

        if (!$isCurrentSpdxCodeValid) {
            $this->sendJsonError("Échec de l'enregistrement de la licence : code SPDX invalide.");
            return;
        }

        // Old license retrieved from the repository or via an enrichment script
        $paperLicenceObject = Episciences_Paper_LicenceManager::getLicenceObjectByDocId($paper->getDocid());

        $spdxLicense = new LicenseCode([
                'code' => $currentSpdxCode,
                'docid' => $docId
        ]);

        if ($paperLicenceObject) {

            if (!$oldLicense) {
                $oldLicense = $paperLicenceObject->getLicence();
            }

            // Leaving "no license": choosing a license replaces the choice of the journal. The raw license must not
            // keep saying NONE: papers:licenses --update would still leave the paper out without --force, and the
            // paper would be read as without license again if its license code were removed.
            // papers:licenses --update --force does the same (UpdateLicensesCommand::applyTransaction()).
            if (Episciences_Paper_LicenceManager::isNoLicense((string)$paperLicenceObject->getLicence())) {
                $paperLicenceObject->setLicence($spdxLicense->getReference());
            }

            $paperLicenceObject->setDocid($paper->getDocid());
            $paperLicenceObject->setUid(Episciences_Auth::getUid());
            $paperLicenceObject->save();
        }

        $spdxLicense->save();

        try {
            $paper->save();
        } catch (InvalidArgumentExceptionAlias|Zend_Db_Adapter_Exception  $e) {
            Episciences_View_Helper_Log::log($e->getMessage(), LogLevel::CRITICAL);
        }

        // the license is part of the Crossref metadata
        $this->enqueueCrossrefUpdate($paper);

        $newLicense = $paper->getLicence();

        $license = [
                'href' => $paper->getLicence(),
                'name' => $spdxLicense->getName(),
                'html' => $this->view->partial('paper/info-license-box.phtml', ['paper' => $paper]),
                'linkHtml' => $this->view->partial('paper/license-link.phtml', ['paper' => $paper])
        ];

        $details = ['user' => ['uid' => Episciences_Auth::getUid(), 'fullname' => Episciences_Auth::getFullName()], 'previousLicense' => $oldLicense, 'newLicense' => $newLicense];

        try {
            echo json_encode($license, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $paper->log(Episciences_Paper_Logger::CODE_LICENSE_UPDATED, Episciences_Auth::getUid(), $details);
        } catch (JsonException|Zend_Db_Adapter_Exception $e) {
            trigger_error($e->getMessage());
            $this->sendJsonError("Échec de l'enregistrement de la licence.");
        }
    }

    /**
     * Records the choice of the journal to leave the paper without license (see savespdxlicenseAction)
     * @throws JsonException
     */
    private function saveNoLicense(Episciences_Paper $paper): void
    {
        try {
            $isSaved = Episciences_Paper_LicenceManager::saveNoLicense($paper, (int)Episciences_Auth::getUid(), (string)Episciences_Auth::getFullName());
        } catch (Zend_Db_Exception $e) {
            trigger_error($e->getMessage());
            $this->sendJsonError("Échec de l'enregistrement de la licence.");
            return;
        }

        if (!$isSaved) {
            echo json_encode(['warning' => 'La licence actuelle est déjà définie.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        try {
            $paper->save();
        } catch (InvalidArgumentExceptionAlias|Zend_Db_Adapter_Exception  $e) {
            Episciences_View_Helper_Log::log($e->getMessage(), LogLevel::CRITICAL);
        }

        // the license is part of the Crossref metadata
        $this->enqueueCrossrefUpdate($paper);

        echo json_encode([
                'href' => '',
                'name' => $this->view->translate(Episciences_Paper_LicenceManager::NO_LICENSE_LABEL),
                'html' => $this->view->partial('paper/info-license-box.phtml', ['paper' => $paper]),
                'linkHtml' => $this->view->partial('paper/license-link.phtml', ['paper' => $paper])
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Send a JSON error response to the client.
     * @param string $message
     * @return void
     * @throws JsonException
     */
    private function sendJsonError(string $message): void
    {
        echo json_encode(
            ['error' => $message],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function savepublicationdateAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->acceptsPaperDateRequest($request)) {
            return;
        }

        $paper = $this->resolvePaperOfDateRequest(($request->getPost('docid')) ?: $request->getParam('docid'));
        if ($paper === null) {
            return;
        }
        $docId = (int)$paper->getDocid();

        if (!Episciences_Auth::isSecretary()) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'paper_permissions', ['docid' => $docId]);
            $this->refusePaperDateRequest($this->paperRefusalMessage(ManagementRefusal::PERMISSIONS, PaperAccess::MANAGE), 403);
            return;
        }

        if ($paper->isImported()) {
            echo false;
            return;
        }

        $newPublicationDate = $request->getPost('publication-date-value-' . $docId);

        // The date is a text field
        if (!is_string($newPublicationDate)) {
            $this->refusePaperDateRequest('Invalid request', 400);
            return;
        }

        if (
            DateTime::createFromFormat('Y-m-d', $newPublicationDate) === false ||
            $newPublicationDate > date('Y-m-d') ||
            $newPublicationDate < date('Y-m-d', strtotime($paper->getAcceptanceDate()))
        ) {
            return;
        }

        $oldDate = $paper->getPublication_date();
        $local = Episciences_Tools::getLocale();
        $localDate = Episciences_View_Helper_Date::Date($newPublicationDate, $local);

        if ($newPublicationDate !== date('Y-m-d', strtotime($oldDate))) {
            $paper->setPublication_date($newPublicationDate);
            $paper->save();
            $status = $paper->getStatus();

            // Update DATE in PAPER_LOGS

            $db = Zend_Db_Table_Abstract::getDefaultAdapter();
            $sql = 'UPDATE PAPER_LOG pl SET pl.DATE = ? WHERE pl.DOCID = ? AND pl.status = ?';
            $stm = $db?->prepare($sql);

            try {
                $stm->execute([$newPublicationDate, $docId, $status]);
            } catch (Exception $e) {
                Episciences_View_Helper_Log::log($e->getMessage(), Psr\Log\LogLevel::CRITICAL);
            }

            $details = ['user' => ['uid' => Episciences_Auth::getUid(), 'fullname' => Episciences_Auth::getFullName()], 'oldDate' => Episciences_View_Helper_Date::Date($oldDate, $local), 'newDate' => $localDate];
            $paper->log(Episciences_Paper_Logger::CODE_ALTER_PUBLICATION_DATE, Episciences_Auth::getUid(), $details);

            $this->indexAndCOARNotify($paper);
            $this->enqueueCrossrefUpdate($paper);
        }

        echo $localDate;
    }

    /**
     * Ask author's final version
     * @return void
     */
    public function acceptedaskauhorfinalversionAction(): void
    {
        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        if (!EditorialDecisionPolicy::mayRequestFinalVersion(
            (int)$journal->getSetting(Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION) === 1,
            Episciences_Auth::isSecretary(),
            Episciences_Auth::isCopyEditor()
        )) {
            AccessLog::denied(
                $this->getRequest()->isXmlHttpRequest() ? AccessLog::HTTP_FORBIDDEN : AccessLog::ACCESS_REDIRECTED,
                'final_version_request_not_allowed',
                ['docid' => PositiveId::from($this->getRequest()->getParam('id'))]
            );
            $this->denyPaperAccess(ManagementRefusal::PERMISSIONS, PaperAccess::MANAGE);
            return;
        }

        // The form of this action requests the final version only
        $this->getRequest()->setParam('type', Episciences_PapersManager::ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE);

        $this->revisionAction();
    }

    /**
     * revision request (can be minor or major)
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */
    public function revisionAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $docId = $request->getParam('id');
        $type = $request->getParam('type');

        // The final version is requested from its own form only (acceptedaskauhorfinalversionAction)
        $allowedTypes = $request->getActionName() === 'acceptedaskauhorfinalversion'
            ? [Episciences_PapersManager::ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE]
            : ['minor', 'major'];

        if (!in_array($type, $allowedTypes, true)) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti : type incorrect !");
            $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
            return;
        }

        $isMinorRevision = ($type === 'minor');
        $isMajorRevision = ($type === 'major');
        $isAcceptedAskAuthorsFinalVersion = ($type === Episciences_PapersManager::ACCEPTED_ASK_AUTHORS_FINAL_VERSION_ACTION_TYPE);

        $paper = $this->resolvePaper($docId, PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }
        $docId = $paper->getDocid();

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        if ($request->isPost()) {
            $csrfPrefix = $isAcceptedAskAuthorsFinalVersion ? '' : 'revision_';
            $csrfName = sprintf('csrf_%s%s_%s', $csrfPrefix, $type, $docId);
            $post = $request->getPost();
            if (!Episciences_Csrf_Helper::validateFormToken($csrfName, $post, 'unique')) {
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;
            }

            $data = $request->getPost();

            // Récupération des infos sur l'auteur
            $submitter = new Episciences_User;
            $result = $submitter->findWithCAS($paper->getUid());

            // check that submitter exists
            if (null === $result) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti : auteur introuvable !");
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;
            }

            $locale = $submitter->getLangueid();

            $subject = $data[$type . 'revisionsubject'];
            $message = $data[$type . 'revisionmessage'];
            $deadline = $data[$type . 'revisiondeadline'] ?: null;

            if (!$deadline) {
                if (
                    $review->getSetting(Episciences_Review::SETTING_TO_REQUIRE_REVISION_DEADLINE)) {
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("Les modifications n'ont pas abouti : la demande de révision n'est pas assortie d'un délai !");
                    $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                    return;

                }

            } elseif (!Ccsd_Tools_String::validateDate($deadline)) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("La date limite de révision n'est pas valide : Veuillez saisir une date limite de révision au format : AAAA-mm-jj.");
                $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
                return;

            }


            $isAlreadyAccepted = $review->getSetting(Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION) &&
                in_array($paper->getStatus(), Episciences_Paper::ACCEPTED_SUBMISSIONS, true);

            // prepare comment options
            $options = [];
            if ($deadline) {
                $options['deadline'] = $deadline;
            }

            if (array_key_exists('auto_reassign', $data)) {
                $options['reassign_reviewers'] = (bool)$data['auto_reassign'];
            }

            $options['isAlreadyAccepted'] = $isAlreadyAccepted;

            // save comment (revision request)
            $comment = new Episciences_Comment([
                'docid' => $docId,
                'uid' => Episciences_Auth::getUid(),
                'message' => $message,
                'type' => Episciences_CommentsManager::TYPE_REVISION_REQUEST,
                'deadline' => $deadline,
                'options' => $options

            ]);

            $comment->save();

            if ($isMinorRevision) {
                $actionLog = Episciences_Paper_Logger::CODE_MINOR_REVISION_REQUEST;
            } elseif ($isMajorRevision) {
                $actionLog = Episciences_Paper_Logger::CODE_MAJOR_REVISION_REQUEST;
            } elseif ($isAcceptedAskAuthorsFinalVersion) {
                $actionLog = Episciences_Paper_Logger::CODE_ACCEPTED_ASK_AUTHORS_FINAL_VERSION;
            } else {
                $actionLog = 'undefined';
            }

            // log revision request
            $paper->log($actionLog, Episciences_Auth::getUid(), [
                'id' => $comment->getPcid(),
                'deadline' => $deadline,
                'subject' => $subject,
                'message' => $message,
                'isAlreadyAccepted' => $isAlreadyAccepted,
                'user' => Episciences_Auth::getUser()->toArray()
            ]);

            // sends an e-mail to the author
            $tags = [
                Episciences_Mail_Tags::TAG_REVISION_DEADLINE =>
                    !empty($deadline) ? Episciences_View_Helper_Date::Date($deadline, $locale) : Zend_Registry::get('Zend_Translate')->translate('dès que possible', $locale)
            ];
            $this->sendMailFromModal($submitter, $paper, $subject, $message, $data, $tags);

            //Demande de modifications, les relecteurs devraient être notifiés (leurs éviter de poursuivre un travail inutile).
            $this->paperStatusChangedNotifyReviewer($paper, Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_REVISION_REQUEST_STOP_PENDING_REVIEWING);

            // if needed, set new status

            if (!$isAlreadyAccepted) {
                $status = ($isMajorRevision) ? Episciences_Paper::STATUS_WAITING_FOR_MAJOR_REVISION : Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION;
            } else {

                $status = ($isMajorRevision) ? Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_MAJOR_REVISION : Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION;

                if ($paper->isTmp()) {
                    $status = ($isMajorRevision) ? Episciences_Paper::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MAJOR_REVISION : Episciences_Paper::STATUS_TMP_VERSION_ACCEPTED_WAITING_FOR_MINOR_REVISION;
                }
            }

            if ($paper->getStatus() !== $status) {
                $paper->setStatus($status);
                $paper->save();
                // log status change
                $paper->log(Episciences_Paper_Logger::CODE_STATUS, null, ['status' => $paper->getStatus()]);
            }

            $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Vos modifications ont bien été prises en compte');
        }

        $this->_helper->redirector->gotoUrl($this->url(['action' => 'view', 'controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'id' => $docId]));
    }

    /**
     * Ask author's validation
     * @return void
     */
    public function acceptedaskauthorvalidationAction(): void
    {
        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        if (!EditorialDecisionPolicy::mayRequestFinalVersion(
            (int)$journal->getSetting(Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION) === 1,
            Episciences_Auth::isSecretary(),
            Episciences_Auth::isCopyEditor()
        )) {
            AccessLog::denied(
                $this->getRequest()->isXmlHttpRequest() ? AccessLog::HTTP_FORBIDDEN : AccessLog::ACCESS_REDIRECTED,
                'final_version_request_not_allowed',
                ['docid' => PositiveId::from($this->getRequest()->getParam('id'))]
            );
            $this->denyPaperAccess(ManagementRefusal::PERMISSIONS, PaperAccess::MANAGE);
            return;
        }

        $this->checkAction();
    }

    /**
     * edit latest version form (ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function latestversioneditingformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        $versionsService = new RepositoryVersionsService();
        $availableVersions = $versionsService->getAvailableVersions($paper);

        foreach ($availableVersions as $index => $value) {

            if ((float)$value > $paper->getVersion()) {
                continue;
            }

            unset($availableVersions[$index]);
        }

        $vString = "version la plus récente dans l’archive ouverte";
        $this->view->label = $paper->getRepoid() === (int)Episciences_Repositories::ZENODO_REPO_ID ? ("L'identifiant de la " . $vString) : ('La ' . $vString);
        $this->view->type = 'select';
        $this->view->options = $availableVersions;
        $this->view->docId = $paper->getDocid();
        $this->view->latestversion = $paper->getVersion();
        $this->view->action = $this->url(['controller' => PaperDefaultController::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'savenewpostedversion']);
        $this->view->prefix = 'latest-repository-version';
        $this->view->isPublished = $paper->isPublished();
        // No version read: told apart from "no newer version", the repository may have one
        $this->view->repositoryUnavailable = $versionsService->isRepositoryUnavailable();
        $this->view->recordWithdrawn = $versionsService->isRecordWithdrawn();

        $this->_helper->layout->disableLayout();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/edit-version-numbers-form.phtml');
        return true;
    }

    /**
     * Update paper version
     * @return false|void
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws \Psr\Cache\InvalidArgumentException
     */

    public function savenewpostedversionAction()
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // This action persists a repository version/identifier, so it must only run on
        // an authenticated POST carrying a valid per-session request token (CSRF).
        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return false;
        }

        $post = $request->getPost();

        $latestPostedVersion = $post['latest-repository-version'] ?? 0; // version or identifier

        // The posted value must be a scalar: an array (e.g. latest-repository-version[]=x)
        // would otherwise reach getDateTimePattern() and raise an uncaught TypeError before
        // the paper rights check, making the endpoint exploitable by any authenticated user.
        if (is_array($latestPostedVersion)) {
            return false;
        }

        $latestPostedVersion = (string)$latestPostedVersion;

        if ($latestPostedVersion === '') {
            return false;
        }

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        $isReadyToPublish = isset($post['ready-to-publish']) && $post['ready-to-publish'] === 'on';
        $hasDateTime = Episciences_Repositories_Common::getDateTimePattern($latestPostedVersion) !== '';
        $isFromZenodo = Episciences_Repositories::ZENODO_REPO_ID === (string)$paper->getRepoid();

        if (
            !$paper->isEditableVersion() ||
            (
                !Episciences_Auth::isSecretary() &&
                !$paper->getEditor(Episciences_Auth::getUid()) &&
                !$paper->getCopyEditor(Episciences_Auth::getUid())
            )
        ) {
            return false;
        }

        $hookedVersion = Episciences_Repositories::callHook('hookVersion', [
            'identifier' => ($isFromZenodo || $hasDateTime) ? $latestPostedVersion : $paper->getIdentifier(),
            'repoId' => $paper->getRepoid(),
            'context' => ['previousVersion' => $paper->getVersion()],
        ]);

        if (isset($hookedVersion['version']) || $hasDateTime) {

            if ($isFromZenodo || $hasDateTime){
                $paper->setIdentifier($latestPostedVersion); // posted identifier
            }

            if ($hasDateTime) {
                $latestPostedVersion = $paper->getVersion() + 1;

            } else {
                $latestPostedVersion = $hookedVersion['version'];
            }
        }

        $result = ['version' => 0, 'isDataRecordUpdated' => false];
        $latestPostedVersion = Episciences_Repositories_Common::normalizeVersion($latestPostedVersion);
        $currentVersion = $paper->getVersion();

        if ($latestPostedVersion > $currentVersion) {

            $paper->setVersion($latestPostedVersion);
            $currentStatus = $paper->getStatus();

            if ($isReadyToPublish && $paper->isEditable()) {
                $paper->setStatus(Episciences_Paper::STATUS_CE_READY_TO_PUBLISH);
            }

            if ($paper->save()) {
                // The backup copy of the main document is keyed on the DOCID: it holds the previous version
                Episciences_Paper_DocumentBackup::deleteForPaper((int)$paper->getDocid(), (int)$paper->getRvid());
                $paper->log(Episciences_Paper_Logger::CODE_VERSION_REPOSITORY_UPDATED, Episciences_Auth::getUid(), ['user' => Episciences_Auth::getUser()->toArray(), 'version' => ['old' => $currentVersion, 'new' => $latestPostedVersion]]);
                if ($isReadyToPublish && $paper->getStatus() !== $currentStatus) {
                    $paper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()]);
                }
                $result['version'] = $latestPostedVersion;
                $failedSteps = [];
                $recordSource = null;

                try {
                    $result['isDataRecordUpdated'] = Episciences_PapersManager::updateRecordData(
                        $paper, $failedSteps, recordSource: $recordSource
                    ) > 0;
                } catch (Throwable $e) {
                    // The new version is saved: its record could not be loaded or saved, which is told, not an error page
                    trigger_error(
                        sprintf('Record update failed for docid %s: %s: %s', $paper->getDocid(), $e::class, $e->getMessage()),
                        E_USER_WARNING
                    );
                    $failedSteps[] = 'record';
                }

                if ($failedSteps !== []) {
                    $result['warning'] = $this->view->translate(Episciences_Submit::POST_SAVE_FAILURE_MESSAGE_STAFF);
                } elseif ($recordSource !== null) {
                    // The repository is unavailable: the record of the new version comes from its fallback source
                    $result['warning'] = $this->view->translate(Episciences_PapersManager::RECORD_FROM_FALLBACK_MESSAGE);
                }
            }

        }

        try {
            echo json_encode($result, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            trigger_error($e->getMessage());
        }

    }

    /**
     * Cancel a pending DOI assignment request.
     *
     * Deletes the DOI queue entry for the paper, clears its DOI field,
     * and logs the cancellation.
     *
     * @return void
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     */
    public function ajaxrequestremovedoiAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !$request->isXmlHttpRequest()) {
            return;
        }

        // 200 + JSON error (not 403) so view.js displays the message and a reload button.
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            echo json_encode(['success' => false, 'error' => $this->getExpiredDoiRequestMessage(), 'reload' => true]);
            return;
        }

        if (!Episciences_Auth::isLogged() || !Episciences_Auth::isAllowedToManageDoi()) {
            echo json_encode(['success' => false, 'error' => 'Unauthorized access']);
            trigger_error(sprintf('Unauthorized access to ajaxrequestremovedoi by uid=%s', Episciences_Auth::getUid()), E_USER_WARNING);
            return;
        }

        $paper = $this->resolveDoiPaper($request, 'docId', 'paperId');
        if ($paper === null) {
            return;
        }

        $paperId = (int)$paper->getPaperid();
        $docId = (int)$paper->getDocid();

        $doiQueue = Episciences_Paper_DoiQueueManager::findByPaperId($paperId);
        if ($doiQueue->getId_doi_queue() <= 0) {
            echo json_encode(['success' => false, 'error' => 'No pending DOI request found']);
            return;
        }

        if (!Episciences_Paper_DoiQueueManager::delete($paperId)) {
            echo json_encode(['success' => false, 'error' => 'Failed to cancel DOI request']);
            return;
        }

        // Clear the DOI on the paper. updateDoi returning 0 is not an error here:
        // it means the DOI field was already empty (idempotent operation).
        Episciences_PapersManager::updateDoi('', $paperId);

        $doi = trim((string)$request->getPost('doi'));
        Episciences_Paper_Logger::log(
            $paperId,
            $docId,
            Episciences_Paper_Logger::CODE_DOI_CANCELED,
            Episciences_Auth::getUid(),
            json_encode(['DOI' => $doi . ' canceled']),
            null,
            RVID
        );

        echo json_encode(['success' => true, 'error' => '']);
    }

    /**
     * Paper of the current journal whose DOI the logged user may change, or null when the request is
     * refused (the refusal is answered). The paper id posted along the docid must be the one of that paper.
     * @param string $docIdKey name of the posted docid
     * @param string|null $paperIdKey name of the posted paper id, null when none is posted
     * @throws Zend_Db_Statement_Exception
     */
    private function resolveDoiPaper(Zend_Controller_Request_Http $request, string $docIdKey, ?string $paperIdKey, bool $withXsl = false): ?Episciences_Paper
    {
        $paper = $this->resolvePaper($request->getPost($docIdKey), PaperAccess::MANAGE, $withXsl);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return null;
        }

        if ($paperIdKey !== null && PositiveId::from($request->getPost($paperIdKey)) !== (int)$paper->getPaperid()) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'doi_paper_mismatch', [
                'docid' => (int)$paper->getDocid(),
                'paperid' => PositiveId::from($request->getPost($paperIdKey)),
            ]);
            // The page sends the ids of the same paper: a mismatch comes from a page left open, or a forged request
            $this->getResponse()->setHttpResponseCode(400);
            return null;
        }

        return $paper;
    }

    /**
     * Message shown when a DOI request is refused because the session expired
     * or the page stayed open too long: the user only has to reload the page.
     */
    private function getExpiredDoiRequestMessage(): string
    {
        return $this->view->translate(
            "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, le DOI n'a pas été modifié. Merci de recharger la page puis de recommencer."
        );
    }

    public function addcoauthorAction()
    {
        // Every answer is a redirection or an HTTP status: this action has no page
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        if (!Episciences_Auth::isAdministrator() && !Episciences_Auth::isSecretary() && !Episciences_Auth::isEditor() && !Episciences_Auth::isGuestEditor()) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        $docId = PositiveId::from($request->getPost('docId')) ?? 0;

        $paper = $this->findPaperForCoAuthorForm($request, $docId);
        if ($paper === null) {
            return;
        }

        $selectedUserId = PositiveId::from($request->getPost('selectedUserId')) ?? 0;
        $user = new Episciences_User();
        $isLocalUser = $selectedUserId > 0 && $user->hasLocalData($selectedUserId) && $user->hasRoles($selectedUserId);
        // An existing account only
        $refusal = $isLocalUser || ($selectedUserId > 0 && self::findCasAccount($selectedUserId, $user))
            ? $this->findCoAuthorRefusal($paper, $selectedUserId)
            : ['reason' => 'co_author_account_unknown', 'message' => "Ce compte n'existe pas."];
        if ($refusal !== null) {
            AccessLog::denied(AccessLog::ACCESS_REDIRECTED, $refusal['reason'], ['docid' => $docId, 'target_uid' => $selectedUserId]);
            $this->_helper->FlashMessenger->setNamespace('error')->addMessage($this->view->translate($refusal['message']));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]));
            return;
        }

        // create an episciences account from a CAS account
        if ($selectedUserId) {

            if ($isLocalUser) {
                $addcoAuthor = $this->addRoleCoAuthor($docId, $selectedUserId);
                if ($addcoAuthor) {
                    $message = Zend_Registry::get('Zend_Translate')->translate("Utilisateur ajouté en tant que co-auteur");
                } else {
                    $message = Zend_Registry::get('Zend_Translate')->translate("L'utilisateur est déjà co-auteur de ce document");
                }
                $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
            } else {
                // CAS data, read above
                $user->setScreenName();
                $user->setIs_valid();
                $user->setRegistrationDate();
                $user->setModificationDate();
                // Inserted into HTML flash messages
                $screenName = $this->view->escape($user->getScreenName());

                if ($user->save()) {
                    $success = Zend_Registry::get('Zend_Translate')->translate("L'utilisateur <strong>%%RECIPIENT_SCREEN_NAME%%</strong> a bien été ajouté en tant que co-auteur du document");
                    $success = str_replace('%%RECIPIENT_SCREEN_NAME%%', $screenName, $success);
                    $addcoAuthor = $this->addRoleCoAuthor($docId, $selectedUserId);
                    if (!$addcoAuthor) {
                        $success .= ' ' . Zend_Registry::get('Zend_Translate')->translate("L'utilisateur est déjà co-auteur de ce document");
                    }
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($success);
                } else {
                    $error = "L'utilisateur <strong>$screenName</strong> n'a pu être ajouté aux coauteur";
                    $error = str_replace('%%RECIPIENT_SCREEN_NAME%%', $screenName, $error);
                    $this->_helper->FlashMessenger->setNamespace('error')->addMessage($error);
                }
            }
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER , 'action' => 'view', 'id' => $docId]));
        }
    }

    /**
     * Reads the CAS account into $user: false for an unknown account
     * @throws Exception
     */
    private static function findCasAccount(int $uid, Episciences_User $user): bool
    {
        /** @var object|null $row null for an unknown account */
        $row = (new Ccsd_User_Models_UserMapper())->find($uid, $user);

        return $row !== null;
    }

    /**
     * Why the account may not be added as a co-author of the paper: its contributor, or already one of its co-authors.
     * Null when it may.
     * @return array{reason: string, message: string}|null
     * @throws Zend_Db_Statement_Exception
     */
    private function findCoAuthorRefusal(Episciences_Paper $paper, int $uid): ?array
    {
        $coAuthors = Episciences_User_AssignmentsManager::findAll([
            'RVID' => RVID,
            'ITEMID' => $paper->getDocid(),
            'UID' => $uid,
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
        ]);
        // The account holds the co-author role; neither conflicts of interest nor declines apply
        $candidate = new AssignmentCandidate(true, $uid === (int)$paper->getUid(), !empty($coAuthors), false, false);

        return match (AssignmentEligibilityPolicy::check($candidate, false)) {
            null => null,
            AssignmentIneligibility::CO_AUTHOR => ['reason' => 'co_author_already_added', 'message' => "L'utilisateur est déjà co-auteur de ce document"],
            AssignmentIneligibility::CONTRIBUTOR,
            AssignmentIneligibility::ROLE_REQUIRED,
            AssignmentIneligibility::CONFLICT_DECLARED,
            AssignmentIneligibility::PAPER_DECLINED => ['reason' => 'co_author_not_eligible', 'message' => 'Cette personne ne peut pas être ajoutée aux co-auteurs de cet article.'],
        };
    }

    /**
     * Same checks as the paper management page the co-author form comes from
     * (viewAction): paper of the current journal, request token, removed or deleted paper,
     * own submission or conflict of interest, paper permissions.
     * Redirects with a flash message when a check fails.
     * @return Episciences_Paper|null null when the request has been rejected
     * @throws Zend_Db_Statement_Exception
     */
    private function findPaperForCoAuthorForm(Zend_Controller_Request_Http $request, int $docId): ?Episciences_Paper
    {
        $paper = $docId ? $this->findPaper($docId) : null;
        $review = $this->findReview();
        $refusal = $paper ? $this->findManagementRefusal($review, $paper) : ManagementRefusal::OTHER_JOURNAL;

        if ($refusal === ManagementRefusal::OTHER_JOURNAL) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->_helper->FlashMessenger->setNamespace('error')->addMessage($this->view->translate("Le document demandé n’existe pas."));
            $this->_helper->redirector->gotoUrl($this->_helper->url('list', self::ADMINISTRATE_PAPER_CONTROLLER));
            return null;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->_helper->FlashMessenger->setNamespace('error')->addMessage($this->view->translate('Erreur: modification non autorisée'));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]));
            return null;
        }

        // each of these redirects with the message of the page the form comes from
        match ($refusal) {
            ManagementRefusal::DELETED_OR_REMOVED => $this->redirectWithFlashMessageIfPaperIsRemovedOrDeleted($paper),
            ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT => $this->redirectWithFlashMessageIfConflictDetected($paper, $review),
            ManagementRefusal::PERMISSIONS => $this->checkPermissions($review, $paper),
            null => null,
        };

        return $refusal === null ? $paper : null;
    }

    protected function findPaper(int $docId): ?Episciences_Paper
    {
        return Episciences_PapersManager::get($docId, false, RVID) ?: null;
    }

    protected function findReview(): Episciences_Review
    {
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        return $review;
    }

    protected function addRoleCoAuthor(int $docId, int $uid): bool
    {
        $existingCoAuthor = Episciences_User_AssignmentsManager::findAll([
            'RVID' => RVID,
            'ITEMID' => $docId,
            'UID' => $uid,
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR
        ]);
        if (empty($existingCoAuthor)) {
            $assignment = new Episciences_User_Assignment();
            $assignment->setRvid(RVID);
            $assignment->setItemid($docId);
            $assignment->setItem('paper');
            $assignment->setUid($uid);
            $assignment->setRoleid(Episciences_Acl::ROLE_CO_AUTHOR);
            $assignment->setStatus(Episciences_User_Assignment::STATUS_ACTIVE);
            return $assignment->save() !== false;
        }
        // Already a co-author
        return true;
    }

    /**
     * @return void
     */
    public function ajaxrequestremovecoauthorAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // A failure of the request token is logged by the helper
        if (
            !$request->isPost() ||
            !$request->isXmlHttpRequest() ||
            !Episciences_Auth::isAdministrator() ||
            !Episciences_Csrf_Helper::validateRequestToken($request)
        ) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $paper = $this->resolvePaper($request->getPost('docId'), PaperAccess::MANAGE, false);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        $assignment = $this->findCoAuthorAssignment((int)$paper->getDocid(), $request->getPost('uid'));
        if ($assignment === null) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (!Episciences_User_AssignmentsManager::removeAssignment((int)$assignment->getId())) {
            echo json_encode(0, JSON_THROW_ON_ERROR);
            return;
        }

        $message = Zend_Registry::get('Zend_Translate')->translate("Co-auteur retiré");
        $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
        echo json_encode(1, JSON_THROW_ON_ERROR);
    }

    /**
     * Co-author assignment of a paper of the current journal, for a uid read from the request;
     * null when there is none (logged as unknown)
     * @param mixed $rawUid uid read from the request
     */
    private function findCoAuthorAssignment(int $docId, mixed $rawUid): ?Episciences_User_Assignment
    {
        $uid = PositiveId::from($rawUid);
        $assignment = $uid === null ? false : Episciences_User_AssignmentsManager::find([
            'RVID' => RVID,
            'ITEM' => Episciences_User_Assignment::ITEM_PAPER,
            'ITEMID' => $docId,
            'UID' => $uid,
            'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR,
        ]);

        if (
            $assignment instanceof Episciences_User_Assignment &&
            (int)$assignment->getRvid() === RVID &&
            $assignment->getItem() === Episciences_User_Assignment::ITEM_PAPER &&
            (int)$assignment->getItemid() === $docId &&
            $assignment->getRoleid() === Episciences_Acl::ROLE_CO_AUTHOR
        ) {
            return $assignment;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'co_author_not_of_paper', ['docid' => $docId, 'uid' => $uid]);
        return null;
    }

    /**
     * Change the contributor (owner) of a paper.
     * Only accessible to administrators and chief editors.
     *
     * POST params:
     *   - docId: int - Document ID
     *   - newUid: int - UID of the new contributor
     *   - add_as_coauthor: bool - Whether to add old contributor as co-author (default: true)
     *
     * @return void
     */
    public function changecontributorAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        // 1. Check permissions
        if (!Episciences_Auth::isAdministrator() && !Episciences_Auth::isChiefEditor()) {
            $this->getResponse()->setHttpResponseCode(403);
            echo json_encode(['success' => false, 'error' => $this->view->translate('Permission denied')]);
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !$request->isXmlHttpRequest()
            || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            echo json_encode(['success' => false, 'error' => $this->view->translate('Invalid request')]);
            return;
        }

        // 2. Load the paper of the current journal the user may manage
        $paper = $this->resolvePaper($request->getPost('docId'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->getResponse()->setHttpResponseCode($paper->httpStatus());
            echo json_encode(['success' => false, 'error' => $this->view->translate($this->paperRefusalMessage($paper, PaperAccess::MANAGE))]);
            return;
        }
        $docId = (int)$paper->getDocid();

        // 3. Get POST parameters
        $newUid = PositiveId::from($request->getPost('new_contributor_uid'));
        if ($newUid === null) {
            $this->getResponse()->setHttpResponseCode(400);
            echo json_encode(['success' => false, 'error' => $this->view->translate('New contributor not found')]);
            return;
        }
        $addAsCoAuthor = filter_var(
            $request->getPost('add_as_coauthor', true),
            FILTER_VALIDATE_BOOLEAN
        );

        // 4. Get old contributor
        $oldUid = $paper->getUid();
        if ($oldUid === $newUid) {
            echo json_encode(['success' => false, 'error' => $this->view->translate('New contributor is the same as current')]);
            return;
        }

        // 5. Load old contributor details
        $oldContributor = new Episciences_User();
        $oldContributor->findWithCAS($oldUid);

        // 6. Load and validate new contributor
        $newContributor = new Episciences_User();
        if (!$newContributor->findWithCAS($newUid)) {
            echo json_encode(['success' => false, 'error' => $this->view->translate('New contributor not found')]);
            return;
        }

        // 6b. Prevent conflict of interest: new contributor must not be assigned to this paper
        $reviewerStatuses = [
            Episciences_User_Assignment::STATUS_ACTIVE,
            Episciences_User_Assignment::STATUS_PENDING
        ];
        if ($paper->isEditor($newUid)
            || array_key_exists($newUid, $paper->getReviewers($reviewerStatuses))
            || array_key_exists($newUid, $paper->getCopyEditors())) {
            echo json_encode([
                'success' => false,
                'error' =>  $this->view->translate('The new contributor is assigned to this paper (editor/reviewer/copy editor)')
            ]);
            return;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->beginTransaction();
        try {
            // Step 7: Update contributor first - if this fails, nothing else changes
            if (!Episciences_PapersManager::updateContributor($paper->getPaperid(), $newUid)) {
                throw new RuntimeException('Failed to update contributor');
            }

            // Step 7b: Grant author role in this journal (as done at submission time)
            $newContributor->addRole(Episciences_Acl::ROLE_AUTHOR);

            // Step 8: Add old contributor as co-author (if requested)
            if ($addAsCoAuthor) {
                if (!$this->addRoleCoAuthor($docId, $oldUid)) {
                    throw new RuntimeException('Failed to add former contributor as co-author');
                }
            }

            // Step 9: Remove all existing co-author assignments of new contributor (avoid duplicate role)
            $newCoAuthorRows = Episciences_User_AssignmentsManager::findAll([
                'RVID' => RVID,
                'ITEMID' => $docId,
                'UID' => $newUid,
                'ROLEID' => Episciences_Acl::ROLE_CO_AUTHOR
            ]);
            foreach ($newCoAuthorRows as $row) {
                Episciences_User_AssignmentsManager::removeAssignment($row->getId());
            }

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            echo json_encode(['success' => false, 'error' => $this->view->translate('Failed to update contributor')]);
            return;
        }


        // 10. Log the action
        $paper->log(
            Episciences_Paper_Logger::CODE_CONTRIBUTOR_CHANGED,
            Episciences_Auth::getUid(),
            [
                'oldContributor' => [
                    'uid' => $oldUid,
                    'fullname' => $oldContributor->getFullName()
                ],
                'newContributor' => [
                    'uid' => $newUid,
                    'fullname' => $newContributor->getFullName()
                ],
                'addedAsCoAuthor' => $addAsCoAuthor,
            ]
        );

        // 11. Send email

        $commonTags = [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle(),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata(),
            Episciences_Mail_Tags::TAG_PAPER_URL => $this->buildPublicPaperUrl($paper->getDocid()),
        ];
        // 11a. Email to former contributor (TAG_CONTRIBUTOR_FULL_NAME = new contributor)
        $formerContributorTags = $commonTags;
        $formerContributorTags[Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME] = $newContributor->getFullName();

        // Get recipient's preferred language
        $oldContributorLang = $oldContributor->getLangueid() ?: Episciences_Review::DEFAULT_LANG;
        $translator = Zend_Registry::get('Zend_Translate');

        // Co-author status message (conditional) - in recipient's language
        $coauthorStatusMessage = $addAsCoAuthor
            ? $translator->translate("Vous avez été ajouté comme co-auteur et continuerez à recevoir les notifications relatives à cet article.", $oldContributorLang)
            : $translator->translate("Vous ne recevrez plus les notifications relatives à cet article.", $oldContributorLang);
        $formerContributorTags[Episciences_Mail_Tags::TAG_COAUTHOR_STATUS_MESSAGE] = $coauthorStatusMessage;

        // Paper URL line (only if added as co-author)
        $paperUrlLine = $addAsCoAuthor
            ? Zend_Registry::get('Zend_Translate')->translate("Vous pouvez consulter l'article ici :", $oldContributorLang) . ' ' . $this->buildPublicPaperUrl($paper->getDocid())
            : '';
        $formerContributorTags[Episciences_Mail_Tags::TAG_PAPER_URL_LINE] = $paperUrlLine;

        try {
            Episciences_Mail_Send::sendMailFromReview(
                $oldContributor,
                Episciences_Mail_TemplatesManager::TYPE_PAPER_FORMER_CONTRIBUTOR_NOTIFICATION,
                $formerContributorTags,
                $paper,
                Episciences_Auth::getUid()
            );
        } catch (Exception $e) {
            error_log('Failed to send former contributor notification email: ' . $e->getMessage());
        }

        // 11b. Email to new contributor (TAG_CONTRIBUTOR_FULL_NAME = old contributor)
        $newContributorTags = $commonTags;
        $newContributorTags[Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME] = $oldContributor->getFullName();

        try {
            Episciences_Mail_Send::sendMailFromReview(
                $newContributor,
                Episciences_Mail_TemplatesManager::TYPE_PAPER_NEW_CONTRIBUTOR_NOTIFICATION,
                $newContributorTags,
                $paper,
                Episciences_Auth::getUid()
            );
        } catch (Exception $e) {
            error_log('Failed to send contributor change email: ' . $e->getMessage());
        }


        // 12. Success response
        $this->_helper->FlashMessenger->setNamespace('success')
            ->addMessage(Zend_Registry::get('Zend_Translate')->translate('Contributor changed successfully'));

        echo json_encode([
            'success' => true,
            'newContributor' => [
                'uid' => $newUid,
                'fullname' => $newContributor->getFullName()
            ]
        ]);
    }

    /**
     *  get revision deadline edit form (ajax)
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function revisiondeadlineformAction(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->resolvePaper($request->getPost('docid'), PaperAccess::MANAGE);
        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return false;
        }

        if (!$paper->isRevisionRequested()) {
            return false;
        }

        $paper->setRevisionDeadline();

        $this->view->paper = $paper;

        $this->_helper->layout->disableLayout();
        $this->renderScript(self::ADMINISTRATE_PAPER_CONTROLLER . '/edit-revision-deadline-form.phtml');
        return true;

    }


    /**
     * /**
     * @return void
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Json_Exception
     */
    public function updaterevisiondeadlineAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->acceptsPaperDateRequest($request)) {
            return;
        }

        $paper = $this->resolvePaperOfDateRequest(($request->getPost('docid')) ?: $request->getParam('docid'));
        if ($paper === null) {
            return;
        }
        $docId = (int)$paper->getDocid();

        if (!Episciences_Auth::isSecretary() && !$paper->isEditor(Episciences_Auth::getUid())) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'paper_permissions', ['docid' => $docId]);
            $this->refusePaperDateRequest("Vous n'avez pas les droits suffisants pour modifier cet article", 403);
            return;
        }

        if (!$paper->isRevisionRequested()) {
            // Answered by the author, or cancelled, since the page was loaded
            $this->refusePaperDateRequest("Cet article n'est plus en attente de modifications : merci de recharger la page.", 409);
            return;
        }

        $commentData = $this->findRevisionRequestOfPaper($request->getPost('pcid'), $docId);
        if ($commentData === null) {
            $this->refusePaperDateRequest($this->paperRefusalMessage(ManagementRefusal::OTHER_JOURNAL, PaperAccess::MANAGE), 404);
            return;
        }

        $next = $request->getPost('revision-deadline-value-' . $docId);

        // The date is a text field
        if (!is_string($next)) {
            $this->refusePaperDateRequest('Invalid request', 400);
            return;
        }

        $current = date($paper->_revisionDeadline ?: 'Y-m-d');

        $maxDate = Episciences_Tools::addDateInterval($current, Episciences_Review::DEFAULT_REVISION_DEADLINE_MAX);

        if (
            $next < $current ||
            $next > $maxDate ||
            DateTime::createFromFormat('Y-m-d', $next) === false // not a date
        ) {
            return;
        }

        $localDate = Episciences_View_Helper_Date::Date($next, Episciences_Tools::getLocale());

        if ($next !== $current) {

            $oDemand = new Episciences_Comment($commentData);
            $oDemand->setDeadline($next);
            $oDemand->setOption('deadline', $oDemand->getDeadline());

            $oDemand->save();

            $paper->_revisionDeadline = $next;


            $details = [
                'user' => [
                    'uid' => Episciences_Auth::getUid(), 'fullname' => Episciences_Auth::getFullName()
                ],
                'oldDate' => $current,
                'newDate' => $next
            ];

            $paper->log(Episciences_Paper_Logger::CODE_REVISION_DEADLINE_UPDATED, Episciences_Auth::getUid(), $details);

        }

        echo $localDate;
    }

    /**
     * Revision request of the paper designated by a comment id read from the request, null when it is not one
     * (logged as unknown)
     * @param mixed $rawPcId comment id read from the request
     * @return array<string, mixed>|null
     */
    private function findRevisionRequestOfPaper(mixed $rawPcId, int $docId): ?array
    {
        $pcId = PositiveId::from($rawPcId);
        $comment = $pcId === null ? false : Episciences_CommentsManager::getComment($pcId);

        if (
            is_array($comment) &&
            (int)($comment['DOCID'] ?? 0) === $docId &&
            (int)($comment['TYPE'] ?? -1) === Episciences_CommentsManager::TYPE_REVISION_REQUEST
        ) {
            return $comment;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'revision_request_not_of_paper', ['docid' => $docId, 'pcid' => $pcId]);
        return null;
    }

    /**
     * Method, Ajax and request token checks of the forms changing a date of a paper (publication date,
     * revision deadline); a refused request is answered here.
     */
    private function acceptsPaperDateRequest(Zend_Controller_Request_Http $request): bool
    {
        if (!$request->isPost() || !$request->isXmlHttpRequest()) {
            $this->refusePaperDateRequest('Invalid request', 405);
            return false;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->refusePaperDateRequest(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE, 403);
            return false;
        }

        return true;
    }

    /**
     * Returns the paper of the current journal whose date is changed, or answers why it may not be changed
     * @param mixed $rawDocId docid read from the request
     * @throws Zend_Db_Statement_Exception
     */
    private function resolvePaperOfDateRequest(mixed $rawDocId): ?Episciences_Paper
    {
        $paper = $this->resolvePaper($rawDocId, PaperAccess::MANAGE);
        if ($paper instanceof Episciences_Paper) {
            return $paper;
        }

        $this->refusePaperDateRequest($this->paperRefusalMessage($paper, PaperAccess::MANAGE), $paper->httpStatus());
        return null;
    }

    /**
     * Answers a refused date change with {message}: a successful one answers the new date as text
     * @param string $message untranslated message
     */
    private function refusePaperDateRequest(string $message, int $httpCode): void
    {
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode(['message' => $this->view->translate($message)]);
    }

    /**
     * @param string $deadline
     * @param string $minRatingDeadlineParameter
     * @return string
     * @throws Exception
     */

    private function getMinEffectiveDeadlineExtension(string $deadline, string $minRatingDeadlineParameter ): string
    {
        return Episciences_Tools::subDateInterval($deadline,$minRatingDeadlineParameter);

    }

    /**
     * Form sending emails rejected for its request token (logged by the helper): nothing was saved nor sent
     */
    private function rejectInvalidFormRequestToken(string $redirectUrl): void
    {
        $this->addErrorFlashMessage(self::STATUS_FORM_EXPIRED_TOKEN_MESSAGE);
        $this->_helper->redirector->gotoUrl($redirectUrl);
    }

    /**
     * Turnitin similarity check panel of the page (spec §6.3), null when it is not shown: user not allowed
     * (SimilarityAccess), platform without Turnitin, or journal that has not switched the check on and never checked
     * this version. A failure here never prevents the page from being shown.
     */
    private function similarityPanel(Episciences_Paper $paper): ?SimilarityPanel
    {
        try {
            return $this->paperSimilarity()?->forPaperPage($paper);
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->warning('Turnitin similarity check panel not available: ' . $e->getMessage());
            return null;
        }
    }

    /** Turnitin services of the paper pages, null on a platform without Turnitin configuration. */
    private function paperSimilarity(): ?PaperSimilarity
    {
        try {
            return new PaperSimilarity($this->similarityServices());
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The Turnitin services of the platform; replaced in tests.
     *
     * @throws InvalidArgumentException no Turnitin configuration on this platform
     */
    protected function similarityServices(): TcaServices
    {
        return TcaServices::fromConstants();
    }

    /**
     * Whether the paper list shows the Turnitin similarity column (spec §6.5) to the logged user. A failure hides it,
     * never the list.
     */
    private function similarityColumnShown(): bool
    {
        if ($this->similarityColumn === null) {
            try {
                $this->similarityColumn = (bool)$this->paperSimilarity()?->listColumnShown(RVID);
            } catch (Throwable $e) {
                AppRegistry::getMonoLogger()?->warning('Turnitin similarity column not available: ' . $e->getMessage());
                $this->similarityColumn = false;
            }
        }

        return $this->similarityColumn;
    }

    /** View variables of the paper list page: the similarity column, and whether it may be sorted. */
    private function showSimilarityColumn(): void
    {
        $this->view->similarityColumn = $this->similarityColumnShown();
        $this->view->similaritySortable = SimilarityAccess::mayUseEveryPaper();
    }

    /**
     * Similarity badges of a page of the paper list, keyed by DOCID; null when the column is not shown. A failure
     * leaves the cells empty, so that the rows keep the columns of the header.
     *
     * The score of the user's own submission, or of a paper with a conflict of interest, is hidden, as the page
     * refuses them (Episciences_Paper_AccessControlControllerTrait::findEditorialRefusal()).
     *
     * @param array<Episciences_Paper> $papers
     * @return array<int, SimilarityPanel|null>|null
     */
    private function similarityBadges(array $papers, Episciences_Review $review): ?array
    {
        if (!$this->similarityColumnShown()) {
            return null;
        }

        $hidden = static fn(Episciences_Paper $paper): bool => $paper->isOwner() || self::isConflictDetected($paper, $review);

        try {
            return $this->paperSimilarity()?->listBadges(array_values($papers), $hidden) ?? [];
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->warning('Turnitin similarity badges not available: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param list<string> $order
     * @return list<string>
     */
    private function allowedListOrder(array $order): array
    {
        return PaperSimilarity::allowedListOrder($order, $this->similarityColumnShown());
    }
}
