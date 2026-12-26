<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Acl;
use Episciences_Review;
use Episciences_Reviewer_Reviewing;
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
        $this->logInAs([$role]);

        $reviewing = new Episciences_Reviewer_Reviewing();
        $reviewing->setStatus(Episciences_Reviewer_Reviewing::STATUS_WIP);

        $view = new Zend_View();
        $view->addScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        $view->addScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');
        $view->addHelperPath('ZendX/JQuery/View/Helper', 'ZendX_JQuery_View_Helper');
        $view->assign([
            'review' => new Episciences_Review(['rvid' => RVID]),
            'reviewings' => $hasReviews ? [$reviewing] : [],
            'allPapers' => [],
            'assignedPapers' => [],
            'user' => ['uid' => self::UID, 'SCREEN_NAME' => 'Ada Lovelace', 'ROLES' => [], 'editorSections' => null],
        ]);

        $html = $view->render('user/dashboard.phtml');

        self::assertSame($reviewsLink, str_contains($html, 'href="/paper/ratings" class="btn'));
        self::assertSame($statisticsLink, str_contains($html, 'href="/myreviewstats"'));
    }
}
