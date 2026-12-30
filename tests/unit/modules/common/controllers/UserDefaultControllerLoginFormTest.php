<?php

declare(strict_types=1);

namespace unit\modules\common\controllers;

use Ccsd\Auth\Adapter\Mysql;
use Ccsd_User_Form_Login;
use Episciences_Acl;
use Episciences_User;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use UserDefaultController;
use Zend_Auth_Result;
use Zend_Controller_Front;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Controller_Router_Interface;
use Zend_Controller_Router_Rewrite;
use Zend_Controller_Router_Route_Regex;

/**
 * Login form of the local accounts, displayed in place of the page asked for by a visitor who is not logged in, and
 * return to this page.
 *
 * The page is a file link: its route has no reverse, so no URL can be built from it.
 */
final class UserDefaultControllerLoginFormTest extends ControllerTestCase
{
    private const string FILE_LINK = 'http://journal.example.org/tmp_files/42/article.pdf';

    private ?Zend_Controller_Router_Interface $previousRouter = null;

    protected function setUp(): void
    {
        self::loadController('common', 'UserDefaultController');

        $front = Zend_Controller_Front::getInstance();
        $this->previousRouter = $front->getRouter();

        $router = new Zend_Controller_Router_Rewrite();
        $router->addDefaultRoutes();
        $router->addRoute('tmp_files', new Zend_Controller_Router_Route_Regex(
            'tmp_files/(\d+)/([^/]+)\.([\w]+)$',
            ['controller' => 'file', 'action' => 'tmp'],
            [1 => 'docId', 2 => 'filename', 3 => 'extension']
        ));
        $front->setRouter($router);
    }

    protected function tearDown(): void
    {
        if ($this->previousRouter !== null) {
            Zend_Controller_Front::getInstance()->setRouter($this->previousRouter);
        }
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function postedCredentialsProvider(): array
    {
        return [
            'first display' => [[]],
            'refused credentials' => [['username' => 'jdoe', 'password' => 'wrong password']],
        ];
    }

    /**
     * @param array<string, string> $credentials
     */
    #[DataProvider('postedCredentialsProvider')]
    public function testLoginFormOfAFileLinkIsPostedToTheSamePage(array $credentials): void
    {
        $form = $this->openFileLink($credentials, new Zend_Auth_Result(Zend_Auth_Result::FAILURE_CREDENTIAL_INVALID, null))->view?->form;

        self::assertInstanceOf(Ccsd_User_Form_Login::class, $form);
        self::assertSame('', $form->getAction());
    }

    public function testLoggedInUserComesBackToTheFileLink(): void
    {
        // an account that has no data in the journal yet
        $user = new Episciences_User(['UID' => 1815, 'FIRSTNAME' => 'Ada', 'LASTNAME' => 'Lovelace']);
        $user->setRoles([RVID => [Episciences_Acl::ROLE_MEMBER]]);

        $result = $this->openFileLink(
            ['username' => 'ada', 'password' => 'correct password'],
            new Zend_Auth_Result(Zend_Auth_Result::SUCCESS, $user)
        );

        self::assertSame('/file/tmp/docId/42/filename/article/extension/pdf', $result->redirectUrl());
    }

    /**
     * Opens the file link while logged out, as the access plugin does: the login page takes the place of the file
     *
     * @param array<string, string> $credentials posted login form, none for the first display
     */
    private function openFileLink(array $credentials, Zend_Auth_Result $authentication): DispatchResult
    {
        $request = new Zend_Controller_Request_HttpTestCase(self::FILE_LINK);
        // the query string and the posted values are read from the superglobals, filled by the previous tests
        $request->clearQuery()->clearPost();
        if ($credentials !== []) {
            $request->setMethod('POST')->setPost($credentials);
        }

        $router = Zend_Controller_Front::getInstance()->getRouter();
        self::assertInstanceOf(Zend_Controller_Router_Rewrite::class, $router);
        $router->route($request);
        self::assertSame('tmp_files', $router->getCurrentRouteName());
        $request->setParam('forward-controller', 'file')->setParam('forward-action', 'tmp');

        $controller = new class ($request, new Zend_Controller_Response_HttpTestCase()) extends UserDefaultController {
            public static ?Zend_Auth_Result $authentication = null;

            #[\Override]
            protected function loginAdapter(): Mysql
            {
                return new class (self::$authentication ?? throw new LogicException('no result')) extends Mysql {
                    public function __construct(private readonly Zend_Auth_Result $result)
                    {
                    }

                    #[\Override]
                    public function authenticate(): Zend_Auth_Result
                    {
                        return $this->result;
                    }
                };
            }

            /**
             * @param string $script
             * @param string|null $name
             */
            #[\Override]
            public function renderScript($script, $name = null): void
            {
            }
        };
        $controller::$authentication = $authentication;

        return $this->dispatch($controller::class, 'login', $request);
    }
}
