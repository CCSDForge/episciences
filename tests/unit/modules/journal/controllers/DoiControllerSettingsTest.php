<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use DoiController;
use Episciences\Form\SavedValues;
use Episciences_Acl;
use Episciences_Review_DoiSettings;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\WrittenReviewSettings;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Form;

/**
 * DoiController::settingsAction (DOI settings page).
 */
final class DoiControllerSettingsTest extends ControllerTestCase
{
    private const PREFIX = '10.12345';
    private const FORMAT = '%R%.%P%';

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'DoiController');
    }

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_ROOT]);
        $this->clearFlashMessages();
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();
    }

    private function clearFlashMessages(): void
    {
        foreach (['warning', 'success', 'danger', 'error'] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    private function givenSavedDoiSettings(string $format = self::FORMAT): void
    {
        $this->givenJournal([
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => self::PREFIX,
            Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => $format,
            Episciences_Review_DoiSettings::SETTING_DOI_ASSIGN_MODE => Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_MANUAL,
            Episciences_Review_DoiSettings::SETTING_DOI_REGISTRATION_AGENCY => 'crossref',
        ]);
    }

    /**
     * @param array<string, string> $values
     */
    private function post(array $values, bool $withRequestToken = true): DispatchResult
    {
        return $this->dispatch(DoiController::class, 'settings', $this->postRequest(array_merge([
            'submit' => 'submit',
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => self::PREFIX,
            Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => self::FORMAT,
            Episciences_Review_DoiSettings::SETTING_DOI_ASSIGN_MODE => Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_MANUAL,
            Episciences_Review_DoiSettings::SETTING_DOI_REGISTRATION_AGENCY => 'crossref',
        ], $values), $withRequestToken));
    }

    private static function form(DispatchResult $result): Zend_Form
    {
        $form = $result->view?->form;
        self::assertInstanceOf(Zend_Form::class, $form);

        return $form;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function savedValues(Zend_Form $form): ?array
    {
        $attribute = $form->getAttrib(SavedValues::ATTRIBUTE);

        return is_string($attribute) ? json_decode($attribute, true) : null;
    }

    public function testAValidPostIsSaved(): void
    {
        $this->givenSavedDoiSettings();

        $result = $this->post([Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => '%R%-%V_INT%']);

        self::assertNotNull($result->redirectUrl(), 'the page is reloaded');
        self::assertSame('%R%-%V_INT%', WrittenReviewSettings::from($this->db)[Episciences_Review_DoiSettings::SETTING_DOI_FORMAT] ?? null);
    }

    /**
     * After a refused save, the form shows the refused values and gives the saved ones,
     * which the unsaved changes warning compares the form with.
     */
    public function testARefusedSaveKeepsTheRefusedValuesAndGivesTheSavedOnes(): void
    {
        $this->givenSavedDoiSettings();

        $form = self::form($this->post([
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => '11.bad',
            Episciences_Review_DoiSettings::SETTING_DOI_ASSIGN_MODE => Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_AUTO,
        ]));

        self::assertSame([], WrittenReviewSettings::from($this->db), 'nothing is saved');
        self::assertSame('11.bad', $form->getValue(Episciences_Review_DoiSettings::SETTING_DOI_PREFIX));
        self::assertSame(Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_AUTO, $form->getValue(Episciences_Review_DoiSettings::SETTING_DOI_ASSIGN_MODE));
        self::assertSame([
            Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => self::PREFIX,
            Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => self::FORMAT,
            Episciences_Review_DoiSettings::SETTING_DOI_REGISTRATION_AGENCY => 'crossref',
            Episciences_Review_DoiSettings::SETTING_DOI_ASSIGN_MODE => Episciences_Review_DoiSettings::DOI_ASSIGN_MODE_MANUAL,
        ], self::savedValues($form));
    }

    /**
     * A format never saved is shown as the default one: it is the saved value to compare with.
     */
    public function testAnEmptySavedFormatIsTheDefaultOne(): void
    {
        $this->givenSavedDoiSettings('');

        $form = self::form($this->post([Episciences_Review_DoiSettings::SETTING_DOI_PREFIX => '11.bad']));

        self::assertSame(
            Episciences_Review_DoiSettings::SETTING_DOI_DEFAULT_DOI_FORMAT,
            self::savedValues($form)[Episciences_Review_DoiSettings::SETTING_DOI_FORMAT] ?? null
        );
    }

    public function testTheFormShownWithTheSavedValuesDoesNotGiveThemAgain(): void
    {
        $this->givenSavedDoiSettings();

        $form = self::form($this->dispatch(DoiController::class, 'settings', $this->getRequest()));

        self::assertSame(self::PREFIX, $form->getValue(Episciences_Review_DoiSettings::SETTING_DOI_PREFIX));
        self::assertNull(self::savedValues($form));
    }

    public function testGetFormContainsSessionToken(): void
    {
        $this->givenSavedDoiSettings();

        $form = self::form($this->dispatch(DoiController::class, 'settings', $this->getRequest()));
        $tokenElement = $form->getElement('csrf_token');

        self::assertNotNull($tokenElement);
        self::assertSame($this->requestToken(), $tokenElement->getValue());
    }

    public function testPostWithoutTokenIsRejectedWithoutSaving(): void
    {
        $this->givenSavedDoiSettings();
        $this->requestToken();

        $result = $this->post([Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => '%R%-%V_INT%'], false);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages()
        );
    }

    public function testPostWithInvalidTokenIsRejectedWithoutSaving(): void
    {
        $this->givenSavedDoiSettings();
        $this->requestToken();

        $result = $this->post([
            Episciences_Review_DoiSettings::SETTING_DOI_FORMAT => '%R%-%V_INT%',
            'csrf_token' => 'invalid-token',
        ], false);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages()
        );
    }
}
