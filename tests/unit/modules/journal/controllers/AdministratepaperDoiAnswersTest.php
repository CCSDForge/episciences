<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Layout_Controller_Action_Helper_Layout;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Answers of the DOI requests of the paper management page (ajaxrequestnewdoi, savedoi, ajaxrequestremovedoi):
 * script requests only, a JSON object with the keys read by the page on every path, without layout.
 */
final class AdministratepaperDoiAnswersTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const string DOI = '10.1234/unit.12';

    private bool $previousLayoutEnabled = true;

    private bool $previousNoRender = false;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        // The layout and the view rendering are on, as at the start of a request
        $this->previousLayoutEnabled = self::layoutHelper()->getLayoutInstance()->isEnabled();
        $this->previousNoRender = self::viewRenderer()->getNoRender();
        self::layoutHelper()->getLayoutInstance()->enableLayout();
        self::viewRenderer()->setNoRender(false);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->previousLayoutEnabled ? self::layoutHelper()->getLayoutInstance()->enableLayout() : self::layoutHelper()->getLayoutInstance()->disableLayout();
        self::viewRenderer()->setNoRender($this->previousNoRender);
    }

    private static function layoutHelper(): Zend_Layout_Controller_Action_Helper_Layout
    {
        $helper = Zend_Controller_Action_HelperBroker::getStaticHelper('layout');
        self::assertInstanceOf(Zend_Layout_Controller_Action_Helper_Layout::class, $helper);

        return $helper;
    }

    private static function viewRenderer(): Zend_Controller_Action_Helper_ViewRenderer
    {
        $helper = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
        self::assertInstanceOf(Zend_Controller_Action_Helper_ViewRenderer::class, $helper);

        return $helper;
    }

    private function givenPaper(): void
    {
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function send(string $action, array $post, ?Zend_Controller_Request_HttpTestCase $request = null): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, $action, $request ?? $this->xhrPostRequest($post, true));
    }

    /**
     * Sends a request refused to the logged user: the refusal is reported once in the PHP error log
     *
     * @param array<string, string> $post
     */
    private function sendRefused(string $action, array $post): DispatchResult
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $result = $this->send($action, $post);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);

        return $result;
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    private function assertJsonOnly(): void
    {
        self::assertFalse(self::layoutHelper()->getLayoutInstance()->isEnabled(), 'the answer is not wrapped in the layout');
        self::assertTrue(self::viewRenderer()->getNoRender(), 'no view script is rendered');
    }

    /**
     * DOI endpoints, the fields posted by their script, and the keys of their JSON answer
     *
     * @return iterable<string, array{string, array<string, string>, list<string>}>
     */
    public static function doiEndpoints(): iterable
    {
        yield 'assign a DOI' => [
            'ajaxrequestnewdoi',
            ['docid' => (string)self::DOCID],
            ['doi', 'doi_status', 'feedback', 'error_message'],
        ];
        yield 'save a DOI' => [
            'savedoi',
            ['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID, 'doi' => self::DOI],
            ['success', 'doi', 'error'],
        ];
        yield 'cancel a DOI' => [
            'ajaxrequestremovedoi',
            ['docId' => (string)self::DOCID, 'paperId' => (string)self::DOCID, 'doi' => self::DOI],
            ['success', 'error'],
        ];
    }

    /**
     * @param array<string, string> $post
     * @param list<string> $keys
     */
    #[DataProvider('doiEndpoints')]
    public function testVisitorIsAnsweredWithTheJsonKeysOfThePage(string $action, array $post, array $keys): void
    {
        $this->givenPaper();

        $result = $this->sendRefused($action, $post);

        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame($keys, array_keys($json));
        self::assertNotSame('', end($json), 'the user is told why');
        $this->assertJsonOnly();
        self::assertSame([], $this->db->queries(), 'nothing is read for a user who may not manage DOIs');
        $this->assertNothingWritten();
    }

    /**
     * @param array<string, string> $post
     * @param list<string> $keys
     */
    #[DataProvider('doiEndpoints')]
    public function testMemberWithoutEditorialRoleIsAnsweredWithTheJsonKeysOfThePage(string $action, array $post, array $keys): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper();

        $result = $this->sendRefused($action, $post);

        $json = $result->json();
        self::assertIsArray($json);
        self::assertSame($keys, array_keys($json));
        self::assertSame([], $this->db->queries());
        $this->assertNothingWritten();
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('doiEndpoints')]
    public function testFormPostedOutsideOfThePageScriptIsIgnored(string $action, array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->send($action, $post, $this->postRequest($post, true));

        self::assertSame('', $result->body());
        $this->assertJsonOnly();
        self::assertSame([], $this->db->queries());
        $this->assertNothingWritten();
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('doiEndpoints')]
    public function testScriptGetRequestIsIgnored(string $action, array $post): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $request = $this->xhrPostRequest($post, true);
        $request->setMethod('GET');

        $result = $this->send($action, $post, $request);

        self::assertSame('', $result->body());
        self::assertSame([], $this->db->queries());
        $this->assertNothingWritten();
    }

    public function testSavedDoiIdentifiesThePaperFromThePostedFieldsOnly(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();
        $request = $this->xhrPostRequest(['doi' => self::DOI], true, ['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID]);
        $request->setQuery(['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID]);

        $result = $this->send('savedoi', [], $request);

        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql);
        }
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int}>
     */
    public static function postedIdsThatAreNotNumbers(): iterable
    {
        yield 'save a DOI: docid' => ['savedoi', ['docid' => self::DOCID . '.0', 'paperid' => (string)self::DOCID, 'doi' => self::DOI], 404];
        yield 'save a DOI: paper id' => ['savedoi', ['docid' => (string)self::DOCID, 'paperid' => self::DOCID . 'abc', 'doi' => self::DOI], 400];
        yield 'cancel a DOI: docid' => ['ajaxrequestremovedoi', ['docId' => self::DOCID . '.0', 'paperId' => (string)self::DOCID, 'doi' => self::DOI], 404];
        yield 'cancel a DOI: paper id' => ['ajaxrequestremovedoi', ['docId' => (string)self::DOCID, 'paperId' => self::DOCID . 'abc', 'doi' => self::DOI], 400];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('postedIdsThatAreNotNumbers')]
    public function testPostedIdsAreNumbers(string $action, array $post, int $status): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->send($action, $post);

        self::assertSame($status, $result->statusCode());
        self::assertSame('', $result->body());
        foreach ($this->db->queries() as $query) {
            self::assertStringNotContainsString(self::DOCID . '.0', $query['sql']);
            self::assertNotContains(self::DOCID . '.0', $query['bind']);
        }
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function doisThatCannotBeSaved(): iterable
    {
        yield 'empty' => ['  ', 'DOI cannot be empty'];
        yield 'prefix without its dot' => ['10X1234/unit.12', 'Motif de DOI incorrect'];
        yield 'prefix without registrant' => ['10./unit.12', 'Motif de DOI incorrect'];
    }

    #[DataProvider('doisThatCannotBeSaved')]
    public function testDoiThatCannotBeSaved(string $doi, string $error): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->send('savedoi', ['docid' => (string)self::DOCID, 'paperid' => (string)self::DOCID, 'doi' => $doi]);

        self::assertSame(['success' => false, 'doi' => '', 'error' => $error], $result->json());
        $this->assertJsonOnly();
        $this->assertNothingWritten();
    }

    public function testCancellingWithoutPendingDoiRequestIsAnsweredInJson(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->send('ajaxrequestremovedoi', ['docId' => (string)self::DOCID, 'paperId' => (string)self::DOCID, 'doi' => self::DOI]);

        self::assertSame(['success' => false, 'error' => 'No pending DOI request found'], $result->json());
        $this->assertJsonOnly();
        $this->assertNothingWritten();
    }
}
