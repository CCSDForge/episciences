<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministrategraphabstractController;
use AdministratelinkeddataController;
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
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Router_Rewrite;
use Zend_Locale;
use Zend_Registry;

require_once APPLICATION_PATH . '/modules/journal/controllers/AdministrategraphabstractController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratelinkeddataController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratepaperController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/CoiController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/CommentsController.php';
require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';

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
        'administratepaper-view',
        'coi-delete',
        'coi-report',
        'comments-addcomment',
        'comments-editcomment',
        'paper-abandonpublicationprocess',
        'paper-ajaxgetlastpaperid',
        'paper-continuepublicationprocess',
        'paper-deleteattachmentreport',
        'paper-getmasterfileform',
        'paper-postorcidauthor',
        'paper-updaterecorddata',
    ];

    /**
     * Actions verified in dedicated behavioural suites.
     *
     * @var array<string, class-string>
     */
    private const array DEDICATED_TEST_ACTIONS = [
        'administrategraphabstract-addgraphabs' => AdministrategraphabstractControllerAccessTest::class,
        'administratepaper-acceptedaskauhorfinalversion' => AdministratepaperEditorialDecisionsTest::class,
        'administratepaper-acceptedaskauthorvalidation' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-assigned' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-copyeditingacceptfinalversion' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-copyeditorsform' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-displayccsdusers' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-doiform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-editorsform' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-getlicenselistform' => AdministratepaperLicenseTest::class,
        'administratepaper-latestversioneditingform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-list' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-publicationdateform' => AdministratepaperPublicationDateTest::class,
        'administratepaper-refreshallmastervolumes' => AdministratepaperResidualFormsAndRefreshTest::class,
        'administratepaper-reviewformattingdeposed' => AdministratepaperResidualWorkflowAndViewsTest::class,
        'administratepaper-revisiondeadlineform' => EditorialFormsRequestGuardTest::class,
        'administratepaper-savecopyeditors' => AdministratepaperAssignmentTargetsTest::class,
        'administratepaper-saveeditors' => AdministratepaperAssignmentTargetsTest::class,
        'administratepaper-savereviewerinvitation' => AdministratepaperReviewerInvitationTest::class,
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
        'file-oafiles' => FileControllerJournalFilesTest::class,
        'file-report' => FileControllerJournalFilesTest::class,
        'file-upload' => FileControllerDocumentFileAccessTest::class,
        'page-render' => \unit\modules\common\controllers\PageDefaultControllerPageCodeTest::class,
        'paper-addaffiliationsauthor' => PaperControllerEditAndViewAccessTest::class,
        'paper-getaffiliationsbyauthor' => PaperControllerEditAndViewAccessTest::class,
        'paper-rating' => PaperControllerRatingAccessTest::class,
        'paper-saveanswer' => PaperControllerRevisionRequestAnswerAccessTest::class,
        'paper-savemasterfile' => PaperControllerEditAndViewAccessTest::class,
        'paper-savenewversion' => PaperControllerEditAndViewAccessTest::class,
        'paper-savetmpversion' => PaperControllerTemporaryVersionAccessTest::class,
        'paper-view' => PaperControllerEditAndViewAccessTest::class,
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
        'folder-render',
        'grid-index',
        'grid-list',
        'index-index',
        'index-notfound',
        'news-index',
        'partial-modal',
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
        'user-create',
        'user-dashboard',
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
        'activity-view',
        'administratemail-deletereminder',
        'administratemail-deletetemplate',
        'administratemail-editreminder',
        'administratemail-edittemplate',
        'administratemail-getrecipients',
        'administratemail-refreshreminders',
        'administratemail-savereminder',
        'administratemail-savetemplate',
        'administratemail-send',
        'administratemail-view',
        'administratemailinglist-delete',
        'administratemailinglist-edit',
        'administratemailinglist-manage',
        'administratepaper-ajaxrequestnewdoi',
        'administratepaper-ajaxrequestremovedoi',
        'administratepaper-displaycopyeditors',
        'administratepaper-displayeditors',
        'administratepaper-displayinvitations',
        'administratepaper-displaylogs',
        'administratepaper-displaysection',
        'administratepaper-invitereviewer',
        'administratepaper-log',
        'administratepaper-othervolumesform',
        'administratepaper-reassign',
        'administratepaper-refreshmastervolume',
        'administratepaper-refreshothervolumes',
        'administratepaper-refreshrating',
        'administratepaper-refusedmonitoringform',
        'administratepaper-removereviewer',
        'administratepaper-savedoi',
        'administratepaper-savenewpostedversion',
        'administratepaper-savereassignment',
        'administratepaper-savereviewerremoval',
        'administratepaper-sectionform',
        'administratepaper-suggeststatus',
        'administratepaper-updatedeadline',
        'administratepaper-updaterevisiondeadline',
        'administratepaper-volumeform',
        'comments-removefilecomment',
        'file-attachments',
        'file-docfiles',
        'file-index',
        'file-tmp',
        'grid-add',
        'grid-addcriterion',
        'grid-addseparator',
        'grid-copy',
        'grid-delete',
        'grid-deletecriterion',
        'grid-editcriterion',
        'grid-editseparator',
        'grid-sortcriterion',
        'grid-view',
        'paper-answerrequest',
        'paper-contactrequest',
        'paper-csl',
        'paper-newversion',
        'paper-pdf',
        'paper-ratings',
        'paper-remove',
        'paper-submitted',
        'paper-tmpversion',
        'review-assignationmode',
        'reviewer-invitation',
        'reviewer-invitationfile',
        'section-delete',
        'section-displayeditors',
        'section-edit',
        'section-editorsform',
        'section-saveeditors',
        'section-sort',
        'section-view',
        'submit-accesscode',
        'submit-getdoc',
        'user-activate',
        'user-ajaxdeletephoto',
        'user-ajaxfindcasuser',
        'user-cancelemailchange',
        'user-card',
        'user-changeaccountemail',
        'user-changepassword',
        'user-confirmemailchange',
        'user-delete',
        'user-displaytags',
        'user-edit',
        'user-findcasusers',
        'user-photo',
        'user-resetpassword',
        'user-rolesform',
        'user-saveroles',
        'user-su',
        'user-view',
        'volume-addfile',
        'volume-delete',
        'volume-displayeditors',
        'volume-edit',
        'volume-editorsform',
        'volume-export',
        'volume-saveeditors',
        'volume-sort',
        'volume-view',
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

        yield 'coi-delete' => [$cc, 'delete', 'POST', true, ['conflictId' => (string)self::UNKNOWN_CID, 'docId' => (string)self::UNKNOWN_DOCID], ['conflictId' => (string)self::FOREIGN_CID, 'docId' => (string)self::FOREIGN_DOCID]];
        yield 'coi-report' => [$cc, 'report', 'GET', false, ['id' => (string)self::UNKNOWN_DOCID], ['id' => (string)self::FOREIGN_DOCID]];

        yield 'paper-ajaxgetlastpaperid' => [$pc, 'ajaxgetlastpaperid', 'POST', true, ['id' => (string)self::UNKNOWN_DOCID, 'from' => ''], ['id' => (string)self::FOREIGN_DOCID, 'from' => '']];
        yield 'paper-deleteattachmentreport' => [$pc, 'deleteattachmentreport', 'POST', false, ['docid' => (string)self::UNKNOWN_DOCID, 'cid' => (string)self::UNKNOWN_CID, 'uid' => (string)self::REVIEWER_UID, 'file' => 'report.pdf'], ['docid' => (string)self::FOREIGN_DOCID, 'cid' => (string)self::FOREIGN_CID, 'uid' => (string)self::REVIEWER_UID, 'file' => 'report.pdf']];
        yield 'paper-updaterecorddata' => [$pc, 'updaterecorddata', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-abandonpublicationprocess' => [$pc, 'abandonpublicationprocess', 'GET', false, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-continuepublicationprocess' => [$pc, 'continuepublicationprocess', 'GET', false, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-getmasterfileform' => [$pc, 'getmasterfileform', 'POST', true, ['docid' => (string)self::UNKNOWN_DOCID], ['docid' => (string)self::FOREIGN_DOCID]];
        yield 'paper-postorcidauthor' => [$pc, 'postorcidauthor', 'POST', true, ['_raw_json' => ['docid' => self::UNKNOWN_DOCID]], ['_raw_json' => ['docid' => self::FOREIGN_DOCID]]];

        yield 'administratelinkeddata-addld' => [$ld, 'addld', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy'], ['docId' => (string)self::FOREIGN_DOCID, 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy']];
        yield 'administratelinkeddata-setnewinfold' => [$ld, 'setnewinfold', 'POST', true, ['ldId' => (string)self::UNKNOWN_LD_ID], ['ldId' => (string)self::FOREIGN_LD_ID]];
        yield 'administratelinkeddata-removeld' => [$ld, 'removeld', 'POST', true, ['id' => (string)self::UNKNOWN_LD_ID], ['id' => (string)self::FOREIGN_LD_ID]];

        yield 'administrategraphabstract-deletegraphabs' => [$ga, 'deletegraphabs', 'POST', true, ['docId' => (string)self::UNKNOWN_DOCID, 'file' => 'abstract.png'], ['docId' => (string)self::FOREIGN_DOCID, 'file' => 'abstract.png']];

        yield 'comments-editcomment' => [$cm, 'editcomment', 'GET', false, ['pcid' => (string)self::UNKNOWN_PCID], ['pcid' => (string)self::FOREIGN_PCID]];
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
