<?php

declare(strict_types=1);

use Episciences\AppRegistry;
use Episciences\Security\AccessLog;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Webhook\WebhookReceiver;
use Episciences\Tca\Webhook\WebhookResponse;

/**
 * Turnitin (TCA) callbacks: one endpoint for the whole platform, https://<portal host>/tca/webhook (spec §4.6).
 *
 * Open to guests in acl.ini: Turnitin is authenticated by the HMAC signature of the body, checked by WebhookReceiver.
 * No CSRF token (server-to-server call). In read-only mode the ReadOnlyGate answers 503 to this POST, and Turnitin
 * sends the event again later.
 */
class TcaController extends Zend_Controller_Action
{
    public const string DENIAL_REASON = 'tca_webhook_signature';

    public function webhookAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $response = $this->getResponse()->setHeader('Content-Type', 'text/plain; charset=utf-8', true);

        if (!$request->isPost()) {
            $response->setHeader('Allow', 'POST', true)->setHttpResponseCode(405)->setBody('Method not allowed');
            return;
        }

        $answer = $this->answer($request);

        if ($answer->status === WebhookResponse::FORBIDDEN) {
            // Security log, with its reason, as the other token checks of the platform
            AccessLog::denied(AccessLog::TOKEN_INVALID, self::DENIAL_REASON);
        }

        $response->setHttpResponseCode($answer->status)->setBody($answer->body);
    }

    /**
     * The receiver of the platform; replaced in tests.
     *
     * @throws InvalidArgumentException the TCA section of pwd.json is missing or invalid
     */
    protected function receiver(): WebhookReceiver
    {
        return TcaServices::fromConstants()->webhookReceiver();
    }

    private function answer(Zend_Controller_Request_Http $request): WebhookResponse
    {
        // Refused before reading the body: the endpoint is reachable without authentication
        if ((int)$request->getServer('CONTENT_LENGTH', 0) > WebhookReceiver::MAX_BODY_BYTES) {
            return WebhookResponse::tooLarge();
        }

        $rawBody = $request->getRawBody();

        if (is_string($rawBody) && strlen($rawBody) > WebhookReceiver::MAX_BODY_BYTES) {
            return WebhookResponse::tooLarge();
        }

        try {
            $receiver = $this->receiver();
        } catch (InvalidArgumentException $e) {
            AppRegistry::getMonoLogger()?->critical('Turnitin webhook received but the TCA configuration is invalid: ' . $e->getMessage());

            return WebhookResponse::retry();
        }

        return $receiver->receive(
            $this->header($request, 'X-Turnitin-EventType'),
            $this->header($request, 'X-Turnitin-Signature'),
            is_string($rawBody) ? $rawBody : ''
        );
    }

    private function header(Zend_Controller_Request_Http $request, string $name): ?string
    {
        $value = $request->getHeader($name);

        return is_string($value) ? $value : null;
    }
}
