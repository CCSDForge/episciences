<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Ccsd_Form;
use Ccsd_User_Models_UserMapper;
use DOMDocument;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_User;
use Episciences_User_Assignment;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use unit\modules\ControllerTestCase;
use Zend_Form_Element;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

require_once dirname(__DIR__, 2) . '/modules/ControllerTestCase.php';

/**
 * Forms of the acceptance, publication and refusal modals: the scripts, the mail sending and the form token rely on
 * their names and ids.
 */
final class Episciences_PapersManager_DecisionFormsTest extends ControllerTestCase
{
    private const int DOCID = 12;
    private const int REVIEWER_UID = 7701;

    protected function setUp(): void
    {
        $this->logInAs(['secretary']);
    }

    protected function tearDown(): void
    {
        self::accountCache([]);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function template(array $changes = []): array
    {
        $author = new Episciences_User(['UID' => 99]);
        $author->setFirstname('Ada');
        $author->setLastname('Lovelace');
        $author->setEmail('ada@example.org');

        return $changes + [
            'id' => self::DOCID,
            'subject' => 'The subject',
            'body' => '<p>The message</p>',
            'author' => $author,
            'coAuthor' => [],
        ];
    }

    /**
     * @param array<string, mixed> $template
     */
    private static function form(string $decision, array $template): Ccsd_Form
    {
        return match ($decision) {
            'accept' => Episciences_PapersManager::getAcceptanceForm($template),
            'publish' => Episciences_PapersManager::getPublicationForm($template),
            default => Episciences_PapersManager::getRefusalForm($template),
        };
    }

    /**
     * @return array<string, array{string, string, string}> decision, form id, prefix of the mail fields
     */
    public static function decisions(): array
    {
        return [
            'acceptance' => ['accept', 'acceptance-form', 'acceptance'],
            'publication' => ['publish', 'publish-form', 'publication'],
            'refusal' => ['refuse', 'refusal-form', 'refusal'],
        ];
    }

    #[DataProvider('decisions')]
    public function testFieldsOfTheForm(string $decision, string $formId, string $prefix): void
    {
        $form = self::form($decision, self::template());

        self::assertSame($formId, $form->getAttrib('id'));
        self::assertSame('form-horizontal', $form->getAttrib('class'));
        self::assertSame('/administratepaper/' . $decision . '/id/12', $form->getAction());
        self::assertSame(
            [
                'csrf_' . $decision . '_12' => 'csrf_' . $decision . '_12',
                'to' => $formId . '-to',
                'cc' => $formId . '-cc',
                'bcc' => $formId . '-bcc',
                'hidden_cc' => $formId . '-hidden_cc',
                'hidden_bcc' => $formId . '-hidden_bcc',
                'from' => $formId . '-from',
                'reply-to' => $formId . '-reply-to',
                $prefix . 'subject' => $prefix . 'subject',
                $prefix . 'message' => $prefix . 'message',
                'docid' => $formId . '-hdocid-12',
            ],
            array_map(static fn(Zend_Form_Element $element): string => (string)$element->getId(), $form->getElements())
        );
        self::assertSame('The subject', $form->getValue($prefix . 'subject'));
        self::assertSame('<p>The message</p>', $form->getValue($prefix . 'message'));
        self::assertSame('full_mce', $form->getElement($prefix . 'message')?->getAttrib('class'));
        self::assertStringContainsString('<ada@example.org>', (string)$form->getValue('to'));
        self::assertSame('[]', $form->getValue('hidden_bcc'));
        foreach (['to', 'from', 'reply-to'] as $readOnlyField) {
            self::assertTrue($form->getElement($readOnlyField)?->getAttrib('disabled'));
        }
        $token = $form->getElement('csrf_' . $decision . '_12');
        self::assertInstanceOf(\Zend_Form_Element_Hash::class, $token);
        self::assertSame('unique', $token->getSalt());
        self::assertSame(3600, $token->getTimeout());
    }

    #[DataProvider('decisions')]
    public function testCoAuthorsAreOfferedACopy(string $decision): void
    {
        $coAuthor = new Episciences_User(['UID' => 100]);
        $coAuthor->setEmail('coauthor@example.org');

        $form = self::form($decision, self::template(['coAuthor' => [100 => $coAuthor]]));

        self::assertSame(['docid', 'coauthormail', 'copycoauthor'], array_slice(array_keys($form->getElements()), -3));
    }

    public function testRefusalIsCopiedToReviewersOnlyWhenTheJournalAsksForIt(): void
    {
        $setting = Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS;

        $this->givenReviewer();

        $form = self::form('refuse', self::template([$setting => '0']));
        self::assertSame([], $this->db->selects(), 'the reviewers are not looked up');
        self::assertSame('[]', $form->getValue('hidden_bcc'));

        $form = self::form('refuse', self::template([$setting => '1']));
        $recipients = json_decode((string)$form->getValue('hidden_bcc'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($recipients);
        self::assertSame(['Grace Hopper <reviewer@example.org>'], array_column($recipients, 'value'));
        self::assertSame('[]', $form->getValue('hidden_cc'), 'the reviewers are only in Bcc');
    }

    /**
     * An active reviewer of the paper, whose account is in the account cache (no CAS database is read).
     */
    private function givenReviewer(): void
    {
        Zend_Registry::set('reviewSettings', []);
        $this->db
            ->respondTo('/FROM `' . preg_quote(T_ASSIGNMENTS, '/') . '`/', [[
                'UID' => self::REVIEWER_UID,
                'STATUS' => Episciences_User_Assignment::STATUS_ACTIVE,
                'WHEN' => '2020-01-01 00:00:00',
                'LANGUEID' => 'en',
                'SCREEN_NAME' => 'Grace Hopper',
            ]])
            ->respondTo('/FROM `' . preg_quote(T_USERS, '/') . '`/', [[
                'UID' => self::REVIEWER_UID,
                'uuid' => '00000000-0000-4000-8000-000000007701',
                'LANGUEID' => 'en',
                'SCREEN_NAME' => 'Grace Hopper',
            ]])
            ->respondTo('/FROM `' . preg_quote(T_PAPERS, '/') . '`/', [[
                'DOCID' => self::DOCID,
                'PAPERID' => self::DOCID,
                'RVID' => RVID,
                'UID' => 99,
            ]]);
        self::accountCache([self::REVIEWER_UID => [
            'UID' => self::REVIEWER_UID,
            'USERNAME' => 'ghopper',
            'EMAIL' => 'reviewer@example.org',
            'CIV' => '',
            'FIRSTNAME' => 'Grace',
            'MIDDLENAME' => '',
            'LASTNAME' => 'Hopper',
            'TIME_REGISTERED' => '2020-01-01 00:00:00',
            'TIME_MODIFIED' => '2020-01-01 00:00:00',
            'VALID' => 1,
        ]]);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts accounts found without reading the CAS database, keyed by uid
     */
    private static function accountCache(array $accounts): void
    {
        (new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache'))->setValue(null, $accounts);
    }

    // ------------------------------------------------------------------
    // Choice of the refusal template
    // ------------------------------------------------------------------

    public function testRefusalFormOffersNoChoiceWithoutVariant(): void
    {
        self::assertNull(self::form('refuse', self::template(['variants' => []]))->getElement('refusal_template_id'));
    }

    public function testRefusalFormOffersTheMainTemplateThenTheVariants(): void
    {
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'en', 'disableNotices' => true]));
        $body = '<p title="a \'quoted\' text">Out of scope</p>';

        $form = self::form('refuse', self::template(['variants' => [
            ['id' => 42, 'label' => 'Scope <b>1</b>', 'subject' => 'Scope', 'body' => $body, 'isTranslated' => true],
            ['id' => 43, 'label' => 'Quality', 'subject' => '', 'body' => '', 'isTranslated' => false],
        ]]));

        $names = array_keys($form->getElements());
        self::assertSame('refusalsubject', $names[(int)array_search('refusal_template_id', $names, true) + 1], 'chosen before the texts it replaces');

        $html = (string)$form->getElement('refusal_template_id')?->render(new Zend_View());
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>'));
        $select = $document->getElementsByTagName('select')->item(0);
        self::assertNotNull($select);
        self::assertSame('refusal_template_id', $select->getAttribute('name'));
        self::assertSame('off', $select->getAttribute('autocomplete'));
        self::assertNotNull($document->getElementById($select->getAttribute('aria-describedby')), 'the help text is linked');
        self::assertSame($select->getAttribute('id'), $document->getElementsByTagName('label')->item(0)?->getAttribute('for'));
        self::assertSame(
            ['' => ['subject' => 'The subject', 'body' => '<p>The message</p>'], 42 => ['subject' => 'Scope', 'body' => $body]],
            json_decode($select->getAttribute('data-templates'), true)
        );

        $options = [];
        foreach ($document->getElementsByTagName('option') as $option) {
            $options[$option->getAttribute('value')] = [$option->textContent, $option->hasAttribute('disabled')];
        }
        self::assertSame([
            '' => ['Modèle principal', false],
            42 => ['Scope <b>1</b>', false],
            43 => ['Quality - non traduite', true],
        ], $options);
    }
}
