<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Rating_Criterion;
use Episciences_Rating_Grid;
use GridController;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Locale;
use Zend_Registry;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Rating grids: the default grid (id 0) and the grids of the volumes of the current journal.
 *
 * The volume lookup answers only for the requested volume of the requested journal: a volume of the
 * journal, and a volume of another journal.
 */
final class GridVolumeOfJournalTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int OTHER_RVID = RVID + 1;
    private const string NOT_FOUND_REASON = 'grid_volume_not_in_journal';

    /** Volume of the journal, with a grid file */
    private int $vid = 0;

    /** Volume of another journal */
    private int $otherVid = 0;

    /** Id of no volume */
    private int $unknownVid = 0;

    private string $gridFile = '';

    /** @var list<string> */
    private array $addedRegistryKeys = [];

    private bool $addedDefaultRoutes = false;

    /** @var array<string>|null */
    private ?array $previousScriptPaths = null;

    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'GridController');
    }

    protected function setUp(): void
    {
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);

        foreach (['Zend_Locale' => new Zend_Locale('en'), 'languages' => ['en', 'fr']] as $key => $value) {
            if (!Zend_Registry::isRegistered($key)) {
                Zend_Registry::set($key, $value);
                $this->addedRegistryKeys[] = $key;
            }
        }
        $router = Zend_Controller_Front::getInstance()->getRouter();
        $this->addedDefaultRoutes = !$router->hasRoute('default');
        if ($this->addedDefaultRoutes) {
            $router->addDefaultRoutes();
        }

        $view = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view;
        if ($view !== null) {
            $this->previousScriptPaths = $view->getScriptPaths();
            $view->addScriptPath(APPLICATION_PATH . '/modules/common/views/scripts/');
        }

        // ids no grid file exists for: the test never overwrites (then deletes) an existing grid
        do {
            $this->vid = random_int(900000, 989999);
            $this->otherVid = $this->vid + 3;
            $this->unknownVid = $this->vid + 7;
        } while (
            file_exists(self::gridPath($this->vid))
            || file_exists(self::gridPath($this->otherVid))
            || file_exists(self::gridPath($this->unknownVid))
        );

        $this->gridFile = self::gridPath($this->vid);
        $grid = new Episciences_Rating_Grid(['filename' => basename($this->gridFile)]);
        $grid->setCriteria([]);
        self::assertTrue($grid->save(REVIEW_GRIDS_PATH));

        $this->givenVolumes();
    }

    protected function tearDown(): void
    {
        foreach ([$this->vid, $this->otherVid, $this->unknownVid] as $vid) {
            if ($vid !== 0 && file_exists(self::gridPath($vid))) {
                @unlink(self::gridPath($vid));
            }
        }

        $view = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view;
        if ($view !== null && $this->previousScriptPaths !== null) {
            $view->setScriptPath($this->previousScriptPaths);
        }
        foreach ($this->addedRegistryKeys as $key) {
            Zend_Registry::getInstance()->offsetUnset($key);
        }
        $this->addedRegistryKeys = [];
        if ($this->addedDefaultRoutes) {
            Zend_Controller_Front::getInstance()->getRouter()->removeRoute('default');
            $this->addedDefaultRoutes = false;
        }
    }

    private static function gridPath(int $id): string
    {
        return REVIEW_GRIDS_PATH . 'grid_' . $id . '.xml';
    }

    // ------------------------------------------------------------------
    // Programmed rows
    // ------------------------------------------------------------------

    /**
     * A volume of the journal and a volume of another journal: a row is returned only when the
     * query asks for its id and for its journal.
     */
    private function givenVolumes(): void
    {
        $volumes = [$this->vid => RVID, $this->otherVid => self::OTHER_RVID];

        $this->db->respondTo('/FROM `VOLUME` WHERE/', static function (string $sql) use ($volumes): array {
            if (
                preg_match("/\\(VID (?:= '?(\\d+)'?|IN \\(([\\d', ]+)\\))\\)/", $sql, $vidMatch) !== 1
                || preg_match("/\\(RVID = '?(\\d+)'?\\)/", $sql, $rvidMatch) !== 1
            ) {
                return [];
            }
            $rvid = (int)$rvidMatch[1];
            // one volume (VID = ...) or several (VID IN (...))
            $vids = array_map('intval', explode(',', str_replace(["'", ' '], '', $vidMatch[1] !== '' ? $vidMatch[1] : $vidMatch[2])));

            $rows = [];
            foreach ($vids as $vid) {
                if (($volumes[$vid] ?? null) === $rvid) {
                    $rows[] = ['VID' => $vid, 'RVID' => $rvid, 'POSITION' => 1, 'titles' => '{"en":"Volume"}'];
                }
            }

            return $rows;
        });
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    /**
     * Each action reading a grid id, with the request carrying $rgid where its page or script sends it.
     *
     * @return array<string, array{string, bool, \Closure(mixed): array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}}>
     */
    private static function actions(): array
    {
        // [post, route parameters, is a POST]
        return [
            'view' => ['view', false, static fn(mixed $rgid): array => [[], ['rgid' => $rgid], false]],
            'add' => ['add', false, static fn(mixed $rgid): array => [['submit' => '1', 'volume' => $rgid], [], true]],
            'copy' => ['copy', false, static fn(mixed $rgid): array => [['from' => '0', 'to' => $rgid], [], true]],
            'addcriterion' => ['addcriterion', false, static fn(mixed $rgid): array => [[], ['rgid' => $rgid], false]],
            'addseparator' => ['addseparator', false, static fn(mixed $rgid): array => [self::separatorPost(), ['rgid' => $rgid], true]],
            'editseparator' => ['editseparator', false, static fn(mixed $rgid): array => [[], ['rgid' => $rgid, 'id' => 'item_0'], false]],
            'editcriterion' => ['editcriterion', false, static fn(mixed $rgid): array => [[], ['rgid' => $rgid, 'id' => 'item_0'], false]],
            'delete' => ['delete', true, static fn(mixed $rgid): array => [['params' => ['rgid' => $rgid]], [], true]],
            'deletecriterion' => ['deletecriterion', true, static fn(mixed $rgid): array => [['params' => ['rgid' => $rgid, 'id' => 'item_0']], [], true]],
            'sortcriterion' => ['sortcriterion', true, static fn(mixed $rgid): array => [['rgid' => $rgid, 'sorted' => ['grid_1_criterion_0']], [], true]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function separatorPost(): array
    {
        return [
            'submit' => 'Valider',
            'critere' => ['en' => 'Part one', 'fr' => 'Partie un'],
            'description' => ['en' => '', 'fr' => ''],
            'visibility' => Episciences_Rating_Criterion::VISIBILITY_EDITORS,
        ];
    }

    private function runAction(string $action, mixed $rgid): DispatchResult
    {
        [, $isXhr, $build] = self::actions()[$action];
        [$post, $params, $isPost] = $build($rgid);
        // a missing id is not sent
        $post = array_filter($post, static fn(mixed $value): bool => $value !== null);

        return $this->dispatch(GridController::class, $action, $this->request($post, $params, $isPost, $isXhr));
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $params
     */
    private function request(array $post, array $params, bool $isPost, bool $isXhr): Zend_Controller_Request_HttpTestCase
    {
        if ($isXhr) {
            return $this->xhrPostRequest($post, true, $params);
        }

        return $isPost ? $this->postRequest($post, true, $params) : $this->getRequest([], $params);
    }

    /**
     * @return list<string> flash messages of every namespace
     */
    private static function flashMessages(): array
    {
        $messages = [];
        foreach ($_SESSION['FlashMessenger'] ?? [] as $namespace) {
            foreach ((array)$namespace as $message) {
                $messages[] = (string)$message;
            }
        }

        return $messages;
    }

    /**
     * @param bool $isXhr a script request gets an empty answer, a page the "not found" page
     */
    private function assertNotFoundAndNothingWritten(DispatchResult $result, string $gridBefore, bool $isXhr): void
    {
        self::assertSame(404, $result->statusCode());
        if ($isXhr) {
            self::assertSame('', $result->body());
        } else {
            self::assertSame('', $result->output);
            self::assertNotSame('', $result->response->getBody());
        }
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::flashMessages());
        self::assertSame($gridBefore, (string)hash_file('sha256', $this->gridFile));
        self::assertFileDoesNotExist(self::gridPath($this->otherVid));
        self::assertFileDoesNotExist(self::gridPath($this->unknownVid));
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    private function volumeLookups(): int
    {
        return count(preg_grep('/FROM `VOLUME` WHERE/', $this->db->selects()) ?: []);
    }

    // ------------------------------------------------------------------
    // Accepted grids
    // ------------------------------------------------------------------

    public function testDefaultGridIsOpenedWithoutVolumeLookup(): void
    {
        $result = $this->runAction('addcriterion', '0');

        self::assertNotSame(404, $result->statusCode());
        self::assertSame(0, $this->volumeLookups());
        self::assertSame([], $this->loggedEvents());
    }

    public function testDefaultGridIsKept(): void
    {
        $result = $this->runAction('delete', '0');

        self::assertSame(403, $result->statusCode());
        self::assertSame('', $result->output);
        self::assertNull($result->redirectUrl());
        self::assertSame([], self::flashMessages());
        self::assertSame(0, $this->volumeLookups());
    }

    public function testSeparatorIsAddedToTheGridOfAVolumeOfTheJournal(): void
    {
        $result = $this->runAction('addseparator', (string)$this->vid);

        self::assertStringEndsWith('/grid/list', (string)$result->redirectUrl());
        $grid = new Episciences_Rating_Grid();
        self::assertTrue($grid->loadXML($this->gridFile));
        self::assertCount(1, $grid->getCriteria() ?? []);
        self::assertSame([], $this->loggedEvents());
    }

    public function testCriterionIsDeletedFromTheGridOfAVolumeOfTheJournal(): void
    {
        $this->runAction('addseparator', (string)$this->vid);
        $_SESSION['FlashMessenger'] = [];

        $result = $this->runAction('deletecriterion', (string)$this->vid);

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->output);
        $grid = new Episciences_Rating_Grid();
        self::assertTrue($grid->loadXML($this->gridFile));
        self::assertSame([], $grid->getCriteria() ?? []);
    }

    public function testGridOfAVolumeOfTheJournalIsCreatedOnce(): void
    {
        $result = $this->runAction('add', (string)$this->vid);

        self::assertStringEndsWith('/grid/list', (string)$result->redirectUrl());
        self::assertSame([], $this->loggedEvents());
    }

    // ------------------------------------------------------------------
    // Other grid ids
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function actionProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::actions()) as $action) {
            $cases[$action] = [$action];
        }

        return $cases;
    }

    #[DataProvider('actionProvider')]
    public function testGridOfAVolumeOfAnotherJournalIsNotFound(string $action): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->runAction($action, (string)$this->otherVid);

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, self::actions()[$action][1]);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, self::NOT_FOUND_REASON, $this->otherVid]], $this->loggedEvents('reason', 'vid'));
    }

    #[DataProvider('actionProvider')]
    public function testGridOfAnUnknownVolumeIsNotFound(string $action): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->runAction($action, (string)$this->unknownVid);

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, self::actions()[$action][1]);
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, self::NOT_FOUND_REASON, $this->unknownVid]], $this->loggedEvents('reason', 'vid'));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function malformedGridIdProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::actions()) as $action) {
            foreach (['array' => ['5'], 'negative' => '-5', 'not a number' => '5abc', 'missing' => null] as $label => $rgid) {
                $cases[$action . ' / ' . $label] = [$action, $rgid];
            }
        }

        return $cases;
    }

    #[DataProvider('malformedGridIdProvider')]
    public function testGridIdIsZeroOrAPositiveInteger(string $action, mixed $rgid): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->runAction($action, $rgid);

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, self::actions()[$action][1]);
        self::assertSame(0, $this->volumeLookups());
        $loggedId = is_scalar($rgid) ? (string)$rgid : '';
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, self::NOT_FOUND_REASON, $loggedId]], $this->loggedEvents('reason', 'rgid'));
    }

    // ------------------------------------------------------------------
    // Posted values
    // ------------------------------------------------------------------

    public function testDeletedCriterionIdIsAString(): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->dispatch(GridController::class, 'deletecriterion', $this->xhrPostRequest(
            ['params' => ['rgid' => (string)$this->vid, 'id' => ['item_0']]],
            true
        ));

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, true);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function criterionEditionProvider(): array
    {
        return ['criterion' => ['editcriterion'], 'separator' => ['editseparator']];
    }

    #[DataProvider('criterionEditionProvider')]
    public function testEditedCriterionIsACriterionOfTheGrid(string $action): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->dispatch(GridController::class, $action, $this->getRequest([], ['rgid' => (string)$this->vid, 'id' => 'item_9']));

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, false);
        self::assertSame([], $this->loggedEvents());
    }

    public function testSortedCriteriaAreAList(): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->dispatch(GridController::class, 'sortcriterion', $this->xhrPostRequest(
            ['rgid' => (string)$this->vid, 'sorted' => 'grid_1_criterion_0'],
            true
        ));

        $this->assertNotFoundAndNothingWritten($result, $gridBefore, true);
    }

    private function givenThreeCriteria(): void
    {
        $grid = new Episciences_Rating_Grid(['filename' => basename($this->gridFile)]);
        $grid->setCriteria(array_map(static fn(string $label): array => [
            'type' => Episciences_Rating_Criterion::TYPE_SEPARATOR,
            'labels' => ['en' => $label],
            'descriptions' => [],
            'visibility' => Episciences_Rating_Criterion::VISIBILITY_EDITORS,
        ], ['First', 'Second', 'Third']));
        self::assertTrue($grid->save(REVIEW_GRIDS_PATH));
    }

    /**
     * @param list<string> $items
     */
    private function sortCriteria(array $items): DispatchResult
    {
        $sorted = array_map(fn(string $item): string => 'grid_' . $this->vid . '_criterion_' . $item, $items);

        return $this->dispatch(GridController::class, 'sortcriterion', $this->xhrPostRequest(
            ['rgid' => (string)$this->vid, 'sorted' => $sorted],
            true
        ));
    }

    public function testAllTheCriteriaAreSorted(): void
    {
        $this->givenThreeCriteria();

        $result = $this->sortCriteria(['item_2', 'item_0', 'item_1']);

        self::assertSame(200, $result->statusCode());
        self::assertSame('1', $result->body());
        $grid = new Episciences_Rating_Grid();
        self::assertTrue($grid->loadXML($this->gridFile));
        self::assertSame(
            ['Third', 'First', 'Second'],
            array_map(static fn(Episciences_Rating_Criterion $criterion): ?string => $criterion->getLabels()['en'] ?? null, $grid->getCriteria() ?? [])
        );
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function outdatedOrderProvider(): array
    {
        return [
            'missing criterion' => [['item_1', 'item_0']],
            'unknown criterion' => [['item_1', 'item_0', 'item_2', 'item_3']],
            'unknown criterion in place of another' => [['item_1', 'item_0', 'item_3']],
            'criterion listed twice' => [['item_1', 'item_0', 'item_0']],
            'malformed id' => [['item_1', 'item_0', 'item_x']],
        ];
    }

    /**
     * @param list<string> $items
     */
    #[DataProvider('outdatedOrderProvider')]
    public function testOrderThatDoesNotListEachCriterionOnceIsRefused(array $items): void
    {
        $this->givenThreeCriteria();
        $gridBefore = (string)hash_file('sha256', $this->gridFile);

        $result = $this->sortCriteria($items);

        self::assertSame(409, $result->statusCode());
        self::assertSame('', $result->body());
        self::assertSame($gridBefore, (string)hash_file('sha256', $this->gridFile));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function malformedSeparatorValueProvider(): array
    {
        return [
            'labels as a string' => ['critere', 'Part one'],
            'label as a list' => ['critere', ['en' => ['Part one']]],
            'descriptions as a string' => ['description', 'About'],
            'visibility as a list' => ['visibility', [Episciences_Rating_Criterion::VISIBILITY_EDITORS]],
        ];
    }

    #[DataProvider('malformedSeparatorValueProvider')]
    public function testSeparatorIsSavedFromTextValues(string $field, mixed $value): void
    {
        $gridBefore = (string)hash_file('sha256', $this->gridFile);
        $post = array_merge(self::separatorPost(), [$field => $value]);

        $this->dispatch(GridController::class, 'addseparator', $this->postRequest($post, true, ['rgid' => (string)$this->vid]));

        self::assertSame($gridBefore, (string)hash_file('sha256', $this->gridFile));
    }

    // ------------------------------------------------------------------
    // Grid list
    // ------------------------------------------------------------------

    public function testGridOfADeletedVolumeIsListedAsUnavailableAndLogged(): void
    {
        $orphan = new Episciences_Rating_Grid(['filename' => basename(self::gridPath($this->unknownVid))]);
        $orphan->setCriteria([]);
        self::assertTrue($orphan->save(REVIEW_GRIDS_PATH));
        $logHandler = new TestHandler();
        $previousLogger = Zend_Registry::isRegistered('appLogger') ? Zend_Registry::get('appLogger') : null;
        Zend_Registry::set('appLogger', new Logger('test', [$logHandler]));

        try {
            $result = $this->dispatch(GridController::class, 'list', $this->getRequest());
        } finally {
            Zend_Registry::set('appLogger', $previousLogger);
        }

        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view);
        $result->view->addScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts/');
        // Script URLs of the data tables, defined by public/const.php outside of the tests
        foreach (['VENDOR_JQUERY_DATATABLES', 'VENDOR_DATATABLES_BOOTSTRAP', 'VENDOR_DATATABLES_CSS'] as $constant) {
            if (!defined($constant)) {
                define($constant, '');
            }
        }
        $page = $result->view->render('grid/list.phtml');
        self::assertStringContainsString('Grille indisponible (volume n° ' . $this->unknownVid . ' supprimé)', $page);
        self::assertStringContainsString('Contactez le support pour la retirer.', $page);
        // no action on the unavailable grid: each of them would answer "not found"
        self::assertStringNotContainsString('rgid=' . $this->unknownVid, $page);
        self::assertStringNotContainsString('/volume/edit?id=' . $this->unknownVid, $page);
        // the grid of a volume of the journal is still listed with its actions
        self::assertStringContainsString('/volume/edit?id=' . $this->vid, $page);
        self::assertTrue($logHandler->hasWarning([
            'message' => 'Rating grid without a volume of the journal',
            'context' => ['grid' => 'grid_' . $this->unknownVid, 'vid' => $this->unknownVid, 'rvid' => RVID],
        ]));
        self::assertFalse($logHandler->hasWarning([
            'message' => 'Rating grid without a volume of the journal',
            'context' => ['grid' => 'grid_' . $this->vid, 'vid' => $this->vid, 'rvid' => RVID],
        ]));
    }
}
