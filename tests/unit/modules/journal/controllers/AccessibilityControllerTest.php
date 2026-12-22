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
        $translate = new Zend_Translate([
            'adapter' => Zend_Translate::AN_ARRAY,
            'content' => ['(ouvre dans un nouvel onglet)' => '(notice ' . $locale . ')'],
            'locale' => $locale,
        ]);
        Zend_Registry::set('Zend_Translate', $translate);

        $controller = new AccessibilityController($this->getRequest(), new Zend_Controller_Response_HttpTestCase());
        // The view and its translate helper are shared by the tests: give it this translator
        $controller->view->getHelper('translate')->setTranslator($translate);
        $controller->indexAction();

        self::assertSame($language, $controller->view->statementLanguage);
        self::assertStringContainsString($expected, $controller->view->statementHtml);
        self::assertStringContainsString(
            'target="_blank"',
            $controller->view->statementHtml,
            'the Défenseur des droits links are external'
        );
        self::assertStringContainsString(
            '<span class="sr-only"> (notice ' . $locale . ')</span>',
            $controller->view->statementHtml
        );
    }
}
