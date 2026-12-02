<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AccessibilityController;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Registry;
use Zend_Translate;

/**
 * /accessibility: accessibility statement in the language of the interface, English otherwise.
 */
final class AccessibilityControllerTest extends ControllerTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AccessibilityController');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function languageProvider(): array
    {
        return [
            'French interface' => ['fr', 'fr', 'État de conformité'],
            'English interface' => ['en', 'en', 'mailto:a11y@episciences.org'],
            'other interface language' => ['de', 'en', 'mailto:a11y@episciences.org'],
        ];
    }

    #[DataProvider('languageProvider')]
    public function testIndexShowsTheStatementInTheInterfaceLanguage(string $locale, string $language, string $expected): void
    {
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => Zend_Translate::AN_ARRAY,
            'content' => ['Accessibilité : non conforme' => 'Accessibilité : non conforme'],
            'locale' => $locale,
        ]));

        $controller = new AccessibilityController($this->getRequest(), new Zend_Controller_Response_HttpTestCase());
        $controller->indexAction();

        self::assertSame($language, $controller->view->statementLanguage);
        self::assertStringContainsString($expected, $controller->view->statementHtml);
    }
}
