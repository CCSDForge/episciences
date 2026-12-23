<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministrategraphabstractController;
use AdministratelinkeddataController;
use AdministratemailController;
use AdministratemailinglistController;
use AdministratepaperController;
use Ccsd_View_Helper_Message;
use CoiController;
use CommentsController;
use Episciences_Acl;
use Episciences_Auth;
use Episciences_CommentsManager;
use Episciences_Csrf_Helper;
use Episciences_Paper;
use Episciences_Paper_Conflict;
use Episciences_Review;
use Episciences_User_AssignmentsManager;
use FileController;
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use SectionController;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;
use VolumeController;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Router_Rewrite;
use Zend_Locale;
use Zend_Registry;

require_once APPLICATION_PATH . '/modules/journal/controllers/AdministrategraphabstractController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratelinkeddataController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratemailController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratemailinglistController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratepaperController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/CoiController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/CommentsController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/FileController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/SectionController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/VolumeController.php';

/**
 * Cross-journal identifier isolation suite for journal module actions and full action coverage map.
 */
final class JournalForeignIdIsolationTest extends ControllerTestCase
{
    private const int FOREIGN_RVID = RVID + 1;
    private const int UNKNOWN_DOCID = 999991;
    private const int FOREIGN_DOCID = 888881;
    private const int UNKNOWN_AID = 999992;
    private const int FOREIGN_AID = 888882;
    private const int UNKNOWN_PCID = 999993;
    private const int FOREIGN_PCID = 888883;
    private const int UNKNOWN_CID = 999994;
    private const int FOREIGN_CID = 888884;
    private const int UNKNOWN_LD_ID = 999995;
    private const int FOREIGN_LD_ID = 888885;
    private const int UNKNOWN_VID = 999996;
    private const int FOREIGN_VID = 888886;
    private const int UNKNOWN_SID = 999997;
    private const int FOREIGN_SID = 888887;
    private const int UNKNOWN_LIST_ID = 999998;
    private const int FOREIGN_LIST_ID = 888888;
    private const int AUTHOR_UID = 99;
    private const int REVIEWER_UID = 177;

    /**
     * Actions exercised by testForeignJournalIdMatchesUnknownId().
     *
     * @var list<string>
     */
    private const array ACTIVE_MATRIX_ACTIONS = [
        'administrategraphabstract-deletegraphabs',
        'administratelinkeddata-addld',
        'administratelinkeddata-removeld',
        'administratelinkeddata-setnewinfold',
        'administratemail-getrecipients',
        'administratemail-send',
        'administratemailinglist-edit',
        'administratepaper-accept',
        'administratepaper-acceptreviewerinvitation',
        'administratepaper-addcoauthor',
        'administratepaper-ajaxrequestremovecoauthor',
        'administratepaper-askothereditors',
        'administratepaper-changecontributor',
        'administratepaper-publish',
        'administratepaper-refuse',
        'administratepaper-revision',
        'administratepaper-saveacceptreviewerinvitation',
        'administratepaper-savemastervolume',
        'administratepaper-savenewdeadline',
        'administratepaper-saveothervolumes',
        'administratepaper-savepublicationdate',
        'administratepaper-saverefusedmonitoring',
        'administratepaper-savesection',
        'administratepaper-savespdxlicense',
        'administratepaper-suggeststatus',
        'administratepaper-view',
        'coi-delete',
        'coi-report',
        'comments-addcomment',
        'comments-editcomment',
        'comments-removefilecomment',
        'file-tmp',
        'paper-abandonpublicationprocess',
        'paper-ajaxgetlastpaperid',
        'paper-continuepublicationprocess',
        'paper-deleteattachmentreport',
        'paper-getmasterfileform',
        'paper-pdf',
        'paper-postorcidauthor',
        'paper-remove',
        'paper-updaterecorddata',
        'section-edit',
        'volume-edit',
        'volume-export',
    ];

    /**
     * Actions verified in dedicated behavioural suites.
     *
     * @var array<string, class-string>
     */
    private const array DEDICATED_TEST_ACTIONS = [
        'administratereviewreport-attach' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-existing' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-file' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-form' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-retrydoi' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-retryhaldoi' => AdministratereviewreportControllerTest::class,
        'administratereviewreport-save' => AdministratereviewreportControllerTest::class,
        'activity-view' => ActivityControllerViewTest::class,
        'administrategraphabstract-addgraphabs' => AdministrategraphabstractControllerAccessTest::class,
        'administratemail-deletereminder' => AdministratemailRecordsOfJournalTest::class,
        'administratemail-deletetemplate' => AdministratemailControllerTemplateScopeTest::class,
        'administratemail-editreminder' => AdministratemailRecordsOfJournalTest::class,
        'administratemail-edittemplate' => AdministratemailRecordsOfJournalTest::class,
        'administratemail-savereminder' => AdministratemailRecordsOfJournalTest::class,
        'administratemail-savetemplate' => AdministratemailSaveTemplateTest::class,
        'administratemail-view' => AdministratemailRecordsOfJournalTest::class,
        'administratemailinglist-delete' => MailingListMembersTest::class,
        'administratemailinglist-manage' => MailingListMembersTest::class,
        'administratepaper-acceptedaskauhorfinalversion' => AdministratepaperEditorialDecisionsTest::class,
        'administratepaper-acceptedaskauthorvalidation' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-ajaxrequestnewdoi' => AdministratepaperWritesTest::class,
        'administratepaper-ajaxrequestremovedoi' => AdministratepaperWritesTest::class,
        'administratepaper-assigned' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-copyeditingacceptfinalversion' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-copyeditorsform' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-displayccsdusers' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-displaycopyeditors' => AdministratepaperEndpointsTest::class,
        'administratepaper-displayeditors' => AdministratepaperEndpointsTest::class,
        'administratepaper-displayinvitations' => AdministratepaperEndpointsTest::class,
        'administratepaper-displaylogs' => AdministratepaperEndpointsTest::class,
        'administratepaper-displaysection' => AdministratepaperEndpointsTest::class,
        'administratepaper-doiform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-editorsform' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-getlicenselistform' => AdministratepaperLicenseTest::class,
        'administratepaper-invitereviewer' => AdministratepaperEndpointsTest::class,
        'administratepaper-latestversioneditingform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-list' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-log' => AdministratepaperEndpointsTest::class,
        'administratepaper-othervolumesform' => AdministratepaperEndpointsTest::class,
        'administratepaper-publicationdateform' => AdministratepaperPublicationDateTest::class,
        'administratepaper-reassign' => PaperReviewActionsRequestGuardTest::class,
        'administratepaper-refreshallmastervolumes' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-refreshmastervolume' => AdministratepaperEndpointsTest::class,
        'administratepaper-refreshothervolumes' => AdministratepaperEndpointsTest::class,
        'administratepaper-refreshrating' => AdministratepaperEndpointsTest::class,
        'administratepaper-refusedmonitoringform' => AdministratepaperEndpointsTest::class,
        'administratepaper-removereviewer' => AdministratepaperEndpointsTest::class,
        'administratepaper-reviewformattingdeposed' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-revisiondeadlineform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-savecopyeditors' => AdministratepaperAssignmentTargetsTest::class,
        'administratepaper-savedoi' => AdministratepaperWritesTest::class,
        'administratepaper-saveeditors' => AdministratepaperAssignmentTargetsTest::class,
        'administratepaper-savenewpostedversion' => AdministratepaperEndpointsTest::class,
        'administratepaper-savereassignment' => PaperReviewActionsRequestGuardTest::class,
        'administratepaper-savereviewerinvitation' => AdministratepaperReviewerInvitationTest::class,
        'administratepaper-savereviewerremoval' => AdministratepaperWritesTest::class,
        'administratepaper-sectionform' => AdministratepaperEndpointsTest::class,
        'administratepaper-updatedeadline' => AdministratepaperEndpointsTest::class,
        'administratepaper-updaterevisiondeadline' => JournalXhrRequestGuardTest::class,
        'administratepaper-volumeform' => AdministratepaperEndpointsTest::class,
        'administratepaper-waitingforauthorformatting' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-waitingforauthorsources' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'export-bibtex' => ExportControllerAccessTest::class,
        'export-crossref' => ExportControllerAccessTest::class,
        'export-datacite' => ExportControllerAccessTest::class,
        'export-dc' => ExportControllerAccessTest::class,
        'export-doaj' => ExportControllerAccessTest::class,
        'export-json' => ExportControllerAccessTest::class,
        'export-jsonv2' => ExportControllerAccessTest::class,
        'export-tei' => ExportControllerAccessTest::class,
        'export-zbjats' => ExportControllerAccessTest::class,
        'file-delete' => FileControllerDocumentFileAccessTest::class,
        'file-docfiles' => FileControllerDocfilesJournalTest::class,
        'file-oafiles' => FileControllerJournalFilesTest::class,
        'file-report' => FileControllerJournalFilesTest::class,
        'file-upload' => FileControllerDocumentFileAccessTest::class,
        'grid-add' => GridVolumeOfJournalTest::class,
        'grid-addcriterion' => GridVolumeOfJournalTest::class,
        'grid-addseparator' => GridVolumeOfJournalTest::class,
        'grid-copy' => GridVolumeOfJournalTest::class,
        'grid-delete' => GridVolumeOfJournalTest::class,
        'grid-deletecriterion' => GridVolumeOfJournalTest::class,
        'grid-editcriterion' => GridVolumeOfJournalTest::class,
        'grid-editseparator' => GridVolumeOfJournalTest::class,
        'grid-sortcriterion' => GridVolumeOfJournalTest::class,
        'grid-view' => GridVolumeOfJournalTest::class,
        'page-render' => \unit\modules\common\controllers\PageDefaultControllerPageCodeTest::class,
        'paper-addaffiliationsauthor' => PaperControllerEditAndViewAccessTest::class,
        'paper-answerrequest' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-contactrequest' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-csl' => PaperControllerCslAccessTest::class,
        'paper-getaffiliationsbyauthor' => PaperControllerEditAndViewAccessTest::class,
        'paper-newversion' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-rating' => PaperControllerRatingAccessTest::class,
        'paper-saveanswer' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-savemasterfile' => PaperControllerEditAndViewAccessTest::class,
        'paper-savenewversion' => PaperControllerEditAndViewAccessTest::class,
        'paper-savetmpversion' => PaperControllerTemporaryVersionAccessTest::class,
        'paper-tmpversion' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-view' => PaperControllerEditAndViewAccessTest::class,
        'reviewreport-view' => ReviewreportControllerTest::class,
        'reviewer-invitation' => ReviewerControllerInvitationAccessTest::class,
        'reviewer-invitationfile' => ReviewerControllerInvitationFileTest::class,
        'section-delete' => JournalScopeGuardTest::class,
        'section-displayeditors' => JournalScopeGuardTest::class,
        'section-editorsform' => JournalScopeGuardTest::class,
        'section-saveeditors' => JournalScopeGuardTest::class,
        'section-sort' => JournalScopeGuardTest::class,
        'section-view' => JournalScopeGuardTest::class,
        'submit-accesscode' => SubmitControllerAjaxInputTest::class,
        'submit-getdoc' => SubmitControllerAjaxInputTest::class,
        'user-activate' => \unit\modules\common\controllers\UserDefaultControllerAccountTokenTest::class,
        'user-ajaxdeletephoto' => \unit\modules\common\controllers\UserDefaultControllerSwitchUserTest::class,
        'user-ajaxfindcasuser' => \unit\modules\common\controllers\UserDefaultControllerLookupAccessTest::class,
        'user-changeaccountemail' => UserAccountEmailTargetTest::class,
        'user-cancelemailchange' => \unit\modules\common\controllers\UserDefaultControllerEmailChangeTest::class,
        'user-card' => \unit\modules\common\controllers\UserDefaultControllerProfileAccessTest::class,
        'user-confirmemailchange' => \unit\modules\common\controllers\UserDefaultControllerEmailChangeTest::class,
        'user-delete' => \unit\modules\common\controllers\UserRolesAndDeletionTest::class,
        'user-displaytags' => \unit\modules\common\controllers\UserRolesAndDeletionTest::class,
        'user-edit' => \unit\modules\common\controllers\UserDefaultControllerSwitchUserTest::class,
        'user-photo' => \unit\modules\common\controllers\UserDefaultControllerProfileAccessTest::class,
        'user-resetpassword' => \unit\modules\common\controllers\UserDefaultControllerAccountTokenTest::class,
        'user-rolesform' => \unit\modules\common\controllers\UserRolesAndDeletionTest::class,
        'user-saveroles' => \unit\modules\common\controllers\UserRolesAndDeletionTest::class,
        'user-su' => \unit\modules\common\controllers\UserDefaultControllerSwitchUserTest::class,
        'user-view' => \unit\modules\common\controllers\UserDefaultControllerProfileAccessTest::class,
        'volume-delete' => JournalScopeGuardTest::class,
        'volume-displayeditors' => JournalScopeGuardTest::class,
        'volume-editorsform' => JournalScopeGuardTest::class,
        'volume-saveeditors' => JournalScopeGuardTest::class,
        'volume-sort' => JournalScopeGuardTest::class,
        'volume-view' => JournalScopeGuardTest::class,
        'website-ajaxformpage' => \unit\modules\common\controllers\WebsiteDefaultControllerAjaxFormPageTest::class,
        'website-ajaxheader' => \unit\modules\common\controllers\WebsiteDefaultControllerHeaderAccessTest::class,
        'website-ajaxorder' => \unit\modules\common\controllers\WebsiteDefaultControllerMenuAccessTest::class,
        'website-ajaxrmpage' => \unit\modules\common\controllers\WebsiteDefaultControllerMenuAccessTest::class,
        'website-header' => \unit\modules\common\controllers\WebsiteDefaultControllerHeaderSaveTest::class,
        'website-menu' => \unit\modules\common\controllers\WebsiteDefaultControllerMenuPermalinkTest::class,
        'website-news' => \unit\modules\common\controllers\WebsiteDefaultControllerNewsTest::class,
        'website-public' => \unit\modules\common\controllers\WebsiteDefaultControllerMenuAccessTest::class,
        'website-style' => \unit\modules\common\controllers\WebsiteDefaultControllerStyleTest::class,
    ];

    /**
     * Actions accepting no entity identifier.
     *
     * @var list<string>
     */
    private const array NO_ENTITY_ID_ACTIONS = [
        'accessibility-index',
        'administrate-index',
        'administrate-review',
        'administratelinkeddata-ajaxgetldform',
        'administratemail-history',
        'administratemail-index',
        'administratemail-refreshreminders',
        'administratemail-reminders',
        'administratemail-tagslist',
        'administratemail-templates',
        'administratemailinglist-index',
        'administratemailinglist-preview',
        'administratepaper-index',
        'browse-accepted-docs',
        'browse-author',
        'browse-currentissues',
        'browse-date',
        'browse-latest',
        'browse-regularissues',
        'browse-section',
        'browse-specialissues',
        'browse-volumes',
        'doi-index',
        'doi-settings',
        'error-deny',
        'error-error',
        'error-index',
        'error-readonly',
        'feed-atom',
        'feed-index',
        'feed-rss',
        'file-index',
        'folder-render',
        'grid-index',
        'grid-list',
        'index-index',
        'index-notfound',
        'news-index',
        'paper-ratings',
        'paper-submitted',
        'partial-modal',
        'review-assignationmode',
        'review-editorsassignation',
        'review-index',
        'review-licenses',
        'review-settings',
        'review-staff',
        'rights-index',
        'robots-index',
        'rss-atom',
        'rss-index',
        'rss-news',
        'rss-papers',
        'search-index',
        'section-add',
        'section-index',
        'section-list',
        'sitemap-index',
        'stats-index',
        'stats-papers',
        'submissionchecklist-index',
        'submissionchecklist-save',
        'submit-ajaxhashook',
        'submit-ajaxisdataverse',
        'submit-index',
        'user-ajaxfindusersbymail',
        'user-altcha-challenge',
        'user-changepassword',
        'user-create',
        'user-dashboard',
        'user-findcasusers',
        'user-findusersbyfirstnameandname',
        'user-index',
        'user-list',
        'user-login',
        'user-logout',
        'user-logoutfromcas',
        'user-lostlogin',
        'user-lostpassword',
        'user-permissions',
        'user-resetapipassword',
        'user-unsu',
        'volume-add',
        'volume-addfile',
        'volume-all',
        'volume-index',
        'volume-list',
        'website-common',
        'website-index',
        'website-reset',
    ];

    /**
     * Other identifier-accepting actions of the journal module.
     *
     * @var list<string>
     */
    private const array PENDING_ACTIONS = [
        'file-attachments',
    ];

    private mixed $previousLocale = null;

    protected function setUp(): void
    {
        $registry = Zend_Registry::getInstance();
        $this->previousLocale = $registry->isRegistered('Zend_Locale') ? $registry->get('Zend_Locale') : null;
        $registry->set('Zend_Locale', new Zend_Locale('en_US'));

        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        Episciences_User_AssignmentsManager::getCachePool()->clear();

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        if ($viewRenderer->view !== null) {
            $viewRenderer->view->clearVars();
        }

        $this->clearFlashMessages();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_CHIEF_EDITOR], 5001);
        $this->seedJournalAndForeignEntities();
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();
        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();

        $registry = Zend_Registry::getInstance();
        if ($this->previousLocale !== null) {
            $registry->set('Zend_Locale', $this->previousLocale);
        } else {
            unset($registry['Zend_Locale']);
        }
    }

    private function clearFlashMessages(): void
    {
        foreach ([
            Ccsd_View_Helper_Message::MSG_ERROR,
            Ccsd_View_Helper_Message::MSG_SUCCESS,
            Ccsd_View_Helper_Message::MSG_WARNING,
            'warning',
            'danger',
            'error',
            'success',
        ] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    private function seedJournalAndForeignEntities(): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '1',
            Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS => '1',
            Episciences_Review::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS => '1',
            Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS => '1',
            Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS => '1',
            Episciences_Review::SETTING_EDITORS_CAN_REJECT_PAPERS => '1',
            Episciences_Review::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS => '1',
        ]);

        $this->db->respondTo('/FROM `PAPERS`/i', static function (string $sql): array {
            if (!str_contains($sql, (string)self::FOREIGN_DOCID)) {
                return [];
            }
            if (str_contains($sql, 'RVID = ' . RVID) || str_contains($sql, 'RVID = \'' . RVID . '\'')) {
                return [];
            }

            return [[
                'DOCID' => self::FOREIGN_DOCID,
                'PAPERID' => self::FOREIGN_DOCID,
                'RVID' => self::FOREIGN_RVID,
                'VID' => 0,
                'SID' => 0,
                'UID' => self::AUTHOR_UID,
                'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
                'VERSION' => 1,
                'IDENTIFIER' => '2601.99999',
                'REPOID' => 1,
                'FLAG' => 'submitted',
                'WHEN' => '2026-01-01 00:00:00',
                'SUBMISSION_DATE' => '2026-01-01 00:00:00',
                'MODIFICATION_DATE' => '2026-01-01 00:00:00',
                'PUBLICATION_DATE' => '2026-01-02 00:00:00',
                'RECORD' => null,
                'CONCEPT_IDENTIFIER' => null,
            ]];
        });

        $this->db->respondTo('/FROM `USER_ASSIGNMENT`/i', static function (string $sql): array {
            if (!str_contains($sql, (string)self::FOREIGN_AID)) {
                return [];
            }
            if (str_contains($sql, 'RVID = ' . RVID) || str_contains($sql, 'RVID = \'' . RVID . '\'')) {
                return [];
            }

            return [[
                'ID' => self::FOREIGN_AID,
                'INVITATION_ID' => 0,
                'RVID' => self::FOREIGN_RVID,
                'ITEMID' => self::FOREIGN_DOCID,
                'ITEM' => 'paper',
                'UID' => self::REVIEWER_UID,
                'ROLEID' => Episciences_Acl::ROLE_REVIEWER,
                'STATUS' => 'active',
                'WHEN' => '2026-01-01 00:00:00',
                'DEADLINE' => '2026-03-01 00:00:00',
            ]];
        });

        $this->db->respondTo('/FROM `PAPER_COMMENTS`/i', static function (string $sql): array {
            if (!str_contains($sql, (string)self::FOREIGN_PCID)) {
                return [];
            }

            return [[
                'PCID' => self::FOREIGN_PCID,
                'PARENTID' => null,
                'TYPE' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT,
                'DOCID' => self::FOREIGN_DOCID,
                'UID' => self::AUTHOR_UID,
                'MESSAGE' => 'Cover letter',
                'FILE' => '',
                'WHEN' => '2026-01-01 00:00:00',
                'OPTIONS' => null,
                'DEADLINE' => null,
            ]];
        });

        $this->db->respondTo('/FROM `paper_conflicts`/i', static function (string $sql): array {
            if (str_contains($sql, (string)self::FOREIGN_CID)) {
                return [[
                    'cid' => self::FOREIGN_CID,
                    'paper_id' => self::FOREIGN_DOCID,
                    'by' => self::REVIEWER_UID,
                    'answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'],
                    'date' => '2026-01-01 00:00:00',
                ]];
            }

            return [];
        });

        $this->db->respondTo('/FROM `paper_datasets`/i', static function (string $sql): array {
            if (!str_contains($sql, (string)self::FOREIGN_LD_ID)) {
                return [];
            }

            return [[
                'id' => self::FOREIGN_LD_ID,
                'doc_id' => self::FOREIGN_DOCID,
                'code' => 'software',
                'name' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
                'value' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
                'link' => 'https://example.org',
                'source_id' => 1,
                'relationship' => 'isSupplementedBy',
                'time' => '2026-01-01 00:00:00',
            ]];
        });

        foreach ([T_VOLUMES => self::FOREIGN_VID, T_SECTIONS => self::FOREIGN_SID] as $table => $foreignId) {
            $this->db->respondTo('/FROM `' . $table . '`/i', static function (string $sql) use ($foreignId): array {
                if (!str_contains($sql, (string)$foreignId) || preg_match('/\bRVID = \'?' . RVID . '\'?\b/', $sql) === 1) {
                    return [];
                }

                return [['VID' => $foreignId, 'SID' => $foreignId, 'RVID' => self::FOREIGN_RVID, 'POSITION' => 1]];
            });
        }

        $this->db->respondTo('/FROM `?mailing_lists`? ml/', static fn(string $sql, array $bind): array => $bind === [self::FOREIGN_LIST_ID]
            ? [[
                'id' => self::FOREIGN_LIST_ID, 'rvid' => self::FOREIGN_RVID, 'name' => 'staff@example.org',
                'type' => 'mailing_list_type_open', 'status' => 1, 'users_json' => null, 'roles_json' => null,
            ]]
            : []);

        $this->db->respondTo('/FROM `RATING_REPORT`/i', static function (string $sql): array {
            if (!str_contains($sql, (string)self::FOREIGN_CID)) {
                return [];
            }

            return [[
                'ID' => self::FOREIGN_CID,
                'DOCID' => self::FOREIGN_DOCID,
                'UID' => Episciences_Auth::getUid(),
                'ONBEHALF_UID' => null,
                'STATUS' => 0,
                'CREATION_DATE' => '2026-01-01 00:00:00',
                'UPDATE_DATE' => '2026-01-01 00:00:00',
            ]];
        });
    }

    /**
     * @return list<string>
     */
    private static function discoverJournalActions(): array
    {
        $files = glob(APPLICATION_PATH . '/modules/journal/controllers/*Controller.php');
        self::assertIsArray($files);
        sort($files);

        $actions = [];
        foreach ($files as $file) {
            require_once $file;
            $class = basename($file, '.php');
            $controller = strtolower(substr($class, 0, -strlen('Controller')));
            /** @var class-string $class */
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $declaring = $method->getDeclaringClass()->getName();
                if ($declaring !== $class && !str_ends_with($declaring, 'DefaultController')) {
                    continue;
                }
                $name = $method->getName();
                if (!str_ends_with($name, 'Action')) {
                    continue;
                }
                $base = substr($name, 0, -strlen('Action'));
                $dashed = strtolower((string)preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $base));
                $actions[] = $controller . '-' . $dashed;
            }
        }

        sort($actions);

        return array_values(array_unique($actions));
    }

    public function testEveryJournalActionIsClassifiedWithoutDuplicatesOrStaleEntries(): void
    {
        $discovered = self::discoverJournalActions();

        foreach (self::DEDICATED_TEST_ACTIONS as $testClass) {
            self::assertTrue(class_exists($testClass), "Missing dedicated test class $testClass");
        }

        $buckets = [
            'ACTIVE_MATRIX_ACTIONS' => self::ACTIVE_MATRIX_ACTIONS,
            'DEDICATED_TEST_ACTIONS' => array_keys(self::DEDICATED_TEST_ACTIONS),
            'NO_ENTITY_ID_ACTIONS' => self::NO_ENTITY_ID_ACTIONS,
            'PENDING_ACTIONS' => self::PENDING_ACTIONS,
        ];

        $classified = [];
        foreach ($buckets as $bucketName => $entries) {
            foreach ($entries as $action) {
                $existingBucket = $classified[$action] ?? '';
                self::assertArrayNotHasKey(
                    $action,
                    $classified,
                    "Duplicate action '$action' in $bucketName (already in $existingBucket)"
                );
                $classified[$action] = $bucketName;
            }
        }

        $unclassified = array_values(array_diff($discovered, array_keys($classified)));
        $stale = array_values(array_diff(array_keys($classified), $discovered));

        self::assertSame([], $unclassified, 'Unclassified journal actions: ' . implode(', ', $unclassified));
        self::assertSame([], $stale, 'Stale entries in coverage buckets: ' . implode(', ', $stale));
    }

    /**
     * @return iterable<string, array{
     *     class-string<\Zend_Controller_Action>,
     *     string,
     *     string,
     *     bool,
     *     array<string, mixed>,
     *     array<string, mixed>
     * }>
     */
    public static function foreignJournalCasesProvider(): iterable
    {
        $ap = AdministratepaperController::class;
        $pc = PaperController::class;
        $cc = CoiController::class;
        $cm = CommentsController::class;
        $ld = AdministratelinkeddataController::class;
        $ga = AdministrategraphabstractController::class;
        $am = AdministratemailController::class;
        $ml = AdministratemailinglistController::class;
        $fc = FileController::class;
        $vc = VolumeController::class;
        $sc = SectionController::class;

        yield 'administratepaper-accept' => [$ap, 'accept', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'administratepaper-publish' => [$ap, 'publish', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'administratepaper-refuse' => [$ap, 'refuse', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'administratepaper-revision' => [$ap, 'revision', 'POST', true, ['id' => (string)self::UNKNOWN_DOCID, 'type' => 'minor'], ['id' => (string)self::FOREIGN_DOCID, 'type' => 'minor']];
        yield 'administratepaper-savenewdeadline' => [$ap, 'savenewdeadline', 'POST', true, ['aid' => (string)self::UNKNOWN_AID, 'deadline' => '2026-05-01'], ['aid' => (string)self::FOREIGN_AID, 'deadline' => '2026-05-01']];
        yield 'administratepaper-savemastervolume' => [$ap, 'savemastervolume', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID, 'vid' => '0'], ['docid' => (string)self::FOREIGN_DOCID, 'vid' => '0']];
        yield 'administratepaper-saveothervolumes' => [$ap, 'saveothervolumes', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID, 'vids' => []], ['docid' => (string)self::FOREIGN_DOCID, 'vids' => []]];
        yield 'administratepaper-savesection' => [$ap, 'savesection', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID, 'sid' => '0'], ['docid' => (string)self::FOREIGN_DOCID, 'sid' => '0']];
        yield 'administratepaper-savespdxlicense' => [$ap, 'savespdxlicense', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID, 'license' => 'CC-BY-4.0'], ['docid' => (string)self::FOREIGN_DOCID, 'license' => 'CC-BY-4.0']];
        yield 'administratepaper-savepublicationdate' => [$ap, 'savepublicationdate', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID, 'publication_date' => '2026-01-01'], ['docid' => (string)self::FOREIGN_DOCID, 'publication_date' => '2026-01-01']];
        yield 'administratepaper-changecontributor' => [$ap, 'changecontributor', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'uid' => '50'], ['docId' => (string)self::FOREIGN_DOCID, 'uid' => '50']];
        yield 'administratepaper-addcoauthor' => [$ap, 'addcoauthor', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'uid' => '50'], ['docId' => (string)self::FOREIGN_DOCID, 'uid' => '50']];
        yield 'administratepaper-ajaxrequestremovecoauthor' => [$ap, 'ajaxrequestremovecoauthor', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'uid' => '50'], ['docId' => (string)self::FOREIGN_DOCID, 'uid' => '50']];
        yield 'administratepaper-saverefusedmonitoring' => [$ap, 'saverefusedmonitoring', 'POST', false, ['_query' => ['id' => (string)self::UNKNOWN_DOCID], 'confirm_refused_monitoring' => '1', 'refused_monitoring_comment' => 'ok'], ['_query' => ['id' => (string)self::FOREIGN_DOCID], 'confirm_refused_monitoring' => '1', 'refused_monitoring_comment' => 'ok']];
        yield 'administratepaper-askothereditors' => [$ap, 'askothereditors', 'POST', true, ['id' => (string)self::UNKNOWN_DOCID, 'message' => 'msg'], ['id' => (string)self::FOREIGN_DOCID, 'message' => 'msg']];
        yield 'administratepaper-acceptreviewerinvitation' => [$ap, 'acceptreviewerinvitation', 'GET', true, ['aid' => (string)self::UNKNOWN_AID], ['aid' => (string)self::FOREIGN_AID]];
        yield 'administratepaper-saveacceptreviewerinvitation' => [$ap, 'saveacceptreviewerinvitation', 'POST', true, ['aid' => (string)self::UNKNOWN_AID, '_form_token_name' => 'accept_invitation_' . self::UNKNOWN_AID], ['aid' => (string)self::FOREIGN_AID, '_form_token_name' => 'accept_invitation_' . self::FOREIGN_AID]];
        yield 'administratepaper-view' => [$ap, 'view', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'administratepaper-suggeststatus' => [$ap, 'suggeststatus', 'POST', false, ['_query' => ['id' => (string)self::UNKNOWN_DOCID]], ['_query' => ['id' => (string)self::FOREIGN_DOCID]]];

        yield 'administratemail-getrecipients' => [$am, 'getrecipients', 'GET', true, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'administratemail-send' => [$am, 'send', 'POST', true, ['in_modal' => '1', 'submit' => '1', 'docid' => (string)self::UNKNOWN_DOCID, 'subject' => 'Hello', 'content' => '<p>Body</p>', 'hidden_to' => '[]', 'hidden_cc' => '[]', 'hidden_bcc' => '[]'], ['in_modal' => '1', 'submit' => '1', 'docid' => (string)self::FOREIGN_DOCID, 'subject' => 'Hello', 'content' => '<p>Body</p>', 'hidden_to' => '[]', 'hidden_cc' => '[]', 'hidden_bcc' => '[]']];
        yield 'administratemailinglist-edit' => [$ml, 'edit', 'GET', false, ['id' => (string)self::UNKNOWN_LIST_ID], ['id' => (string)self::FOREIGN_LIST_ID]];

        yield 'file-tmp' => [$fc, 'tmp', 'GET', false, ['docId' => (string)self::UNKNOWN_DOCID, 'filename' => 'article', 'extension' => 'pdf'], ['docId' => (string)self::FOREIGN_DOCID, 'filename' => 'article', 'extension' => 'pdf']];

        yield 'volume-edit' => [$vc, 'edit', 'GET', false, ['id' => (string)self::UNKNOWN_VID], ['id' => (string)self::FOREIGN_VID]];
        yield 'volume-export' => [$vc, 'export', 'GET', false, ['id' => (string)self::UNKNOWN_VID], ['id' => (string)self::FOREIGN_VID]];
        yield 'section-edit' => [$sc, 'edit', 'GET', false, ['id' => (string)self::UNKNOWN_SID], ['id' => (string)self::FOREIGN_SID]];

        yield 'coi-delete' => [$cc, 'delete', 'POST', true, ['conflictId' => (string)self::UNKNOWN_CID, 'docId' => (string)self::UNKNOWN_DOCID], ['conflictId' => (string)self::FOREIGN_CID, 'docId' => (string)self::FOREIGN_DOCID]];
        yield 'coi-report' => [$cc, 'report', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];

        yield 'paper-ajaxgetlastpaperid' => [$pc, 'ajaxgetlastpaperid', 'POST', true, ['id' => (string)self::UNKNOWN_DOCID, 'from' => ''], ['id' => (string)self::FOREIGN_DOCID, 'from' => '']];
        yield 'paper-deleteattachmentreport' => [$pc, 'deleteattachmentreport', 'POST', false, ['docid' => (string)self::UNKNOWN_DOCID, 'cid' => (string)self::UNKNOWN_CID, 'uid' => (string)self::REVIEWER_UID, 'file' => 'report.pdf'], ['docid' => (string)self::FOREIGN_DOCID, 'cid' => (string)self::FOREIGN_CID, 'uid' => (string)self::REVIEWER_UID, 'file' => 'report.pdf']];
        yield 'paper-updaterecorddata' => [$pc, 'updaterecorddata', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-abandonpublicationprocess' => [$pc, 'abandonpublicationprocess', 'GET', false, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-continuepublicationprocess' => [$pc, 'continuepublicationprocess', 'GET', false, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-getmasterfileform' => [$pc, 'getmasterfileform', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-pdf' => [$pc, 'pdf', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'paper-remove' => [$pc, 'remove', 'POST', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];
        yield 'paper-postorcidauthor' => [$pc, 'postorcidauthor', 'POST', true, ['_raw_json' => ['docid' => self::UNKNOWN_DOCID]], ['_raw_json' => ['docid' => self::FOREIGN_DOCID]]];

        yield 'administratelinkeddata-addld' => [$ld, 'addld', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy'], ['docId' => (string)self::FOREIGN_DOCID, 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy']];
        yield 'administratelinkeddata-setnewinfold' => [$ld, 'setnewinfold', 'POST', true, ['ldId' => (string)self::UNKNOWN_LD_ID], ['ldId' => (string)self::FOREIGN_LD_ID]];
        yield 'administratelinkeddata-removeld' => [$ld, 'removeld', 'POST', true, ['id' => (string)self::UNKNOWN_LD_ID], ['id' => (string)self::FOREIGN_LD_ID]];

        yield 'administrategraphabstract-deletegraphabs' => [$ga, 'deletegraphabs', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'file' => 'abstract.png'], ['docId' => (string)self::FOREIGN_DOCID, 'file' => 'abstract.png']];

        yield 'comments-editcomment' => [$cm, 'editcomment', 'GET', false, ['pcid' => (string)self::UNKNOWN_PCID], ['pcid' => (string)self::FOREIGN_PCID]];
        yield 'comments-removefilecomment' => [$cm, 'removefilecomment', 'POST', false, ['csrf_token_name' => 'remove_file', '_form_token_name' => 'remove_file', 'docid' => (string)self::UNKNOWN_DOCID, 'pcid' => (string)self::UNKNOWN_PCID, 'file' => 'cover.pdf'], ['csrf_token_name' => 'remove_file', '_form_token_name' => 'remove_file', 'docid' => (string)self::FOREIGN_DOCID, 'pcid' => (string)self::FOREIGN_PCID, 'file' => 'cover.pdf']];
        yield 'comments-addcomment' => [$cm, 'addcomment', 'POST', false, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildActionRequest(string $method, bool $xhr, array $params): Zend_Controller_Request_HttpTestCase
    {
        if ($method === 'POST') {
            $queryParams = [];
            if (isset($params['_query']) && is_array($params['_query'])) {
                $queryParams = $params['_query'];
                unset($params['_query']);
            }
            $rawJson = null;
            if (isset($params['_raw_json']) && is_array($params['_raw_json'])) {
                $rawJson = $params['_raw_json'];
                unset($params['_raw_json']);
            }
            if (isset($params['_form_token_name']) && is_string($params['_form_token_name'])) {
                $tokenName = $params['_form_token_name'];
                unset($params['_form_token_name']);
                $params[$tokenName] = Episciences_Csrf_Helper::generateToken($tokenName)['value'];
            }

            $request = $xhr
                ? $this->xhrPostRequest($params, true)
                : $this->postRequest($params, true);

            foreach ($queryParams as $qKey => $qVal) {
                $request->setQuery((string)$qKey, $qVal);
            }
            if ($rawJson !== null) {
                $request->setRawBody((string)json_encode($rawJson, JSON_THROW_ON_ERROR));
                $request->setHeader('Content-Type', 'application/json');
            }

            return $request;
        }

        $request = $this->getRequest($params);
        if ($xhr) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }

        return $request;
    }

    /**
     * @param class-string<\Zend_Controller_Action> $controllerClass
     * @param array<string, mixed> $unknownParams
     * @param array<string, mixed> $foreignParams
     */
    #[DataProvider('foreignJournalCasesProvider')]
    public function testForeignJournalIdMatchesUnknownId(
        string $controllerClass,
        string $action,
        string $method,
        bool $xhr,
        array $unknownParams,
        array $foreignParams
    ): void {
        $selectsBeforeUnknown = count($this->db->selects());
        $unknownResult = $this->dispatch(
            $controllerClass,
            $action,
            $this->buildActionRequest($method, $xhr, $unknownParams)
        );
        self::assertGreaterThan(
            $selectsBeforeUnknown,
            count($this->db->selects()),
            "$action (unknown ID) stopped before querying the database"
        );
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());

        $this->clearFlashMessages();
        Episciences_CommentsManager::getCachePool()->clear();
        Episciences_User_AssignmentsManager::getCachePool()->clear();

        $selectsBeforeForeign = count($this->db->selects());
        $foreignResult = $this->dispatch(
            $controllerClass,
            $action,
            $this->buildActionRequest($method, $xhr, $foreignParams)
        );
        self::assertGreaterThan(
            $selectsBeforeForeign,
            count($this->db->selects()),
            "$action (foreign ID) stopped before querying the database"
        );

        self::assertSame($unknownResult->statusCode(), $foreignResult->statusCode());
        self::assertSame($unknownResult->redirectUrl(), $foreignResult->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }
}
