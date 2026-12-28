<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Web sites of a profile (user/user_additional_profile_informations.phtml): only http(s) URLs become
 * links, including values set before the check of Episciences_User::setWebSites() (user in session).
 */
final class UserAdditionalProfileInformationsViewTest extends TestCase
{
    public function testOnlyHttpWebSitesAreRendered(): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');

        $html = $view->partial('user/user_additional_profile_informations.phtml', [
            'webSites' => ['https://example.org/a?b=1&c=2', 'javascript://example.com/%0Aalert(1)', 'ftp://example.com/file'],
            'socialMedias' => [],
        ]);

        self::assertStringContainsString('href="https://example.org/a?b=1&amp;c=2"', $html);
        self::assertStringNotContainsString('javascript', $html);
        self::assertStringNotContainsString('ftp:', $html);
    }

    public function testNoParagraphWithoutHttpWebSite(): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');

        $html = $view->partial('user/user_additional_profile_informations.phtml', [
            'webSites' => ['javascript://example.com/%0Aalert(1)'],
            'socialMedias' => [],
        ]);

        self::assertStringNotContainsString('<p>', $html);
    }

    public function testSocialMediaUrlsAreEncodedAndLabelsEscapedOnce(): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');

        $html = $view->partial('user/user_additional_profile_informations.phtml', [
            'webSites' => [],
            'socialMedias' => ['@a?b#c', '@alice@mastodon.social', 'bob.bsky.social', 'O&Brien'],
        ]);

        // X handle: a path segment, never a query or a fragment
        self::assertStringContainsString('href="https://x.com/a%3Fb%23c"', $html);
        self::assertStringContainsString('href="https://mastodon.social/@alice"', $html);
        self::assertStringContainsString('href="https://bsky.app/profile/bob.bsky.social"', $html);
        // Escaped once: no double-escaped entity in the label
        self::assertStringContainsString('O&amp;Brien', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }

    public function testAHandleWithoutProfileIsShownAsText(): void
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');

        $html = $view->partial('user/user_additional_profile_informations.phtml', [
            'webSites' => [],
            'socialMedias' => ['https://social.example.org/about'],
        ]);

        self::assertStringContainsString('https://social.example.org/about', $html);
        self::assertStringNotContainsString('<a ', $html);
    }
}
