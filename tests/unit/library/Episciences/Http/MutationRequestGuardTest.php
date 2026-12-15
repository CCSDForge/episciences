<?php

declare(strict_types=1);

namespace unit\library\Episciences\Http;

use Episciences\Http\MutationRequestGuard;
use Episciences\Http\MutationRequestRefusal;
use Episciences_Csrf_Helper;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Request_HttpTestCase;
use Zend_Session;

final class MutationRequestGuardTest extends TestCase
{
    private bool $previousSessionTestMode;

    /** @var array<mixed>|null */
    private ?array $previousSession;

    protected function setUp(): void
    {
        $this->previousSessionTestMode = Zend_Session::$_unitTestEnabled;
        $this->previousSession = $_SESSION ?? null;
        Zend_Session::$_unitTestEnabled = true;
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        Zend_Session::$_unitTestEnabled = $this->previousSessionTestMode;
        if ($this->previousSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->previousSession;
        }
    }

    public function testGetRequestIsRejectedWithMethodNotAllowed(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('GET');

        $refusal = MutationRequestGuard::checkPostWithToken($request);

        self::assertSame(MutationRequestRefusal::METHOD_NOT_ALLOWED, $refusal);
        self::assertSame(405, $refusal->httpStatusCode());
    }

    public function testPostWithoutTokenIsRejectedWithForbidden(): void
    {
        Episciences_Csrf_Helper::getSessionToken();

        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST');

        $refusal = MutationRequestGuard::checkPostWithToken($request);

        self::assertSame(MutationRequestRefusal::INVALID_TOKEN, $refusal);
        self::assertSame(403, $refusal->httpStatusCode());
    }

    public function testPostWithInvalidTokenIsRejectedWithForbidden(): void
    {
        Episciences_Csrf_Helper::getSessionToken();

        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST');
        $request->setPost(['csrf_token' => 'wrong-token']);

        $refusal = MutationRequestGuard::checkPostWithToken($request);

        self::assertSame(MutationRequestRefusal::INVALID_TOKEN, $refusal);
        self::assertSame(403, $refusal->httpStatusCode());
    }

    public function testPostWithValidFormTokenIsAccepted(): void
    {
        $token = Episciences_Csrf_Helper::getSessionToken();

        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST');
        $request->setPost(['csrf_token' => $token]);

        self::assertNull(MutationRequestGuard::checkPostWithToken($request));
    }

    public function testPostWithValidHeaderTokenIsAccepted(): void
    {
        $token = Episciences_Csrf_Helper::getSessionToken();

        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST');
        $request->setHeader('X-CSRF-Token', $token);

        self::assertNull(MutationRequestGuard::checkPostWithToken($request));
    }
}
