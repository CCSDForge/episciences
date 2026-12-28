<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use PHPUnit\Framework\TestCase;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Statistics page: a chart without any data is replaced by a message (stats/chart-panel.phtml).
 */
final class StatsChartPanelViewTest extends TestCase
{
    private const CHARTS = ['submissions-by-year-chart', 'submissions-by-repo-chart', 'submissions-delay-chart'];

    private ?Zend_Translate $previousTranslate = null;

    public static function setUpBeforeClass(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/StatsController.php';
    }

    protected function setUp(): void
    {
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
        $this->useTranslations(['x' => 'x'], 'fr');
    }

    protected function tearDown(): void
    {
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
        }
    }

    /**
     * @param array<string, string> $content
     */
    private function useTranslations(array $content, string $language): void
    {
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => $content, 'locale' => $language]));
    }

    private function render(bool $hasData): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->chart1Title = 'Soumissions';
        $view->chart2Title = 'Par année';
        $view->chart3Title = 'Par archive';
        $view->chart4Title = 'Délais par année';
        $view->charts = [
            'byYear' => ['hasData' => $hasData, 'imported' => ['2023' => 5]],
            'byRepo' => ['hasData' => $hasData],
            'delays' => ['hasData' => $hasData],
        ];

        return $view->render('stats/submissions.phtml');
    }

    public function testChartsWithData(): void
    {
        $html = $this->render(true);

        foreach (self::CHARTS as $id) {
            self::assertStringContainsString('<canvas id="' . $id . '"', $html);
            self::assertStringContainsString('data-chart="' . $id . '"', $html);
        }

        self::assertStringNotContainsString('Aucune donnée disponible.', $html);
    }

    public function testChartsWithoutData_MessageInsteadOfTheChartAndItsExport(): void
    {
        $html = $this->render(false);

        self::assertStringNotContainsString('<canvas', $html);
        self::assertStringNotContainsString('data-chart=', $html);
        self::assertSame(count(self::CHARTS), substr_count($html, 'Aucune donnée disponible.'));

        // the panels are kept, with the note which explains why there is nothing to draw
        self::assertStringContainsString('Par archive', $html);
        self::assertStringContainsString('Délais par année', $html);
        self::assertStringContainsString('Articles importés non représentés : 5 en 2023.', $html);
    }

    public function testChartsWithoutData_MessageInEnglish(): void
    {
        $this->useTranslations(require APPLICATION_PATH . '/languages/en/views.php', 'en');

        self::assertStringContainsString('No data available.', $this->render(false));
    }
}
