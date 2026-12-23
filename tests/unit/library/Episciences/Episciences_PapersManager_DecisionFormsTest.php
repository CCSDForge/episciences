<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Ccsd_Form;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Form_Element;

require_once dirname(__DIR__, 2) . '/modules/ControllerTestCase.php';

/**
 * Forms of the acceptance, publication and refusal modals: the scripts, the mail sending and the form token rely on
 * their names and ids.
 */
final class Episciences_PapersManager_DecisionFormsTest extends ControllerTestCase
{
    private const int DOCID = 12;

    protected function setUp(): void
    {
        $this->logInAs(['secretary']);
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

        self::form('refuse', self::template([$setting => '0']));
        self::assertSame([], $this->db->selects(), 'the reviewers are not looked up');

        self::form('refuse', self::template([$setting => '1']));
        self::assertNotSame([], $this->db->selects());
    }
}
