<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Zend_Auth;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Table_Abstract;
use Zend_Registry;
use unit\modules\support\RecordingDbAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * ExportController::getPaperToExport(): the paper page access rules applied to the metadata exports.
 * The logged user is a real identity with roles; the paper and its published version, read from the
 * database, are stubbed. Redirections and the 404 answer stop the request, they are turned into exceptions.
 */
final class ExportControllerAccessTest extends TestCase
{
    use SecurityLogCaptureTrait;

    private const UID = 4242;
    private const DOCID = 12;
    private const PAPERID = 10;
    private const PUBLISHED_DOCID = 15;

    private mixed $previousSettings = null;

    protected function setUp(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/ExportController.php';
        $this->previousSettings = Zend_Registry::isRegistered('reviewSettings') ? Zend_Registry::get('reviewSettings') : null;
        Zend_Registry::set('reviewSettings', []);
    }

    protected function tearDown(): void
    {
        Zend_Auth::getInstance()->clearIdentity();
        Zend_Registry::set('reviewSettings', $this->previousSettings);
    }

    /**
     * @param string[] $roles
     */
    private function logInAs(array $roles = [Episciences_Acl::ROLE_MEMBER]): void
    {
        $user = new Episciences_User(['UID' => self::UID]);
        $user->setRoles([RVID => $roles]);
        Zend_Auth::getInstance()->getStorage()->write($user);
    }

    /**
     * @param array<string, bool|int> $state published, owner, coauthor, reviewer, assigned, deleted, removed, rvid, repoid
     */
    private function paper(array $state = []): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getPaperid')->willReturn(self::PAPERID);
        $paper->method('getRvid')->willReturn($state['rvid'] ?? RVID);
        $paper->method('getRepoid')->willReturn($state['repoid'] ?? 1);
        $paper->method('isDeleted')->willReturn($state['deleted'] ?? false);
        $paper->method('isRemoved')->willReturn($state['removed'] ?? false);
        $paper->method('isPublished')->willReturn($state['published'] ?? false);
        $paper->method('isOwner')->willReturn($state['owner'] ?? false);
        $paper->method('isCoauthor')->willReturn($state['coauthor'] ?? false);
        $paper->method('getReviewers')->willReturn(($state['reviewer'] ?? false) ? [self::UID => new \stdClass()] : []);
        $paper->method('isAssignedEditorOrCopyEditor')->willReturn($state['assigned'] ?? false);

        return $paper;
    }

    private function controller(?Episciences_Paper $paper, int $publishedDocId = 0, ?string $docId = null): \ExportController
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setControllerName('export')->setActionName('bibtex')->setParam('id', $docId ?? (string)self::DOCID);

        // The stubs reach the controller as invoke arguments, the way the front controller passes its own
        $invokeArgs = ['paper' => $paper, 'publishedDocId' => $publishedDocId];

        $controller = new class ($request, new Zend_Controller_Response_HttpTestCase(), $invokeArgs) extends \ExportController {
            protected function findPaper(int $docId): ?Episciences_Paper
            {
                return $this->getInvokeArg('paper');
            }

            protected function findPublishedDocId(int $paperId): int
            {
                return $this->getInvokeArg('publishedDocId');
            }

            protected function notFound(): never
            {
                throw new RuntimeException('404');
            }

            /**
             * @param array<string, mixed> $options
             */
            public function redirect($url, array $options = []): never
            {
                throw new RuntimeException('redirect:' . $url);
            }
        };
        $controller->view = new \Zend_View();

        return $controller;
    }

    private function export(\ExportController $controller): Episciences_Paper
    {
        $method = new ReflectionMethod($controller, 'getPaperToExport');
        $method->setAccessible(true);

        return $method->invoke($controller);
    }

    private function assertStopsWith(string $expected, \ExportController $controller): void
    {
        try {
            $this->export($controller);
        } catch (RuntimeException $e) {
            self::assertSame($expected, $e->getMessage());
            return;
        }
        self::fail("The export must stop with '$expected'");
    }

    public function testPublishedPaperIsExportedToAnonymousVisitors(): void
    {
        $paper = $this->paper(['published' => true]);

        self::assertSame($paper, $this->export($this->controller($paper)));
    }

    public function testUnpublishedVersionRedirectsToThePublishedOne(): void
    {
        $this->assertStopsWith('redirect:/' . self::PUBLISHED_DOCID . '/bibtex', $this->controller($this->paper(), self::PUBLISHED_DOCID));
        self::assertSame([], $this->loggedEvents(), 'nothing is refused');
    }

    public function testAnonymousVisitorIsSentToTheLoginPage(): void
    {
        // On manager branches the url() helper adds the journal path prefix and passes the parameters as a query string
        $this->assertStopsWith(
            'redirect:' . (defined('PREFIX_URL') ? PREFIX_URL : '/') . 'user/login?forward-controller=export&forward-action=bibtex&id=' . self::DOCID,
            $this->controller($this->paper())
        );
        self::assertSame([[AccessLog::AUTH_REQUIRED, 'unpublished_paper']], $this->loggedEvents());
    }

    public function testMemberWithoutRoleOnThePaperIsSentToTheHomePage(): void
    {
        $this->logInAs();

        $this->assertStopsWith('redirect:/', $this->controller($this->paper()));
        self::assertSame([[AccessLog::ACCESS_REDIRECTED, 'unpublished_paper']], $this->loggedEvents());
    }

    public function testUnassignedEditorIsRefusedWhenTheJournalRestrictsEditors(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_ENCAPSULATE_EDITORS => '1']);

        $this->assertStopsWith('redirect:/', $this->controller($this->paper()));
    }

    /**
     * @dataProvider allowedUsers
     * @param string[] $roles
     * @param array<string, bool> $state
     */
    public function testUserAllowedToSeeTheUnpublishedPaperExportsIt(array $roles, array $state): void
    {
        $this->logInAs($roles);
        $paper = $this->paper($state);

        self::assertSame($paper, $this->export($this->controller($paper)));
    }

    /**
     * @return iterable<string, array{string[], array<string, bool>}>
     */
    public static function allowedUsers(): iterable
    {
        yield 'owner' => [[Episciences_Acl::ROLE_MEMBER], ['owner' => true]];
        yield 'co-author' => [[Episciences_Acl::ROLE_MEMBER], ['coauthor' => true]];
        yield 'assigned reviewer' => [[Episciences_Acl::ROLE_REVIEWER], ['reviewer' => true]];
        yield 'assigned editor' => [[Episciences_Acl::ROLE_EDITOR], ['assigned' => true]];
        yield 'assigned copy editor' => [[Episciences_Acl::ROLE_COPY_EDITOR], ['assigned' => true]];
        yield 'secretary' => [[Episciences_Acl::ROLE_SECRETARY], []];
    }

    /**
     * @dataProvider notExportedPapers
     * @param array<string, bool|int> $state
     */
    public function testPaperThatCannotBeExportedAnswers404(array $state): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $this->assertStopsWith('404', $this->controller($this->paper($state + ['published' => true])));
    }

    /**
     * @return iterable<string, array{array<string, bool|int>}>
     */
    public static function notExportedPapers(): iterable
    {
        yield 'deleted' => [['deleted' => true]];
        yield 'removed' => [['removed' => true]];
        yield 'other journal' => [['rvid' => RVID + 1]];
        yield 'no repository' => [['repoid' => 0]];
    }

    public function testUnknownPaperAnswers404(): void
    {
        $this->assertStopsWith('404', $this->controller(null));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    public function testPaperOfAnotherJournalIsAnsweredAsAnUnknownPaper(): void
    {
        $this->assertStopsWith('404', $this->controller($this->paper(['published' => true, 'rvid' => RVID + 1])));
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
    }

    /**
     * @dataProvider idsOtherThanAPositiveInteger
     */
    public function testIdOtherThanAPositiveIntegerAnswers404(string $docId): void
    {
        $this->assertStopsWith('404', $this->controller($this->paper(['published' => true]), 0, $docId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsOtherThanAPositiveInteger(): iterable
    {
        yield 'text' => ['abc'];
        yield 'decimal' => [self::DOCID . '.5'];
        yield 'negative' => ['-' . self::DOCID];
        yield 'zero' => ['0'];
        yield 'exponent' => ['1e3'];
    }

    public function testPaperIsLookedUpInTheCurrentJournal(): void
    {
        $db = new RecordingDbAdapter();
        $previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        try {
            $request = new Zend_Controller_Request_HttpTestCase();
            $controller = new \ExportController($request, new Zend_Controller_Response_HttpTestCase());
            $method = new ReflectionMethod($controller, 'findPaper');

            self::assertNull($method->invoke($controller, self::DOCID));
        } finally {
            Zend_Db_Table_Abstract::setDefaultAdapter($previousAdapter);
        }

        self::assertMatchesRegularExpression(
            '/FROM `PAPERS`.*\(DOCID = ' . self::DOCID . '\).*\(RVID = ' . RVID . '\)/',
            $db->selects()[0] ?? ''
        );
    }
}
