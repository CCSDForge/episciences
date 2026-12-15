<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Auth;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_Auth_Storage_NonPersistent;
use Zend_View;

/**
 * Accessibility and UX tests for layout/commons/user.phtml.
 */
final class UserMenuViewTest extends TestCase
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

    private function renderUserMenu(): DOMXPath
    {
        $user = new Episciences_User();
        $user->setUid(999999999);
        $user->setScreenName('Alice Martin');
        $user->setRoles(['reviewer']);
        Episciences_Auth::setIdentity($user);

        $view = new Zend_View();
        $view->setScriptPath([
            APPLICATION_PATH . '/modules/common/views/scripts',
            APPLICATION_PATH . '/modules/common/views/layout',
        ]);
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $view->render('commons/user.phtml'));
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function single(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    public function testUserMenuUsesAccessibleButtonTriggerInitialsFallbackAndModernActions(): void
    {
        $xpath = $this->renderUserMenu();

        $trigger = $this->single($xpath, '//button[contains(@class, "user-menu__trigger")]');
        self::assertSame('button', $trigger->getAttribute('type'));
        // Disclosure pattern: the panel is not an ARIA menu, so no aria-haspopup
        self::assertFalse($trigger->hasAttribute('aria-haspopup'));
        self::assertSame('false', $trigger->getAttribute('aria-expanded'));
        $this->single($xpath, '//*[@id="' . $trigger->getAttribute('aria-controls') . '" and contains(@class, "user-menu__panel")]');

        // The avatar repeats the "Mon espace" link: out of the keyboard and screen reader paths
        $avatarLink = $this->single($xpath, '//a[contains(@class, "user-menu__avatar-link")]');
        self::assertSame('-1', $avatarLink->getAttribute('tabindex'));
        self::assertSame('true', $avatarLink->getAttribute('aria-hidden'));

        $this->single($xpath, '//i[contains(@class, "user-menu__chevron") and @aria-hidden="true"]');

        // No layout table inside the user menu
        $tables = $xpath->query('//table');
        self::assertNotFalse($tables);
        self::assertSame(0, $tables->length);

        // Initials avatar fallback when user has no uploaded photo
        $thumb = $this->single($xpath, '//img[contains(@class, "user-photo-thumb")]');
        self::assertStringContainsString('/user/photo/name/Alice%20Martin/size/initials', $thumb->getAttribute('src'));
        self::assertSame('', $thumb->getAttribute('alt'));

        $normal = $this->single($xpath, '//img[contains(@class, "user-photo-normal")]');
        self::assertStringContainsString('/user/photo/name/Alice%20Martin/size/initials', $normal->getAttribute('src'));
        self::assertSame('', $normal->getAttribute('alt'));

        // Actions: email change present, API password reset removed
        $this->single($xpath, '//ul[contains(@class, "user-menu__actions")]//a[@href="/user"]');
        $this->single($xpath, '//ul[contains(@class, "user-menu__actions")]//a[@href="/user/edit"]');
        $this->single($xpath, '//ul[contains(@class, "user-menu__actions")]//a[@href="/user/change_account_email"]');
        $this->single($xpath, '//ul[contains(@class, "user-menu__actions")]//a[@href="/user/changepassword"]');
        // Every focusable item of the panel sits in a list item (Bootstrap arrow-key navigation)
        $this->single($xpath, '//ul[contains(@class, "user-menu__footer")]/li/a[@href="/user/logout"]');

        $apiResetLinks = $xpath->query('//a[@href="/user/reset_api_password"]');
        self::assertNotFalse($apiResetLinks);
        self::assertSame(0, $apiResetLinks->length);
    }
}
