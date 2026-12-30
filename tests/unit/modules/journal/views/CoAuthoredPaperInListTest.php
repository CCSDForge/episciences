<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use Episciences_User_Tmp;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use Zend_Controller_Front;
use Zend_View;

/**
 * What the editorial staff see of a paper they submitted or co-author: in the paper list, neither its reviewers nor
 * its editors (nor its volume and section for the submitter); on the paper page, no link to its management page.
 */
final class CoAuthoredPaperInListTest extends ControllerTestCase
{
    private const int DOCID = 12;
    private const string REVIEWER = 'Name of the reviewer';

    public static function setUpBeforeClass(): void
    {
        // PaperDefaultController, read by the view
        self::loadController('journal', 'AdministratepaperController');
    }

    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');

        return $view;
    }

    private function paper(int $uid, bool $isCoAuthor = false): Episciences_Paper
    {
        $reviewer = $this->createMock(Episciences_User_Tmp::class);
        $reviewer->method('getScreenName')->willReturn(self::REVIEWER);

        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(self::DOCID);
        $paper->method('getPaperid')->willReturn(self::DOCID);
        $paper->method('getUid')->willReturn($uid);
        $paper->method('getStatus')->willReturn(Episciences_Paper::STATUS_SUBMITTED);
        $paper->method('getTitle')->willReturn('Title');
        $paper->method('getVersion')->willReturn(1.0);
        $paper->method('getVid')->willReturn(0);
        $paper->method('getSid')->willReturn(0);
        $paper->method('getWhen')->willReturn('2026-10-01 10:00:00');
        $paper->method('getReviewers')->willReturn([7 => $reviewer]);
        $paper->method('isOwnerOrCoAuthor')->willReturn($isCoAuthor || $uid === self::UID);
        $paper->method('isOwnerOrCoAuthorOfAnyVersion')->willReturn($isCoAuthor || $uid === self::UID);

        return $paper;
    }

    private function render(Zend_View $view, string $script, string $controller): string
    {
        $request = $this->getRequest();
        $request->setControllerName($controller)->setActionName('list');
        Zend_Controller_Front::getInstance()->setRequest($request);

        return $view->render($script);
    }

    /**
     * @param array<int, true> $coAuthoredDocIds
     */
    private function renderList(int $contributorUid, array $coAuthoredDocIds): string
    {
        $view = $this->view();
        $view->list = [$this->paper($contributorUid)];
        $view->review = $this->createMock(Episciences_Review::class);
        $view->volumes = [];
        $view->sections = [];
        $view->coAuthoredDocIds = $coAuthoredDocIds;

        return $this->render($view, 'administratepaper/datatable_list.phtml', 'administratepaper');
    }

    public function testStaffSeeTheReviewersOfThePapersOfOthers(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $html = $this->renderList(5, [99 => true]);

        self::assertStringContainsString(self::REVIEWER, $html);
        self::assertStringContainsString('id="editors_block_' . self::DOCID . '"', $html);
    }

    public function testCoAuthorSeesNeitherTheReviewersNorTheEditors(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $html = $this->renderList(5, [self::DOCID => true]);

        self::assertStringNotContainsString(self::REVIEWER, $html);
        self::assertStringNotContainsString('id="editors_block_', $html);
        self::assertSame(1, substr_count($html, 'dont vous êtes co-auteur'), 'editors');
        self::assertStringNotContainsString('déposé vous-même', $html);
    }

    public function testCoAuthorReadsTheVolumeAndTheSectionWithoutChangingThem(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $html = $this->renderList(5, [self::DOCID => true]);

        self::assertStringContainsString('id="master_volume_name_' . self::DOCID . '"', $html);
        self::assertStringContainsString('id="section_block_' . self::DOCID . '"', $html);
        self::assertMatchesRegularExpression('/<button[^>]* disabled\s[^>]*data-modal="master-volume"/', $html);
        self::assertStringNotContainsString('data-modal="section"', $html);
    }

    public function testSubmitterKeepsTheirOwnExplanation(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        $html = $this->renderList(self::UID, []);

        self::assertStringNotContainsString(self::REVIEWER, $html);
        self::assertSame(3, substr_count($html, 'déposé vous-même'));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function links(): iterable
    {
        yield 'other paper' => [false, true];
        yield 'co-authored paper' => [true, false];
    }

    #[DataProvider('links')]
    public function testLinkToTheManagementPage(bool $isCoAuthor, bool $isExpected): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $view = $this->view();
        $view->paper = $this->paper(5, $isCoAuthor);

        $html = $this->render($view, 'partials/paper_controller_link_switch.phtml', 'paper');

        self::assertSame($isExpected, str_contains($html, '/administratepaper/view?id=' . self::DOCID));
    }
}
