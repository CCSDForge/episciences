<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use DOMDocument;
use DOMXPath;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Reviewer;
use Episciences_Reviewer_Reviewing;
use Episciences_Section;
use Episciences_User_Assignment;
use Episciences_User_Invitation;
use MyreviewstatsController;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_Locale;
use Zend_Registry;
use Zend_Translate;
use Zend_View;

/**
 * The reviewers' own pages: their statistics (myreviewstats) and the list of their reviews (paper/ratings).
 */
final class MyReviewStatsViewTest extends ControllerTestCase
{
    private const string TITLE = 'Notes on the <Analytical Engine>';

    private bool $hadLocale = false;

    protected function tearDown(): void
    {
        if (!$this->hadLocale) {
            Zend_Registry::getInstance()->offsetUnset('Zend_Locale');
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Read by the Date view helper
        $this->hadLocale = Zend_Registry::isRegistered('Zend_Locale');
        if (!$this->hadLocale) {
            Zend_Registry::set('Zend_Locale', new Zend_Locale('fr'));
        }
        self::loadController('journal', 'MyreviewstatsController');
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Zend_Controller_Front::getInstance()->setRequest($this->getRequest());
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function render(array $vars = []): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->assign($vars + [
            'stats' => null, 'recentStats' => null, 'managersPeriod' => 24,
            'areEditorsRestricted' => false, 'isCoiEnabled' => false,
        ]);

        $document = new DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="UTF-8"><body>' . $view->render('myreviewstats/index.phtml') . '</body>'));

        return new DOMXPath($document);
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);

        return trim((string)preg_replace('/\s+/u', ' ', (string)$nodes->item(0)?->nodeValue));
    }

    private static function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * @return array<string, mixed>
     */
    private function statistics(): array
    {
        return [
            'invitations_pending' => 1, 'reviews_pending' => 1, 'reviews_completed' => 2, 'reviews_overdue' => 1,
            'max_overdue_days' => 10, 'total_invitations' => 4, 'total_responses' => 3, 'total_accepted' => 3,
            'avg_review_delay_seconds' => 49 * 86400, 'reminders' => 29,
        ];
    }

    public function testRatesShowTheFiguresTheyAreComputedFrom(): void
    {
        $xpath = $this->render(['stats' => $this->statistics()]);

        $row = '//tr[contains(th, "Taux de réponse")]';
        self::assertMatchesRegularExpression('/^75\s?% \(3 sur 4\)$/u', $this->text($xpath, $row . '/td[1]'));
        // Nothing over the period: no misleading 0 %
        self::assertStringContainsString('Non renseigné', $this->text($xpath, $row . '/td[2]'));
    }

    /**
     * @param array<string, mixed> $list variables of the list
     */
    private function renderReviewRow(int $status, ?string $deadline, array $list = []): DOMXPath
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(12);
        $paper->method('getPaperid')->willReturn(10);
        $paper->method('getTitle')->willReturn(self::TITLE);
        $paper->method('getStatus')->willReturn(Episciences_Paper::STATUS_PUBLISHED);
        $paper->method('getWhen')->willReturn('2026-01-01 00:00:00');
        $assignment = $this->createMock(Episciences_User_Assignment::class);
        $assignment->method('getDeadline')->willReturn($deadline);
        $assignment->method('getWhen')->willReturn('2026-01-01 00:00:00');
        $reviewing = $this->createMock(Episciences_Reviewer_Reviewing::class);
        $reviewing->method('getStatus')->willReturn($status);
        $reviewing->method('getAssignment')->willReturn($assignment);
        $reviewing->method('getUpdateDate')->willReturn('2026-02-01 00:00:00');
        $invitation = $this->createMock(Episciences_User_Invitation::class);
        $invitation->method('getId')->willReturn(5);
        $reviewer = $this->createMock(Episciences_Reviewer::class);
        $reviewer->method('getReviewing')->willReturn($reviewing);
        $reviewer->method('getInvitation')->willReturn($invitation);

        $request = $this->getRequest();
        $request->setControllerName('paper')->setActionName('ratings');
        Zend_Controller_Front::getInstance()->setRequest($request);
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $helpers = dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper';
        $view->addHelperPath($helpers, 'Episciences_View_Helper_');
        $view->addHelperPath($helpers, 'Episciences\\View\\Helper\\');
        $view->assign($list + ['papers' => [$paper], 'reviewer' => $reviewer, 'volumes' => [], 'sections' => [], 'review_deadline' => '1 month']);

        $document = new DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="UTF-8"><table>' . $view->render('partials/datatable_ratings.phtml') . '</table>'));

        return new DOMXPath($document);
    }

    public function testListShowsTheNameOfTheSectionAsTyped(): void
    {
        // "Rubrique" is also a key of the catalogue of the application
        Zend_Registry::set('Zend_Translate', new Zend_Translate([
            'adapter' => 'array', 'content' => ['Rubrique' => 'Section'], 'locale' => 'en', 'disableNotices' => true,
        ]));

        foreach (['Rubrique', '<b>1</b> & Co'] as $name) {
            $section = $this->createStub(Episciences_Section::class);
            $section->method('getNameKey')->willReturn($name);

            // the paper of the row has 0 as section id
            $xpath = $this->renderReviewRow(Episciences_Reviewer_Reviewing::STATUS_PENDING, null, ['sections' => [0 => $section]]);

            self::assertStringEndsWith(' - ' . $name, $this->text($xpath, '//span[@class="my-reviews-detail"]'));
        }
    }

    /**
     * @return iterable<string, array{int, string, string}> status, label and path of the button
     */
    public static function reviewActions(): iterable
    {
        yield 'invitation' => [Episciences_Reviewer_Reviewing::STATUS_UNANSWERED, 'Répondre à l’invitation', '/reviewer/invitation/id/5'];
        yield 'to start' => [Episciences_Reviewer_Reviewing::STATUS_PENDING, 'Commencer la relecture', '/paper/rating?id=12'];
        yield 'completed' => [Episciences_Reviewer_Reviewing::STATUS_COMPLETE, 'Voir ma relecture', '/paper/rating?id=12'];
    }

    #[DataProvider('reviewActions')]
    public function testListOffersTheNextActionOfEachReview(int $status, string $label, string $path): void
    {
        $xpath = $this->renderReviewRow($status, '2999-01-01 00:00:00');

        self::assertSame($label . ' : ' . self::TITLE, $this->text($xpath, '//td[4]/a[@href="' . $path . '"]'));
        // Only what is left to do stands out
        self::assertSame($status === Episciences_Reviewer_Reviewing::STATUS_COMPLETE ? 0 : 1, self::countNodes($xpath, '//td[4]/a[contains(@class, "btn-primary")]'));
        self::assertSame($status === Episciences_Reviewer_Reviewing::STATUS_COMPLETE, str_contains($this->text($xpath, '//td[3]'), 'Non renseigné'));
        self::assertSame(0, self::countNodes($xpath, '//*[contains(@class, "reviewers-stats-overdue")]'));
        // As many cells as columns in paper/ratings.phtml
        self::assertSame(4, self::countNodes($xpath, '//tr/td'));
    }

    /**
     * @return iterable<string, array{list<int>, string, int}> selection, label of the current tab, number of tabs
     */
    public static function tabs(): iterable
    {
        yield 'no filter' => [[], 'Toutes', 4];
        yield 'to do' => [[0, 1, 3], 'À faire', 4];
        yield 'completed' => [[2], 'Terminées', 4];
        yield 'in progress, from the menu' => [[0, 1], 'Relectures en cours', 5];
        yield 'declined, from the dashboard' => [[5], 'Invitation déclinée', 5];
    }

    /**
     * @param list<int> $statuses
     */
    #[DataProvider('tabs')]
    public function testCurrentTabTellsWhatIsListed(array $statuses, string $label, int $count): void
    {
        $xpath = $this->renderTabs($statuses);

        self::assertSame($label, $this->text($xpath, '//li[@class="active"]/a[@aria-current="page"]'));
        self::assertSame($count, self::countNodes($xpath, '//nav//li'));
    }

    public function testStatisticsAreATabOfTheReviews(): void
    {
        $current = '//li[@class="active"]/a[@aria-current="page"]';

        self::assertSame('Mes statistiques', $this->text($this->renderTabs(null), $current));
        self::assertSame('Mes statistiques', $this->text($this->render(), $current));
        self::assertSame(1, self::countNodes($this->renderTabs([]), '//li[not(@class)]/a[contains(@href, "/myreviewstats")]'));
    }

    /**
     * @param list<int>|null $statuses
     */
    private function renderTabs(?array $statuses): DOMXPath
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        $view->assign('statuses', $statuses);
        $document = new DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="UTF-8"><body>' . $view->render('partials/my_reviews_tabs.phtml') . '</body>'));

        return new DOMXPath($document);
    }

    public function testListShowsTheDelayOfAnOverdueReview(): void
    {
        $xpath = $this->renderReviewRow(Episciences_Reviewer_Reviewing::STATUS_WIP, date('Y-m-d H:i:s', time() - 10 * 86400 - 60));

        self::assertSame('En retard de 10 jours', $this->text($xpath, '//strong[contains(@class, "reviewers-stats-overdue")]'));
    }

    public function testListLinksToThePublishedArticleOnly(): void
    {
        $status = Episciences_Reviewer_Reviewing::STATUS_COMPLETE;

        self::assertSame(1, self::countNodes($this->renderReviewRow($status, null, ['publishedDocIds' => [10 => 14]]), '//a[@href="/paper/view/id/14"]'));
        self::assertSame(0, self::countNodes($this->renderReviewRow($status, null, ['publishedDocIds' => []]), '//a[contains(@href, "/paper/view")]'));
    }

    public function testReviewWithNothingLeftToDoHasNoButton(): void
    {
        $xpath = $this->renderReviewRow(Episciences_Reviewer_Reviewing::STATUS_NOT_NEED_REVIEWING, '2020-01-01 00:00:00');

        self::assertSame(0, self::countNodes($xpath, '//a[contains(@class, "btn")]'));
        self::assertSame(0, self::countNodes($xpath, '//*[contains(@class, "reviewers-stats-overdue")]'));
    }

    public function testFiguresHaveAButtonToTheirList(): void
    {
        $xpath = $this->render(['stats' => $this->statistics(), 'recentStats' => $this->statistics()]);

        $button = '//tr[contains(th, "%s")]/td[3]/a[@href="/paper/ratings?%s"]';
        self::assertSame('Voir les invitations ouvertes', $this->text($xpath, sprintf($button, 'Invitations en attente', 'ratingStatus%5B0%5D=3')));
        self::assertSame('Voir les relectures en cours', $this->text($xpath, sprintf($button, 'Relectures en cours', 'ratingStatus%5B0%5D=0&ratingStatus%5B1%5D=1')));
        self::assertSame('Voir les relectures terminées', $this->text($xpath, sprintf($button, 'Relectures effectuées', 'ratingStatus%5B0%5D=2')));
        self::assertSame(3, self::countNodes($xpath, '//td//a'));

        $withoutReviews = ['invitations_pending' => 0, 'reviews_pending' => 0, 'reviews_completed' => 0] + $this->statistics();
        self::assertSame(0, self::countNodes($this->render(['stats' => $withoutReviews]), '//td//a'));
    }

    public function testWithoutInvitationThePageStillSaysWhoSeesTheStatistics(): void
    {
        $xpath = $this->render();

        self::assertSame(0, self::countNodes($xpath, '//table'));
        self::assertSame(3, self::countNodes($xpath, '//section[@aria-labelledby="who-can-see"]//li'));
    }

    public function testActionOnlyReadsTheDataOfTheLoggedUserInTheJournal(): void
    {
        $this->givenJournal();
        $this->db->respondTo('/^\s*SELECT\s+CASE/', [$this->statistics() + ['EMAIL' => 'ada@example.org', 'item_ids' => '12']]);

        // An id sent in the request is ignored
        $result = $this->dispatch(MyreviewstatsController::class, 'index', $this->getRequest(['uid' => '1', 'userid' => '1']));

        self::assertSame('private, no-store', $result->header('Cache-Control'));
        $periods = [];
        foreach ($this->db->queries() as ['sql' => $sql, 'bind' => $bind]) {
            if (!str_contains($sql, 'ua.ROLEID = :role_reviewer')) {
                continue;
            }
            self::assertSame(self::UID, $bind['current_user_uid'] ?? $bind['uid'] ?? null);
            self::assertSame((int)RVID, $bind['rvid']);
            $periods[] = $bind['period_months'] ?? null;
        }
        self::assertContains(null, $periods);
        self::assertContains(24, $periods);
    }
}
