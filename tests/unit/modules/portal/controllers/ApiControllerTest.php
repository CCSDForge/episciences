<?php

declare(strict_types=1);

namespace unit\modules\portal\controllers;

use Episciences\Security\AccessLog;
use PHPUnit\Framework\TestCase;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * Behavioural tests for the account merging token check of the portal API.
 */
final class ApiControllerTest extends TestCase
{
    use SecurityLogCaptureTrait;

    protected function setUp(): void
    {
        require_once APPLICATION_PATH . '/modules/portal/controllers/ApiController.php';
    }

    public function testMatchingTokenIsAccepted(): void
    {
        self::assertTrue(\ApiController::isValidMergeAuthToken('expected-token', 'expected-token'));
    }

    public function testWrongTokenIsRejected(): void
    {
        self::assertFalse(\ApiController::isValidMergeAuthToken('expected-token', 'other-token'));
        self::assertFalse(\ApiController::isValidMergeAuthToken('expected-token', ''));
    }

    public function testEmptyConfiguredTokenRejectsEveryRequest(): void
    {
        self::assertFalse(\ApiController::isValidMergeAuthToken('', ''));
        self::assertFalse(\ApiController::isValidMergeAuthToken('', 'anything'));
    }

    /**
     * A merge request with a wrong authentication token is refused before any account is read, and logged
     */
    public function testMergeRequestWithAWrongTokenIsRefusedAndLogged(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setParams(['merger' => '100', 'keeper' => '200', 'authToken' => 'forged-token']);
        $response = new Zend_Controller_Response_HttpTestCase();
        // The security log reads the request of the front controller
        $front = \Zend_Controller_Front::getInstance();
        $previousRequest = $front->getRequest();
        $front->setRequest($request);

        try {
            (new \ApiController($request, $response))->mergeAction();
        } finally {
            // setRequest() does not accept null
            (new \ReflectionProperty(\Zend_Controller_Front::class, '_request'))->setValue($front, $previousRequest);
        }

        self::assertSame(\Episciences_Merge_MergingManager::HTTP_UNAUTHORIZED, $response->getHttpResponseCode());
        $records = $this->securityLogRecords();
        self::assertCount(1, $records);
        self::assertSame(AccessLog::TOKEN_INVALID, $records[0]->message);
        self::assertSame('merge_auth_token', $records[0]->context['reason']);
        self::assertSame('***', $records[0]->context['params']['authToken'], 'the token is never logged');
        self::assertStringNotContainsString('forged-token', (string)json_encode($records[0]->context));
    }

    public function testArrayAuthTokenIsRejectedWithoutWarningOnGetAndPost(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $request = new Zend_Controller_Request_HttpTestCase();
            $request->setMethod($method);
            if ($method === 'POST') {
                $request->setPost(['authToken' => ['bad'], 'token' => 'abc']);
            } else {
                $request->setParams(['merger' => '100', 'keeper' => '200', 'authToken' => ['bad']]);
            }
            $response = new Zend_Controller_Response_HttpTestCase();
            $front = \Zend_Controller_Front::getInstance();
            $previousRequest = $front->getRequest();
            $front->setRequest($request);

            try {
                (new \ApiController($request, $response))->mergeAction();
            } finally {
                (new \ReflectionProperty(\Zend_Controller_Front::class, '_request'))->setValue($front, $previousRequest);
            }

            self::assertSame(\Episciences_Merge_MergingManager::HTTP_UNAUTHORIZED, $response->getHttpResponseCode());
        }
    }

    public function testPostWithArrayOrEmptyTokenReturnsBadRequestWithoutCallingMerge(): void
    {
        foreach ([['bad'], ''] as $badToken) {
            $request = new Zend_Controller_Request_HttpTestCase();
            $request->setMethod('POST')->setPost(['authToken' => 'valid-secret', 'token' => $badToken]);
            $response = new Zend_Controller_Response_HttpTestCase();
            $front = \Zend_Controller_Front::getInstance();
            $previousRequest = $front->getRequest();
            $front->setRequest($request);

            $controller = new class ($request, $response) extends \ApiController {
                protected static function configuredMergeAuthToken(): string
                {
                    return 'valid-secret';
                }
            };

            try {
                $controller->mergeAction();
            } finally {
                (new \ReflectionProperty(\Zend_Controller_Front::class, '_request'))->setValue($front, $previousRequest);
            }

            self::assertSame(400, $response->getHttpResponseCode());
            $body = $response->getBody();
            self::assertIsString($body);
            $decoded = json_decode($body, true);
            self::assertSame(400, $decoded['httpStatusCode'] ?? null);
            self::assertSame('Parameter missing or incorrect : token', $decoded['message'] ?? null);
        }
    }

    public function testGetWithArrayKeeperOrMergerDoesNotEmitWarning(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('GET')->setParams(['keeper' => ['200'], 'merger' => ['100'], 'authToken' => 'valid-secret']);
        $response = new Zend_Controller_Response_HttpTestCase();
        $front = \Zend_Controller_Front::getInstance();
        $previousRequest = $front->getRequest();
        $front->setRequest($request);

        $controller = new class ($request, $response) extends \ApiController {
            protected static function configuredMergeAuthToken(): string
            {
                return 'valid-secret';
            }
        };

        try {
            $controller->mergeAction();
        } finally {
            (new \ReflectionProperty(\Zend_Controller_Front::class, '_request'))->setValue($front, $previousRequest);
        }

        $body = $response->getBody();
        self::assertIsString($body);
        $decoded = json_decode($body, true);
        self::assertSame(\Episciences_Merge_MergingManager::HTTP_ERROR_SERVER, $decoded['httpStatusCode'] ?? null);
        self::assertSame('Parameter incorrect : merger [ 0 ]', $decoded['message'] ?? null);
    }
}
