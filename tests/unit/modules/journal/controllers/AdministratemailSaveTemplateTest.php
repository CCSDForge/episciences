<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratemailController;
use Episciences\Security\AccessLog;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Request_HttpTestCase;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Saving a mail template accepts the journal languages and the name, subject and body fields only,
 * each given as text, on a POST request carrying the session token.
 */
final class AdministratemailSaveTemplateTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int TEMPLATE_ID = 7;

    /** @var list<string> PHP notices and warnings raised by the save */
    private array $raisedErrors = [];

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratemailController');
    }

    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en', 'fr']);
        $this->logInAs(['webmaster']);
    }

    private function givenDefaultTemplate(): void
    {
        $this->db->respondTo('/MAIL_TEMPLATE/', [
            ['ID' => self::TEMPLATE_ID, 'PARENTID' => null, 'RVID' => null, 'RVCODE' => null, 'KEY' => 'paper_accepted', 'TYPE' => 0],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $query
     */
    private function save(array $post, array $query = ['id' => '7'], bool $withRequestToken = true): DispatchResult
    {
        $request = $this->postRequest($post, $withRequestToken);
        $request->setQuery($query);

        return $this->dispatchCollectingErrors($request);
    }

    private function dispatchCollectingErrors(Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        // Out of a journal, the translation folders of the tests do not exist: the file writes report it
        set_error_handler(function (int $level, string $message): bool {
            $this->raisedErrors[] = $message;

            return true;
        }, E_USER_NOTICE | E_WARNING | E_NOTICE);

        try {
            return $this->dispatch(AdministratemailController::class, 'savetemplate', $request);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function validPost(): array
    {
        return [
            'en' => ['name' => 'Accepted', 'subject' => 'Your article', 'body' => 'Dear author'],
            'fr' => ['name' => 'Accepté', 'subject' => 'Votre article', 'body' => 'Bonjour'],
        ];
    }

    private function assertRefusedWithoutWrite(DispatchResult $result): void
    {
        self::assertStringEndsWith('/administratemail/templates', (string)$result->redirectUrl());
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->raisedErrors, 'no file write was attempted');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function postOutsideTheFormProvider(): array
    {
        $valid = self::validPost();

        return [
            'language key with a parent segment' => [['../../other' => $valid['en']] + $valid],
            'language key with a separator' => [['en/emails' => $valid['en']]],
            'language outside the journal' => [['de' => $valid['en']] + $valid],
            'unknown field' => [['en' => $valid['en'] + ['key' => 'other']]],
            'field given as an array' => [['en' => ['name' => ['x'], 'subject' => 's', 'body' => 'b']]],
            'language given as text' => [['en' => 'text']],
            'no language' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('postOutsideTheFormProvider')]
    public function testSaveAcceptsOnlyTheFieldsOfTheJournalLanguages(array $post): void
    {
        $this->givenDefaultTemplate();

        $result = $this->save($post);

        $this->assertRefusedWithoutWrite($result);
        self::assertSame([], $this->db->selects(), 'the template is not looked up');
        self::assertSame([[AccessLog::UNSAFE_PATH, 'template_form_mismatch']], $this->loggedEvents());
    }

    /**
     * @return iterable<string, array{string|list<string>, string}>
     */
    public static function returnPageProvider(): iterable
    {
        yield 'list' => ['templates', '/administratemail/templates'];
        yield 'tags' => ['tagslist', '/administratemail/tagslist'];
        yield 'other page' => ['//example.org', '/administratemail/templates'];
        yield 'array' => [['tagslist'], '/administratemail/templates'];
    }

    /**
     * @param string|list<string> $page
     */
    #[DataProvider('returnPageProvider')]
    public function testSaveLeadsBackToThePageOfTheForm(string|array $page, string $expected): void
    {
        $this->givenDefaultTemplate();

        $url = (string)$this->save(self::validPost(), ['id' => '7', 'page' => $page])->redirectUrl();

        self::assertSame($expected, substr($url, (int)strpos($url, '/administratemail')));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidIdProvider(): array
    {
        return [
            'missing' => [[]],
            'zero' => [['id' => '0']],
            'not a number' => [['id' => '7abc']],
            'array' => [['id' => ['7']]],
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidIdProvider')]
    public function testSaveRequiresAPositiveTemplateId(array $query): void
    {
        $this->givenDefaultTemplate();

        $result = $this->save(self::validPost(), $query);

        $this->assertRefusedWithoutWrite($result);
        self::assertSame([], $this->db->selects());
    }

    public function testSaveChecksTheTokenBeforeLookingUpTheTemplate(): void
    {
        $this->givenDefaultTemplate();

        $result = $this->save(self::validPost(), withRequestToken: false);

        $this->assertRefusedWithoutWrite($result);
        self::assertSame([], $this->db->selects());
    }

    public function testSaveOnlyReachesATemplateOfTheJournal(): void
    {
        // No template answered: the id belongs to another journal
        $result = $this->save(self::validPost());

        $this->assertRefusedWithoutWrite($result);
        self::assertCount(1, $this->db->selects());
        self::assertMatchesRegularExpression('/\(RVID IS NULL OR RVID = ' . RVID . '\)/', $this->db->selects()[0]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function incompletePosts(): array
    {
        $valid = self::validPost();
        $empty = ['name' => '', 'subject' => '', 'body' => ''];

        return [
            'everything empty' => [['en' => $empty, 'fr' => $empty]],
            'empty name' => [['en' => ['name' => ''] + $valid['en']] + $valid],
            'blank subject' => [['en' => ['subject' => '  '] + $valid['en']] + $valid],
            'emptied editor' => [['en' => ['body' => '<p>&nbsp;</p>'] + $valid['en']] + $valid],
            'one language only' => [['en' => $valid['en']]],
            'missing field' => [['en' => ['name' => 'Accepted', 'subject' => 'Your article']] + $valid],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[DataProvider('incompletePosts')]
    public function testSaveRequiresEveryTextInEveryLanguage(array $post): void
    {
        $this->givenDefaultTemplate();

        $this->assertRefusedWithoutWrite($this->save($post));
    }

    public function testSaveCustomisesADefaultTemplateInEveryJournalLanguage(): void
    {
        $this->givenDefaultTemplate();

        $result = $this->save(self::validPost());

        self::assertStringEndsWith('/administratemail/templates', (string)$result->redirectUrl());
        self::assertSame([], $this->loggedEvents());
        $inserts = $this->db->inserts();
        self::assertCount(1, $inserts);
        self::assertSame(self::TEMPLATE_ID, $inserts[0]['values']['PARENTID']);
        self::assertSame(RVID, $inserts[0]['values']['RVID']);
        self::assertSame('custom_paper_accepted', $inserts[0]['values']['KEY']);
    }
}
