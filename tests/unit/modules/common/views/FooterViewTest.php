<?php

declare(strict_types=1);

namespace unit\modules\common\views;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Episciences_Review;
use PHPUnit\Framework\TestCase;
use Zend_Registry;
use Zend_View;

/**
 * Accessibility and structural tests for layout/commons/footer.phtml.
 */
final class FooterViewTest extends TestCase
{
    private bool $hadReviewSettings = false;

    /** @var mixed */
    private mixed $previousReviewSettings = null;

    protected function setUp(): void
    {
        if (Zend_Registry::isRegistered('reviewSettings')) {
            $this->hadReviewSettings = true;
            $this->previousReviewSettings = Zend_Registry::get('reviewSettings');
        }
        Zend_Registry::set('reviewSettings', [
            Episciences_Review::SETTING_CONTACT_JOURNAL_EMAIL => 'journal@example.org',
            Episciences_Review::SETTING_CONTACT_TECH_SUPPORT_EMAIL => 'support@example.org',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->hadReviewSettings) {
            Zend_Registry::set('reviewSettings', $this->previousReviewSettings);
        } else {
            Zend_Registry::set('reviewSettings', []);
        }
    }

    private function renderFooter(): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/common/views/layout');
        $view->addHelperPath('Episciences/View/Helper', 'Episciences_View_Helper');

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $view->render('commons/footer.phtml'));
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    public function testFooterListsContainOnlyListItemsAndReferenceHeadings(): void
    {
        $xpath = $this->renderFooter();
        $lists = $xpath->query('//footer//ul');
        self::assertNotFalse($lists);
        self::assertSame(3, $lists->length);

        foreach ($lists as $list) {
            self::assertInstanceOf(DOMElement::class, $list);

            $nonLiChildren = $xpath->query('./*[not(self::li)]', $list);
            self::assertNotFalse($nonLiChildren);
            self::assertSame(0, $nonLiChildren->length, 'Footer <ul> must only contain <li> direct children');

            $labelledBy = $list->getAttribute('aria-labelledby');
            self::assertNotSame('', $labelledBy);
            $headings = $xpath->query('//footer//h2[@id="' . $labelledBy . '" and contains(@class, "footer-heading")]');
            self::assertNotFalse($headings);
            self::assertSame(1, $headings->length);
        }
    }

    public function testFooterBlankTargetLinksAnnounceNewWindow(): void
    {
        $xpath = $this->renderFooter();
        $externalLinks = $xpath->query('//footer//a[@target="_blank"]');
        self::assertNotFalse($externalLinks);
        self::assertGreaterThan(0, $externalLinks->length);

        foreach ($externalLinks as $link) {
            self::assertInstanceOf(DOMElement::class, $link);
            $srOnly = $xpath->query('.//span[contains(@class, "sr-only")]', $link);
            self::assertNotFalse($srOnly);
            self::assertSame(1, $srOnly->length, 'target="_blank" link should have a screen-reader new-window hint');
        }
    }

    public function testContactLinkIsRenderedForHttpUrlsOnly(): void
    {
        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_CONTACT_JOURNAL => 'https://example.org/contact?a=1&b=2']);
        $links = $this->renderFooter()->query('//a[@href="https://example.org/contact?a=1&b=2"]');
        self::assertNotFalse($links);
        self::assertSame(1, $links->length);

        Zend_Registry::set('reviewSettings', [Episciences_Review::SETTING_CONTACT_JOURNAL => 'javascript:alert(1)']);
        $scriptLinks = $this->renderFooter()->query('//a[starts-with(@href, "javascript")]');
        self::assertNotFalse($scriptLinks);
        self::assertSame(0, $scriptLinks->length);
    }
}
