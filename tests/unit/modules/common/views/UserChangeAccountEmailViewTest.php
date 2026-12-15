<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Rendering tests for user/change-account-email.phtml: the banner explains how the address will change.
 */
final class UserChangeAccountEmailViewTest extends TestCase
{
    private const CONFIRMATION_BANNER = 'Un lien de confirmation sera envoyé à la nouvelle adresse';
    private const ADMINISTRATOR_BANNER = 'un autre compte utilisateur';

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts');
        foreach ($vars as $name => $value) {
            $view->$name = $value;
        }

        return $view->render('user/change-account-email.phtml');
    }

    public function testTheOwnerIsToldAConfirmationLinkWillBeSent(): void
    {
        $html = $this->render(['confirmationRequired' => true, 'isNotAllowedToChangeEmail' => false]);

        self::assertStringContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringNotContainsString(self::ADMINISTRATOR_BANNER, $html);
    }

    public function testAnAdministratorIsToldTheChangeIsImmediate(): void
    {
        $html = $this->render(['confirmationRequired' => false, 'isNotAllowedToChangeEmail' => false]);

        self::assertStringContainsString(self::ADMINISTRATOR_BANNER, $html);
        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
    }

    public function testNoBannerWhenNoAccountWasLoaded(): void
    {
        // the action stops before setting the page variables when the account is not found
        $html = $this->render([]);

        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringNotContainsString(self::ADMINISTRATOR_BANNER, $html);
    }

    public function testNoConfirmationBannerWhenTheAddressCannotBeChanged(): void
    {
        $html = $this->render([
            'confirmationRequired' => true,
            'isNotAllowedToChangeEmail' => true,
            'infoMsg' => 'Plusieurs comptes ont été créés avec cette adresse de courriel.',
            'userloginsStr' => '',
        ]);

        self::assertStringNotContainsString(self::CONFIRMATION_BANNER, $html);
        self::assertStringContainsString('alert-warning', $html);
    }
}
