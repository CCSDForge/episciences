<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Csrf_Helper;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

/**
 * ORCID and affiliations of the authors of a paper (postorcidauthor, getaffiliationsbyauthor,
 * addaffiliationsauthor): a paper of the current journal and the permissions of its linked data
 * (Episciences_Paper::isAllowedToEditAuthorsAndLinkedData()); the request token for the affiliations.
 *
 * The actions run for real on programmed rows.
 */
final class PaperAuthorChangesPermissionsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int PAPERID = 10;
    private const string AUTHORS = '{"0":{"fullname":"C. Hooley"},"1":{"fullname":"A. Author"}}';

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        $this->givenJournal();
    }

    protected function tearDown(): void
    {
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
        $_POST = [];
    }

    private function givenPaper(int $rvid = RVID, int $uid = 99, int $status = Episciences_Paper::STATUS_PUBLISHED): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => $uid,
            'STATUS' => $status,
            'VERSION' => 1,
            'IDENTIFIER' => '1234',
            'REPOID' => 1,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            'PUBLICATION_DATE' => '2026-01-02 00:00:00',
        ]]);
        $this->db->respondTo('/FROM `' . T_PAPER_AUTHORS . '`/', [[
            'idauthors' => 1,
            'paperid' => self::PAPERID,
            'authors' => self::AUTHORS,
        ]]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function saveAffiliations(array $post = [], bool $withRequestToken = true): DispatchResult
    {
        $post += [
            'paperidauthors' => (string)self::PAPERID,
            'ideditedaffiauthor' => '1',
            'authorfullname' => 'A. Author',
            'affiliations' => ['CCSD#https://ror.org/01xyz'],
            'affiliationAcronym' => '',
        ];

        return $this->dispatch(\PaperController::class, 'addaffiliationsauthor', $this->postRequest($post, $withRequestToken));
    }

    /**
     * @return list<array<string, mixed>> values written to the authors table
     */
    private function authorUpdates(): array
    {
        $updates = array_filter($this->db->updates(), static fn(array $update): bool => $update['table'] === T_PAPER_AUTHORS);

        return array_column($updates, 'values');
    }

    public function testSecretarySavesTheAffiliationsOfAnAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->saveAffiliations();

        self::assertCount(1, $this->authorUpdates());
        $authors = json_decode((string)$this->authorUpdates()[0]['authors'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('CCSD', $authors[1]['affiliation'][0]['name']);
        self::assertSame('https://ror.org/01xyz', $authors[1]['affiliation'][0]['id'][0]['id']);
        self::assertArrayNotHasKey('affiliation', $authors[0]);
        self::assertStringEndsWith((string)self::DOCID, (string)$result->redirectUrl());
    }

    /**
     * Only a ROR URL is stored as the identifier of an affiliation.
     */
    public function testAnAffiliationWithoutRorIsSavedAsAName(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $this->saveAffiliations(['affiliations' => ['CCSD#https://example.org/ccsd', 'Free text lab']]);

        $authors = json_decode((string)$this->authorUpdates()[0]['authors'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['name' => 'CCSD'], ['name' => 'Free text lab']], array_values($authors[1]['affiliation']));
    }

    public function testOwnerSavesTheAffiliationsOfAnUnpublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID, Episciences_Paper::STATUS_ACCEPTED);

        $this->saveAffiliations();

        self::assertCount(1, $this->authorUpdates());
    }

    public function testOwnerCannotChangeTheAffiliationsOfAPublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID);

        $result = $this->saveAffiliations();

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testCopyEditorCannotChangeTheAffiliations(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->givenPaper(RVID, 99, Episciences_Paper::STATUS_ACCEPTED);

        $result = $this->saveAffiliations();

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testUserWithoutPermissionOnThePaperIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper();

        $result = $this->saveAffiliations();

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testPaperOfAnotherJournalIsRefused(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(RVID + 1);

        $result = $this->saveAffiliations();

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testRequestWithoutTokenSavesNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->saveAffiliations([], false);

        self::assertSame([], $this->db->updates());
        self::assertStringEndsWith((string)self::DOCID, (string)$result->redirectUrl());
    }

    public function testGetRequestSavesNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->dispatch(\PaperController::class, 'addaffiliationsauthor', $this->getRequest([
            'paperidauthors' => (string)self::PAPERID,
            'ideditedaffiauthor' => '1',
        ]));

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->updates());
    }

    public function testUnknownAuthorSavesNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $this->saveAffiliations(['ideditedaffiauthor' => '7']);

        self::assertSame([], $this->db->updates());
    }

    public function testAffiliationsThatAreNotAListSaveNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $this->saveAffiliations(['affiliations' => 'CCSD']);

        self::assertSame([], $this->db->updates());
    }

    public function testAffiliationsWithANestedEntryKeepTheStoredAffiliations(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $this->saveAffiliations(['affiliations' => [['unexpected']]]);

        self::assertSame([], $this->db->updates());
    }

    public function testAffiliationsOfANamesakeWithAnotherOrcidSaveNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        // Same name, but the form was loaded for the author who had this ORCID
        $this->saveAffiliations(['authororcid' => '0000-0002-1825-0097']);

        self::assertSame([], $this->authorUpdates());
    }

    public function testAffiliationsAreNotWrittenOverAuthorsChangedSinceTheyWereRead(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        // Read again under lock: a synchronization wrote the authors after the action read them
        $this->db->respondTo('/FOR UPDATE/', [['idauthors' => 1, 'authors' => '{"0":{"fullname":"Written meanwhile"}}']]);
        $this->givenPaper();

        $this->saveAffiliations();

        self::assertSame([], $this->authorUpdates());
    }

    public function testAffiliationsOfAnAuthorNoLongerAtThisPositionSaveNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        // The form was loaded for "B. Other": a new version changed the list before it was saved
        $this->saveAffiliations(['authorfullname' => 'B. Other']);

        self::assertSame([], $this->authorUpdates());
    }

    private function affiliationsForm(int $paperId): DispatchResult
    {
        $request = $this->postRequest();
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $request->setRawBody(json_encode(['paperId' => (string)$paperId, 'idAuthor' => '1'], JSON_THROW_ON_ERROR));

        return $this->dispatch(\PaperController::class, 'getaffiliationsbyauthor', $request);
    }

    public function testTheFormIsGivenForAPaperTheUserMayManage(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $result = $this->affiliationsForm(self::PAPERID);

        self::assertStringContainsString('form-affi-authors', $result->output);
        self::assertStringContainsString('name="csrf_token"', $result->output);
        self::assertMatchesRegularExpression('/name="authorfullname"[^>]*value="A\. Author"|value="A\. Author"[^>]*name="authorfullname"/', $result->output);
    }

    public function testTheFormIsRefusedForAPaperOfAnotherJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(RVID + 1);

        $result = $this->affiliationsForm(self::PAPERID);

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
    }

    // ------------------------------------------------------------------
    // ORCID
    // ------------------------------------------------------------------

    /**
     * @param list<array{0: string, 1: string}>|null $authors [name, ORCID] of each author shown by the page
     */
    private function postOrcid(?string $csrfToken = null, bool $withCsrf = true, ?array $authors = null): DispatchResult
    {
        $request = $this->postRequest();
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        if ($withCsrf) {
            $request->setHeader('X-CSRF-Token', $csrfToken ?? $this->requestToken());
        }
        $authors ??= [['C. Hooley', ''], ['A. Author', '0000-0002-1825-0097']];
        $request->setRawBody(json_encode(['docid' => self::DOCID, 'authors' => $authors], JSON_THROW_ON_ERROR));

        return $this->dispatch(\PaperController::class, 'postorcidauthor', $request);
    }

    public function testPostOrcidRejectsMissingOrInvalidRequestToken(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        // The page holds a session token, which these requests do not send
        $this->requestToken();
        $expired = ['message' => Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE];

        $missing = $this->postOrcid(null, false);
        self::assertSame(403, $missing->statusCode());
        self::assertSame($expired, json_decode($missing->output, true));

        $invalid = $this->postOrcid('invalid-token', true);
        self::assertSame(403, $invalid->statusCode());
        self::assertSame($expired, json_decode($invalid->output, true));
        self::assertSame([['csrf_failed', 'missing'], ['csrf_failed', 'mismatch']], $this->loggedEvents());
        self::assertSame([], $this->db->updates());
    }

    public function testSecretarySavesTheOrcidOfAnAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        $this->postOrcid();

        self::assertCount(1, $this->authorUpdates());
        self::assertStringContainsString('0000-0002-1825-0097', (string)$this->authorUpdates()[0]['authors']);
    }

    public function testOrcidOfAnotherAuthorListSavesNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        // A former version whose authors were kept apart shows another list than the stored one
        $this->postOrcid(null, true, [['C. Hooley', '0000-0002-1825-0097']]);

        self::assertSame([], $this->authorUpdates());
    }

    public function testOrcidIsNotWrittenOverAuthorsChangedSinceTheyWereRead(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/FOR UPDATE/', [['idauthors' => 1, 'authors' => '{"0":{"fullname":"Written meanwhile"}}']]);
        $this->givenPaper();

        $this->postOrcid();

        self::assertSame([], $this->authorUpdates());
    }

    public function testOrcidOfAReorderedAuthorListSavesNothing(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper();

        // Same number of authors, but the page was loaded before a new version changed their order
        $this->postOrcid(null, true, [['A. Author', ''], ['C. Hooley', '0000-0002-1825-0097']]);

        self::assertSame([], $this->authorUpdates());
    }

    public function testOwnerSavesTheOrcidOfAnUnpublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID, Episciences_Paper::STATUS_ACCEPTED);

        $this->postOrcid();

        self::assertCount(1, $this->authorUpdates());
    }

    public function testOwnerCannotChangeTheOrcidOfAPublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID);

        $this->postOrcid();

        self::assertSame([], $this->db->updates());
    }

    public function testCopyEditorCannotChangeTheOrcid(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_COPY_EDITOR]);
        $this->givenPaper(RVID, 99, Episciences_Paper::STATUS_ACCEPTED);

        $this->postOrcid();

        self::assertSame([], $this->db->updates());
    }

    public function testUnsavedPaperWithoutDocidDoesNotCrashPermissionCheck(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $paper = new Episciences_Paper();
        $paper->setUid(self::UID);

        self::assertFalse($paper->isEditor(self::UID));
        self::assertSame([], $paper->getEditors());
        self::assertTrue($paper->isAllowedToEditAuthorsAndLinkedData());
    }

    public function testSecretaryWithConflictOfInterestSeesNoAuthorControls(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER, Episciences_Acl::ROLE_SECRETARY]);
        $paper = $this->createPartialMock(Episciences_Paper::class, ['isConflictDetectedForLoggedUser']);
        $paper->method('isConflictDetectedForLoggedUser')->willReturn(true);
        $paper->setUid(self::UID + 1);

        self::assertFalse($paper->isAllowedToEditAuthorsAndLinkedData());
    }

    public function testOwnerOfAnUnpublishedPaperKeepsAuthorControlsWhateverTheConflictAnswer(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $paper = $this->createPartialMock(Episciences_Paper::class, ['isConflictDetectedForLoggedUser']);
        $paper->expects(self::never())->method('isConflictDetectedForLoggedUser');
        $paper->setUid(self::UID);

        self::assertTrue($paper->isAllowedToEditAuthorsAndLinkedData());
    }

    // ------------------------------------------------------------------
    // Author controls displayed on an obsolete version
    // ------------------------------------------------------------------

    private function obsoleteVersion(int $uid): Episciences_Paper
    {
        return new Episciences_Paper([
            'DOCID' => self::DOCID - 1,
            'PAPERID' => self::PAPERID,
            'RVID' => RVID,
            'UID' => $uid,
            'STATUS' => Episciences_Paper::STATUS_OBSOLETE,
        ]);
    }

    public function testOwnerSeesNoAuthorControlsOnAnObsoleteVersionOfAPublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID);
        $obsoleteVersion = $this->obsoleteVersion(self::UID);

        self::assertTrue($obsoleteVersion->isAllowedToEditAuthorsAndLinkedData());
        self::assertFalse($obsoleteVersion->isAllowedToEditAuthorsOfLatestVersion());
    }

    public function testOwnerSeesTheAuthorControlsOnAnObsoleteVersionOfAnUnpublishedPaper(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID, Episciences_Paper::STATUS_ACCEPTED);

        self::assertTrue($this->obsoleteVersion(self::UID)->isAllowedToEditAuthorsOfLatestVersion());
    }
}
