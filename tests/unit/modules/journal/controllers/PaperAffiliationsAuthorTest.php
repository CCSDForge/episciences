<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

/**
 * Affiliations of the authors of a paper (getaffiliationsbyauthor, addaffiliationsauthor): a paper
 * of the current journal, the same permissions as the ORCID of its authors, and the request token.
 *
 * The actions run for real on programmed rows.
 */
final class PaperAffiliationsAuthorTest extends ControllerTestCase
{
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

    private function givenPaper(int $rvid = RVID, int $uid = 99): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::PAPERID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => $uid,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED,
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

    public function testOwnerSavesTheAffiliationsOfAnAuthor(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_MEMBER]);
        $this->givenPaper(RVID, self::UID);

        $this->saveAffiliations();

        self::assertCount(1, $this->authorUpdates());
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
    }

    public function testTheFormIsRefusedForAPaperOfAnotherJournal(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->givenPaper(RVID + 1);

        $result = $this->affiliationsForm(self::PAPERID);

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
    }
}
