<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Ccsd_Db_Adapter_Cas;
use Ccsd_View_Helper_Message;
use Episciences_Acl;
use Episciences_Paper;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use unit\modules\support\RecordingDbAdapter;
use Zend_Controller_Action_HelperBroker;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Session_Namespace;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Editorial decisions on a paper (accept, refuse, publish, revision request): each one is the answer to the form
 * displayed on the paper management page, recognised by its form token.
 */
final class AdministratepaperEditorialDecisionsTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const string VIEW_URL = '/administratepaper/view/id/12';

    private ?Zend_Db_Adapter_Abstract $previousCasAdapter = null;

    private ?RecordingDbAdapter $casDb = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        // Accounts are never read from a real CAS database
        $this->casDb = $casDb = new RecordingDbAdapter();
        $casDb->respondTo('/^DESCRIBE `T_UTILISATEURS`/', array_map(
            static fn(string $column): array => ['Field' => $column, 'Type' => 'varchar(255)', 'Null' => 'YES', 'Key' => $column === 'UID' ? 'PRI' : '', 'Default' => null, 'Extra' => ''],
            ['UID', 'USERNAME', 'EMAIL', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'TIME_REGISTERED', 'TIME_MODIFIED', 'VALID']
        ));
        $this->previousCasAdapter = self::casAdapter($casDb);
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if (!$router->hasRoute('default')) {
            $router->addDefaultRoutes();
        }
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);

        $this->givenJournal();
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => RVID,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_BEING_REVIEWED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::casAdapter($this->previousCasAdapter);
        self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR);
    }

    /**
     * Replaces the adapter of the CAS database, returns the previous one
     */
    private static function casAdapter(?Zend_Db_Adapter_Abstract $adapter): ?Zend_Db_Adapter_Abstract
    {
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $property->setValue(null, $adapter);

        return $previous instanceof Zend_Db_Adapter_Abstract ? $previous : null;
    }

    /**
     * @return list<string> messages of the namespace, which is emptied
     */
    private static function takeFlashMessages(string $namespace): array
    {
        $flash = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
        $messages = $flash->setNamespace($namespace)->getCurrentMessages();
        $flash->clearCurrentMessages();

        return array_values($messages);
    }

    /**
     * Runs the request with the user warnings raised by the token check silenced
     */
    private function send(string $action, Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        set_error_handler(static fn(): bool => true, E_USER_WARNING);
        try {
            return $this->dispatch(AdministratepaperController::class, $action, $request);
        } finally {
            restore_error_handler();
        }
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->casDb?->selects(), 'the author of the paper is not read');
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
    }

    /**
     * Decision, its route parameters, its form token and the fields of its form
     *
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>}>
     */
    public static function decisions(): iterable
    {
        yield 'acceptance' => ['accept', [], 'csrf_accept_12', ['acceptancesubject' => 'Accepted', 'acceptancemessage' => 'Congratulations']];
        yield 'refusal' => ['refuse', [], 'csrf_refuse_12', ['refusalsubject' => 'Refused', 'refusalmessage' => 'Sorry']];
        yield 'publication' => ['publish', [], 'csrf_publish_12', ['publicationsubject' => 'Published', 'publicationmessage' => 'Online']];
        yield 'minor revision request' => [
            'revision',
            ['type' => 'minor'],
            'csrf_revision_minor_12',
            ['minorrevisionsubject' => 'Revision', 'minorrevisionmessage' => 'Please revise', 'minorrevisiondeadline' => ''],
        ];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    #[DataProvider('decisions')]
    public function testDecisionWithoutItsFormTokenChangesNothing(string $action, array $params, string $tokenName, array $fields): void
    {
        $request = $this->postRequest($fields, false, ['id' => (string)self::DOCID] + $params);

        $result = $this->send($action, $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $this->assertNothingWritten();
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $fields
     */
    #[DataProvider('decisions')]
    public function testDecisionWithAnotherFormTokenChangesNothing(string $action, array $params, string $tokenName, array $fields): void
    {
        // The form was displayed: its token is in the session
        $session = new Zend_Session_Namespace('Zend_Form_Element_Hash_unique_' . $tokenName);
        $session->hash = 'token-of-the-displayed-form';
        $request = $this->postRequest([$tokenName => 'token-of-another-form'] + $fields, false, ['id' => (string)self::DOCID] + $params);

        $result = $this->send($action, $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        $this->assertNothingWritten();
        unset($session->hash);
    }

    public function testRevisionRequestOfAnUnknownTypeIsRefusedBeforeReadingThePaper(): void
    {
        $request = $this->getRequest([], ['id' => (string)self::DOCID, 'type' => 'other']);

        $result = $this->send('revision', $request);

        self::assertSame(self::VIEW_URL, $result->redirectUrl());
        self::assertSame(["Les modifications n'ont pas abouti : type incorrect !"], self::takeFlashMessages(Ccsd_View_Helper_Message::MSG_ERROR));
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('`PAPERS`', $sql);
        }
        $this->assertNothingWritten();
    }
}
