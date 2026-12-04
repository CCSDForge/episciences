<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Submit\Checklist\ChecklistProvider;
use Episciences\Submit\Checklist\ChecklistRepository;
use Episciences\Submit\Checklist\ChecklistValidator;
use Episciences\Submit\Checklist\DefaultChecklist;
use Episciences_Acl;
use SubmissionchecklistController;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\ResponseSent;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;

/**
 * Journal settings > Submission checklist: default list with a closed editor, Save (first save
 * creates the journal list), back to the default list (list saved empty or identical to it).
 *
 * Stored rows are programmed on the recording adapter; writes are recorded, nothing is executed.
 */
final class SubmissionchecklistControllerTest extends ControllerTestCase
{
    private const PAGE_URL = '/submissionchecklist/index';
    private const DEFAULT_JSON = '{"version":1,"items":[{"key":"c_00000a","labels":{"en":"Default EN","fr":"Default FR"}}]}';
    private const JOURNAL_JSON = '{"version":1,"items":[{"key":"c_00000b","labels":{"en":"Journal EN","fr":"Journal FR"}}]}';

    /** @var array<int, string> VALUE of the submissionChecklist rows, by RVID */
    private array $stored = [];

    private ?SubmissionchecklistController $controller = null;

    /** @var array{0: mixed}|null languages of the registry before givenJournalLanguages() (wrapped: null when not changed, [null] when not registered) */
    private ?array $previousLanguages = null;

    protected function setUp(): void
    {
        self::loadController('journal', 'SubmissionchecklistController');

        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }

        $this->db->respondTo('/FROM `REVIEW_SETTING`/', function (string $sql): array {
            preg_match('/RVID = (\d+)/', $sql, $match);
            $value = $this->stored[(int)($match[1] ?? -1)] ?? null;

            return $value === null ? [] : [['VALUE' => $value]];
        });

        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        // The flash messages are kept for the whole PHPUnit process: drop those left by other tests
        foreach (['success', 'error'] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousLanguages !== null) {
            if ($this->previousLanguages[0] !== null) {
                Zend_Registry::set('languages', $this->previousLanguages[0]);
            } else {
                Zend_Registry::getInstance()->offsetUnset('languages');
            }
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Page
    // ------------------------------------------------------------------

    public function testJournalWithoutOwnListSeesTheDefaultListAndAClosedEditor(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $this->runAction('index', $this->getRequest());

        self::assertFalse($this->view('isCustomised'));
        self::assertFalse($this->view('editorOpen'));
        self::assertSame(['Default EN'], array_map(static fn($item) => $item->getLabel('en'), $this->view('listItems')));
        // The editor starts from the default list, keys included
        self::assertSame([['key' => 'c_00000a', 'labels' => ['en' => 'Default EN', 'fr' => 'Default FR']]], $this->view('rows'));
        self::assertSame(['save'], array_keys($this->view('tokens')));
        $this->assertNothingWritten();
    }

    public function testCustomisedJournalSeesItsListAndAClosedEditor(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('index', $this->getRequest());

        self::assertTrue($this->view('isCustomised'));
        // The journal list is shown read-only; "Edit" opens the editor
        self::assertFalse($this->view('editorOpen'));
        self::assertSame(['Journal EN'], array_map(static fn($item) => $item->getLabel('en'), $this->view('listItems')));
        self::assertSame([['key' => 'c_00000b', 'labels' => ['en' => 'Journal EN', 'fr' => 'Journal FR']]], $this->view('rows'));
    }

    public function testItemWithInvalidKeyIsNotShownInTheEditor(): void
    {
        // Edited by hand in SQL: shown in the editor, its key would be refused on every save
        $this->stored[RVID] = '{"version":1,"items":[{"key":"bad","labels":{"en":"Bad","fr":"Bad FR"}},'
            . '{"key":"c_00000b","labels":{"en":"Journal EN","fr":"Journal FR"}}]}';

        $this->runAction('index', $this->getRequest());

        self::assertSame([['key' => 'c_00000b', 'labels' => ['en' => 'Journal EN', 'fr' => 'Journal FR']]], $this->view('rows'));
    }

    // ------------------------------------------------------------------
    // Save
    // ------------------------------------------------------------------

    public function testFirstSaveCreatesTheJournalListAndKeepsTheDefaultKeys(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000a', 'en' => 'Changed EN', 'fr' => 'Changed FR'],
            ['key' => '', 'en' => 'Added EN', 'fr' => 'Added FR'],
        ]));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $inserts = $this->inserts();
        self::assertCount(1, $inserts);
        self::assertSame(RVID, $inserts[0][1]['RVID']);
        $saved = json_decode((string)$inserts[0][1]['VALUE'], true);
        self::assertSame('c_00000a', $saved['items'][0]['key']);
        self::assertSame('Changed EN', $saved['items'][0]['labels']['en']);
        self::assertMatchesRegularExpression(ChecklistValidator::KEY_PATTERN, $saved['items'][1]['key']);
        self::assertArrayNotHasKey('required', $saved['items'][1]);
        self::assertNotEmpty($this->flash('success'));
    }

    public function testSaveOverAnEmptyStoredListKeepsTheDefaultKeys(): void
    {
        // A journal row without any checkbox: the page shows the default list, the save checks
        // the posted keys against it too
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;
        $this->stored[RVID] = '{"version":1,"items":[]}';

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000a', 'en' => 'Edited EN', 'fr' => 'Default FR'],
        ]));

        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(
            '{"version":1,"items":[{"key":"c_00000a","labels":{"en":"Edited EN","fr":"Default FR"}}]}',
            $updates[0]['values']['VALUE']
        );
    }

    public function testFirstSaveWithoutStoredDefaultAcceptsNewCheckboxes(): void
    {
        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => '', 'en' => 'EN', 'fr' => 'FR'],
        ]));

        self::assertCount(1, $this->inserts());
    }

    public function testValidListUpdatesTheJournalRow(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => ' Edited EN ', 'fr' => 'Moins de <30 pages, p<0.05'],
            ['key' => '', 'en' => '', 'fr' => ''],
        ]));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $updates = $this->db->updates();
        self::assertCount(1, $updates);
        self::assertSame(
            '{"version":1,"items":[{"key":"c_00000b","labels":{"en":"Edited EN","fr":"Moins de <30 pages, p<0.05"}}]}',
            $updates[0]['values']['VALUE']
        );
    }

    public function testListWithErrorsIsShownAgainInAnOpenEditorAndNotSaved(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000a', 'en' => 'Edited EN', 'fr' => ''],
        ]));

        $this->assertNothingWritten();
        self::assertSame([['message' => 'The French text is required', 'item' => 1]], $this->view('errors'));
        self::assertSame('Edited EN', $this->view('rows')[0]['labels']['en']);
        self::assertFalse($this->view('isCustomised'));
        self::assertTrue($this->view('editorOpen'));
    }

    public function testKeyMissingFromTheSavedListIsSavedAsANewStatement(): void
    {
        // The editor was opened on the journal list (c_00000b), then the list was reset in another
        // tab: the saved list is now the default one (c_00000a)
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => 'Typed EN', 'fr' => 'Typed FR'],
        ]));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $inserts = $this->inserts();
        self::assertCount(1, $inserts);
        $saved = json_decode((string)$inserts[0][1]['VALUE'], true);
        self::assertCount(1, $saved['items']);
        self::assertMatchesRegularExpression(ChecklistValidator::KEY_PATTERN, $saved['items'][0]['key']);
        self::assertSame(['en' => 'Typed EN', 'fr' => 'Typed FR'], $saved['items'][0]['labels']);
    }

    public function testInvalidUtf8IsReportedOnItsRow(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => 'Valid EN', 'fr' => 'Valid FR'],
            // "é" in Latin-1 (one byte 0xE9): not valid UTF-8
            ['key' => '', 'en' => 'Valid EN', 'fr' => "Donn\xE9es"],
        ]));

        $this->assertNothingWritten();
        self::assertSame(
            [['message' => 'The French text contains invalid characters', 'item' => 2]],
            $this->view('errors')
        );
    }

    public function testLineBreaksAreNotCountedInTheLength(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;
        $max = ChecklistValidator::MAX_LABEL_LENGTH;
        // At the limit once the line breaks are removed
        $atTheLimit = str_repeat('a', $max - 2) . "\r\n" . 'bb';

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => $atTheLimit, 'fr' => 'FR'],
            ['key' => '', 'en' => str_repeat('a', $max) . "\nb", 'fr' => 'FR'],
        ]));

        // Only the second text is too long
        $this->assertNothingWritten();
        self::assertSame(
            [['message' => 'The English text is too long', 'item' => 2]],
            $this->view('errors')
        );
    }

    public function testLinkThatIsNotHttpIsReportedOnItsRow(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => 'See [rules](https://journal.example.org)', 'fr' => 'Voir [règles](https://journal.example.org)'],
            ['key' => '', 'en' => 'Click [here](javascript:alert(1))', 'fr' => 'Valid FR'],
        ]));

        $this->assertNothingWritten();
        self::assertSame(
            [['message' => 'English text: each link needs a full address starting with http:// or https://', 'item' => 2]],
            $this->view('errors')
        );
    }

    public function testMalformedKeyIsRefused(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'disclaimer1', 'en' => 'EN', 'fr' => 'FR'],
        ]));

        $this->assertNothingWritten();
        self::assertSame(
            [['message' => ChecklistValidator::ERROR_INVALID_KEY, 'item' => 1]],
            $this->view('errors')
        );
    }

    public function testSaveWithExpiredTokenKeepsTheTypedTexts(): void
    {
        // Token expired, or replaced by opening the page again in another tab
        $result = $this->runAction('save', $this->postRequest([
            SubmissionchecklistController::TOKEN_SAVE => 'expired',
            'items' => [['key' => '', 'en' => 'Typed EN', 'fr' => 'Typed FR']],
        ]));

        $this->assertNothingWritten();
        self::assertNull($result->redirectUrl());
        self::assertSame(
            [['message' => SubmissionchecklistController::ERROR_EXPIRED, 'item' => null]],
            $this->view('errors')
        );
        self::assertSame([['key' => null, 'labels' => ['en' => 'Typed EN', 'fr' => 'Typed FR']]], $this->view('rows'));
        self::assertTrue($this->view('editorOpen'));
        // A fresh token: the next "Save" works
        self::assertNotEmpty($this->view('tokens')['save']['value']);
    }

    public function testSaveByGetChangesNothing(): void
    {
        $result = $this->runAction('save', $this->getRequest());

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Back to the default list: list saved empty, or identical to the default list
    // ------------------------------------------------------------------

    public function testEmptyListDeletesOnlyTheJournalRow(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;
        $this->stored[RVID] = self::JOURNAL_JSON;

        // Every block deleted: no "items" posted at all
        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $this->assertOnlyTheJournalRowDeleted();
        self::assertSame([SubmissionchecklistController::MSG_BACK_TO_DEFAULT], $this->flash('success'));
    }

    public function testEveryTextEmptiedDeletesTheJournalRow(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => '  ', 'fr' => ''],
        ]));

        $this->assertOnlyTheJournalRowDeleted();
        self::assertSame([SubmissionchecklistController::MSG_BACK_TO_DEFAULT], $this->flash('success'));
    }

    public function testListIdenticalToTheDefaultListDeletesTheJournalRow(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;
        $this->stored[RVID] = self::JOURNAL_JSON;

        // Texts typed again in a new block (no key), spaces around them: same list for the authors
        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => '', 'en' => ' Default EN ', 'fr' => 'Default FR'],
        ]));

        $this->assertOnlyTheJournalRowDeleted();
        self::assertSame([SubmissionchecklistController::MSG_BACK_TO_DEFAULT], $this->flash('success'));
    }

    public function testDefaultListSavedUnchangedIsNotCopiedIntoTheJournal(): void
    {
        // "Customise", then "Save" without any change: the journal keeps following the default list
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000a', 'en' => 'Default EN', 'fr' => 'Default FR'],
        ]));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([SubmissionchecklistController::MSG_STILL_DEFAULT], $this->flash('success'));
    }

    public function testDefaultTextsInAnotherOrderAreTheJournalList(): void
    {
        $this->stored[ChecklistProvider::DEFAULT_RVID] = '{"version":1,"items":['
            . '{"key":"c_00000a","labels":{"en":"A","fr":"A FR"}},{"key":"c_00000c","labels":{"en":"C","fr":"C FR"}}]}';

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000c', 'en' => 'C', 'fr' => 'C FR'],
            ['key' => 'c_00000a', 'en' => 'A', 'fr' => 'A FR'],
        ]));

        self::assertCount(1, $this->inserts());
        self::assertSame([], $this->db->deletes());
        self::assertSame([SubmissionchecklistController::MSG_SAVED], $this->flash('success'));
    }

    public function testListIdenticalToTheCodeDefaultDeletesTheJournalRow(): void
    {
        // No stored default list: the code texts (DefaultChecklist) are the default list
        $this->stored[RVID] = self::JOURNAL_JSON;
        $default = (new DefaultChecklist())->toPrefill();

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, array_map(
            static fn($item): array => ['key' => '', 'en' => $item->labels['en'], 'fr' => $item->labels['fr']],
            $default
        )));

        $this->assertOnlyTheJournalRowDeleted();
    }

    public function testEmptyListWithExpiredTokenDeletesNothing(): void
    {
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->postRequest([SubmissionchecklistController::TOKEN_SAVE => 'forged']));

        $this->assertNothingWritten();
        self::assertTrue($this->view('editorOpen'));
    }

    // ------------------------------------------------------------------
    // Journal in one language
    // ------------------------------------------------------------------

    public function testAJournalInFrenchOnlySeesTheFrenchTextsInTheEditor(): void
    {
        $this->givenJournalLanguages(['fr']);
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        $this->runAction('index', $this->getRequest());

        self::assertSame(['fr'], $this->view('locales'));
    }

    public function testAJournalWithBothLanguagesSeesBothTexts(): void
    {
        $this->givenJournalLanguages(['fr', 'en']);

        $this->runAction('index', $this->getRequest());

        self::assertSame(['en', 'fr'], $this->view('locales'));
    }

    public function testAJournalInFrenchOnlySavesItsListWithoutEnglishTexts(): void
    {
        $this->givenJournalLanguages(['fr']);
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;

        // the editor does not post the English texts
        $result = $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000a', 'fr' => 'Changed FR'],
        ]));

        self::assertSame(self::PAGE_URL, $result->redirectUrl());
        $inserts = $this->inserts();
        self::assertCount(1, $inserts);
        $saved = json_decode((string)$inserts[0][1]['VALUE'], true);
        self::assertSame(['en' => '', 'fr' => 'Changed FR'], $saved['items'][0]['labels']);
        self::assertSame([SubmissionchecklistController::MSG_SAVED], $this->flash('success'));
    }

    public function testAJournalInFrenchOnlyMustTypeTheFrenchText(): void
    {
        $this->givenJournalLanguages(['fr']);
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => 'c_00000b', 'en' => 'Journal EN', 'fr' => ''],
        ]));

        $this->assertNothingWritten();
        self::assertSame([['message' => ChecklistValidator::ERROR_LABEL_REQUIRED['fr'], 'item' => 1]], $this->view('errors'));
    }

    /**
     * The French texts of the default list saved unchanged: the journal keeps following the
     * default list, its English texts included.
     */
    public function testAJournalInFrenchOnlySavingTheDefaultFrenchTextsStaysOnTheDefaultList(): void
    {
        $this->givenJournalLanguages(['fr']);
        $this->stored[ChecklistProvider::DEFAULT_RVID] = self::DEFAULT_JSON;
        $this->stored[RVID] = self::JOURNAL_JSON;

        $this->runAction('save', $this->post(SubmissionchecklistController::TOKEN_SAVE, [
            ['key' => '', 'fr' => 'Default FR'],
        ]));

        $this->assertOnlyTheJournalRowDeleted();
        self::assertSame([SubmissionchecklistController::MSG_BACK_TO_DEFAULT], $this->flash('success'));
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Runs the action and keeps the controller, to read the view variables afterwards.
     */
    private function runAction(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        $request->setActionName($action)->setControllerName('submissionchecklist');
        $response = new Zend_Controller_Response_HttpTestCase();
        Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
        $this->controller = new SubmissionchecklistController($request, $response);
        $stopped = false;

        ob_start();
        try {
            $this->controller->{$action . 'Action'}();
        } catch (ResponseSent) {
            $stopped = true;
        } finally {
            $output = (string)ob_get_clean();
        }

        return new DispatchResult($response, $output, $stopped);
    }

    /**
     * POST with the valid form token of $tokenName and the editor rows.
     *
     * @param list<array<string, string>> $items
     */
    private function post(string $tokenName, array $items = []): Zend_Controller_Request_HttpTestCase
    {
        return $this->postRequest($this->formToken($tokenName) + ['items' => $items]);
    }

    /**
     * Interface languages of the journal (Site web > Général), as set by Episciences_Translation_Plugin.
     *
     * @param list<string> $languages
     */
    private function givenJournalLanguages(array $languages): void
    {
        $this->previousLanguages ??= [Zend_Registry::isRegistered('languages') ? Zend_Registry::get('languages') : null];
        Zend_Registry::set('languages', $languages);
    }

    private function view(string $name): mixed
    {
        self::assertNotNull($this->controller);

        return $this->controller->view->{$name};
    }

    /**
     * @return list<string>
     */
    private function flash(string $namespace): array
    {
        self::assertNotNull($this->controller);

        return $this->controller->getHelper('FlashMessenger')->setNamespace($namespace)->getCurrentMessages();
    }

    /**
     * @return list<array{0: mixed, 1: array<string, mixed>}>
     */
    private function inserts(): array
    {
        return array_map(static fn(array $insert): array => [$insert['table'], $insert['values']], $this->db->inserts());
    }

    private function assertOnlyTheJournalRowDeleted(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame(
            [[T_REVIEW_SETTINGS, ['RVID = ?' => RVID, 'SETTING = ?' => ChecklistRepository::SETTING]]],
            array_map(static fn(array $delete): array => [$delete['table'], $delete['where']], $this->db->deletes())
        );
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }
}
