<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Ccsd_User_Models_UserMapper;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_CommentsManager;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Episciences_Repositories;
use Episciences_Review;
use Episciences_User_Assignment;
use Episciences_User_AssignmentsManager;
use PaperController;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Registry;
use Zend_View_Interface;

require_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';
require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Paper page of a previous version: editors and copy editors are unassigned from a version when a new one is
 * submitted, so their assignment is looked up on the latest version.
 */
final class PaperControllerPreviousVersionAccessTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int PREVIOUS_DOCID = 300;
    private const int LATEST_DOCID = 301;
    private const int PAPERID = 300;
    private const int OWNER_UID = 1111;
    private const int STAFF_UID = 5555;

    /** Editors and copy editors only handle the papers they are assigned to */
    private const array ENCAPSULATION = [
        Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1',
        Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS => '1',
    ];

    /** @var list<array{docid: int, uid: int, role: string}> */
    private array $assignments = [];

    private bool $hadMetadataSources = false;

    private mixed $originalMetadataSources = null;

    private bool $hadReviewSettings = false;

    private mixed $originalReviewSettings = null;

    private bool $previousNoRender = false;

    protected function setUp(): void
    {
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $this->previousNoRender = $viewRenderer->getNoRender();
        $viewRenderer->view?->clearVars();

        $registry = Zend_Registry::getInstance();
        $this->hadMetadataSources = $registry->isRegistered('metadataSources');
        $this->originalMetadataSources = $this->hadMetadataSources ? $registry->get('metadataSources') : null;
        $this->hadReviewSettings = $registry->isRegistered('reviewSettings');
        $this->originalReviewSettings = $this->hadReviewSettings ? $registry->get('reviewSettings') : null;

        Zend_Registry::set('metadataSources', self::metadataSources());
        // read by the unpublished version guard (redirectFromUnpublishedVersion()): same settings as the journal
        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_REPOSITORIES => [1]] + self::ENCAPSULATION);
        self::resetRepositoriesCache();

        Episciences_User_AssignmentsManager::getCachePool()->clear();
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        self::setMapperCache([self::OWNER_UID, self::STAFF_UID]);

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $this->assignments = [];
    }

    protected function tearDown(): void
    {
        $viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $viewRenderer);
        $viewRenderer->setNoRender($this->previousNoRender);
        self::setMapperCache([]);
        Episciences_User_AssignmentsManager::getCachePool()->clear();
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());

        $registry = Zend_Registry::getInstance();
        foreach ([
            'metadataSources' => [$this->hadMetadataSources, $this->originalMetadataSources],
            'reviewSettings' => [$this->hadReviewSettings, $this->originalReviewSettings],
        ] as $key => [$hadValue, $originalValue]) {
            if ($hadValue) {
                $registry->set($key, $originalValue);
            } elseif ($registry->isRegistered($key)) {
                $registry->offsetUnset($key);
            }
        }
        self::resetRepositoriesCache();
    }

    /**
     * @return iterable<string, array{string, int, bool, bool}>
     */
    public static function staffOfThePaper(): iterable
    {
        // role, version the user is assigned to, non-public details expected, report details expected
        yield 'editor assigned to the latest version' => [Episciences_Acl::ROLE_EDITOR, self::LATEST_DOCID, true, true];
        yield 'editor assigned to the previous version' => [Episciences_Acl::ROLE_EDITOR, self::PREVIOUS_DOCID, true, true];
        yield 'copy editor assigned to the latest version' => [Episciences_Acl::ROLE_COPY_EDITOR, self::LATEST_DOCID, true, false];
    }

    #[DataProvider('staffOfThePaper')]
    public function testStaffAssignedToAVersionSeesThePreviousVersion(
        string $role,
        int $assignedDocId,
        bool $expectedNoPublicDetails,
        bool $expectedReportDetails,
    ): void {
        $this->givenEncapsulatedJournal();
        $this->assignments[] = ['docid' => $assignedDocId, 'uid' => self::STAFF_UID, 'role' => $role];
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role], self::STAFF_UID);

        $view = $this->viewPreviousVersion();

        self::assertSame($expectedNoPublicDetails, $view->isAllowedToSeeNoPublicDetails);
        self::assertSame($expectedReportDetails, $view->isAllowedToSeeReportDetails);
    }

    #[DataProvider('coAuthorRoles')]
    public function testCoAuthorDoesNotSeeTheReportsAsEditorialStaff(string $role, bool $isCoAuthorOfThisVersion): void
    {
        $this->givenEncapsulatedJournal();
        $this->assignments[] = ['docid' => self::PREVIOUS_DOCID, 'uid' => self::STAFF_UID, 'role' => $role];
        if ($isCoAuthorOfThisVersion) {
            $this->assignments[] = ['docid' => self::PREVIOUS_DOCID, 'uid' => self::STAFF_UID, 'role' => Episciences_Acl::ROLE_CO_AUTHOR];
        }
        $this->coAuthoredDocIds = [self::PREVIOUS_DOCID];
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role], self::STAFF_UID);

        $view = $this->viewPreviousVersion();

        self::assertNull($view->reports, 'the reports must not be loaded');
        self::assertNotTrue($view->isAllowedToSeeReportDetails);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function readersOfTheComments(): iterable
    {
        yield 'secretary' => [false, 'relecteur 1 : Name of the reviewer'];
        yield 'secretary who is a co-author' => [true, 'relecteur 1'];
    }

    #[DataProvider('readersOfTheComments')]
    public function testCoAuthorDoesNotSeeTheNameOfTheReviewers(bool $isCoAuthor, string $expectedName): void
    {
        Episciences_CommentsManager::getCachePool()->clear();
        // before the rules of the journal: the query of the comments also reads the assignments
        $this->db->respondTo('/' . preg_quote(T_PAPER_COMMENTS, '/') . '/', [[
            'PCID' => 1,
            'PARENTID' => null,
            'TYPE' => Episciences_CommentsManager::TYPE_INFO_REQUEST,
            'DOCID' => self::PREVIOUS_DOCID,
            'UID' => 7,
            'MESSAGE' => 'Question',
            'FILE' => null,
            'WHEN' => '2026-01-02 00:00:00',
            'DEADLINE' => null,
            'OPTIONS' => null,
            'ALIAS' => 1,
            'SCREEN_NAME' => 'Name of the reviewer',
        ]]);
        $this->givenEncapsulatedJournal();
        if ($isCoAuthor) {
            $this->coAuthoredDocIds = [self::PREVIOUS_DOCID];
        }
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], self::STAFF_UID);

        $comments = $this->viewPreviousVersion()->comments;
        Episciences_CommentsManager::getCachePool()->clear();

        self::assertSame([$expectedName], array_values(array_column($comments, 'SCREEN_NAME')));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function coAuthorRoles(): iterable
    {
        yield 'secretary' => [Episciences_Acl::ROLE_SECRETARY, true];
        yield 'assigned editor' => [Episciences_Acl::ROLE_EDITOR, true];
        yield 'secretary, co-author of another version' => [Episciences_Acl::ROLE_SECRETARY, false];
        yield 'assigned editor, co-author of another version' => [Episciences_Acl::ROLE_EDITOR, false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staffRoles(): iterable
    {
        yield 'editor' => [Episciences_Acl::ROLE_EDITOR];
        yield 'copy editor' => [Episciences_Acl::ROLE_COPY_EDITOR];
    }

    #[DataProvider('staffRoles')]
    public function testStaffNotAssignedToThePaperIsSentBackFromThePreviousVersion(string $role): void
    {
        $this->givenEncapsulatedJournal();
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, $role], self::STAFF_UID);

        $result = $this->dispatch(
            PaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::PREVIOUS_DOCID])
        );

        self::assertSame('/', $result->redirectUrl());
        self::assertContains([AccessLog::ACCESS_REDIRECTED, 'unpublished_paper'], $this->loggedEvents());
        self::assertNull($result->view?->isAllowedToSeeReportDetails, 'the reviews must not be loaded');
    }

    private function viewPreviousVersion(): Zend_View_Interface
    {
        $result = $this->dispatch(
            PaperController::class,
            'view',
            $this->getRequest([], ['id' => (string)self::PREVIOUS_DOCID])
        );

        self::assertNull($result->redirectUrl());
        $view = $result->view;
        self::assertNotNull($view);
        self::assertSame(self::LATEST_DOCID, (int)$view->latestDocId, 'the page must show the previous version');

        return $view;
    }

    private function givenEncapsulatedJournal(): void
    {
        $this->givenJournal(self::ENCAPSULATION);

        $rows = [
            self::LATEST_DOCID => self::paperRow(self::LATEST_DOCID, 2, Episciences_Paper::STATUS_BEING_REVIEWED, '2026-02-01 00:00:00'),
            self::PREVIOUS_DOCID => self::paperRow(self::PREVIOUS_DOCID, 1, Episciences_Paper::STATUS_OBSOLETE, '2026-01-01 00:00:00'),
        ];

        // the latest version first: getLatestVersionId() reads the first DOCID of the versions sorted by date;
        // no version is published (looked up by the unpublished version guard)
        $this->db->respondTo('/FROM `PAPERS`/', static function (string $sql) use ($rows): array {
            if (preg_match('/\bSTATUS`?\s*= \'?(\d+)/', $sql, $match) === 1) {
                $rows = array_filter($rows, static fn(array $row): bool => $row['STATUS'] === (int)$match[1]);
            }
            if (preg_match('/\bDOCID\W*= \'?(\d+)/', $sql, $match) === 1) {
                return isset($rows[(int)$match[1]]) ? [$rows[(int)$match[1]]] : [];
            }

            return array_values($rows);
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', function (string $sql): array {
            $rows = [];
            foreach ($this->assignments as $index => $entry) {
                if (preg_match('/ITEMID = \'?(\d+)/', $sql, $match) === 1 && (int)$match[1] !== $entry['docid']) {
                    continue;
                }
                if (preg_match("/ROLEID = '([^']+)'/", $sql, $match) === 1 && $match[1] !== $entry['role']) {
                    continue;
                }
                $rows[] = [
                    'UID' => $entry['uid'],
                    'ID' => $index + 1,
                    'RVID' => RVID,
                    'ITEMID' => $entry['docid'],
                    'ITEM' => 'paper',
                    'TMP_USER' => 0,
                    'ROLEID' => $entry['role'],
                    'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                    'WHEN' => '2026-01-01 00:00:00',
                    'DEADLINE' => null,
                    'LANGUEID' => 'en',
                    'SCREEN_NAME' => 'Staff',
                ];
            }

            return $rows;
        });

        $this->db->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', static fn(string $sql): array => preg_match('/\bUID = (\d+)/', $sql, $match) === 1 ? [[
            'UID' => (int)$match[1],
            'uuid' => '00000000-0000-4000-8000-' . str_pad($match[1], 12, '0', STR_PAD_LEFT),
            'LANGUEID' => 'en',
            'SCREEN_NAME' => 'User ' . $match[1],
            'EMAIL' => 'user' . $match[1] . '@example.org',
            'FIRSTNAME' => 'Ada',
            'LASTNAME' => 'Lovelace',
        ]] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function paperRow(int $docId, int $version, int $status, string $when): array
    {
        return [
            'DOCID' => $docId,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => self::OWNER_UID,
            'STATUS' => $status,
            'VERSION' => $version,
            'IDENTIFIER' => '42',
            'REPOID' => 1,
            'DOI' => '',
            'FLAG' => 'submitted',
            'WHEN' => $when,
            'SUBMISSION_DATE' => $when,
            'MODIFICATION_DATE' => $when,
            'PUBLICATION_DATE' => null,
            'RECORD' => '<record></record>',
        ];
    }

    /**
     * @param list<int> $uids
     */
    private static function setMapperCache(array $uids): void
    {
        $accounts = [];
        foreach ($uids as $uid) {
            $accounts[$uid] = [
                'UID' => $uid,
                'USERNAME' => 'user_' . $uid,
                'EMAIL' => 'user' . $uid . '@example.org',
                'CIV' => '',
                'FIRSTNAME' => 'Ada',
                'MIDDLENAME' => '',
                'LASTNAME' => 'Lovelace',
                'TIME_REGISTERED' => '2026-01-01 00:00:00',
                'TIME_MODIFIED' => '2026-01-01 00:00:00',
                'VALID' => 1,
            ];
        }
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function metadataSources(): array
    {
        return [
            (int)Episciences_Repositories::HAL_REPO_ID => [
                'id' => Episciences_Repositories::HAL_REPO_ID,
                'name' => 'HAL',
                'type' => 'repository',
                'status' => '1',
                'identifier' => 'oai:HAL:%%IDv%%VERSION',
                'base_url' => 'https://api.archives-ouvertes.fr/oai/hal/',
                'doi_prefix' => '',
                'api_url' => 'https://api.archives-ouvertes.fr',
                'doc_url' => 'https://hal.science/%%IDv%%VERSION',
                'paper_url' => 'https://hal.science/%%IDv%%VERSION/document',
            ],
        ];
    }

    private static function resetRepositoriesCache(): void
    {
        (new ReflectionProperty(Episciences_Repositories::class, '_repositories'))->setValue(null, []);
    }
}
