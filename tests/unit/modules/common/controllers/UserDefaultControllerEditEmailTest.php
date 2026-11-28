<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Episciences_User_Form_Edit;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The email is display-only in the profile form (UserDefaultController::editAction()):
 * a submission without it is accepted, a posted value is never saved, and the stored
 * address is still shown when the form comes back with a validation error.
 */
final class UserDefaultControllerEditEmailTest extends TestCase
{
    private const STORED_EMAIL = 'stored@example.org';

    protected function setUp(): void
    {
        require_once APPLICATION_PATH . '/modules/common/controllers/UserDefaultController.php';
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function withStoredEmail(array $post): array
    {
        $method = new ReflectionMethod(\UserDefaultController::class, 'withStoredEmail');

        return $method->invoke(null, $post, self::STORED_EMAIL);
    }

    private function form(): Episciences_User_Form_Edit
    {
        $form = new Episciences_User_Form_Edit(['UID' => 1788032]);
        $form->setDefaults(['EMAIL' => self::STORED_EMAIL]);

        return $form;
    }

    public function testThePostedEmailIsReplacedByTheStoredOne(): void
    {
        $post = $this->withStoredEmail(['submit' => '', 'ccsd' => ['LASTNAME' => 'Doe', 'EMAIL' => 'forged@example.org']]);

        self::assertSame(self::STORED_EMAIL, $post['ccsd']['EMAIL']);
        self::assertSame('Doe', $post['ccsd']['LASTNAME']);
        self::assertSame('', $post['submit']);
    }

    public function testTheStoredEmailIsAddedWhenNotPosted(): void
    {
        self::assertSame(['ccsd' => ['EMAIL' => self::STORED_EMAIL]], $this->withStoredEmail([]));
        self::assertSame(['ccsd' => ['EMAIL' => self::STORED_EMAIL]], $this->withStoredEmail(['ccsd' => 'not an array']));
    }

    public function testTheEmailIsNotRequiredNorPartOfTheSavedValues(): void
    {
        $form = $this->form();
        $form->isValid($this->withStoredEmail(['ccsd' => ['LASTNAME' => 'Doe']]));

        self::assertSame([], $form->getSubForm('ccsd')?->getElement('EMAIL')?->getMessages());
        self::assertArrayNotHasKey('EMAIL', $form->getValues()['ccsd']);
    }

    public function testTheStoredEmailIsStillShownAfterAValidationError(): void
    {
        $form = $this->form();
        // An empty last name fails validation: the form is displayed again
        self::assertFalse($form->isValid($this->withStoredEmail(['ccsd' => ['LASTNAME' => '']])));

        self::assertSame(self::STORED_EMAIL, $form->getSubForm('ccsd')?->getElement('EMAIL')?->getValue());
    }
}
