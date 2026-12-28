<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Acl;
use Episciences_Review;
use Episciences_Reviewer_Reviewing;
use Episciences_User_Assignment;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_View;

/**
 * Links of the "my reviews" panel of the dashboard (journal user/dashboard.phtml).
 */
final class DashboardReviewingsLinksTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest());
        $this->givenJournal();
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool}> role, has reviews, reviews link, statistics link
     */
    public static function cases(): iterable
    {
        yield 'reviewer with reviews' => [Episciences_Acl::ROLE_REVIEWER, true, true, true];
        yield 'reviewer without review' => [Episciences_Acl::ROLE_REVIEWER, false, false, true];
        yield 'editor with reviews, not a reviewer' => [Episciences_Acl::ROLE_EDITOR, true, true, false];
        yield 'member with reviews' => [Episciences_Acl::ROLE_MEMBER, true, false, false];
    }

    #[DataProvider('cases')]
    public function testLinks(string $role, bool $hasReviews, bool $reviewsLink, bool $statisticsLink): void
    {
        $html = $this->renderDashboard($role, $hasReviews ? [$this->reviewing(Episciences_Reviewer_Reviewing::STATUS_WIP)] : []);

        self::assertSame($reviewsLink, str_contains($html, 'href="/paper/ratings" class="btn'));
        self::assertSame($reviewsLink, str_contains($html, 'btn-primary'));
        self::assertSame($statisticsLink, str_contains($html, 'href="/myreviewstats"'));
    }

    public function testWhatIsLeftToDoComesFirstWithItsDelay(): void
    {
        $html = $this->renderDashboard(Episciences_Acl::ROLE_REVIEWER, [
            $this->reviewing(Episciences_Reviewer_Reviewing::STATUS_COMPLETE, '2020-01-01 00:00:00'),
            $this->reviewing(Episciences_Reviewer_Reviewing::STATUS_PENDING, '2020-01-01 00:00:00'),
            $this->reviewing(Episciences_Reviewer_Reviewing::STATUS_PENDING, '2999-01-01 00:00:00'),
            $this->reviewing(Episciences_Reviewer_Reviewing::STATUS_UNANSWERED),
        ]);
        $text = (string)preg_replace('/\s+/u', ' ', strip_tags($html));

        self::assertStringContainsString('1 invitation en attente 2 relectures en attente 1 en retard 1 relecture terminée Total : 4 relectures', $text);
        self::assertStringContainsString('À faire 3', $text);
        self::assertStringContainsString('href="/paper/ratings?ratingStatus%5B0%5D=2"', $html);
    }

    public function testNothingToDoHasNoMainButton(): void
    {
        $html = $this->renderDashboard(Episciences_Acl::ROLE_REVIEWER, [$this->reviewing(Episciences_Reviewer_Reviewing::STATUS_COMPLETE)]);

        self::assertStringNotContainsString('btn-primary', $html);
    }

    public function testGuestEditorsReachTheReviewerStatisticsFromTheirAssignedPapers(): void
    {
        $html = $this->renderDashboard(Episciences_Acl::ROLE_GUEST_EDITOR, []);

        self::assertSame(1, substr_count($html, 'href="/reviewersstats"'));
        self::assertStringNotContainsString('panel-title">Statistiques des relecteurs', $html);
        self::assertMatchesRegularExpression('#Articles assignés</h2>.*href="/reviewersstats".*Mes articles</h2>#s', $html);
    }

    private function reviewing(int $status, ?string $deadline = null): Episciences_Reviewer_Reviewing
    {
        $assignment = $this->createMock(Episciences_User_Assignment::class);
        $assignment->method('getDeadline')->willReturn($deadline);
        $reviewing = new Episciences_Reviewer_Reviewing();
        $reviewing->setStatus($status);
        $reviewing->setAssignment($assignment);

        return $reviewing;
    }

    /**
     * @param list<Episciences_Reviewer_Reviewing> $reviewings
     */
    private function renderDashboard(string $role, array $reviewings): string
    {
        $this->logInAs([$role]);

        $view = new Zend_View();
        $view->addScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->assign([
            'review' => new Episciences_Review(['rvid' => RVID]),
            'reviewings' => $reviewings,
            'allPapers' => [],
            'assignedPapers' => [],
            'user' => ['uid' => self::UID, 'SCREEN_NAME' => 'Ada Lovelace', 'ROLES' => [], 'editorSections' => null],
        ]);

        return $view->render('user/dashboard.phtml');
    }
}
