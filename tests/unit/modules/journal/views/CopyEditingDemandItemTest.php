<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use AdministratepaperController;
use Episciences_CommentsManager;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use unit\modules\ControllerTestCase;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * Badge of a copy editing request or answer: it has the colour of the status given to the paper.
 */
final class CopyEditingDemandItemTest extends ControllerTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Zend_Registry::set('Zend_Locale', new Zend_Locale('en'));
        // Texts are left as they are written in the code
        Zend_Registry::set('Zend_Translate', new Zend_Translate(['adapter' => 'array', 'content' => ['x' => 'x'], 'locale' => 'en', 'disableNotices' => true]));
    }

    private static function render(int|string $type): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->item = [
            'PCID' => 1,
            'DOCID' => 1,
            'UID' => 999999,
            'SCREEN_NAME' => 'Jane Doe',
            'WHEN' => '2026-01-01 00:00:00',
            'MESSAGE' => 'Message',
            'TYPE' => $type,
        ];
        $view->paperId = 1;
        $view->linkToLatestDocId = '/1';

        return $view->render('partials/copy_editing_demand_item.phtml');
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function badges(): array
    {
        return [
            'sources submitted' => [Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER, Episciences_Paper::STATUS_CE_AUTHOR_SOURCES_DEPOSED],
            'formatting by the author requested' => [Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_FORMATTING_REQUEST, Episciences_Paper::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION],
            'formatted version submitted' => [Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER, Episciences_Paper::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED],
            'formatted version accepted' => [Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_VALIDATED_REQUEST, Episciences_Paper::STATUS_CE_AUTHOR_FORMATTING_DEPOSED],
            'formatting by the journal completed' => [Episciences_CommentsManager::TYPE_REVIEW_FORMATTING_DEPOSED_REQUEST, Episciences_Paper::STATUS_CE_REVIEW_FORMATTING_DEPOSED],
            'sources requested' => [Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST, Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES],
            'validation by the author requested' => [Episciences_CommentsManager::TYPE_ACCEPTED_ASK_AUTHOR_VALIDATION, Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION],
        ];
    }

    #[DataProvider('badges')]
    public function testBadgeHasTheColourOfTheStatusOfThePaper(int $type, int $status): void
    {
        // The type comes from the database as a string
        self::assertStringContainsString('class="label label-status-' . $status . '"', self::render((string)$type));
    }

    public function testFinalVersionIsALinkWithoutBadge(): void
    {
        $html = self::render(Episciences_CommentsManager::TYPE_CE_AUTHOR_FINAL_VERSION_SUBMITTED);

        self::assertStringContainsString('btn btn-primary', $html);
        self::assertStringNotContainsString('label-status-', $html);
    }

    public function testTypeWithoutStatusHasANeutralBadge(): void
    {
        self::assertStringContainsString('class="label label-default"', self::render(Episciences_CommentsManager::TYPE_EDITOR_COMMENT));
    }

    /**
     * The colours follow the statuses set by the copy editing actions.
     */
    public function testRequestsMatchTheStatusSetByTheirAction(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratepaperController.php';
        $config = new ReflectionMethod(AdministratepaperController::class, 'copyEditingActionConfig');
        $actions = ['waitingforauthorsources', 'waitingforauthorformatting', 'reviewformattingdeposed', 'copyeditingacceptfinalversion', 'acceptedaskauthorvalidation'];

        foreach ($actions as $action) {
            $settings = $config->invoke(null, $action);
            self::assertIsArray($settings, $action);
            self::assertSame($settings['newStatus'], Episciences_CommentsManager::COPY_EDITING_PAPER_STATUS[$settings['commentType']] ?? null, $action);
        }
    }
}
