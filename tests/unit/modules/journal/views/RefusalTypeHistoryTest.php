<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Paper;
use Episciences_Paper_Logger;
use unit\modules\ControllerTestCase;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Type of a refusal in the history of a paper and in its activity timeline.
 */
final class RefusalTypeHistoryTest extends ControllerTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        // Texts are left as they are written in the code
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'en', 'disableNotices' => true]));
    }

    private static function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');

        return $view;
    }

    private static function text(string $html): string
    {
        return trim((string)preg_replace('/\s+/', ' ', strip_tags($html)));
    }

    public function testTypeAndNameFollowTheStatus(): void
    {
        $view = self::view();
        $view->status = 'refusé';
        $view->refusalLabel = 'Desk reject - Scope <img src=x>';

        self::assertSame('Refusé - Desk reject - Scope &lt;img src=x&gt;', self::text($view->render('partials/paper_history_logs_status.phtml')), 'escaped: the name is typed by the journal');
    }

    public function testStatusWithoutTypeIsUnchanged(): void
    {
        $view = self::view();
        $view->status = 'refusé';
        $view->refusalLabel = null;

        self::assertSame('Refusé', self::text($view->render('partials/paper_history_logs_status.phtml')));
    }

    public function testTimelineRecapShowsTheTypeOnce(): void
    {
        $view = self::view();
        $view->block = [
            'VERSION' => 1,
            'CATEGORY' => Episciences_Paper_Logger::getCategory(Episciences_Paper_Logger::CODE_STATUS),
            'DATE' => '2026-01-01 00:00:00',
            'LOGS' => [[
                'LOGID' => 1,
                'ACTION' => Episciences_Paper_Logger::CODE_STATUS,
                'DATE' => '2026-01-01 00:00:00',
                'DETAIL' => json_encode(['status' => Episciences_Paper::STATUS_REFUSED, 'refusal_type' => 'after_review', 'template_name' => ['en' => 'Weak <b>reports</b>']]),
            ]],
        ];

        self::assertSame(1, substr_count($view->render('partials/activity_timeline_recap_block.phtml'), 'Refus après évaluation - Weak &lt;b&gt;reports&lt;/b&gt;'));
    }
}
