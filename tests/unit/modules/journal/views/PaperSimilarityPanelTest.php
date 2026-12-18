<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DateTimeImmutable;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Ui\PanelAction;
use Episciences\Tca\Ui\PanelContext;
use Episciences\Tca\Ui\PaperSimilarity;
use Episciences\Tca\Ui\PanelStatus;
use Episciences\Tca\Ui\SimilarityPanel;
use PHPUnit\Framework\TestCase;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Turnitin similarity check panel of the paper page (partials/paper_similarity.phtml and its body).
 */
final class PaperSimilarityPanelTest extends TestCase
{
    private mixed $previousTranslate = null;

    protected function setUp(): void
    {
        $this->previousTranslate = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
    }

    protected function tearDown(): void
    {
        if ($this->previousTranslate !== null) {
            Zend_Registry::set('Zend_Translate', $this->previousTranslate);
        } else {
            Zend_Registry::getInstance()->offsetUnset('Zend_Translate');
        }
    }

    private function render(SimilarityPanel $panel, string $language = 'fr'): string
    {
        $content = $language === 'en' ? require APPLICATION_PATH . '/languages/en/views.php' : ['x' => 'x'];
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => $content, 'locale' => $language]));

        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->panel = $panel;
        $view->docId = 4242;

        return $view->render('partials/paper_similarity.phtml');
    }

    public function testACompleteCheckShowsTheScoreWithItsLevelAndTheReportButtons(): void
    {
        $html = $this->render(new SimilarityPanel(PanelStatus::COMPLETE, null, 23.0, [PanelAction::VIEW_REPORT, PanelAction::DOWNLOAD_PDF]));

        self::assertStringContainsString('similarity-check-score-medium', $html);
        self::assertMatchesRegularExpression('/23 %\s*\(modéré\)/', $html, 'the level is written, not only coloured');
        self::assertStringContainsString('data-similarity-action="viewer"', $html);
        self::assertStringContainsString('href="/similaritycheck/pdf?docid=4242"', $html);
        self::assertStringNotContainsString('data-similarity-action="start"', $html);
    }

    public function testThePanelHasALiveRegionAndTheTextsOfTheScript(): void
    {
        $html = $this->render(new SimilarityPanel(PanelStatus::NOT_CHECKED, actions: [PanelAction::START]));

        self::assertMatchesRegularExpression('/class="similarity-check-message" role="status" aria-live="polite"/', $html);
        self::assertStringContainsString('data-docid="4242"', $html);
        self::assertStringContainsString('data-confirm-start="Chaque analyse est factur', $html);
        self::assertStringContainsString('data-similarity-action="start"', $html);
        self::assertStringContainsString('Aucune analyse de similarité pour cette version.', $html);
    }

    public function testAnErrorAndAWaitingCheckAreSaidInWords(): void
    {
        $error = $this->render(new SimilarityPanel(PanelStatus::ERROR, SimilarityPanel::errorMessage('FILE_LOCKED')));
        $running = $this->render(new SimilarityPanel(PanelStatus::RUNNING, 'Analyse en cours…'));

        self::assertStringContainsString('text-danger', $error);
        self::assertStringContainsString('Le fichier est verrouillé ou protégé par un mot de passe.', $error);
        self::assertStringContainsString('data-waiting="1"', $running);
        self::assertMatchesRegularExpression('/fa-spinner[^>]*aria-hidden="true"/', $running);
    }

    public function testThePanelIsTranslated(): void
    {
        $html = $this->render(new SimilarityPanel(PanelStatus::COMPLETE, null, 41.0, [PanelAction::VIEW_REPORT, PanelAction::DOWNLOAD_PDF]), 'en');

        foreach (['Turnitin similarity check', 'Similarity score:', '41 %', '(high)', 'View the interactive report', 'new tab', 'Download the PDF report', 'Each check is billed'] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function testANewCheckAfterAFailureSaysItIsBilled(): void
    {
        $html = $this->render(new SimilarityPanel(PanelStatus::ERROR, SimilarityPanel::errorMessage('PROCESSING_ERROR'), actions: [PanelAction::START]), 'en');

        self::assertStringContainsString('Start a new check (billed)', $html);
        self::assertStringContainsString('data-popup-blocked="The browser blocked', $html);
    }

    /**
     * Every message the panel and its buttons can give has an English translation (keys are the French strings).
     */
    public function testEveryMessageOfThePanelIsTranslated(): void
    {
        $catalog = require APPLICATION_PATH . '/languages/en/views.php';
        $codes = [...array_map(static fn(SubmissionErrorCode $code): string => $code->value, SubmissionErrorCode::cases()), SubmissionErrorCode::MANUSCRIPT_UNAVAILABLE, SubmissionErrorCode::MANUSCRIPT_TOO_LARGE];
        $messages = array_map(SimilarityPanel::errorMessage(...), $codes);
        $context = new PanelContext(true, now: new DateTimeImmutable('2026-12-18 23:00:00'));
        foreach (['QUEUED' => [], 'UPLOADED' => [], 'PDF_REQUESTED' => ['overall_match_percentage' => 3], 'COMPLETE' => [], 'FAILED' => ['failed_step' => 'UPLOADED'], 'STALLED' => ['failed_step' => 'CREATING'], 'CREATED' => ['status_changed_at' => '2026-12-18 01:00:00']] as $status => $row) {
            $messages[] = SimilarityPanel::of(self::check($status, $row), $context)->message;
        }
        $reflection = new \ReflectionClass(PaperSimilarity::class);
        $messages = [...$messages, ...array_values($reflection->getConstants())];

        foreach (array_filter($messages) as $message) {
            self::assertArrayHasKey($message, $catalog, $message);
        }
    }

    /** @param array<string, mixed> $row */
    private static function check(string $status, array $row): SubmissionRecord
    {
        return SubmissionRecord::fromRow($row + [
            'id' => 1,
            'docid' => 4242,
            'paperid' => 4242,
            'rvid' => 3,
            'submission_id' => 'e884f478-9757-41c7-80da-37b94ebb2838',
            'status' => $status,
            'status_changed_at' => '2026-12-18 22:00:00',
            'created_at' => '2026-12-18 10:00:00',
        ]);
    }
}
