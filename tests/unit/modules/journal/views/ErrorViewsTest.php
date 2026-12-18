<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * The error views escape the messages they print unless the controller flags trusted markup.
 */
final class ErrorViewsTest extends TestCase
{
    private const string SCRIPTS = '/modules/journal/views/scripts/error/';

    /**
     * @param array<string, mixed> $vars
     */
    private function render(string $script, array $vars): string
    {
        $view = new class extends Zend_View {
            public function translate($messageid = null): string
            {
                return (string) $messageid;
            }
        };
        foreach ($vars as $name => $value) {
            $view->$name = $value;
        }
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPTS);

        return $view->render($script);
    }

    public function testErrorViewEscapesUntrustedMessages(): void
    {
        $html = $this->render('error.phtml', [
            'message' => '<img src=x onerror=alert(1)>',
            'description' => '<script>alert(2)</script>',
        ]);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testErrorViewRendersGuestLoginLinks(): void
    {
        $html = $this->render('error.phtml', [
            'message' => 'm',
            'showLoginLinks' => true,
        ]);

        self::assertStringContainsString('<a href="/user/login">', $html);
        self::assertStringContainsString('<a href="/user/create">', $html);
    }

    public function testErrorViewOmitsGuestLoginLinksByDefault(): void
    {
        self::assertStringNotContainsString('/user/login', $this->render('error.phtml', ['message' => 'm']));
    }

    public function testDenyAndHttpErrorViewsEscapeTheMessage(): void
    {
        foreach (['deny', 'http_error'] as $script) {
            $html = $this->render("$script.phtml", ['message' => '<b>x</b>']);
            self::assertStringNotContainsString('<b>', $html, $script);
        }
    }
}
