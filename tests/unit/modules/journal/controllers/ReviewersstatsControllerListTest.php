<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use ReviewersstatsController;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_Layout;
use Zend_View;

/**
 * List and suggestions of reviewersstats: request values, scope of the viewer, links.
 */
final class ReviewersstatsControllerListTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        self::loadController('journal', 'ReviewersstatsController');
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function row(array $values = []): array
    {
        return $values + [
            'assignment_id' => '31', 'UID' => '5', 'TMP_USER' => '0', 'no_identity' => '0', 'SCREEN_NAME' => 'Ada Lovelace', 'EMAIL' => 'ada+review@example.org',
            'invitations_pending' => '0', 'reviews_pending' => '0', 'reviews_completed' => '0', 'reviews_overdue' => '0',
            'max_overdue_days' => null, 'last_invitation_date' => null, 'last_review_completed_date' => null,
            'response_rate' => '0', 'acceptance_rate' => '0', 'total_invitations' => '0', 'total_responses' => '0',
            'avg_review_delay_seconds' => null,
        ];
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars): string
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->addHelperPath('ZendX/JQuery/View/Helper/', 'ZendX_JQuery_View_Helper');
        $view->assign($vars + [
            'stats' => [], 'remindersCount' => [], 'totalCount' => 1, 'currentPage' => 1, 'totalPages' => 1, 'pageRange' => [1],
            'period' => 12, 'search' => null, 'onlyPendingInv' => false, 'onlyPendingRev' => false, 'onlyOverdue' => false,
            'onlyMyResponsibility' => false, 'canFilterByResponsibility' => true, 'sort' => 'name', 'direction' => 'asc',
        ]);

        return $view->render('reviewersstats/index.phtml');
    }

    public function testLinksCarryNeitherTheNameNorASlashInThePath(): void
    {
        $html = $this->render(['stats' => [self::row()], 'search' => 'a/b', 'totalPages' => 2, 'pageRange' => [1, 2]]);

        self::assertStringContainsString('/reviewersstats/detail?period=12&amp;assignment=31"', $html);
        self::assertDoesNotMatchRegularExpression('#href="[^"]*(@|%40)#', $html, 'no e-mail in an address');
        self::assertStringNotContainsString('name=Ada', $html);
        self::assertStringNotContainsString('/name/', $html);
        self::assertMatchesRegularExpression('#href="[^"?]*\?[^"]*search=a%2Fb[^"]*page=2|href="[^"?]*\?[^"]*page=2[^"]*search=a%2Fb#', $html);
        self::assertDoesNotMatchRegularExpression('#href="[^"?]*%2F#', $html);
        self::assertNotSame('', (string)Zend_Layout::getMvcInstance()?->documentTitle);
    }

    public function testADisabledAccountHasNoLink(): void
    {
        $html = $this->render(['stats' => [self::row(['SCREEN_NAME' => null, 'EMAIL' => null, 'no_identity' => '1'])]]);

        self::assertStringNotContainsString('/reviewersstats/detail', $html);
    }

    public function testAReviewerInvitedWithoutAccountIsLinkedTheSameWay(): void
    {
        self::assertSame(
            ['period' => 6, 'only_my_responsibility' => 1, 'assignment' => 31],
            ReviewersstatsController::detailQuery(self::row(['EMAIL' => null, 'TMP_USER' => '1', 'no_identity' => '1']), 6, true)
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unexpectedValues(): iterable
    {
        yield 'huge page' => [['page' => (string)PHP_INT_MAX]];
        yield 'long page' => [['page' => str_repeat('9', 18)]];
        yield 'negative values' => [['page' => '-3', 'period' => '-1']];
        yield 'arrays' => [['page' => ['1'], 'period' => ['1'], 'search' => ['x'], 'sort' => ['name'], 'dir' => ['asc']]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('unexpectedValues')]
    public function testUnexpectedRequestValuesAreAnswered(array $query): void
    {
        $this->givenJournal();
        $result = $this->dispatch(ReviewersstatsController::class, 'index', $this->getRequest($query));

        self::assertSame(200, $result->statusCode());
        self::assertInstanceOf(Zend_View::class, $result->view);
        self::assertSame(12, $result->view->period);
        self::assertSame('name', $result->view->sort);
    }

    public function testRemindersAreSortable(): void
    {
        self::assertMatchesRegularExpression(
            '#aria-sort="none"[^>]*>\s*<a href="[^"]*sort=reminders&amp;dir=desc#',
            $this->render(['stats' => [self::row()]])
        );

        $this->givenJournal();
        $view = $this->dispatch(ReviewersstatsController::class, 'index', $this->getRequest(['sort' => 'reminders', 'dir' => 'desc']))->view;
        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame('reminders', $view->sort);
        self::assertSame('desc', $view->direction);
    }

    public function testSuggestionsLinkToTheDetailWithoutTheName(): void
    {
        $this->givenJournal();
        $this->db->respondTo('/GROUP BY identity_key ORDER BY/', [self::row()]);

        $suggestions = $this->dispatch(ReviewersstatsController::class, 'suggest', $this->getRequest(['q' => 'ada']))->json();

        self::assertSame([[
            'name' => 'Ada Lovelace',
            'email' => 'ada+review@example.org',
            'overdue' => 0,
            'url' => '/reviewersstats/detail?period=12&assignment=31',
        ]], $suggestions);
    }

    public function testSuggestionsRefuseAnArray(): void
    {
        self::assertSame([], $this->dispatch(ReviewersstatsController::class, 'suggest', $this->getRequest(['q' => ['ada']]))->json());
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function viewers(): iterable
    {
        yield 'secretary' => [[Episciences_Acl::ROLE_SECRETARY], true, false];
        yield 'secretary and guest editor' => [[Episciences_Acl::ROLE_SECRETARY, Episciences_Acl::ROLE_GUEST_EDITOR], true, false];
        yield 'administrator' => [[Episciences_Acl::ROLE_ADMIN], true, false];
        yield 'editor' => [[Episciences_Acl::ROLE_EDITOR], false, false];
        yield 'encapsulated editor' => [[Episciences_Acl::ROLE_EDITOR], true, true];
        yield 'guest editor' => [[Episciences_Acl::ROLE_GUEST_EDITOR], false, true];
        yield 'editor and guest editor' => [[Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_GUEST_EDITOR], false, false];
        yield 'encapsulated editor and guest editor' => [[Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_GUEST_EDITOR], true, true];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('viewers')]
    public function testWhoIsRestrictedToTheirOwnPapers(array $roles, bool $encapsulated, bool $restricted): void
    {
        $this->givenJournal([Episciences_Review::SETTING_ENCAPSULATE_EDITORS => $encapsulated ? '1' : '0']);
        $this->logInAs($roles);

        $view = $this->dispatch(ReviewersstatsController::class, 'index', $this->getRequest())->view;

        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame(!$restricted, $view->canFilterByResponsibility);
        $lists = array_filter($this->db->queries(), static fn(array $query): bool => str_contains($query['sql'], 'GROUP BY identity_key'));
        self::assertNotEmpty($lists);
        foreach ($lists as $list) {
            self::assertSame($restricted, str_contains($list['sql'], 'WHERE UID = :current_user_uid AND TMP_USER = 0'));
        }
    }
}
