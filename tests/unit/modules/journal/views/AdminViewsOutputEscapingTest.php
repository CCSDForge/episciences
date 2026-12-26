<?php

declare(strict_types=1);

namespace unit\modules\journal\views;

use PHPUnit\Framework\TestCase;
use unit\modules\support\RecordingDbAdapter;
use Zend_View;

/**
 * Output escaping of values coming from users or from repository records in the
 * administration views.
 */
final class AdminViewsOutputEscapingTest extends TestCase
{
    private const SCRIPTS = '/modules/journal/views/scripts/';

    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        // the list of papers calls DefaultController::isConflictDetected()
        require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';
    }

    private function view(): Zend_View
    {
        $view = new Zend_View();
        $view->setScriptPath(APPLICATION_PATH . self::SCRIPTS);
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences_View_Helper_');
        $view->addHelperPath(dirname(APPLICATION_PATH) . '/library/Episciences/View/Helper', 'Episciences\\View\\Helper\\');

        return $view;
    }

    public function testLinkedDataLogEscapesTheActingUserName(): void
    {
        $view = $this->view();
        $view->username = self::PAYLOAD;
        $view->typeLd = 'doi';
        $view->valueLd = '10.1234/abc';

        $html = $view->render('partials/paper_history_logs_linked_data.phtml');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testLinkedDataLogToleratesAMissingUserName(): void
    {
        $view = $this->view();
        $view->username = null;
        $view->typeLd = 'doi';
        $view->valueLd = '10.1234/abc';

        self::assertStringContainsString('log-user-name"></span>', $view->render('partials/paper_history_logs_linked_data.phtml'));
    }

    public function testUserActionLogEscapesTheTagAndToleratesNull(): void
    {
        $view = $this->view();
        $view->fullName = 'Jane Doe';
        $view->tag = self::PAYLOAD;

        $html = $view->render('partials/paper_history_logs_user_action.phtml');
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);

        $view->tag = null;
        self::assertStringContainsString('Jane Doe', $view->render('partials/paper_history_logs_user_action.phtml'));
    }

    public function testDeadlineElementEscapesTheStoredValue(): void
    {
        $element = new \Zend_Form_Element_Text('review_deadline');
        $element->setValue('"><img src=x onerror=alert(1)> day');

        $view = $this->view();
        $view->element = $element;

        $html = $view->render('review/deadline_element.phtml');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('value="&quot;&gt;&lt;img', $html);
    }

    public function testReviewingDeadlineLogEscapesTheScreenName(): void
    {
        $view = $this->view();
        $view->newDeadline = '2026-12-31';
        $view->screenName = self::PAYLOAD;

        $html = $view->render('partials/paper_history_logs_reviewing_deadline.phtml');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    private function newVersionLink(): string
    {
        $request = new \Zend_Controller_Request_HttpTestCase();
        $request->setControllerName('paper');
        $front = \Zend_Controller_Front::getInstance();
        $previous = $front->getRequest();
        $front->setRequest($request);

        try {
            $paper = $this->createMock(\Episciences_Paper::class);
            $paper->method('isRevisionRequested')->willReturn(true);
            $paper->method('getStatus')->willReturn(\Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION);

            $view = $this->view();
            $view->paper = $paper;
            $view->review = $this->createMock(\Episciences_Review::class);
            $view->current_demand = ['PCID' => 12];
            $view->isAllowedToAnswerRevisionRequest = true;
            $view->doNotDisplayContactChoice = true;

            return $view->render('partials/answer_revision_request_form.phtml');
        } finally {
            if ($previous !== null) {
                $front->setRequest($previous);
            } else {
                (new \ReflectionProperty($front, '_request'))->setValue($front, null);
            }
        }
    }

    public function testNewVersionLinkTargetsTheRevisionRequest(): void
    {
        self::assertStringContainsString('href="/paper/newversion?id=12"', $this->newVersionLink());
    }

    // ------------------------------------------------------------------
    // Paper titles harvested from the repositories
    // ------------------------------------------------------------------

    /**
     * Renders a script with a request on the given controller, as the paper lists build their
     * links from it.
     */
    private function renderWithRequest(Zend_View $view, string $script, string $controller): string
    {
        $request = new \Zend_Controller_Request_HttpTestCase();
        $request->setControllerName($controller)->setActionName('list');
        $front = \Zend_Controller_Front::getInstance();
        $previous = $front->getRequest();
        $front->setRequest($request);

        try {
            return $view->render($script);
        } finally {
            if ($previous !== null) {
                $front->setRequest($previous);
            } else {
                (new \ReflectionProperty($front, '_request'))->setValue($front, null);
            }
        }
    }

    /**
     * @return \Episciences_Paper&\PHPUnit\Framework\MockObject\MockObject
     */
    private function paperWithTitle(string $title): \Episciences_Paper
    {
        $submitter = $this->createMock(\Episciences_User::class);
        $submitter->method('getFullname')->willReturn(self::PAYLOAD);
        $submitter->method('getScreenName')->willReturn(self::PAYLOAD);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(12);
        $paper->method('getPaperid')->willReturn(12);
        $paper->method('getStatus')->willReturn(\Episciences_Paper::STATUS_SUBMITTED);
        $paper->method('getTitle')->willReturn($title);
        $paper->method('getVersion')->willReturn(1.0);
        $paper->method('getVid')->willReturn(0);
        $paper->method('getSid')->willReturn(0);
        $paper->method('getWhen')->willReturn('2026-10-01 10:00:00');
        $paper->method('getPreviousVersions')->willReturn(null);
        $paper->method('getSubmitter')->willReturn($submitter);
        $paper->method('getMetadata')->willReturn(null);

        return $paper;
    }

    /**
     * The view of a paper list, with no volume and no section. For the rating list, the
     * reviewer has a pending reviewing and no invitation.
     */
    private function paperListView(\Episciences_Paper $paper): Zend_View
    {
        $reviewing = $this->createMock(\Episciences_Reviewer_Reviewing::class);
        $reviewing->method('getStatus')->willReturn(\Episciences_Reviewer_Reviewing::STATUS_PENDING);
        $reviewing->method('getAssignment')->willReturn(null);

        $reviewer = $this->createMock(\Episciences_Reviewer::class);
        $reviewer->method('getInvitation')->willReturn(null);
        $reviewer->method('getReviewing')->willReturn($reviewing);

        $view = $this->view();
        $view->papers = [$paper];
        $view->reviewer = $reviewer;
        $view->volumes = [];
        $view->sections = [];

        return $view;
    }

    /**
     * The paper lists render partials that are not under test.
     */
    private function stubPartials(Zend_View $view): void
    {
        $view->registerHelper(new class extends \Zend_View_Helper_Abstract {
            public function partial(): string
            {
                return '';
            }
        }, 'partial');
    }

    public function testReviewerRatingListEscapesThePaperTitle(): void
    {
        $view = $this->paperListView($this->paperWithTitle(self::PAYLOAD));

        $html = $this->renderWithRequest($view, 'partials/datatable_ratings.phtml', 'reviewer');

        // The status icon is the only image of the row
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('<strong>&lt;img src=x onerror=alert(1)&gt;</strong>', $html);
    }

    public function testAuthorPaperListEscapesThePaperTitle(): void
    {
        $view = $this->paperListView($this->paperWithTitle(self::PAYLOAD));

        $html = $this->renderWithRequest($view, 'partials/datatable_author_papers_list.phtml', 'paper');

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('<strong>&lt;img src=x onerror=alert(1)&gt;</strong>', $html);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function paperListProvider(): array
    {
        return [
            'reviewer rating list' => ['partials/datatable_ratings.phtml', 'reviewer'],
            'author paper list' => ['partials/datatable_author_papers_list.phtml', 'paper'],
        ];
    }

    /**
     * @dataProvider paperListProvider
     */
    public function testPaperListsEscapeTheVolumeAndSectionNames(string $script, string $controller): void
    {
        $volume = $this->createMock(\Episciences_Volume::class);
        $volume->method('getNameKey')->willReturn(self::PAYLOAD . ' volume');
        $section = $this->createMock(\Episciences_Section::class);
        $section->method('getNameKey')->willReturn(self::PAYLOAD . ' section');

        $view = $this->paperListView($this->paperWithTitle('Title'));
        $view->volumes = [0 => $volume];
        $view->sections = [0 => $section];

        $html = $this->renderWithRequest($view, $script, $controller);

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; volume', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; section', $html);
    }

    /**
     * Paper::getTitle() already decodes the LaTeX sequences and the ampersands: the list does
     * not decode them a second time.
     */
    public function testAuthorPaperListDecodesTheTitleOnlyOnce(): void
    {
        $view = $this->paperListView($this->paperWithTitle('R&amp;D'));

        $html = $this->renderWithRequest($view, 'partials/datatable_author_papers_list.phtml', 'paper');

        self::assertStringContainsString('<strong>R&amp;amp;D</strong>', $html);
    }

    /**
     * Long titles are cut before being escaped, so that no entity is cut in the middle.
     */
    public function testPaperListsCutLongTitlesBeforeEscapingThem(): void
    {
        $title = str_repeat('a', 74) . '&b';

        $view = $this->paperListView($this->paperWithTitle($title));

        $html = $this->renderWithRequest($view, 'partials/datatable_author_papers_list.phtml', 'paper');

        self::assertStringContainsString('<strong>' . str_repeat('a', 74) . '&amp;...</strong>', $html);
    }

    public function testInviteReviewerPageDescriptionEscapesThePaperTitle(): void
    {
        $layout = new \Zend_Layout();
        $layoutHelper = new \Zend_View_Helper_Layout();
        $layoutHelper->setLayout($layout);

        $view = $this->view();
        $view->paper = $this->paperWithTitle(self::PAYLOAD);
        $view->reinvitationRefusal = 'Not invited <again>';
        $view->registerHelper($layoutHelper, 'layout');
        // The scripts and the invitation forms are not under test
        $view->registerHelper(new class extends \Zend_View_Helper_Abstract {
            public function jQuery(): self
            {
                return $this;
            }

            /**
             * @param array<mixed> $arguments
             */
            public function __call(string $name, array $arguments): self
            {
                return $this;
            }
        }, 'jQuery');
        $this->stubPartials($view);

        // Script URLs of the page, defined by public/const.php outside of the tests
        foreach (['VENDOR_TINYMCE_JQUERY', 'VENDOR_TINYMCE', 'TINYMCE_DIR', 'VENDOR_JQUERY_DATATABLES', 'VENDOR_DATATABLES_BOOTSTRAP', 'VENDOR_DATATABLES_CSS', 'VENDOR_JQUERY_UI_THEME_CSS'] as $constant) {
            if (!defined($constant)) {
                define($constant, '');
            }
        }

        $hadLang = \Zend_Registry::isRegistered('lang');
        if (!$hadLang) {
            \Zend_Registry::set('lang', 'en');
        }
        // The page gives the name of the inviting editor to its scripts
        $auth = \Episciences_Auth::getInstance();
        $previousStorage = $auth->getStorage();
        $auth->setStorage(new \Zend_Auth_Storage_NonPersistent());
        $editor = $this->createMock(\Episciences_User::class);
        $editor->method('getFullName')->willReturn('Jane Editor');
        $auth->getStorage()->write($editor);

        try {
            $html = $view->render('administratepaper/invitereviewer.phtml');
        } finally {
            $auth->clearIdentity();
            $auth->setStorage($previousStorage);
            if (!$hadLang) {
                \Zend_Registry::getInstance()->offsetUnset('lang');
            }
        }

        // The layout prints the description as it is
        self::assertStringNotContainsString('<img', (string)$layout->description);
        self::assertStringEndsWith('#12 - &lt;img src=x onerror=alert(1)&gt;', (string)$layout->description);
        self::assertStringContainsString('role="alert">Not invited &lt;again&gt;</div>', $html);
    }

    public function testKnownReviewersListEscapesTheNamesAndLoginOfTheAccounts(): void
    {
        $reviewer = $this->createMock(\Episciences_Reviewer::class);
        $reviewer->method('getUid')->willReturn(7);
        $reviewer->method('getFirstname')->willReturn(self::PAYLOAD . ' first');
        $reviewer->method('getLastname')->willReturn(self::PAYLOAD . ' last');
        $reviewer->method('getEmail')->willReturn(self::PAYLOAD . ' email');
        $reviewer->method('getUsername')->willReturn(self::PAYLOAD . ' login');
        $reviewer->method('getLangueid')->willReturn('en');

        $view = $this->view();
        $view->paper = $this->paperWithTitle('Title');
        $view->isExistingCriterionGrid = true;
        $view->reviewers = [7 => $reviewer];
        $view->referer = '/administratepaper/list';

        $html = $this->renderWithRequest($view, 'partials/invitereviewer.phtml', 'administratepaper');

        self::assertStringNotContainsString('<img src=x', $html);
        foreach (['first', 'last', 'email', 'login'] as $field) {
            self::assertStringContainsString('<td>&lt;img src=x onerror=alert(1)&gt; ' . $field . '</td>', $html);
        }
    }

    public function testReviewersSuggestedByTheAuthorAreEscaped(): void
    {
        $paper = $this->paperWithTitle('Title');
        $paper->method('getSetting')->willReturnMap([
            [\Episciences_Paper::SETTING_SUGGESTED_REVIEWER, self::PAYLOAD . ' suggested'],
            [\Episciences_Paper::SETTING_UNWANTED_REVIEWER, self::PAYLOAD . ' unwanted'],
        ]);

        $view = $this->view();
        $view->paper = $paper;
        $view->isExistingCriterionGrid = true;
        $view->reviewers = [];
        $view->referer = '/administratepaper/list';

        $html = $this->renderWithRequest($view, 'partials/invitereviewer.phtml', 'administratepaper');

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; suggested', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; unwanted', $html);
    }

    public function testListOfPapersEscapesTheNameOfTheContributor(): void
    {
        $view = $this->view();
        $view->list = [$this->paperWithTitle('Title')];
        $view->review = $this->createMock(\Episciences_Review::class);
        $view->volumes = [];
        $view->sections = [];

        $html = $this->renderWithRequest($view, 'administratepaper/datatable_list.phtml', 'administratepaper');

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testTooltipOfThePaperTitleHoldsItAsText(): void
    {
        $view = $this->view();
        $view->list = [$this->paperWithTitle(self::PAYLOAD . ' R&D')];
        $view->review = $this->createMock(\Episciences_Review::class);
        $view->volumes = [];
        $view->sections = [];

        $html = $this->renderWithRequest($view, 'administratepaper/datatable_list.phtml', 'administratepaper');

        self::assertSame(1, preg_match('/view\?id=12"\s+data-toggle="tooltip"\s+title="([^"]*)"/', $html, $matches));
        // the tooltip displays the decoded attribute as HTML
        $tooltip = html_entity_decode($matches[1]);
        self::assertStringNotContainsString('<img', $tooltip);
        self::assertSame(self::PAYLOAD . ' R&D', html_entity_decode($tooltip));
    }

    public function testEditorsAskedForTheirOpinionAreEscaped(): void
    {
        $editor = $this->createMock(\Episciences_Editor::class);
        $editor->method('getUid')->willReturn(7);
        $editor->method('getFullname')->willReturn(self::PAYLOAD . ' name');
        $editor->method('getEmail')->willReturn(self::PAYLOAD . ' email');
        $form = new \Zend_Form();
        $form->setDecorators([['ViewScript', ['viewScript' => 'administratepaper/askothereditors_form.phtml', 'editors' => [$editor]]]]);

        $view = $this->view();
        $view->paper = $this->paperWithTitle('Title');
        $view->element = $form;

        $html = $view->render('administratepaper/askothereditors_form.phtml');

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; name', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; email', $html);
    }

    public function testTooltipOfTheAssignedEditorsHoldsTheirNamesAsText(): void
    {
        $editor = $this->createMock(\Episciences_Editor::class);
        $editor->method('getScreenName')->willReturn(self::PAYLOAD);

        $view = $this->view();
        $view->paper = $this->paperWithTitle('Title');
        $view->users = [$editor, $editor];
        $view->userRole = \Episciences_User_Assignment::ROLE_EDITOR;

        $html = $view->render('partials/paper_assigned_editors_copyeditors.phtml');

        self::assertSame(1, preg_match('/title="([^"]*)"/', $html, $matches));
        // the tooltip displays the decoded attribute as HTML
        $tooltip = html_entity_decode($matches[1]);
        self::assertStringNotContainsString('<img', $tooltip);
        self::assertStringContainsString('&lt;img', $tooltip);
    }

    public function testListOfPapersEscapesTheNamesOfTheReviewers(): void
    {
        $named = $this->createMock(\Episciences_User_Tmp::class);
        $named->method('getScreenName')->willReturn(self::PAYLOAD . ' screen name');
        // without screen name, the full name of the account is displayed
        $unnamed = $this->createMock(\Episciences_User_Tmp::class);
        $unnamed->method('getScreenName')->willReturn('');
        $unnamed->method('getFullName')->willReturn(self::PAYLOAD . ' full name');

        $paper = $this->paperWithTitle('Title');
        $paper->method('getUid')->willReturn(5);
        $paper->method('getReviewers')->willReturn([7 => $named, 8 => $unnamed]);

        $view = $this->view();
        $view->list = [$paper];
        $view->review = $this->createMock(\Episciences_Review::class);
        $view->volumes = [];
        $view->sections = [];

        // the reviewers are hidden from a visitor who is not logged in
        $auth = \Zend_Auth::getInstance();
        $previousStorage = $auth->getStorage();
        $auth->setStorage(new \Zend_Auth_Storage_NonPersistent());
        $auth->getStorage()->write(new \Episciences_User(['UID' => 100, 'SCREEN_NAME' => 'Editor']));
        try {
            $html = $this->renderWithRequest($view, 'administratepaper/datatable_list.phtml', 'administratepaper');
        } finally {
            $auth->setStorage($previousStorage);
        }

        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; screen name', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; full name', $html);
    }

    public function testRatingReportsEscapeTheNamesOfTheReviewerAndOfTheirSubstitute(): void
    {
        // the model removes the tags of a screen name, not its other special characters
        \Episciences_User::setStaticCache(7, ['UID' => 7, 'LANGUEID' => 'en', 'uuid' => null, 'SCREEN_NAME' => 'Reviewer R&D']);
        \Episciences_User::setStaticCache(8, ['UID' => 8, 'LANGUEID' => 'en', 'uuid' => null, 'SCREEN_NAME' => 'Substitute R&D']);
        $previousAdapter = \Zend_Db_Table_Abstract::getDefaultAdapter();
        \Zend_Db_Table_Abstract::setDefaultAdapter(new RecordingDbAdapter());

        $paper = $this->paperWithTitle('Title');
        $paper->method('getRatings')->willReturn([]);
        $report = $this->createMock(\Episciences_Rating_Report::class);
        $report->method('getUid')->willReturn(7);
        $report->method('getOnbehalf_uid')->willReturn(8);
        $report->method('getStatus')->willReturn(\Episciences_Rating_Report::STATUS_COMPLETED);
        $report->method('getCriteria')->willReturn([]);

        $view = $this->view();
        $view->paper = $paper;
        $view->reports = [7 => $report];
        $view->isAllowedToSeeReportDetails = true;

        try {
            $html = $this->renderWithRequest($view, 'partials/paper_reports.phtml', 'administratepaper');
        } finally {
            \Zend_Db_Table_Abstract::setDefaultAdapter($previousAdapter);
            \Episciences_User::clearStaticCache();
        }

        self::assertStringContainsString('[ Reviewer R&amp;D ]', $html);
        self::assertStringContainsString('[ Substitute R&amp;D ]', $html);
    }
}
