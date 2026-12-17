<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences_Acl;
use Episciences_Csrf_Helper;
use Episciences_ReviewsManager;
use Episciences_User;
use ReflectionProperty;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Auth;
use Zend_Auth_Storage_NonPersistent;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Statement_Interface;
use Zend_Db_Table_Abstract;
use Zend_Session;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/SpyMessageBus.php';
require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/SpyEnqueueFailureStore.php';
require_once __DIR__ . '/../../../library/Episciences/Messenger/Enqueue/RestoresStaticQueuePort.php';

/**
 * Authorization of the linked data actions (add, remove, update).
 *
 * The actions must refuse anything that is not an AJAX POST of a logged-in user, and the
 * paper concerned must be the one stored with the dataset, looked up in the current journal:
 * the docId and paperId sent by the client are never trusted. Controllers are dispatched for
 * real; the database adapter is a partial mock that captures the queries and writes.
 */
final class AdministratelinkeddataControllerTest extends TestCase
{
    use RestoresStaticQueuePort;
    use SecurityLogCaptureTrait;

    /** Answer of a change refused for its content (unknown relationship), explained by a flash message */
    private const DENIED = '[false]';
    private const EXPIRED_TOKEN_MESSAGE = Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE;
    private const PERMISSIONS_MESSAGE = "Vous n'avez pas les droits suffisants pour modifier cet article";
    private const PUBLISHED_PAPER_MESSAGE = "Les données liées d'un article publié ne peuvent plus être modifiées par ses auteurs : merci de contacter la revue.";

    private Zend_Db_Adapter_Abstract $previousAdapter;

    /** @var MockObject&Zend_Db_Adapter_Abstract */
    private $adapter;

    /** @var list<string> */
    private array $queries = [];

    private mixed $previousAuthStorage;

    private SpyMessageBus $crossrefQueue;

    private bool $previousSessionTestMode;

    /** @var array<mixed>|null */
    private ?array $previousSession = null;

    private ?Zend_Controller_Response_HttpTestCase $lastResponse = null;

    /** @var array<mixed> flash messages already in the session before the last dispatch */
    private array $flashMessagesBefore = [];

    /** @var array<mixed> */
    private array $previousReviewCache = [];

    protected function setUp(): void
    {
        require_once APPLICATION_PATH . '/modules/journal/controllers/AdministratelinkeddataController.php';

        $property = new ReflectionProperty(Episciences_ReviewsManager::class, '_cache');
        $current = $property->getValue();
        $this->previousReviewCache = is_array($current) ? $current : [];
        $property->setValue(null, []);

        $this->previousSessionTestMode = Zend_Session::$_unitTestEnabled;
        $this->previousSession = $_SESSION ?? null;
        Zend_Session::$_unitTestEnabled = true;

        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->adapter = $this->getMockBuilder($this->previousAdapter::class)
            ->setConstructorArgs([$this->previousAdapter->getConfig()])
            ->onlyMethods(['fetchRow', 'fetchAll', 'fetchAssoc', 'query', 'insert', 'update', 'delete'])
            ->getMock();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->adapter);

        $this->previousAuthStorage = Zend_Auth::getInstance()->getStorage();
        Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

        // automatic Crossref updates on, every paper eligible
        $this->captureStaticQueuePort(CrossrefDeposit::class);
        $this->crossrefQueue = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->crossrefQueue, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
        (new ReflectionProperty(Episciences_ReviewsManager::class, '_cache'))->setValue(null, $this->previousReviewCache);
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        Zend_Auth::getInstance()->setStorage($this->previousAuthStorage);
        $_SESSION = $this->previousSession ?? [];
        Zend_Session::$_unitTestEnabled = $this->previousSessionTestMode;
    }

    private function logIn(string $role = Episciences_Acl::ROLE_MEMBER): void
    {
        $user = new Episciences_User(['UID' => 12345]);
        $user->setRoles([RVID => [$role]]);
        Zend_Auth::getInstance()->getStorage()->write($user);
    }

    /**
     * Dataset lookups return $datasetRow; paper lookups (queries) return $paperRow.
     *
     * @param array<string, mixed>|false $datasetRow
     * @param array<string, mixed>|false $paperRow
     */
    private function stubDatabase(array|false $datasetRow, array|false $paperRow): void
    {
        $this->adapter->method('fetchRow')->willReturnCallback(
            function ($select) use ($datasetRow) {
                $sql = $select instanceof Zend_Db_Select ? (string)$select->assemble() : (string)$select;
                $this->queries[] = $sql;
                if (str_contains($sql, 'FROM `' . T_REVIEW . '`')) {
                    return false;
                }

                return $datasetRow;
            }
        );

        $this->adapter->method('fetchAll')->willReturnCallback(
            function ($select): array {
                $this->queries[] = $select instanceof Zend_Db_Select ? (string)$select->assemble() : (string)$select;

                return [];
            }
        );

        $this->adapter->method('fetchAssoc')->willReturnCallback(
            function ($select): array {
                $this->queries[] = $select instanceof Zend_Db_Select ? (string)$select->assemble() : (string)$select;

                return [];
            }
        );

        $this->adapter->method('query')->willReturnCallback(
            function ($sql) use ($paperRow) {
                $this->queries[] = $sql instanceof Zend_Db_Select ? $sql->assemble() : (string)$sql;

                // One row per query, so that fetch() loops end
                $statement = $this->createMock(Zend_Db_Statement_Interface::class);
                $statement->method('fetch')->willReturnOnConsecutiveCalls($paperRow, false);
                // No assignment, no comment
                $statement->method('fetchAll')->willReturn([]);
                // Nothing written: an INSERT is only recorded in $this->queries
                $statement->method('rowCount')->willReturn(0);

                return $statement;
            }
        );
    }

    /**
     * @param array<string, mixed> $post
     */
    private function dispatch(
        string $action,
        array $post,
        bool $ajax = true,
        string $method = 'POST',
        ?string $csrfToken = null,
        bool $withCsrf = true
    ): string {
        // The session token of the page, whether the request sends it or not
        $sessionToken = Episciences_Csrf_Helper::getSessionToken();
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod($method)->setPost($post);
        if ($ajax) {
            $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        }
        if ($withCsrf) {
            $request->setHeader('X-CSRF-Token', $csrfToken ?? $sessionToken);
        }
        $response = new Zend_Controller_Response_HttpTestCase();
        $this->lastResponse = $response;
        $this->flashMessagesBefore = $this->flashMessages();
        $controller = new \AdministratelinkeddataController($request, $response);

        // Some actions open their own output buffer: restore the initial level afterwards
        $level = ob_get_level();
        ob_start();
        try {
            $controller->$action();
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string)ob_get_clean() . $output;
            }
        }

        return $output;
    }

    /**
     * The request is refused with {result: false, message} and the given status, so that the page explains it
     * at once, without a flash message left for a later page.
     */
    private function assertRefused(string $output, int $httpCode, string $message): void
    {
        self::assertSame(['result' => false, 'message' => $message], json_decode($output, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($httpCode, $this->lastResponse?->getHttpResponseCode());
        self::assertSame($this->flashMessagesBefore, $this->flashMessages(), 'the refusal must not leave a flash message for a later page');
    }

    /**
     * @return array<mixed>
     */
    private function flashMessages(): array
    {
        $messages = [];
        foreach ($_SESSION ?? [] as $namespace => $values) {
            if (str_starts_with((string)$namespace, 'FlashMessenger') && is_array($values)) {
                $messages[] = $values;
            }
        }

        return array_merge([], ...$messages);
    }

    private function assertNothingWasWritten(): void
    {
        $this->adapter->expects(self::never())->method('insert');
        $this->adapter->expects(self::never())->method('update');
        $this->adapter->expects(self::never())->method('delete');
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function writeActionsProvider(): array
    {
        return [
            'add' => ['addldAction', ['docId' => '5', 'typeld' => 'software', 'valueld' => 'x', 'relationship' => 'isSupplementedBy']],
            'remove' => ['removeldAction', ['docId' => '5', 'id' => '9']],
            'update' => ['setnewinfoldAction', ['ldId' => '9', 'docId' => '5', 'valueLd' => 'x', 'typeld' => 'software', 'relationship' => 'cites']],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider writeActionsProvider
     */
    public function testAnonymousRequestIsDenied(string $action, array $post): void
    {
        $this->assertNothingWasWritten();
        $this->stubDatabase(false, false);

        $output = $this->dispatch($action, $post);

        // Most likely a session that has expired since the page was loaded
        $this->assertRefused($output, 403, self::EXPIRED_TOKEN_MESSAGE);
        self::assertSame([['http_forbidden', 'not_logged_in']], $this->loggedEvents());
        self::assertSame([], $this->queries, 'an anonymous request must not reach the database');
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider writeActionsProvider
     */
    public function testLoggedInRequestThatIsNotAnAjaxPostIsDenied(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(false, false);

        $this->assertRefused($this->dispatch($action, $post, false), 405, 'Invalid request');
        $this->assertRefused($this->dispatch($action, $post, true, 'GET'), 405, 'Invalid request');

        self::assertSame([], $this->queries, 'a non-AJAX or non-POST request must not reach the database');
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider writeActionsProvider
     */
    public function testMissingRequestTokenIsDenied(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(false, false);

        $output = $this->dispatch($action, $post, true, 'POST', null, false);

        $this->assertRefused($output, 403, self::EXPIRED_TOKEN_MESSAGE);
        self::assertSame([['csrf_failed', 'missing']], $this->loggedEvents());
        self::assertSame([], $this->queries, 'a request without a token must not reach the database');
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider writeActionsProvider
     */
    public function testInvalidRequestTokenIsDenied(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(false, false);

        $output = $this->dispatch($action, $post, true, 'POST', 'invalid-token', true);

        $this->assertRefused($output, 403, self::EXPIRED_TOKEN_MESSAGE);
        self::assertSame([['csrf_failed', 'mismatch']], $this->loggedEvents());
        self::assertSame([], $this->queries, 'a request with an invalid token must not reach the database');
    }

    public function testUnknownDatasetIsDeniedOnRemoval(): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(false, false);

        $this->assertRefused($this->dispatch('removeldAction', ['docId' => '5', 'id' => '9']), 404, 'La donnée liée demandée n’existe pas.');
        self::assertSame([['not_found_masked', 'dataset_not_in_journal']], $this->loggedEvents());
    }

    /**
     * The paper is derived from the stored dataset (DOCID 77), whatever docId the client sends
     * (5), and looked up in the current journal: a dataset of another journal is refused identically.
     */
    public function testRemovalUsesTheDocIdOfTheStoredDatasetAndTheCurrentJournal(): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'], false);

        $output = $this->dispatch('removeldAction', ['docId' => '5', 'paperId' => '5', 'id' => '9']);

        $this->assertRefused($output, 404, 'La donnée liée demandée n’existe pas.');
        self::assertSame([['not_found_masked', 'dataset_not_in_journal', 77]], $this->loggedEvents('reason', 'docid'));

        $paperQueries = array_values(array_filter(
            $this->queries,
            static fn(string $sql): bool => str_contains($sql, 'DOCID')
        ));
        self::assertNotEmpty($paperQueries, 'the paper must be looked up');
        foreach ($paperQueries as $sql) {
            self::assertMatchesRegularExpression('/DOCID = 77\b/', $sql);
            self::assertDoesNotMatchRegularExpression('/DOCID = 5\b/', $sql);
            self::assertMatchesRegularExpression('/RVID = ' . RVID . '\b/', $sql);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function paperOwnedByTheLoggedInUser(int $status): array
    {
        return ['DOCID' => 77, 'PAPERID' => 77, 'RVID' => RVID, 'UID' => 12345, 'STATUS' => $status];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function unpublishedStatusProvider(): array
    {
        return [
            'submitted' => [\Episciences_Paper::STATUS_SUBMITTED],
            'accepted' => [\Episciences_Paper::STATUS_ACCEPTED],
        ];
    }

    /**
     * @dataProvider unpublishedStatusProvider
     */
    public function testOwnerCanUpdateTheRelationshipOfAnUnpublishedPaper(int $status): void
    {
        $this->logIn();
        $this->adapter->expects(self::once())->method('update')->willReturn(0);
        $this->stubDatabase(['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'], $this->paperOwnedByTheLoggedInUser($status));

        $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']);
    }

    public function testTheUpdatedRelationshipIsStoredInTheLinkedDataVocabulary(): void
    {
        $this->logIn();
        $this->adapter->expects(self::once())->method('update')
            ->with(self::anything(), self::callback(static fn(array $values): bool => $values['relationship'] === 'hasReview'))
            ->willReturn(1);
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_SUBMITTED)
        );

        $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => ' IsReviewedBy ']);
    }

    public function testTheAddedRelationshipIsStoredInTheLinkedDataVocabulary(): void
    {
        $this->logIn();
        $this->stubDatabase(false, $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_SUBMITTED));

        $this->dispatch('addldAction', [
            'docId' => '77',
            'typeld' => 'software',
            'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505',
            'relationship' => ' IsReviewedBy ',
        ]);

        $inserts = array_values(array_filter(
            $this->queries,
            static fn(string $sql): bool => str_starts_with($sql, 'INSERT') && str_contains($sql, T_PAPER_DATASETS)
        ));
        self::assertCount(1, $inserts);
        self::assertStringContainsString("'hasReview'", $inserts[0]);
        self::assertStringNotContainsString('IsReviewedBy', $inserts[0]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unknownRelationshipProvider(): array
    {
        return [
            'add' => ['addldAction', ['docId' => '77', 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isWhatever']],
            'update' => ['setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => '<b>references</b>']],
            'update without relationship' => ['setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software']],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider unknownRelationshipProvider
     */
    public function testAnUnknownRelationshipIsRejected(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_SUBMITTED)
        );

        self::assertSame(self::DENIED, $this->dispatch($action, $post));
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider validWriteActionsProvider
     */
    public function testOwnerCannotChangeTheLinkedDataOfAPublishedPaper(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_PUBLISHED)
        );

        $this->assertRefused($this->dispatch($action, $post), 403, self::PUBLISHED_PAPER_MESSAGE);
        self::assertSame([['http_forbidden', 'published_paper', 77]], $this->loggedEvents('reason', 'docid'));
    }

    /**
     * @param array<string, mixed> $post
     * @dataProvider validWriteActionsProvider
     */
    public function testUserWhoIsNeitherAuthorNorInChargeOfThePaperIsRefused(string $action, array $post): void
    {
        $this->logIn();
        $this->assertNothingWasWritten();
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            ['UID' => 999] + $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_SUBMITTED)
        );

        $this->assertRefused($this->dispatch($action, $post), 403, self::PERMISSIONS_MESSAGE);
        self::assertSame([['http_forbidden', 'paper_permissions', 77]], $this->loggedEvents('reason', 'docid'));
    }

    /**
     * Requests that would be written if the user were allowed (the added value is a valid SWHID).
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function validWriteActionsProvider(): array
    {
        return [
            'add' => ['addldAction', ['docId' => '77', 'typeld' => 'software', 'valueld' => 'swh:1:dir:d198bc9d7a6bcf6db04f476d29314f157507d505', 'relationship' => 'isSupplementedBy']],
            'remove' => ['removeldAction', ['id' => '9']],
            'update' => ['setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']],
        ];
    }

    // ------------------------------------------------------------------
    // Crossref metadata update
    // ------------------------------------------------------------------

    /**
     * @return list<int> ids of the papers queued for a Crossref metadata update
     */
    private function crossrefUpdatedPapers(): array
    {
        $messages = array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage);

        return array_values(array_map(static fn(UpdateDoiMetadataMessage $message): int => $message->paperId, $messages));
    }

    public function testRelationshipChangeOfAPublishedPaperQueuesACrossrefUpdate(): void
    {
        $this->logIn(Episciences_Acl::ROLE_SECRETARY);
        $this->adapter->method('update')->willReturn(1);
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            ['DOCID' => 77, 'PAPERID' => 70, 'RVID' => RVID, 'UID' => 1, 'STATUS' => \Episciences_Paper::STATUS_PUBLISHED]
        );

        $output = $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']);

        self::assertSame('[true]', $output);
        // the linked data are sent to Crossref as relations
        self::assertSame([70], $this->crossrefUpdatedPapers());
    }

    public function testRelationshipChangeOfAnUnpublishedPaperQueuesNothing(): void
    {
        $this->logIn();
        $this->adapter->method('update')->willReturn(1);
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_SUBMITTED)
        );

        self::assertSame('[true]', $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']));
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testUnchangedRelationshipQueuesNothing(): void
    {
        $this->logIn(Episciences_Acl::ROLE_SECRETARY);
        $this->adapter->method('update')->willReturn(0);
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            ['DOCID' => 77, 'PAPERID' => 70, 'RVID' => RVID, 'UID' => 1, 'STATUS' => \Episciences_Paper::STATUS_PUBLISHED]
        );

        self::assertSame(self::DENIED, $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']));
        self::assertSame([], $this->crossrefUpdatedPapers());
    }

    public function testRefusedChangeQueuesNothing(): void
    {
        $this->logIn();
        $this->stubDatabase(
            ['id' => 9, 'doc_id' => 77, 'code' => 'x', 'value' => 'v', 'name' => 'n'],
            $this->paperOwnedByTheLoggedInUser(\Episciences_Paper::STATUS_PUBLISHED)
        );

        $output = $this->dispatch('setnewinfoldAction', ['ldId' => '9', 'valueLd' => 'v', 'typeld' => 'software', 'relationship' => 'cites']);
        $this->assertRefused($output, 403, self::PUBLISHED_PAPER_MESSAGE);
        self::assertSame([], $this->crossrefUpdatedPapers());
    }
}
