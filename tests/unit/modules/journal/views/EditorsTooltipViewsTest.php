<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Editor;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use Zend_View;

/**
 * Tooltips listing several editors: Bootstrap shows their title as text
 * (activateTooltips() sets html: false), so the names are joined as plain text.
 */
final class EditorsTooltipViewsTest extends TestCase
{
    private const string SCRIPTS = '/modules/journal/views/scripts/';

    // Screen names are cleaned of markup when set: check the attribute escaping
    private const string NAME = 'Ada & "Byron"';

    private const string ESCAPED_NAME = 'Ada &amp; &quot;Byron&quot;';

    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPTS);
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');

        return $view;
    }

    /**
     * @return list<Episciences_Editor>
     */
    private function editors(int $count): array
    {
        $editors = [];
        for ($i = 1; $i <= $count; $i++) {
            $editor = new Episciences_Editor();
            $editor->setScreenName($i === 1 ? self::NAME : 'Ada Lovelace ' . $i);
            $editors[] = $editor;
        }

        return $editors;
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function editorsListProvider(): array
    {
        return [
            'volume' => ['volume/editors_list.phtml', 3],
            'section' => ['section/editors_list.phtml', 2],
        ];
    }

    /**
     * @dataProvider editorsListProvider
     */
    public function testEditorsListTooltipIsPlainText(string $script, int $count): void
    {
        $view = $this->view();
        $view->editors = $this->editors($count);

        $html = $view->render($script);

        self::assertStringNotContainsString('&lt;br', $html);
        self::assertStringNotContainsString('&lt;span', $html);
        self::assertStringContainsString(
            'title="' . self::ESCAPED_NAME . ', Ada Lovelace 2',
            $html
        );
    }

    public function testAssignedEditorsTooltipIsPlainText(): void
    {
        $users = [];
        foreach ([self::NAME, 'Ada Lovelace'] as $name) {
            $user = new Episciences_User();
            $user->setScreenName($name);
            $users[] = $user;
        }

        $view = $this->view();
        $view->paper = null;
        $view->users = $users;
        $view->userRole = 'editor';

        $html = $view->render('partials/paper_assigned_editors_copyeditors.phtml');

        self::assertStringNotContainsString('&lt;br', $html);
        self::assertStringContainsString(
            'title="' . self::ESCAPED_NAME . ', Ada Lovelace"',
            $html
        );
    }
}
