<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Review;
use Episciences_ReviewsManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReviewController;
use unit\modules\ControllerTestCase;
use unit\modules\support\WrittenReviewSettings;
use Zend_Controller_Action_Helper_FlashMessenger;
use Zend_Form;

/**
 * ReviewController::editorsassignationAction (automatic editors assignment settings page)
 * and ReviewController::assignationmodeAction (mode changed by script on the same page).
 */
final class ReviewControllerEditorsAssignationTest extends ControllerTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'ReviewController');
    }

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_CHIEF_EDITOR]);
        $this->clearFlashMessages();
    }

    protected function tearDown(): void
    {
        $this->clearFlashMessages();
    }

    private function clearFlashMessages(): void
    {
        foreach (['warning', 'success', 'danger'] as $namespace) {
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace($namespace)->clearCurrentMessages();
        }
    }

    private function givenEditorsAssignationJournal(string $mode = Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced']): void
    {
        $this->givenJournal([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => $mode,
        ]);
    }

    public function testGetFormContainsSessionToken(): void
    {
        $this->givenEditorsAssignationJournal();

        $form = $this->dispatch(ReviewController::class, 'editorsassignation', $this->getRequest())->view?->form;

        self::assertInstanceOf(Zend_Form::class, $form);
        $tokenElement = $form->getElement('csrf_token');
        self::assertNotNull($tokenElement);
        self::assertSame($this->requestToken(), $tokenElement->getValue());
    }

    public function testPostWithoutTokenIsRejectedBeforeSavingDefaultMode(): void
    {
        // Even with an unset assignment mode, a forged POST must not reach $review->save().
        $this->givenJournal();
        $this->requestToken();

        $request = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'advancedAssignation' => [
                Episciences_Review::SETTING_EDITORS_ASSIGNMENT_DETAILS => [
                    (string)Episciences_Review::ASSIGNMENT_EDITORS_DETAIL[Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS],
                ],
                'save' => 'save',
            ],
        ], false);

        $result = $this->dispatch(ReviewController::class, 'editorsassignation', $request);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages()
        );
    }

    public function testPostWithInvalidTokenIsRejectedWithoutSaving(): void
    {
        $this->givenEditorsAssignationJournal();
        $this->requestToken();

        $request = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'advancedAssignation' => [
                Episciences_Review::SETTING_EDITORS_ASSIGNMENT_DETAILS => [
                    (string)Episciences_Review::ASSIGNMENT_EDITORS_DETAIL[Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS],
                ],
                'save' => 'save',
            ],
            'csrf_token' => 'invalid-token',
        ], false);

        $result = $this->dispatch(ReviewController::class, 'editorsassignation', $request);

        self::assertNotNull($result->redirectUrl());
        self::assertSame([], WrittenReviewSettings::from($this->db));
        $messages = (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('danger')->getCurrentMessages();
        self::assertCount(1, $messages);
        // The redirect drops the submitted values: the user must be told that nothing was saved
        self::assertStringContainsString("les paramètres n'ont pas été enregistrés", $messages[0]);
    }

    public function testPostWithValidTokenSavesAdvancedOptions(): void
    {
        $this->givenEditorsAssignationJournal();
        $specialVolumeValue = (string)Episciences_Review::ASSIGNMENT_EDITORS_DETAIL[Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS];

        $request = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'advancedAssignation' => [
                Episciences_Review::SETTING_EDITORS_ASSIGNMENT_DETAILS => [$specialVolumeValue],
                'save' => 'save',
            ],
        ], true);

        $this->dispatch(ReviewController::class, 'editorsassignation', $request);

        self::assertNotSame(
            [],
            (new Zend_Controller_Action_Helper_FlashMessenger())->setNamespace('success')->getCurrentMessages()
        );
        $journal = Episciences_ReviewsManager::find(RVID);
        self::assertInstanceOf(Episciences_Review::class, $journal);
        self::assertSame(
            Episciences_Review::ENABLED,
            $journal->getSetting(Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS)
        );
        self::assertSame(
            Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            WrittenReviewSettings::from($this->db)[Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT] ?? null
        );
    }

    public function testAssignationModeWithoutTokenIsForbiddenWithoutSaving(): void
    {
        $this->givenEditorsAssignationJournal(Episciences_Review::ASSIGNMENT_EDITORS_MODE['default']);
        $this->requestToken();

        $request = $this->xhrPostRequest([
            'editors_assignment_mode' => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
        ]);

        $result = $this->dispatch(ReviewController::class, 'assignationmode', $request);

        self::assertSame(403, $result->statusCode());
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    public function testAssignationModeWithValidTokenSavesMode(): void
    {
        $this->givenEditorsAssignationJournal(Episciences_Review::ASSIGNMENT_EDITORS_MODE['default']);

        $request = $this->xhrPostRequest([
            'editors_assignment_mode' => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
        ], true);

        $result = $this->dispatch(ReviewController::class, 'assignationmode', $request);

        self::assertNotSame(403, $result->statusCode());
        self::assertSame(
            Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            WrittenReviewSettings::from($this->db)[Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT] ?? null
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function modesOutsideTheForm(): iterable
    {
        yield 'unknown value' => ['3'];
        yield 'empty value' => [''];
        yield 'free text' => ['advanced'];
        yield 'list' => [[Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced']]];
    }

    #[DataProvider('modesOutsideTheForm')]
    public function testAssignationModeAcceptsOnlyTheModesOfTheForm(mixed $mode): void
    {
        $this->givenEditorsAssignationJournal(Episciences_Review::ASSIGNMENT_EDITORS_MODE['default']);

        $request = $this->xhrPostRequest(['editors_assignment_mode' => $mode], true);

        $result = $this->dispatch(ReviewController::class, 'assignationmode', $request);

        self::assertSame(400, $result->statusCode());
        self::assertIsString($result->json()['message'] ?? null);
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    public function testAssignationModeIsReadFromTheSubmittedForm(): void
    {
        $this->givenEditorsAssignationJournal(Episciences_Review::ASSIGNMENT_EDITORS_MODE['default']);

        $request = $this->xhrPostRequest(
            ['editors_assignment_mode' => Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined']],
            true,
            ['editors_assignment_mode' => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced']]
        );

        $result = $this->dispatch(ReviewController::class, 'assignationmode', $request);

        self::assertSame(200, $result->statusCode());
        self::assertSame(
            Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined'],
            WrittenReviewSettings::from($this->db)[Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT] ?? null
        );
    }

    public function testGetWithUnsetModeDoesNotWriteToDatabase(): void
    {
        $this->givenJournal();

        $form = $this->dispatch(ReviewController::class, 'editorsassignation', $this->getRequest())->view?->form;

        self::assertInstanceOf(Zend_Form::class, $form);
        self::assertSame(
            Episciences_Review::ASSIGNMENT_EDITORS_MODE['predefined'],
            $form->getElement(Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT)?->getValue()
        );
        self::assertSame([], WrittenReviewSettings::from($this->db));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    public function testPostWithNonArrayAssignmentOptionsDoesNotSaveOrFail(): void
    {
        $this->givenEditorsAssignationJournal();
        $specialVolumeValue = (string)Episciences_Review::ASSIGNMENT_EDITORS_DETAIL[Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS];

        // Scalar advancedAssignation subform value
        $request1 = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'advancedAssignation' => 'invalid',
        ], true);
        $this->dispatch(ReviewController::class, 'editorsassignation', $request1);
        self::assertSame([], WrittenReviewSettings::from($this->db));

        // Scalar top-level editorsAssignmentDetails alongside save and valid subform
        $request2 = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'editorsAssignmentDetails' => 'invalid',
            'advancedAssignation' => [
                Episciences_Review::SETTING_EDITORS_ASSIGNMENT_DETAILS => [$specialVolumeValue],
            ],
            'save' => 'save',
        ], true);
        $this->dispatch(ReviewController::class, 'editorsassignation', $request2);
        self::assertCount(0, WrittenReviewSettings::from($this->db));

        // Nested array inside top-level editorsAssignmentDetails is ignored while valid scalar entries save cleanly
        $request3 = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'editorsAssignmentDetails' => [['nested'], $specialVolumeValue],
            'advancedAssignation' => [
                Episciences_Review::SETTING_EDITORS_ASSIGNMENT_DETAILS => [$specialVolumeValue],
            ],
            'save' => 'save',
        ], true);
        $this->dispatch(ReviewController::class, 'editorsassignation', $request3);
        // Non-string systemAutoEditorsAssignment and omitted editorsAssignmentDetails do not save or fail
        $request4 = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => [Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced']],
            'advancedAssignation' => ['save' => 'save'],
        ], true);
        $this->dispatch(ReviewController::class, 'editorsassignation', $request4);

        $request5 = $this->postRequest([
            Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT => Episciences_Review::ASSIGNMENT_EDITORS_MODE['advanced'],
            'advancedAssignation' => ['save' => 'save'],
        ], true);
        $this->dispatch(ReviewController::class, 'editorsassignation', $request5);

        $journal = Episciences_ReviewsManager::find(RVID);
        self::assertInstanceOf(Episciences_Review::class, $journal);
        self::assertSame(
            Episciences_Review::ENABLED,
            $journal->getSetting(Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS)
        );
    }
}
