<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use PHPUnit\Framework\TestCase;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_View;

/**
 * Contents of the shared modal (public/js/components/app-modal.js): the modal does not run their
 * scripts, so they render none and declare their code with data-js-init, their data as JSON in
 * data-js-init-data (escaped in the attribute).
 */
final class ModalContentJsInitViewsTest extends TestCase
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
        $view->form = '<form id="content-form" action="/save?docid=12"></form>';

        return $view;
    }

    /**
     * Renders a script with a request on the given action.
     */
    private function renderWithRequest(Zend_View $view, string $script, string $controller, string $action): string
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setControllerName($controller)->setActionName($action);
        $front = Zend_Controller_Front::getInstance();
        $previous = $front->getRequest();
        $front->setRequest($request);

        try {
            return $view->render($script);
        } finally {
            if ($previous !== null) {
                $front->setRequest($previous);
            } else {
                (new \ReflectionProperty($front, '_request'))->setValue($front, null);
            }
        }
    }

    /**
     * Names declared by the only data-js-init element of the content, and its data
     *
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

    /**
     * Pre-encoded JSON of the controllers (Zend_Json::encode())
     */
    private function setMailData(Zend_View $view): void
    {
        $view->available_languages = json_encode(['en' => 'English', 'fr' => 'Français'], JSON_THROW_ON_ERROR);
        $view->js_reviewer = json_encode(['full_name' => self::PAYLOAD, 'locale' => 'en'], JSON_THROW_ON_ERROR);
        $view->js_review = json_encode(['code' => 'test', 'name' => 'Test'], JSON_THROW_ON_ERROR);
        $view->js_paper = json_encode(['id' => 12, 'title' => ['en' => 'Title']], JSON_THROW_ON_ERROR);
        $view->js_editor = json_encode(['full_name' => 'Ada Lovelace', 'email' => 'ada@example.org'], JSON_THROW_ON_ERROR);
    }

    public function testUpdateDeadlineDeclaresItsScriptAndData(): void
    {
        $view = $this->view();
        $this->setMailData($view);

        $html = $view->render('administratepaper/updatedeadline.phtml');

        $this->assertNoScript($html);
        [$name, $data] = $this->jsInit($html);
        self::assertSame('update-deadline', $name);
        self::assertSame(self::PAYLOAD, $data['reviewer']['full_name']);
        self::assertSame(['en' => 'English', 'fr' => 'Français'], $data['available_languages']);
        self::assertSame(['id' => 12, 'title' => ['en' => 'Title']], $data['paper']);
        self::assertSame('Ada Lovelace', $data['editor']['full_name']);
        self::assertStringContainsString('<form id="content-form"', $html);
    }

    public function testRemoveReviewerDeclaresItsScriptAndData(): void
    {
        $view = $this->view();
        $this->setMailData($view);
        $view->isUninvited = false;

        $html = $view->render('administratepaper/removereviewer.phtml');

        $this->assertNoScript($html);
        [$name, $data] = $this->jsInit($html);
        self::assertSame('reviewer-removal', $name);
        self::assertFalse($data['isUninvited']);
        self::assertSame(self::PAYLOAD, $data['reviewer']['full_name']);
        self::assertStringContainsString('errors-message', $html);
    }

    public function testRemoveUninvitedReviewerDeclaresNoMessageData(): void
    {
        $view = $this->view();
        $view->isUninvited = true;

        $html = $view->render('administratepaper/removereviewer.phtml');

        $this->assertNoScript($html);
        [$name, $data] = $this->jsInit($html);
        self::assertSame('reviewer-removal', $name);
        self::assertSame(['isUninvited' => true], $data);
    }

    public function testReassignDeclaresItsScriptAndData(): void
    {
        $view = $this->view();
        $this->setMailData($view);
        $view->js_template = json_encode(['subject' => ['en' => 'Subject'], 'body' => ['en' => 'Body']], JSON_THROW_ON_ERROR);
        $view->js_editors = json_encode([7 => ['full_name' => self::PAYLOAD]], JSON_THROW_ON_ERROR);

        $html = $view->render('administratepaper/reassign.phtml');

        $this->assertNoScript($html);
        [$name, $data] = $this->jsInit($html);
        self::assertSame('reassign-editor', $name);
        self::assertSame(self::PAYLOAD, $data['editors'][7]['full_name']);
        self::assertSame('Subject', $data['template']['subject']['en']);
    }

    public function testReassignRefusalHasNoScript(): void
    {
        $view = $this->view();
        $view->errors = [self::PAYLOAD];

        $html = $view->render('administratepaper/reassign.phtml');

        $this->assertNoScript($html);
        self::assertStringNotContainsString('data-js-init', $html);
    }

    public function testAcceptReviewerInvitationDeclaresItsScript(): void
    {
        $view = $this->view();
        $view->errorMessage = null;
        $view->aid = 5;
        $view->docId = 12;
        $view->reviewerFullName = self::PAYLOAD;
        $view->accountMode = 'attach';
        $view->accountLogin = 'ada';
        $view->csrfInput = '';

        $html = $view->render('administratepaper/acceptreviewerinvitation.phtml');

        $this->assertNoScript($html);
        [$name] = $this->jsInit($html);
        self::assertSame('accept-invitation', $name);
    }

    /**
     * Also rendered by continuepublicationprocess: the data names the action of the request.
     */
    public function testPublicationProcessDeclaresTheActionOfTheRequest(): void
    {
        $view = $this->view();
        $view->errors = [];
        $view->docid = 12;
        $view->message = '<div class="panel panel-danger">Sure?</div>';

        $html = $this->renderWithRequest($view, 'paper/abandonpublicationprocess.phtml', 'paper', 'continuepublicationprocess');

        $this->assertNoScript($html);
        [$name, $data] = $this->jsInit($html);
        self::assertSame('publication-process', $name);
        self::assertSame(['controller' => 'paper', 'action' => 'continuepublicationprocess', 'docId' => 12], $data);
    }

    public function testNewVersionFormDeclaresItsScripts(): void
    {
        $html = $this->view()->render('paper/new_version_show_result.phtml');

        $this->assertNoScript($html);
        [$name] = $this->jsInit($html);
        self::assertSame('new-version', $name);
        self::assertStringContainsString('id="showResult"', $html);
    }
}
