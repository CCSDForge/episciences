<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Section;
use PHPUnit\Framework\Attributes\DataProvider;
use SectionController;
use unit\modules\ControllerTestCase;
use Zend_Form;
use Zend_Locale;
use Zend_Registry;

/**
 * The fields refused in the section form refer to their error messages (WCAG 1.3.1, 3.3.1).
 */
final class SectionFormErrorsTest extends ControllerTestCase
{
    private const SID = 28;

    private const TITLE = Episciences_Section::SECTION_PREFIX_TITLE . 'en';

    #[\Override]
    protected function setUp(): void
    {
        self::loadController('journal', 'SectionController');
        // The section form has a title per language of the journal, named from the locale
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        Zend_Registry::set('languages', ['en']);
        $this->logInAs([Episciences_Acl::ROLE_CHIEF_EDITOR]);
        $this->db->respondTo('/FROM `SECTION`/', [['SID' => self::SID, 'RVID' => RVID, 'POSITION' => 1, 'titles' => '{"en":"Logic"}', 'descriptions' => null]]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function actionProvider(): array
    {
        return ['creation' => ['add'], 'edition' => ['edit']];
    }

    #[DataProvider('actionProvider')]
    public function testTheRefusedFieldRefersToItsErrors(string $action): void
    {
        $request = $this->postRequest(['submit' => '1', self::TITLE => '', 'status' => '1'], true)->setQuery('id', (string)self::SID);

        $title = $this->form($action, $request)->getElement(self::TITLE);

        self::assertNotNull($title);
        $html = $title->render();
        self::assertMatchesRegularExpression('#<input[^>]*aria-invalid="true"#', $html);
        self::assertMatchesRegularExpression('#<input[^>]*aria-describedby="title_en-errors"#', $html);
        self::assertMatchesRegularExpression('#<span[^>]*id="title_en-errors"#', $html);
    }

    #[DataProvider('actionProvider')]
    public function testNoFieldIsInErrorBeforeTheFormIsSent(string $action): void
    {
        $title = $this->form($action, $this->getRequest(['id' => (string)self::SID]))->getElement(self::TITLE);

        self::assertNotNull($title);
        self::assertStringNotContainsString('aria-invalid', $title->render());
    }

    private function form(string $action, \Zend_Controller_Request_HttpTestCase $request): Zend_Form
    {
        $form = $this->dispatch(SectionController::class, $action, $request)->view->form;
        self::assertInstanceOf(Zend_Form::class, $form);

        return $form;
    }
}
