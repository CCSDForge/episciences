<?php

namespace unit\library\Ccsd\Auth\Adapter;

use Ccsd\Auth\Adapter\Mysql;
use Ccsd_Db_Adapter_Cas;
use Ccsd_User_Models_User;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Zend_Auth_Exception;
use Zend_Auth_Result;
use Zend_Controller_Action;
use Zend_Controller_Request_HttpTestCase;
use Zend_Controller_Response_HttpTestCase;
use Zend_Db_Adapter_Pdo_Mysql;
use Zend_View;

/**
 * Unit tests for Ccsd\Auth\Adapter\Mysql
 *
 * The queries of authenticate() and logout() require DB/session: not tested here.
 * All pure-logic paths are covered.
 *
 * Bug fixes covered:
 * A2 - setUsername/setCredential: UTF-8 NBSP (\xC2\xA0) trimmed before empty check.
 */
class Ccsd_Auth_Adapter_MysqlTest extends TestCase
{
    private Mysql $adapter;

    protected function setUp(): void
    {
        $this->adapter = new Mysql();
        // the test requests write the query string and the posted form to $_GET and $_POST
        $_GET = $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = [];
    }

    // ------------------------------------------------------------------
    // toHtml
    // ------------------------------------------------------------------

    public function testToHtmlReturnsAdapterName(): void
    {
        $this->assertSame('MYSQL', $this->adapter->toHtml());
    }

    // ------------------------------------------------------------------
    // Identity / IdentityStructure
    // ------------------------------------------------------------------

    public function testGetIdentityNullByDefault(): void
    {
        $this->assertNull($this->adapter->getIdentity());
    }

    public function testSetIdentityAndGet(): void
    {
        $user = $this->createMock(Ccsd_User_Models_User::class);
        $this->adapter->setIdentity($user);
        $this->assertSame($user, $this->adapter->getIdentity());
    }

    public function testSetIdentityReturnsSelf(): void
    {
        $user = $this->createMock(Ccsd_User_Models_User::class);
        $result = $this->adapter->setIdentity($user);
        $this->assertSame($this->adapter, $result);
    }

    public function testGetIdentityStructureNullByDefault(): void
    {
        $this->assertNull($this->adapter->getIdentityStructure());
    }

    public function testSetIdentityStructureSetsBoth(): void
    {
        $user = $this->createMock(Ccsd_User_Models_User::class);
        $this->adapter->setIdentityStructure($user);
        $this->assertSame($user, $this->adapter->getIdentity());
        $this->assertSame($user, $this->adapter->getIdentityStructure());
    }

    public function testSetIdentityStructureReturnsSelf(): void
    {
        $user = $this->createMock(Ccsd_User_Models_User::class);
        $result = $this->adapter->setIdentityStructure($user);
        $this->assertSame($this->adapter, $result);
    }

    // ------------------------------------------------------------------
    // setServiceURL (no-op)
    // ------------------------------------------------------------------

    public function testSetServiceUrlReturnsSelf(): void
    {
        $result = $this->adapter->setServiceURL(['foo' => 'bar']);
        $this->assertSame($this->adapter, $result);
    }

    // ------------------------------------------------------------------
    // pre_auth: credentials from the posted login form only
    // ------------------------------------------------------------------

    /**
     * Controller whose login form rendering is only recorded.
     */
    private static function loginController(Zend_Controller_Request_HttpTestCase $request): Zend_Controller_Action
    {
        $controller = new class ($request, new Zend_Controller_Response_HttpTestCase()) extends Zend_Controller_Action {
            public ?string $renderedScript = null;

            public function renderScript($script, $name = null): void
            {
                $this->renderedScript = $script;
            }
        };
        $controller->view = new class extends Zend_View {
            public function url(): string
            {
                return '/user/login';
            }
        };

        return $controller;
    }

    private function username(): ?string
    {
        return (new ReflectionProperty(Mysql::class, '_username'))->getValue($this->adapter);
    }

    public function testPreAuthReadsThePostedLoginForm(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST')->setPost(['username' => 'jdoe', 'password' => 'S3cur3P@ssw0rd!']);

        $this->assertTrue($this->adapter->pre_auth(self::loginController($request)));
        $this->assertSame('jdoe', $this->username());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function credentialsOutsideThePostedForm(): iterable
    {
        yield 'route parameters' => ['GET', 'route'];
        yield 'query string' => ['GET', 'query'];
        yield 'query string of a post' => ['POST', 'query'];
    }

    /**
     * @dataProvider credentialsOutsideThePostedForm
     */
    public function testPreAuthDisplaysTheFormForCredentialsOutsideThePostedForm(string $method, string $source): void
    {
        $credentials = ['username' => 'jdoe', 'password' => 'S3cur3P@ssw0rd!'];
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod($method);
        $source === 'route' ? $request->setParams($credentials) : $request->setQuery($credentials);
        $controller = self::loginController($request);

        $this->assertFalse($this->adapter->pre_auth($controller));
        $this->assertSame('user/login.phtml', $controller->renderedScript);
        $this->assertNull($this->username());
    }

    public function testPreAuthDisplaysTheFormForNonStringCredentials(): void
    {
        $request = new Zend_Controller_Request_HttpTestCase();
        $request->setMethod('POST')->setPost(['username' => ['jdoe'], 'password' => 'S3cur3P@ssw0rd!']);
        $controller = self::loginController($request);

        $this->assertFalse($this->adapter->pre_auth($controller));
        $this->assertSame('user/login.phtml', $controller->renderedScript);
    }

    // ------------------------------------------------------------------
    // createUserFromAdapter
    // ------------------------------------------------------------------

    public function testCreateUserFromAdapterReturnsFalse(): void
    {
        $this->assertFalse($this->adapter->createUserFromAdapter([], true));
        $this->assertFalse($this->adapter->createUserFromAdapter([], false));
    }

    // ------------------------------------------------------------------
    // alt_login
    // ------------------------------------------------------------------

    public function testAltLoginReturnsTrue(): void
    {
        $user = $this->createMock(Ccsd_User_Models_User::class);
        $this->assertTrue($this->adapter->alt_login($user, []));
    }

    // ------------------------------------------------------------------
    // setUsername — A2 fix: NBSP trimming, AL1: validation
    // ------------------------------------------------------------------

    private function callSetUsername(string $value): void
    {
        $m = new ReflectionMethod(Mysql::class, 'setUsername');
        $m->setAccessible(true);
        $m->invoke($this->adapter, $value);
    }

    private function callSetCredential(string $value): void
    {
        $m = new ReflectionMethod(Mysql::class, 'setCredential');
        $m->setAccessible(true);
        $m->invoke($this->adapter, $value);
    }

    public function testSetUsernameEmptyStringThrows(): void
    {
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetUsername('');
    }

    public function testSetUsernameWhitespaceOnlyThrows(): void
    {
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetUsername('   ');
    }

    public function testSetUsernameNbspOnlyThrows(): void
    {
        // A2 fix: UTF-8 non-breaking space must be treated as whitespace
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetUsername("\xC2\xA0");
    }

    public function testSetUsernameNbspMixedWithSpacesThrows(): void
    {
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetUsername(" \xC2\xA0 ");
    }

    public function testSetUsernameValidDoesNotThrow(): void
    {
        $this->expectNotToPerformAssertions();
        $this->callSetUsername('john.doe@example.com');
    }

    public function testSetUsernameNbspMixedWithValidCharsDoesNotThrow(): void
    {
        // Leading NBSP trimmed, remaining content is valid
        $this->expectNotToPerformAssertions();
        $this->callSetUsername("\xC2\xA0john");
    }

    public function testSetCredentialEmptyStringThrows(): void
    {
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetCredential('');
    }

    public function testSetCredentialWhitespaceOnlyThrows(): void
    {
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetCredential('   ');
    }

    public function testSetCredentialNbspOnlyThrows(): void
    {
        // A2 fix
        $this->expectException(Zend_Auth_Exception::class);
        $this->callSetCredential("\xC2\xA0");
    }

    public function testSetCredentialValidDoesNotThrow(): void
    {
        $this->expectNotToPerformAssertions();
        $this->callSetCredential('S3cur3P@ssw0rd!');
    }

    // ------------------------------------------------------------------
    // authenticate: username that the accounts table cannot store
    // ------------------------------------------------------------------

    /**
     * @dataProvider usernamesThatCannotBeStored
     */
    public function testAUsernameThatCannotBeStoredIsRefusedWithoutQuery(string $username): void
    {
        $db = $this->createMock(Zend_Db_Adapter_Pdo_Mysql::class);
        $db->expects($this->never())->method('select');
        $db->expects($this->never())->method('fetchRow');
        $property = new ReflectionProperty(Ccsd_Db_Adapter_Cas::class, 'cas_adapter');
        $previous = $property->getValue();
        $property->setValue(null, $db);

        try {
            $this->callSetUsername($username);
            $this->callSetCredential('secret');
            $result = $this->adapter->authenticate();
        } finally {
            $property->setValue(null, $previous);
        }

        $this->assertFalse($result->isValid());
        $this->assertSame(Zend_Auth_Result::FAILURE_CREDENTIAL_INVALID, $result->getCode());
        $this->assertNull($result->getIdentity());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function usernamesThatCannotBeStored(): iterable
    {
        yield 'emoji' => ["ada\u{1F52C}"];
        yield 'malformed UTF-8' => ["ada\xFF"];
    }
}
