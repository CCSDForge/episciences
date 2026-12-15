<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;

/**
 * DOI requests of the paper management page: assigning a DOI (ajaxrequestnewdoi), saving a
 * DOI typed by hand (savedoi) and cancelling a DOI (ajaxrequestremovedoi).
 *
 * Each one needs the session request token. Without it (expired session, page left open too
 * long, forged request) nothing is read or written, and the JSON answer asks the page to reload.
 *
 * @covers \AdministratepaperController::ajaxrequestnewdoiAction
 * @covers \AdministratepaperController::savedoiAction
 * @covers \AdministratepaperController::ajaxrequestremovedoiAction
 */
final class AdministratepaperDoiRequestTest extends ControllerTestCase
{
    private const int PAPER_ID = 321;
    private const int DOC_ID = 654;
    private const string DOI = '10.1234/unit.654';

    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratepaperController');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    protected function tearDown(): void
    {
        // Zend_Controller_Request_HttpTestCase::setPost() writes to $_POST
        $_POST = [];
    }

    /**
     * @param array<string, mixed> $post
     * @param string|null $token request token header; null sends none
     */
    private function doiRequest(array $post, ?string $token): Zend_Controller_Request_HttpTestCase
    {
        $request = $this->xhrPostRequest($post);
        if ($token !== null) {
            $request->setHeader('X-CSRF-Token', $token);
        }

        return $request;
    }

    /**
     * A paper of the current journal, whose docid is not its paper id (a later version)
     */
    private function givenPaper(): void
    {
        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOC_ID,
            'PAPERID' => self::PAPER_ID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'VERSION' => 2,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function send(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        return $this->dispatch(AdministratepaperController::class, $action, $request);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function doiActionProvider(): array
    {
        return [
            'assign a DOI' => [
                'ajaxrequestnewdoi',
                ['docid' => self::DOC_ID],
                'error_message',
            ],
            'save a DOI' => [
                'savedoi',
                ['docid' => self::DOC_ID, 'paperid' => self::PAPER_ID, 'doi' => self::DOI],
                'error',
            ],
            'cancel a DOI' => [
                'ajaxrequestremovedoi',
                ['docId' => self::DOC_ID, 'paperId' => self::PAPER_ID, 'doi' => self::DOI],
                'error',
            ],
        ];
    }

    private function assertRefusedWithoutAnyQuery(DispatchResult $result, string $errorKey): void
    {
        $json = $result->json();
        self::assertIsArray($json);
        self::assertTrue($json['reload'] ?? null, 'the page is asked to reload');
        self::assertIsString($json[$errorKey]);
        self::assertNotSame('', $json[$errorKey], 'the user is told why');
        self::assertSame([], $this->db->queries(), 'nothing is read');
        self::assertSame([], $this->db->inserts(), 'nothing is inserted');
        self::assertSame([], $this->db->updates(), 'nothing is updated');
        self::assertSame([], $this->db->deletes(), 'nothing is deleted');
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('doiActionProvider')]
    public function testRequestWithoutTokenIsRefused(string $action, array $post, string $errorKey): void
    {
        $result = $this->send($action, $this->doiRequest($post, null));

        $this->assertRefusedWithoutAnyQuery($result, $errorKey);
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('doiActionProvider')]
    public function testRequestWithWrongTokenIsRefused(string $action, array $post, string $errorKey): void
    {
        $this->requestToken(); // the session has a token, the request sends another one
        $result = $this->send($action, $this->doiRequest($post, 'forged-token'));

        $this->assertRefusedWithoutAnyQuery($result, $errorKey);
    }

    public function testAssignDoiWithValidTokenReachesTheUsualChecks(): void
    {
        $result = $this->send('ajaxrequestnewdoi', $this->doiRequest(['docid' => 0], $this->requestToken()));

        // The docid check answered: the token and access checks let the request through.
        self::assertSame(404, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame([], $this->db->updates());
    }

    public function testSaveDoiWithValidTokenSavesTheDoi(): void
    {
        $this->givenPaper();
        $this->db
            ->respondTo('/FROM `doi_queue`/i', []);

        $result = $this->send('savedoi', $this->doiRequest(
            ['docid' => self::DOC_ID, 'paperid' => self::PAPER_ID, 'doi' => self::DOI],
            $this->requestToken()
        ));

        self::assertSame(['success' => true, 'doi' => self::DOI, 'error' => ''], $result->json());

        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(['DOI' => self::DOI], $updates[0]['values']);

        $queued = array_values(array_filter(
            $this->db->inserts(),
            static fn(array $insert): bool => ($insert['values']['doi_status'] ?? null) === Episciences_Paper_DoiQueue::STATUS_ASSIGNED
        ));
        self::assertCount(1, $queued);
        self::assertSame(self::PAPER_ID, $queued[0]['values']['paperid']);
    }

    public function testCancelDoiWithValidTokenClearsTheDoi(): void
    {
        $this->givenPaper();
        $this->db
            ->respondTo('/FROM `doi_queue`/i', [[
                'id_doi_queue' => 9,
                'paperid' => self::PAPER_ID,
                'doi_status' => Episciences_Paper_DoiQueue::STATUS_ASSIGNED,
            ]]);

        $result = $this->send('ajaxrequestremovedoi', $this->doiRequest(
            ['docId' => self::DOC_ID, 'paperId' => self::PAPER_ID, 'doi' => self::DOI],
            $this->requestToken()
        ));

        self::assertSame(['success' => true, 'error' => ''], $result->json());
        self::assertCount(1, $this->db->deletes());
        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(['DOI' => ''], $updates[0]['values']);
    }
}
