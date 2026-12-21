<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd_Auth_Adapter_CasAbstract;
use Episciences_Acl;
use Episciences_User;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use UserDefaultController;
use Zend_Auth_Result;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Controller_Router_Rewrite;

/**
 * Page a user returns to after logging in: a page of the journal, named by its controller and action.
 */
final class UserDefaultControllerLoginReturnPageTest extends ControllerTestCase
{
    /** @var array<string, mixed> */
    private array $previousServer = [];

    protected function setUp(): void
    {
        self::loadController('common', 'UserDefaultController');
        // the hostname of the CAS service URL is read from $_SERVER
        $this->previousServer = $_SERVER;
        $_SERVER['SERVER_NAME'] = 'journal.example.org';
        $_SERVER['SERVER_PORT'] = '443';
        $router = Zend_Controller_Front::getInstance()->getRouter();
        if ($router instanceof Zend_Controller_Router_Rewrite) {
            $router->addDefaultRoutes();
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->previousServer;
    }

    /**
     * Log in, with an account that has no data in the journal yet, through an adapter that accepts it
     */
    private function logIn(Zend_Controller_Request_HttpTestCase $request): DispatchResult
    {
        $adapter = new class extends Ccsd_Auth_Adapter_CasAbstract {
            protected function setLogger(): void
            {
            }

            protected function setCasOptions(): self
            {
                return $this;
            }

            /**
             * @param mixed $controller
             */
            public function pre_auth($controller): bool
            {
                return true;
            }

            #[\Override]
            public function authenticate(): Zend_Auth_Result
            {
                $user = new Episciences_User(['UID' => 1815, 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace']);
                $user->setRoles([RVID => [Episciences_Acl::ROLE_MEMBER]]);

                return new Zend_Auth_Result(Zend_Auth_Result::SUCCESS, $user);
            }
        };

        $controller = new class ($request, new Zend_Controller_Response_HttpTestCase()) extends UserDefaultController {
            public static ?Ccsd_Auth_Adapter_CasAbstract $adapter = null;

            #[\Override]
            protected function loginAdapter(): Ccsd_Auth_Adapter_CasAbstract
            {
                return self::$adapter ?? throw new \LogicException('no adapter');
            }
        };
        $controller::$adapter = $adapter;

        return $this->dispatch($controller::class, 'login', $request);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonRouteSegmentProvider(): array
    {
        return [
            'absolute URL' => ['//example.org/page'],
            'path' => ['paper/view'],
            'empty' => [''],
        ];
    }

    #[DataProvider('nonRouteSegmentProvider')]
    public function testReturnActionIsARouteSegment(string $action): void
    {
        $result = $this->logIn($this->getRequest([], ['forward-action' => $action]));

        self::assertSame('/user/edit', $result->redirectUrl());
    }

    public function testReturnActionOfTheProfileIsKept(): void
    {
        $result = $this->logIn($this->getRequest([], ['forward-action' => 'view']));

        self::assertSame('/user/view', $result->redirectUrl());
    }

    public function testReturnActionIsReadAsText(): void
    {
        $result = $this->logIn($this->getRequest([], ['forward-action' => ['view']]));

        self::assertSame('/user/edit', $result->redirectUrl());
    }

    #[DataProvider('nonRouteSegmentProvider')]
    public function testReturnControllerIsARouteSegment(string $controller): void
    {
        $result = $this->logIn($this->getRequest([], ['forward-controller' => $controller, 'forward-action' => 'view']));

        self::assertSame('/user/view', $result->redirectUrl());
    }
}
