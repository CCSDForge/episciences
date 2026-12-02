<?php

declare(strict_types=1);

namespace unit\library\Ccsd\Form\Decorator;

use Ccsd_Form_Decorator_Picture;
use Ccsd_User_Models_User;
use Episciences_Auth;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_Auth_Storage_NonPersistent;
use Zend_Form_Element_File;
use Zend_View;

/**
 * Unit tests for Ccsd_Form_Decorator_Picture and Ccsd_User_Models_User::getInitialsPhotoUrl().
 */
final class PictureTest extends TestCase
{
    protected function setUp(): void
    {
        Episciences_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
        Episciences_Auth::getInstance()->clearIdentity();
    }

    protected function tearDown(): void
    {
        Episciences_Auth::getInstance()->clearIdentity();
    }

    public function testGetInitialsPhotoUrlEncodesScreenNameAndOptionalVersion(): void
    {
        self::assertSame(
            '/user/photo/name/Jean+Dupont/size/initials',
            Ccsd_User_Models_User::getInitialsPhotoUrl('Jean Dupont')
        );
        self::assertSame(
            '/user/photo/name/Jean+Dupont/size/initials?v=42',
            Ccsd_User_Models_User::getInitialsPhotoUrl('Jean Dupont', '42')
        );
    }

    private function makeDecorator(int $uid): Ccsd_Form_Decorator_Picture
    {
        $element = new Zend_Form_Element_File('PHOTO');
        $element->setView(new Zend_View());

        $decorator = new Ccsd_Form_Decorator_Picture(['uid' => $uid]);
        $decorator->setElement($element);

        return $decorator;
    }

    public function testRenderReturnsContentUnchangedWhenNotLoggedIn(): void
    {
        $decorator = $this->makeDecorator(999999999);
        $result = $decorator->render('<input type="file"/>');

        self::assertSame('<input type="file"/>', $result);
    }

    public function testRenderShowsInitialsAvatarWithoutDeleteButtonWhenUserHasNoPhoto(): void
    {
        $user = new Episciences_User();
        $user->setUid(999999999);
        $user->setScreenName('Alice Martin');
        Episciences_Auth::setIdentity($user);

        $decorator = $this->makeDecorator(999999999);
        $html = $decorator->render('<input type="file"/>');

        self::assertStringContainsString('/user/photo/name/Alice+Martin/size/initials', $html);
        self::assertStringContainsString('alt=""', $html);
        self::assertStringNotContainsString('delete-photo', $html);
    }
}
