<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Profile page of the portal (common user/user_profile.phtml): the photo is the one of the profile
 * shown, not the one of the logged-in user.
 */
final class UserProfileViewTest extends ControllerTestCase
{
    private const string UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest());
    }

    /**
     * @param array<string, mixed> $user
     */
    private function render(array $user): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->user = $user + ['SCREEN_NAME' => 'Ada Editor', 'ROLES' => [], 'editorSections' => null];

        return $view->render('user/user_profile.phtml');
    }

    public function testRootViewingAnotherAccountWithoutPhotoSeesTheInitialsOfThatAccount(): void
    {
        $this->logInAs(['root']);

        $html = $this->render(['uid' => self::UID + 1, 'uuid' => self::UUID, 'SCREEN_NAME' => 'Ada Editor']);

        // Never the photo of the logged-in root, and no photo request for an account without photo
        self::assertStringContainsString('src="/user/photo/name/Ada%20Editor/size/initials"', $html);
        self::assertStringNotContainsString('/user/photo/size/', $html);
        self::assertStringNotContainsString('/user/photo/uuid/', $html);
    }

    public function testOwnProfileWithoutPhotoShowsOwnInitials(): void
    {
        $this->logInAs(['member']);

        $html = $this->render(['uid' => self::UID, 'uuid' => self::UUID, 'SCREEN_NAME' => 'Grace Member']);

        self::assertStringContainsString('src="/user/photo/name/Grace%20Member/size/initials"', $html);
    }

    public function testProfileWithoutUuidNeverShowsThePhotoOfTheLoggedInUser(): void
    {
        $this->logInAs(['root']);

        $html = $this->render(['uid' => self::UID + 1]);

        self::assertStringNotContainsString('/user/photo/size/', $html);
        self::assertStringContainsString('/size/initials"', $html);
    }

    public function testAccountLessReviewerShowsTheirOwnInitials(): void
    {
        $this->logInAs(['secretary']);

        // Episciences_User_Tmp::toArray(): neither uid nor uuid
        $html = $this->render(['id' => 12, 'SCREEN_NAME' => 'Ada Lovelace', 'email' => 'ada@example.org']);

        self::assertStringContainsString('src="/user/photo/name/Ada%20Lovelace/size/initials"', $html);
    }
}
