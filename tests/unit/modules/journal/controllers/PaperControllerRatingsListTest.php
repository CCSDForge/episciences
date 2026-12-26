<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use Episciences_Paper;
use Episciences_Reviewer_Reviewing;
use Episciences_User_AssignmentsManager;
use PaperController;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_Controller_Router_Rewrite;
use Zend_Locale;
use Zend_Registry;
use Zend_View;

/**
 * paper/ratings ("My reviews"): the rows of the table, loaded by DataTables.
 */
final class PaperControllerRatingsListTest extends ControllerTestCase
{
    private const int DOCID = 999401;

    protected function setUp(): void
    {
        self::loadController('journal', 'PaperController');
        // Read by the Date view helper; the registry is restored after each test
        if (!Zend_Registry::isRegistered('Zend_Locale')) {
            Zend_Registry::set('Zend_Locale', new Zend_Locale('fr'));
        }
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite && !$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter(0, false));
        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_REVIEWER]);
    }

    protected function tearDown(): void
    {
        Episciences_User_AssignmentsManager::setCachePool(new ArrayAdapter());
        parent::tearDown();
    }

    private function givenAReview(): void
    {
        $this->db
            ->respondTo('/MAX\(ID\).*ROLEID/s', [['ITEMID' => (string)self::DOCID, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00']])
            ->respondTo('/^SELECT `' . T_ASSIGNMENTS . '`\.\*/', [[
                'ID' => '1', 'RVID' => (string)RVID, 'ITEMID' => (string)self::DOCID, 'ITEM' => 'paper', 'UID' => (string)self::UID,
                'TMP_USER' => '0', 'ROLEID' => 'reviewer', 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00', 'DEADLINE' => null,
            ]])
            ->respondTo('/FROM `' . T_PAPERS . '`/', [[
                'DOCID' => (string)self::DOCID, 'PAPERID' => (string)self::DOCID, 'RVID' => (string)RVID, 'UID' => '1', 'VID' => '0', 'SID' => '0',
                'STATUS' => (string)Episciences_Paper::STATUS_BEING_REVIEWED, 'VERSION' => '1', 'REPOID' => '0', 'IDENTIFIER' => 'test',
                'WHEN' => '2026-01-01 00:00:00', 'SUBMISSION_DATE' => '2026-01-01 00:00:00', 'MODIFICATION_DATE' => '2026-01-01 00:00:00',
            ]]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function rows(array $post = []): array
    {
        $answer = $this->dispatch(PaperController::class, 'ratings', $this->xhrPostRequest($post + ['draw' => '3', 'start' => '0', 'length' => '25']))->json();
        self::assertIsArray($answer);

        return $answer;
    }

    public function testEachPageAsksForItsOwnRows(): void
    {
        $this->givenAReview();

        $this->rows(['start' => '25']);

        $pages = array_filter($this->db->selects(), static fn(string $sql): bool => str_contains($sql, 'LIMIT 25 OFFSET 25'));
        self::assertNotEmpty($pages, 'the offset sent by the table reaches the query');
    }

    public function testTheReviewIsListedAndCounted(): void
    {
        $this->givenAReview();

        $answer = $this->rows();

        self::assertSame(3, (int)$answer['draw']);
        self::assertSame(1, (int)$answer['recordsTotal']);
        self::assertSame(1, (int)$answer['recordsFiltered']);
        self::assertCount(1, $answer['data']);
        // The link to the published article is looked up in this journal only
        $lookups = array_values(array_filter($this->db->queries(), static fn(array $query): bool => str_contains($query['sql'], 'MAX(DOCID) AS DOCID') && isset($query['bind']['status'])));
        self::assertCount(1, $lookups);
        self::assertSame((int)RVID, $lookups[0]['bind']['rvid']);
    }

    public function testWithoutReviewTheTableIsEmpty(): void
    {
        $answer = $this->rows();

        self::assertSame(0, (int)$answer['recordsTotal']);
        self::assertEmpty($answer['data']);
    }

    public function testTheTabIsReadFromTheAddress(): void
    {
        $status = (string)Episciences_Reviewer_Reviewing::STATUS_COMPLETE;
        $view = $this->dispatch(PaperController::class, 'ratings', $this->getRequest(['ratingStatus' => [$status]]))->view;

        self::assertInstanceOf(Zend_View::class, $view);
        self::assertSame([(int)$status], $view->ratingStatuses);
    }
}
