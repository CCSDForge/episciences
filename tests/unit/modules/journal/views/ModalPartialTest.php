<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use PHPUnit\Framework\TestCase;
use Zend_Form;
use Zend_View;

/**
 * Frame of the shared modal (partials/modal.phtml): a native <dialog> named by its title,
 * without script, whose width only comes from the view.
 */
final class ModalPartialTest extends TestCase
{
    private const string SCRIPTS = '/modules/journal/views/scripts/';

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars = []): string
    {
        $view = new class extends Zend_View {
            public function translate($messageid = null): string
            {
                return (string) $messageid;
            }
        };
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPTS);
        foreach ($vars as $name => $value) {
            $view->$name = $value;
        }

        return $view->render('partials/modal.phtml');
    }

    public function testTheFrameIsANamedDialogWithoutScript(): void
    {
        $html = $this->render();

        self::assertStringContainsString('<dialog id="modal-box" class="app-dialog app-modal" aria-labelledby="modal-title"', $html);
        self::assertStringContainsString('<h2 class="modal-title" id="modal-title">', $html);
        self::assertStringContainsString('aria-label="Fermer"', $html);
        self::assertStringContainsString('id="submit-modal"', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testTheFrameRendersTheFormGivenByTheView(): void
    {
        $form = new Zend_Form();
        $form->setView(new Zend_View());
        $form->addElement('text', 'mTitle');

        self::assertStringContainsString('id="mTitle"', $this->render(['form' => $form]));
    }

    public function testTheFrameIgnoresAContentThatIsNotAForm(): void
    {
        $html = $this->render([
            'style' => ['x' => '" onload="alert(1)'],
            'content' => '<script>alert(1)</script>',
            'form' => '<script>alert(1)</script>',
        ]);

        self::assertStringNotContainsString('onload', $html);
        self::assertStringNotContainsString('alert(1)', $html);
    }

    public function testTheWidthGivenByTheViewIsApplied(): void
    {
        self::assertStringContainsString(
            'style="width: min(50%, calc(100vw - 20px));"',
            $this->render(['style' => ['width' => '50%']])
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidStyleProvider(): array
    {
        return [
            'not a length' => [['width' => '50%;background:url(x)']],
            'other property' => [['height' => '50%']],
            'not an array' => ['width: 50%'],
        ];
    }

    /**
     * @dataProvider invalidStyleProvider
     */
    public function testAnyOtherStyleIsIgnored(mixed $style): void
    {
        self::assertStringNotContainsString('style=', $this->render(['style' => $style]));
    }

    public function testTheButtonsAreHiddenOnlyWhenAskedTo(): void
    {
        self::assertStringContainsString('modal-footer', $this->render());
        self::assertStringNotContainsString('modal-footer', $this->render(['buttons' => false]));
        self::assertStringNotContainsString('submit-modal', $this->render(['hideSubmit' => true]));
    }
}
