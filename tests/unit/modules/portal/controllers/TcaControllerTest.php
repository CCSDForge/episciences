<?php

declare(strict_types=1);

namespace unit\modules\portal\controllers;

use Episciences\Security\AccessLog;
use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Repository\WebhookEventRepository;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Webhook\WebhookReceiver;
use Episciences\Tca\Webhook\WebhookSignature;
use Episciences_Acl;
use Psr\Log\NullLogger;
use TcaController;
use unit\library\Episciences\Tca\TcaTestTrait;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\library\Episciences\Tca\Repository\TcaTestDatabase;
use unit\modules\ControllerTestCase;
use unit\modules\support\ReceiverStubTcaController;
use Zend_Controller_Action_Helper_ViewRenderer;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Layout;
use Zend_Layout_Controller_Action_Helper_Layout;
use Zend_View;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * The HTTP side of the Turnitin webhook: access, method, size limit, headers and raw body handed to the receiver,
 * answer. What the receiver does with an event is covered by WebhookReceiverTest.
 */
final class TcaControllerTest extends ControllerTestCase
{
    use TcaTestTrait;
    use SecurityLogCaptureTrait;

    /** Reference data of the spec (§4.6): raw secret "Turnitin2018", registered base64-encoded. */
    private const string KEY = 'Turnitin2018';
    private const string ENCODED_KEY = 'VHVybml0' . 'aW4yMDE4';
    private const string BODY = '{"submission_id":"e884f478-9757-41c7-80da-37b94ebb2838","status":"COMPLETE"}';
    /** printf '%s' BODY | openssl dgst -sha256 -hmac Turnitin2018 */
    private const string SIGNATURE = '7f42cbce36ec733957aafb061be7e55e1906b6dd5c12c4297f5f0e6e1ac048f2';

    private ?SpyMessageBus $bus = null;
    private mixed $previousNoViewRenderer = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::loadController('portal', 'TcaController');

        // The action only disables the layout and the view: fresh helpers, whatever earlier tests left in the broker,
        // and no view initialization (it needs the controller directories of the front controller, reset elsewhere)
        $viewRenderer = new Zend_Controller_Action_Helper_ViewRenderer(new Zend_View());
        $viewRenderer->setNeverRender(true);
        $this->replaceHelper('viewRenderer', $viewRenderer);
        $this->replaceHelper('layout', new Zend_Layout_Controller_Action_Helper_Layout(new Zend_Layout()));
        $this->previousNoViewRenderer = Zend_Controller_Front::getInstance()->getParam('noViewRenderer');
        Zend_Controller_Front::getInstance()->setParam('noViewRenderer', true);

        $this->bus = new SpyMessageBus();
        ReceiverStubTcaController::$receiver = new WebhookReceiver(
            new WebhookSignature(self::KEY),
            new WebhookEventRepository(TcaTestDatabase::create()),
            $this->queue(),
            new NullLogger()
        );
    }

    protected function tearDown(): void
    {
        ReceiverStubTcaController::$receiver = null;
        Zend_Controller_Front::getInstance()->setParam('noViewRenderer', $this->previousNoViewRenderer);
        parent::tearDown();
    }

    public function testTheEndpointIsOpenToTurnitinWithoutLogin(): void
    {
        $acl = new Episciences_Acl();
        $acl->loadRoles();
        $acl->loadDefaultAcl();

        self::assertTrue($acl->has('tca-webhook'), 'declared in acl.ini: an undeclared action is answered "not found"');
        self::assertTrue($acl->isAllowed(Episciences_Acl::ROLE_GUEST, 'tca-webhook'));
    }

    public function testTheReceiverOfThePlatformChecksTheSignatureWithTheDecodedSecret(): void
    {
        $services = new TcaServices(
            new TcaConfig('https://example.turnitin.com', 'api-key', self::ENCODED_KEY, 'test'),
            new NullLogger(),
            db: TcaTestDatabase::create(),
            queue: $this->queue()
        );

        self::assertSame(403, $services->webhookReceiver()->receive('SIMILARITY_COMPLETE', hash_hmac('sha256', self::BODY, self::ENCODED_KEY), self::BODY)->status, 'keyed with the encoded secret');
        self::assertSame(201, $services->webhookReceiver()->receive('SIMILARITY_COMPLETE', self::SIGNATURE, self::BODY)->status);
    }

    public function testASignedEventIsAcknowledgedWith201(): void
    {
        $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->webhook(self::BODY, self::SIGNATURE));

        self::assertSame(201, $result->statusCode());
        self::assertSame('OK', $result->body());
        self::assertEquals([new SimilarityCompletedMessage('e884f478-9757-41c7-80da-37b94ebb2838', 1)], $this->bus?->dispatched);
        self::assertContains(['name' => 'Content-Type', 'value' => 'text/plain; charset=utf-8', 'replace' => true], $result->response->getHeaders());
        self::assertSame([], $this->securityLogRecords());
    }

    public function testAnUnsignedCallIsRefusedWith403AndLoggedAsADenial(): void
    {
        $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->webhook(self::BODY, null));

        self::assertSame(403, $result->statusCode());
        self::assertSame([], $this->bus?->dispatched);
        $records = $this->securityLogRecords();
        self::assertCount(1, $records);
        self::assertSame(AccessLog::TOKEN_INVALID, $records[0]->message);
        self::assertSame(TcaController::DENIAL_REASON, $records[0]->context['reason']);
    }

    public function testOnlyPostIsAccepted(): void
    {
        $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->getRequest());

        self::assertSame(405, $result->statusCode());
        self::assertContains(['name' => 'Allow', 'value' => 'POST', 'replace' => true], $result->response->getHeaders());
    }

    public function testABodyLargerThanAnyEventIsRefusedBeforeBeingRead(): void
    {
        $_SERVER['CONTENT_LENGTH'] = (string)(WebhookReceiver::MAX_BODY_BYTES + 1);

        try {
            $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->webhook('{}', 'x'));
        } finally {
            unset($_SERVER['CONTENT_LENGTH']);
        }

        self::assertSame(413, $result->statusCode());
    }

    public function testABodyLargerThanAnnouncedIsRefusedToo(): void
    {
        $body = '{"a":"' . str_repeat('x', WebhookReceiver::MAX_BODY_BYTES) . '"}';

        $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->webhook($body, WebhookSignature::sign(self::KEY, $body)));

        self::assertSame(413, $result->statusCode());
        self::assertSame([], $this->bus?->dispatched);
    }

    public function testAnInvalidConfigurationAnswers500SoThatTurnitinSendsTheEventAgain(): void
    {
        ReceiverStubTcaController::$receiver = null;

        $result = $this->dispatch(ReceiverStubTcaController::class, 'webhook', $this->webhook(self::BODY, self::SIGNATURE));

        self::assertSame(500, $result->statusCode());
    }

    private function queue(): TcaQueue
    {
        self::assertNotNull($this->bus);

        return self::queueOver($this->bus);
    }

    private function webhook(string $body, ?string $signature): Zend_Controller_Request_HttpTestCase
    {
        $request = $this->postRequest();
        $request->setRawBody($body);
        $request->setHeader('X-Turnitin-EventType', 'SIMILARITY_COMPLETE');

        if ($signature !== null) {
            $request->setHeader('X-Turnitin-Signature', $signature);
        }

        return $request;
    }
}
