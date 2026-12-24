<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratemailController;
use Ccsd_View_Helper_Message;
use DOMDocument;
use DOMXPath;
use Episciences\Mail\TemplateVariantManager;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Request_HttpTestCase;
use Zend_Layout;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Variants of the refusal template: form, creation, change, deletion and display in the list of templates.
 */
final class AdministratemailVariantsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int REFUSAL = 60;
    private const int ACCEPTANCE = 61;
    private const int OTHER_JOURNAL_TEMPLATE = 62;
    private const int VARIANT = 81;

    private int $variantCount = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratemailController');

        // Defined by the web entry point only
        foreach (['VENDOR_TINYMCE_JQUERY', 'VENDOR_TINYMCE', 'TINYMCE_DIR'] as $constant) {
            defined($constant) || define($constant, '/tinymce/');
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en', 'fr']);
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'en', 'disableNotices' => true]));
        $_SESSION['FlashMessenger'] = [];
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $rows = [
            self::REFUSAL => self::row(self::REFUSAL, 'paper_refused'),
            self::ACCEPTANCE => self::row(self::ACCEPTANCE, 'paper_accepted'),
            self::OTHER_JOURNAL_TEMPLATE => self::row(self::OTHER_JOURNAL_TEMPLATE, 'custom_paper_refused', self::REFUSAL, RVID + 1),
            self::VARIANT => self::row(self::VARIANT, 'custom_paper_refused_v81', self::REFUSAL, RVID, true),
        ];
        // Variants of the journal
        $this->db->respondTo('/IS_VARIANT = 1/', fn(): array => array_map(
            static fn(int $id): array => self::row($id, 'custom_paper_refused_v' . $id, self::REFUSAL, RVID, true),
            $this->variantCount === 0 ? [] : range(1, $this->variantCount)
        ));
        // Lookups by id, limited to the journal as the conditions of the query are
        $this->db->respondTo('/\(ID = \d+\)/', static function (string $sql) use ($rows): array {
            preg_match('/\(ID = (\d+)\)/', $sql, $matches);
            $row = $rows[(int)($matches[1] ?? 0)] ?? null;
            if ($row === null || ($row['RVID'] !== null && $row['RVID'] !== RVID)) {
                return [];
            }

            return str_contains($sql, 'PARENTID > 0') && $row['PARENTID'] === null ? [] : [$row];
        });
        $this->db->respondTo("/`KEY` = 'paper_refused'/", [$rows[self::REFUSAL]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(int $id, string $key, ?int $parentId = null, ?int $rvid = null, bool $isVariant = false): array
    {
        return [
            'ID' => $id, 'PARENTID' => $parentId, 'IS_VARIANT' => (int)$isVariant, 'RVID' => $rvid, 'RVCODE' => $rvid === null ? null : RVCODE,
            'KEY' => $key, 'TYPE' => 'paper_final_decision', 'REFUSAL_TYPE' => $isVariant ? 'desk_reject' : null, 'POSITION' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function validPost(): array
    {
        return [
            'refusal_type' => 'desk_reject',
            'en' => ['name' => 'Out of scope', 'subject' => 'Your article', 'body' => '<p>Dear author</p>'],
            'fr' => ['name' => 'Hors périmètre', 'subject' => 'Votre article', 'body' => '<p>Bonjour</p>'],
        ];
    }

    /**
     * The translation folder of the journal does not exist in the tests: the file writes fail
     */
    private function send(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        set_error_handler(static fn(): bool => true, E_USER_NOTICE | E_WARNING | E_NOTICE | E_USER_WARNING);
        try {
            return $this->dispatch(AdministratemailController::class, $action, $request);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function write(string $action, array $post, mixed $id, bool $withRequestToken = true): DispatchResult
    {
        $request = $this->postRequest($post, $withRequestToken);
        $request->setQuery(['id' => $id]);

        return $this->send($action, $request);
    }

    /**
     * @return list<string>
     */
    private static function messages(string $namespace = Ccsd_View_Helper_Message::MSG_ERROR): array
    {
        return array_values(Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')->setNamespace($namespace)->getCurrentMessages());
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    // ------------------------------------------------------------------
    // Creation form
    // ------------------------------------------------------------------

    public function testCreationFormIsAnEmptyChoiceSentToTheCreationAction(): void
    {
        $result = $this->send('addvariant', $this->xhrPostRequest(['id' => (string)self::REFUSAL]));

        self::assertSame(200, $result->statusCode());
        $form = $result->view?->form;
        self::assertInstanceOf(\Zend_Form::class, $form);
        self::assertSame('/administratemail/savevariant?id=' . self::REFUSAL, $form->getAction());
        self::assertSame('', $form->getElement('refusal_type')?->getValue());
        self::assertSame('', $form->getSubForm('en')?->getElement('name')?->getValue());
        self::assertFalse($result->view?->isLimitReached);
        $this->assertNothingWritten();
    }

    public function testCreationFormTellsThatTheLimitIsReached(): void
    {
        $this->variantCount = TemplateVariantManager::MAX_VARIANTS;

        $result = $this->send('addvariant', $this->xhrPostRequest(['id' => (string)self::REFUSAL]));

        self::assertTrue($result->view?->isLimitReached);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedParents(): array
    {
        return [
            'unknown template' => ['999'],
            'template of another journal' => [(string)self::OTHER_JOURNAL_TEMPLATE],
            'template without variants' => [(string)self::ACCEPTANCE],
            'variant' => [(string)self::VARIANT],
            'not a number' => ['60abc'],
            'array' => [['60']],
            'empty' => [''],
        ];
    }

    #[DataProvider('refusedParents')]
    public function testVariantIsOnlyAddedToTheDefaultRefusalTemplate(mixed $id): void
    {
        $form = $this->send('addvariant', $this->xhrPostRequest(['id' => $id]));
        self::assertSame(404, $form->statusCode());
        self::assertContains([AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal'], $this->loggedEvents());

        $creation = $this->write('savevariant', self::validPost(), $id);
        self::assertStringEndsWith('/administratemail/templates', (string)$creation->redirectUrl());
        self::assertSame(["Les modifications n'ont pas abouti !"], self::messages());
        $this->assertNothingWritten();
    }

    public function testCreationFormAnswersOnlyThePageScript(): void
    {
        self::assertSame(403, $this->send('addvariant', $this->postRequest(['id' => (string)self::REFUSAL]))->statusCode());
        self::assertSame([], $this->db->selects());
    }

    public function testVariantsAreManagedByTheUsersWhoEditTheTemplates(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
        Zend_Registry::set('reviewSettings', []);

        self::assertSame(403, $this->send('addvariant', $this->xhrPostRequest(['id' => (string)self::REFUSAL]))->statusCode());
        self::assertStringEndsWith('/error/deny', (string)$this->write('savevariant', self::validPost(), (string)self::REFUSAL)->redirectUrl());
        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Creation
    // ------------------------------------------------------------------

    public function testCreationRequiresTheRequestToken(): void
    {
        $this->write('savevariant', self::validPost(), (string)self::REFUSAL, false);

        self::assertSame([], $this->db->selects());
        $this->assertNothingWritten();
    }

    public function testCreationBelongsToTheCurrentJournal(): void
    {
        // Fields of the row are not read from the request
        $request = $this->postRequest(self::validPost(), true);
        $request->setQuery(['id' => (string)self::REFUSAL, 'rvid' => (string)(RVID + 1), 'key' => 'paper_accepted']);

        $this->send('savevariant', $request);

        $values = $this->db->inserts()[0]['values'];
        self::assertSame(RVID, $values['RVID']);
        self::assertSame(RVCODE, $values['RVCODE']);
        self::assertSame(self::REFUSAL, $values['PARENTID']);
        self::assertSame('desk_reject', $values['REFUSAL_TYPE']);
        // The files cannot be written here: the creation is cancelled and reported
        self::assertSame(['begin', 'rollback'], $this->db->transactions());
        self::assertSame(["Les modifications n'ont pas abouti !"], self::messages());
    }

    public function testCreationAboveTheLimitIsRefused(): void
    {
        $this->variantCount = TemplateVariantManager::MAX_VARIANTS;

        $this->write('savevariant', self::validPost(), (string)self::REFUSAL);

        self::assertStringStartsWith('Le nombre maximal de variantes est atteint', self::messages()[0]);
        $this->assertNothingWritten();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function incompleteVariants(): array
    {
        $valid = self::validPost();

        return [
            'no type' => [array_diff_key($valid, ['refusal_type' => 1])],
            'empty type' => [['refusal_type' => ''] + $valid],
            'unknown type' => [['refusal_type' => 'forged'] + $valid],
            'type given as an array' => [['refusal_type' => ['desk_reject']] + $valid],
            'missing language' => [array_diff_key($valid, ['fr' => 1])],
            'empty name' => [['fr' => ['name' => ' '] + $valid['fr']] + $valid],
            'emptied editor' => [['fr' => ['body' => '<p>&nbsp;</p>'] + $valid['fr']] + $valid],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('incompleteVariants')]
    public function testVariantHasATypeAndItsTextsInEveryLanguage(array $post): void
    {
        $this->write('savevariant', $post, (string)self::REFUSAL);

        self::assertStringStartsWith('Le type de refus, le nom', self::messages()[0]);
        $this->assertNothingWritten();
    }

    // ------------------------------------------------------------------
    // Change and deletion
    // ------------------------------------------------------------------

    public function testVariantIsChangedWithItsType(): void
    {
        $this->write('savetemplate', ['refusal_type' => 'other'] + self::validPost(), (string)self::VARIANT);

        self::assertSame([], $this->db->inserts());
        self::assertSame(['REFUSAL_TYPE' => 'other'], $this->db->updates()[0]['values']);
        self::assertSame(['ID = ?' => self::VARIANT, 'RVID = ?' => (int)RVID], $this->db->updates()[0]['where']);
    }

    /**
     * @return array<string, array{int, array<string, mixed>}>
     */
    public static function refusedChanges(): array
    {
        $valid = self::validPost();

        return [
            'variant without type' => [self::VARIANT, ['refusal_type' => ''] + $valid],
            'unknown type' => [self::VARIANT, ['refusal_type' => 'forged'] + $valid],
            'variant with a missing language' => [self::VARIANT, array_diff_key($valid, ['fr' => 1])],
            'type on another template' => [self::ACCEPTANCE, $valid],
            'template of another journal' => [self::OTHER_JOURNAL_TEMPLATE, $valid],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('refusedChanges')]
    public function testRefusedChangeWritesNothing(int $id, array $post): void
    {
        $this->write('savetemplate', $post, (string)$id);

        self::assertCount(1, self::messages());
        $this->assertNothingWritten();
    }

    public function testMainTemplateCanBeGivenATypeOrNone(): void
    {
        $this->write('savetemplate', self::validPost(), (string)self::REFUSAL);
        $this->write('savetemplate', ['refusal_type' => ''] + self::validPost(), (string)self::REFUSAL);

        self::assertSame('desk_reject', $this->db->inserts()[0]['values']['REFUSAL_TYPE']);
        self::assertArrayNotHasKey('REFUSAL_TYPE', $this->db->inserts()[1]['values']);
    }

    public function testVariantIsDeleted(): void
    {
        $this->send('deletetemplate', $this->postRequest(['id' => (string)self::VARIANT], true));

        self::assertSame(['ID = ?' => self::VARIANT], $this->db->deletes()[0]['where']);
        self::assertSame(['La variante a été supprimée'], self::messages('success'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedDeletions(): array
    {
        return [
            'template of another journal' => [(string)self::OTHER_JOURNAL_TEMPLATE],
            'default template' => [(string)self::REFUSAL],
            'array' => [[(string)self::VARIANT]],
        ];
    }

    #[DataProvider('refusedDeletions')]
    public function testOnlyACustomTemplateOfTheJournalIsDeleted(mixed $id): void
    {
        $this->send('deletetemplate', $this->postRequest(['id' => $id], true));

        $this->assertNothingWritten();
        self::assertContains([AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal'], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // List
    // ------------------------------------------------------------------

    /**
     * @param int $variantCount variants of the refusal template, customised by the journal
     */
    private function renderPage(string $action, int $variantCount = 1): DOMXPath
    {
        $rows = [self::row(70, 'custom_paper_refused', self::REFUSAL, RVID), self::row(self::ACCEPTANCE, 'paper_accepted')];
        for ($id = self::VARIANT; $id < self::VARIANT + $variantCount; $id++) {
            $rows[] = self::row($id, 'custom_paper_refused_v' . $id, self::REFUSAL, RVID, true);
        }
        $this->db->respondTo('/ORDER BY `TYPE`/', $rows);
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array',
            'content' => ['custom_paper_refused_v81_tpl_name' => '<b>Name</b>'],
            'locale' => 'en',
            'disableNotices' => true,
        ]));

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->getHelper('layout')->setLayout(new Zend_Layout());
        $view->assign($this->send($action, $this->getRequest())->view?->getVars() ?? []);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $view->render('administratemail/' . $action . '.phtml'));

        return new DOMXPath($document);
    }

    public function testVariantFollowsItsTemplateAndShowsItsType(): void
    {
        $page = $this->renderPage('templates');
        $variant = '//li[@data-key="paper_refused_v81"]';

        self::assertCount(1, $page->query('//li[@id="paper_refused"]/following-sibling::li[1][@id="paper_refused_v81"]'));
        self::assertSame('<b>Name</b>', trim((string)$page->evaluate('string(' . $variant . '//h3)')), 'the name typed by the journal is escaped');
        self::assertCount(0, $page->query('//b'));
        self::assertStringContainsString('Rejet sans évaluation (desk reject)', (string)$page->evaluate('string(' . $variant . ')'));
        self::assertCount(1, $page->query($variant . '//span[@class="badge text-bg-secondary"]'));
        self::assertCount(0, $page->query($variant . '//span[contains(@class, "rounded-pill")]'), 'only a customised template has this badge');
        self::assertCount(1, $page->query('//li[@id="paper_refused"]//span[@class="badge rounded-pill text-bg-light"]'));
        self::assertSame('Supprimer', trim((string)$page->evaluate('string(' . $variant . '//form//button)')));
        self::assertCount(1, $page->query($variant . '//form//button[starts-with(@aria-label, "Supprimer la variante - ")]'));
        self::assertCount(1, $page->query($variant . '//form[@data-variant="1"]/input[@name="id" and @value="81"]'));
        self::assertCount(0, $page->query($variant . '//*[contains(@data-edit-url, "addvariant")]'));
        self::assertCount(1, $page->query($variant . '//a[@href="/administratemail/tagslist#paper_refused"]'));
    }

    public function testVariantIsAddedFromTheRefusalTemplateUntilTheLimit(): void
    {
        $page = $this->renderPage('templates', TemplateVariantManager::MAX_VARIANTS - 1);

        self::assertCount(1, $page->query('//*[contains(@data-edit-url, "addvariant")]'));
        self::assertCount(1, $page->query('//li[@data-key="paper_refused"]//button[@data-edit-url="/administratemail/addvariant?id=' . self::REFUSAL . '"]'));
        self::assertSame('Rétablir', trim((string)$page->evaluate('string(//li[@data-key="paper_refused"]//form//button)')));
    }

    public function testVariantCannotBeAddedAboveTheLimit(): void
    {
        $page = $this->renderPage('templates', TemplateVariantManager::MAX_VARIANTS);

        self::assertCount(0, $page->query('//*[contains(@data-edit-url, "addvariant")]'));
        self::assertStringContainsString('Nombre maximal de variantes atteint : 10', (string)$page->evaluate('string(//li[@data-key="paper_refused"])'));
    }

    public function testVariantsAreReadOnlyWithoutTheRightToEdit(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_EDITOR]);
        Zend_Registry::set('reviewSettings', []);
        $page = $this->renderPage('templates');

        self::assertCount(3, $page->query('//li[@data-key]'));
        self::assertCount(0, $page->query('//li[@data-key]//button'));
    }

    public function testTagsPageLeavesOutTheVariants(): void
    {
        $page = $this->renderPage('tagslist');

        self::assertCount(2, $page->query('//li[@data-key]'));
        self::assertCount(0, $page->query('//li[@data-key="paper_refused_v81"]'));
    }
}
