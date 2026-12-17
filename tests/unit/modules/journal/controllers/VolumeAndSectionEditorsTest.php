<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 4) . '/unit/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Editors of the volumes and sections, volume file upload and volume / section pages.
 *
 * The actions run for real on programmed rows: each lookup answers only for the requested
 * volume or section of the current journal.
 */
final class VolumeAndSectionEditorsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int VID = 5;
    private const int SID = 7;
    private const int EDITOR_UID = 12;
    private const int GUEST_EDITOR_UID = 15;
    private const int MEMBER_UID = 31;

    private ?int $previousReviewId = null;

    protected function setUp(): void
    {
        $this->previousReviewId = Episciences_Review::getCurrentReviewId();
        Episciences_Review::setCurrentReviewId(RVID);
        self::loadController('journal', 'VolumeController');
        self::loadController('journal', 'SectionController');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    protected function tearDown(): void
    {
        Episciences_Review::setCurrentReviewId((int)$this->previousReviewId);
    }

    // ------------------------------------------------------------------
    // Programmed rows
    // ------------------------------------------------------------------

    private function givenVolumeOfTheJournal(): void
    {
        $this->db->respondTo('/FROM `VOLUME` WHERE/', static function (string $sql): array {
            $isRequested = preg_match("/\\(VID = '?" . self::VID . "'?\\)/", $sql) === 1 && str_contains($sql, '(RVID = ' . RVID . ')');

            return $isRequested ? [['VID' => self::VID, 'RVID' => RVID, 'POSITION' => 1, 'titles' => '{"en":"Volume"}']] : [];
        });
    }

    private function givenSectionOfTheJournal(): void
    {
        $this->db->respondTo('/FROM `SECTION` WHERE/', static function (string $sql): array {
            $isRequested = preg_match("/\\(SID = '?" . self::SID . "'?\\)/", $sql) === 1 && str_contains($sql, '(RVID = ' . RVID . ')');

            return $isRequested ? [['SID' => self::SID, 'RVID' => RVID, 'POSITION' => 1, 'titles' => '{"en":"Section"}']] : [];
        });
    }

    /**
     * Users of the current journal with an editorial role: an editor and a guest editor.
     * The lookup answers with the requested users among them.
     */
    private function givenJournalEditors(): void
    {
        $this->db->respondTo('/FROM `USER` AS `u`\s+INNER JOIN `USER_ROLES`/', static function (string $sql): array {
            if (!str_contains($sql, '(RVID = ' . RVID . ')') || preg_match('/\(u\.UID IN \(([^)]*)\)\)/', $sql, $matches) !== 1) {
                return [];
            }
            $requested = array_map('intval', array_map('trim', explode(',', str_replace("'", '', $matches[1]))));
            $editors = [];
            if (str_contains($sql, "'editor'")) {
                $editors[] = self::EDITOR_UID;
            }
            if (str_contains($sql, "'guest_editor'")) {
                $editors[] = self::GUEST_EDITOR_UID;
            }

            return array_map(
                static fn(int $uid): array => ['UID' => (string)$uid],
                array_values(array_intersect($editors, $requested))
            );
        });
    }

    /**
     * @return list<int> users assigned by the action
     */
    private function assignedUids(): array
    {
        $assignments = array_filter($this->db->inserts(), static fn(array $insert): bool => $insert['table'] === T_ASSIGNMENTS);

        return array_values(array_map(static fn(array $insert): int => (int)$insert['values']['UID'], $assignments));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function saveEditors(string $controller, array $post, bool $withRequestToken = true): DispatchResult
    {
        return $this->dispatch($controller, 'saveeditors', $this->xhrPostRequest($post, $withRequestToken));
    }

    // ------------------------------------------------------------------
    // Volume editors
    // ------------------------------------------------------------------

    public function testVolumeEditorsAreAssignedAmongTheJournalEditors(): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => (string)self::VID, 'editors' => [(string)self::EDITOR_UID, (string)self::GUEST_EDITOR_UID]]);

        self::assertSame('1', $result->output);
        self::assertSame([self::EDITOR_UID, self::GUEST_EDITOR_UID], $this->assignedUids());
        $vids = array_map(static fn(array $insert): mixed => $insert['values']['ITEMID'] ?? null, $this->db->inserts());
        self::assertSame([self::VID, self::VID], $vids);
    }

    public function testVolumeEditorsAreAUserWithAnEditorialRoleInTheJournal(): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => (string)self::VID, 'editors' => [(string)self::EDITOR_UID, (string)self::MEMBER_UID]]);

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    /**
     * @param mixed $editors
     */
    #[DataProvider('malformedEditorsProvider')]
    public function testVolumeEditorsMustBePositiveIntegers(mixed $editors): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => (string)self::VID, 'editors' => $editors]);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedEditorsProvider(): array
    {
        return [
            'not a list' => ['12'],
            'not a positive integer' => [['12abc']],
            'zero' => [['0']],
            'negative' => [['-12']],
            'nested array' => [[['12']]],
        ];
    }

    /**
     * @param mixed $vid
     */
    #[DataProvider('malformedIdProvider')]
    public function testVolumeOfTheEditorsMustBeAPositiveInteger(mixed $vid): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => $vid, 'editors' => [(string)self::EDITOR_UID]]);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], preg_grep('/FROM `VOLUME`/', $this->db->selects()));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedIdProvider(): array
    {
        return [
            'array value' => [['5']],
            'not a positive integer' => ['5abc'],
            'exponent' => ['5e0'],
        ];
    }

    public function testEditorsOfAVolumeOutsideTheJournalAreNotFound(): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => '99', 'editors' => [(string)self::EDITOR_UID]]);

        self::assertSame(404, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal', 99]], $this->loggedEvents('reason', 'vid'));
    }

    public function testVolumeEditorsAreSavedFromAPostWithTheRequestToken(): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\VolumeController::class, ['vid' => (string)self::VID, 'editors' => [(string)self::EDITOR_UID]], false);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
    }

    public function testVolumeEditorsAreListedForAVolumeOfTheJournal(): void
    {
        $this->givenVolumeOfTheJournal();

        $result = $this->dispatch(\VolumeController::class, 'displayeditors', $this->xhrPostRequest(['vid' => '99']));

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal']], $this->loggedEvents());
    }

    public function testListedVolumeEditorsNeedAPositiveVolumeId(): void
    {
        $result = $this->dispatch(\VolumeController::class, 'displayeditors', $this->xhrPostRequest(['vid' => ['5']]));

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->queries());
    }

    // ------------------------------------------------------------------
    // Section editors
    // ------------------------------------------------------------------

    public function testSectionEditorsAreAssignedAmongTheJournalEditors(): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\SectionController::class, ['sid' => (string)self::SID, 'editors' => [(string)self::EDITOR_UID]]);

        self::assertSame('1', $result->output);
        self::assertSame([self::EDITOR_UID], $this->assignedUids());
    }

    public function testSectionEditorsAreEditorsOfTheJournal(): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        // Guest editors are offered for volumes only
        $result = $this->saveEditors(\SectionController::class, ['sid' => (string)self::SID, 'editors' => [(string)self::GUEST_EDITOR_UID]]);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
    }

    /**
     * @param mixed $editors
     */
    #[DataProvider('malformedEditorsProvider')]
    public function testSectionEditorsMustBePositiveIntegers(mixed $editors): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\SectionController::class, ['sid' => (string)self::SID, 'editors' => $editors]);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
    }

    /**
     * @param mixed $sid
     */
    #[DataProvider('malformedIdProvider')]
    public function testSectionOfTheEditorsMustBeAPositiveInteger(mixed $sid): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\SectionController::class, ['sid' => $sid, 'editors' => [(string)self::EDITOR_UID]]);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], preg_grep('/FROM `SECTION`/', $this->db->selects()));
    }

    public function testEditorsOfASectionOutsideTheJournalAreNotFound(): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\SectionController::class, ['sid' => '99', 'editors' => [(string)self::EDITOR_UID]]);

        self::assertSame(404, $result->statusCode());
        self::assertSame([], $this->db->inserts());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'section_not_in_journal', 99]], $this->loggedEvents('reason', 'sid'));
    }

    public function testSectionEditorsAreSavedFromAPostWithTheRequestToken(): void
    {
        $this->givenSectionOfTheJournal();
        $this->givenJournalEditors();

        $result = $this->saveEditors(\SectionController::class, ['sid' => (string)self::SID, 'editors' => [(string)self::EDITOR_UID]], false);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->inserts());
    }

    public function testSectionEditorsAreListedForASectionOfTheJournal(): void
    {
        $this->givenSectionOfTheJournal();

        $result = $this->dispatch(\SectionController::class, 'displayeditors', $this->xhrPostRequest(['sid' => '99']));

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'section_not_in_journal']], $this->loggedEvents());
    }

    public function testListedSectionEditorsNeedAPositiveSectionId(): void
    {
        $result = $this->dispatch(\SectionController::class, 'displayeditors', $this->xhrPostRequest(['sid' => '7abc']));

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->db->queries());
    }

    // ------------------------------------------------------------------
    // Editors forms
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{class-string<\Zend_Controller_Action>, string, string}>
     */
    public static function editorsFormProvider(): array
    {
        return [
            'volume' => [\VolumeController::class, 'vid', 'volume_not_in_journal'],
            'section' => [\SectionController::class, 'sid', 'section_not_in_journal'],
        ];
    }

    /**
     * @param class-string<\Zend_Controller_Action> $controller
     * @param array<string, mixed> $post
     * @param bool|null $isLayoutEnabled set to whether the page layout is still enabled after the action
     */
    private function dispatchEditorsForm(string $controller, array $post, ?bool &$isLayoutEnabled = null): DispatchResult
    {
        $layout = \Zend_Controller_Action_HelperBroker::getStaticHelper('Layout')->getLayoutInstance();
        $wasEnabled = $layout->isEnabled();
        $layout->enableLayout();
        try {
            $result = $this->dispatch($controller, 'editorsform', $this->xhrPostRequest($post));
            $isLayoutEnabled = $layout->isEnabled();
        } finally {
            $wasEnabled ? $layout->enableLayout() : $layout->disableLayout();
        }

        return $result;
    }

    /**
     * @param class-string<\Zend_Controller_Action> $controller
     */
    #[DataProvider('editorsFormProvider')]
    public function testEditorsFormIsShownForAnItemOfTheJournalOnly(string $controller, string $key, string $reason): void
    {
        $this->givenVolumeOfTheJournal();
        $this->givenSectionOfTheJournal();

        $result = $this->dispatchEditorsForm($controller, [$key => '99'], $isLayoutEnabled);

        self::assertSame(404, $result->statusCode());
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, $reason, 99]], $this->loggedEvents('reason', $key));
        self::assertFalse($isLayoutEnabled);
    }

    /**
     * @param class-string<\Zend_Controller_Action> $controller
     */
    #[DataProvider('editorsFormProvider')]
    public function testEditorsFormNeedsAPositiveId(string $controller, string $key): void
    {
        foreach ([['5'], '5abc', '5e0', ''] as $id) {
            $result = $this->dispatchEditorsForm($controller, [$key => $id], $isLayoutEnabled);

            self::assertSame(403, $result->statusCode(), var_export($id, true));
            self::assertFalse($isLayoutEnabled);
        }
        self::assertSame([], $this->db->queries());
    }

    // ------------------------------------------------------------------
    // Volume file upload
    // ------------------------------------------------------------------

    public function testVolumeFileIsUploadedWithAPost(): void
    {
        $result = $this->dispatch(\VolumeController::class, 'addfile', $this->getRequest());

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
    }

    public function testVolumeFileIsNotUploadedFromAGetWithTheRequestToken(): void
    {
        $request = $this->getRequest();
        $request->setHeader('X-CSRF-Token', $this->requestToken());

        $result = $this->dispatch(\VolumeController::class, 'addfile', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
    }

    public function testVolumeFileIsUploadedWithTheRequestToken(): void
    {
        $result = $this->dispatch(\VolumeController::class, 'addfile', $this->xhrPostRequest());

        // The upload script shows the message: the page must be reloaded to get a new token
        self::assertSame(403, $result->statusCode());
        self::assertSame(['error' => 1, 'message' => 'Jeton de sécurité invalide, veuillez recharger la page.'], json_decode($result->output, true));
    }

    public function testVolumeFileWithTheRequestTokenIsChecked(): void
    {
        $result = $this->dispatch(\VolumeController::class, 'addfile', $this->xhrPostRequest([], true));

        // No file was sent: the upload check answers
        self::assertSame(422, $result->statusCode());
    }

    // ------------------------------------------------------------------
    // Volume and section pages
    // ------------------------------------------------------------------

    /**
     * @param mixed $id
     */
    #[DataProvider('malformedIdProvider')]
    public function testVolumePageNeedsAPositiveVolumeId(mixed $id): void
    {
        $result = $this->dispatch(\VolumeController::class, 'view', $this->getRequest([], ['id' => $id]));

        self::assertSame('/browse/volumes', $result->redirectUrl());
        self::assertSame([], $this->db->queries());
    }

    /**
     * @param mixed $id
     */
    #[DataProvider('malformedIdProvider')]
    public function testSectionPageNeedsAPositiveSectionId(mixed $id): void
    {
        $result = $this->dispatch(\SectionController::class, 'view', $this->getRequest([], ['id' => $id]));

        self::assertSame('/browse/section', $result->redirectUrl());
        self::assertSame([], $this->db->queries());
    }

    public function testVolumePageOfAVolumeOutsideTheJournalSendsBackToTheVolumes(): void
    {
        $this->givenVolumeOfTheJournal();

        $result = $this->dispatch(\VolumeController::class, 'view', $this->getRequest([], ['id' => '99']));

        self::assertSame('/browse/volumes', $result->redirectUrl());
    }
}
