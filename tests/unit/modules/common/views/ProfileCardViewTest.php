<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Profile card (common user/profile_card.phtml): the photo is the one of the profile shown, not the
 * one of the logged-in user, and the private details need both the page and the visitor to allow them.
 */
final class ProfileCardViewTest extends ControllerTestCase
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
     * @param array<string, mixed> $options headingLevel, withPrivateDetails
     */
    private function render(array $user, array $options = []): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->user = $user + ['SCREEN_NAME' => 'Ada Editor', 'ROLES' => [], 'editorSections' => null];
        $view->assign($options);

        return $view->render('user/profile_card.phtml');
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

    /**
     * @return iterable<string, array{list<string>, int, array<string, mixed>, bool, bool, bool}>
     *         roles and uid of the visitor, journal settings, whether the person holds a role in the journal,
     *         whether the page asks for the private details, whether they are shown
     */
    public static function privateDetailsCases(): iterable
    {
        $other = self::UID + 1;
        yield 'secretary' => [['secretary'], $other, [], true, true, true];
        yield 'secretary, person of another journal' => [['secretary'], $other, [], false, true, false];
        yield 'secretary, dialog' => [['secretary'], $other, [], true, false, false];
        yield 'editor' => [['editor'], $other, [], true, true, true];
        yield 'encapsulated editor' => [['editor'], $other, ['encapsulateEditors' => '1'], true, true, false];
        yield 'guest editor' => [['guest_editor'], $other, [], true, true, false];
        yield 'member' => [['member'], $other, [], true, true, false];
        yield 'the person themself' => [['member'], self::UID, [], true, true, true];
        yield 'the person themself, dialog' => [['member'], self::UID, [], true, false, false];
        yield 'anonymous visitor' => [[], $other, [], true, true, false];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $settings
     */
    #[DataProvider('privateDetailsCases')]
    public function testPrivateDetails(array $roles, int $uid, array $settings, bool $inJournal, bool $asked, bool $shown): void
    {
        $this->givenJournal($settings);
        $this->db->respondTo('/FROM `USER_ROLES`/', $inJournal ? [['ROLEID' => 'reviewer']] : []);
        if ($roles !== []) {
            $this->logInAs($roles);
        }

        $html = $this->render(
            ['uid' => $uid, 'email' => 'ada@example.org', 'biography' => 'Wrote the first program', 'time_registered' => '2024-03-15 10:20:30'],
            $asked ? ['withPrivateDetails' => true] : []
        );

        foreach (['ada@example.org', 'Wrote the first program', '2024-03-15'] as $detail) {
            self::assertSame($shown, str_contains($html, $detail), $detail);
        }
    }

    public function testDialogHeadingNamesTheCard(): void
    {
        $html = $this->render(['uid' => self::UID]);

        self::assertMatchesRegularExpression('#<h2 [^>]*data-profile-card-title>Ada Editor</h2>#', $html);
        self::assertStringContainsString('<article class="profile-card" aria-label="Ada Editor">', $html);
    }

    public function testHeadingLevelFollowsThePage(): void
    {
        self::assertStringContainsString('<h3 ', $this->render(['uid' => self::UID], ['headingLevel' => 3]));
        self::assertStringNotContainsString('data-profile-card-title', $this->render(['uid' => self::UID], ['headingLevel' => 0]));
    }

    public function testValuesAreEscaped(): void
    {
        $this->logInAs(['member']);
        $xss = '"><script>alert(1)</script>';

        $html = $this->render([
            'uid' => self::UID,
            'SCREEN_NAME' => $xss,
            'orcid' => $xss,
            'email' => $xss,
            'biography' => $xss,
            'web_sites' => ['javascript:alert(1)', 'https://example.org/' . $xss],
            'affiliations' => [['label' => $xss, 'rorId' => $xss]],
            'ROLES' => [RVID => [$xss]],
        ], ['withPrivateDetails' => true]);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('href="javascript:', $html);
    }
}
