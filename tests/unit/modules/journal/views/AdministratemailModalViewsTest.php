<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Mail_Reminder;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Mail views shown in the shared modal (public/js/components/app-modal.js): the modal does not run
 * their scripts, so they render none and declare their code with data-js-init, their data as JSON
 * escaped in data-js-init-data.
 */
final class AdministratemailModalViewsTest extends TestCase
{
    private const string SCRIPTS = '/modules/journal/views/scripts/';

    private const string PAYLOAD = '"></div><script>alert(1)</script>';

    private function view(): Zend_View
    {
        $view = new class extends Zend_View {
            public function translate($messageid = null): string
            {
                return (string) $messageid;
            }
        };
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPTS);

        return $view;
    }

    /**
     * @return array{0: string, 1: array<mixed>}
     */
    private function jsInit(string $html): array
    {
        self::assertSame(1, preg_match_all('/data-js-init="([^"]*)"/', $html, $names));
        $data = [];
        if (preg_match('/data-js-init-data="([^"]*)"/', $html, $json) === 1) {
            $data = json_decode(html_entity_decode($json[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
        }

        return [$names[1][0], $data];
    }

    private function assertNoScript(string $html): void
    {
        self::assertStringNotContainsString('<script', $html);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $html);
    }

    public function testSendFormInTheModalDeclaresItsCodeAndRendersNoScript(): void
    {
        $view = $this->view();
        $view->ajax = true;
        $view->form = '<form id="send_form"></form>';
        $view->js_sender = json_encode(['uid' => 1, 'fullname' => 'Ada Lovelace'], JSON_THROW_ON_ERROR);
        $view->js_recipient = json_encode(['uid' => 2, 'fullname' => self::PAYLOAD], JSON_THROW_ON_ERROR);

        $html = $view->render('administratemail/send.phtml');

        $this->assertNoScript($html);
        [$names, $data] = $this->jsInit($html);
        self::assertSame('mail-send upload-widgets', $names);
        self::assertSame([
            'sender' => ['uid' => 1, 'fullname' => 'Ada Lovelace'],
            'recipient' => ['uid' => 2, 'fullname' => self::PAYLOAD],
            'in_modal' => true,
        ], $data);
        self::assertStringContainsString('<form id="send_form"></form>', $html);
    }

    public function testSendFormWithoutSenderNorRecipientGivesNullData(): void
    {
        $view = $this->view();
        $view->ajax = true;
        $view->form = '<form id="send_form"></form>';
        $view->js_sender = 'null';

        [, $data] = $this->jsInit($view->render('administratemail/send.phtml'));

        self::assertSame(['sender' => null, 'recipient' => null, 'in_modal' => true], $data);
    }

    public function testReminderFormDeclaresItsCodeAndRendersNoScript(): void
    {
        $view = $this->view();
        $view->reminderForm = '<form id="reminder_form"></form>';
        $view->js_recipient_options = json_encode(['1' => ['reviewer' => 'reviewer']], JSON_THROW_ON_ERROR);
        $view->js_reminder = json_encode(['recipient' => 'reviewer', 'custom' => ['fr' => self::PAYLOAD]], JSON_THROW_ON_ERROR);

        $html = $view->render('administratemail/editreminder.phtml');

        $this->assertNoScript($html);
        [$names, $data] = $this->jsInit($html);
        self::assertSame('reminder-edit', $names);
        self::assertSame(['reviewer' => 'reviewer'], $data['recipient_options'][1] ?? null);
        self::assertSame(['recipient' => 'reviewer', 'custom' => ['fr' => self::PAYLOAD]], $data['reminder']);
    }

    public function testNewReminderFormHasNoReminder(): void
    {
        $view = $this->view();
        $view->reminderForm = '<form id="reminder_form"></form>';
        $view->js_recipient_options = '{}';

        [, $data] = $this->jsInit($view->render('administratemail/editreminder.phtml'));

        self::assertNull($data['reminder']);
    }

    public function testTemplateFormDeclaresItsCodeAndRendersNoScript(): void
    {
        $view = $this->view();
        $view->langs = ['fr' => 'Français', 'en' => 'English'];
        $view->form = '<form id="template-12"></form>';

        $html = $view->render('administratemail/edittemplate.phtml');

        $this->assertNoScript($html);
        [$names] = $this->jsInit($html);
        self::assertSame('template-edit', $names);
        self::assertMatchesRegularExpression('/data-flag="flag_fr"/', $html);
    }

    public function testRemindersListRendersNoScriptAndNamesTheCallbackOfItsOpeners(): void
    {
        $reminder = new class extends Episciences_Mail_Reminder {
            #[\Override]
            public function getName($lang = null): string
            {
                return 'Relance <b>';
            }
        };
        $reminder->setId(4);
        $reminder->setType(0);
        $view = $this->view();
        $view->reminders = [$reminder];

        $html = $view->render('administratemail/reminders_list.phtml');

        $this->assertNoScript($html);
        self::assertStringContainsString('data-callback="reminder-submit"', $html);
        self::assertStringContainsString('href="/administratemail/deletereminder?id=4"', $html);
        self::assertStringContainsString('>Relance &lt;b&gt;</a>', $html);
    }
}
