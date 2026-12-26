<?php

namespace unit\library\Ccsd\User;

use Ccsd_User_Models_User;
use Ccsd_User_Models_UserMapper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Zend_Db_Table_Abstract;

/**
 * Unit tests for Ccsd_User_Models_UserMapper
 *
 * Focuses on the static find() cache path (no DB required).
 *
 * @covers Ccsd_User_Models_UserMapper
 */
class Ccsd_User_Models_UserMapperTest extends TestCase
{
    private static array $sampleRow = [
        'UID'              => 123,
        'USERNAME'         => 'jdoe',
        'EMAIL'            => 'jdoe@example.com',
        'CIV'              => 'M.',
        'FIRSTNAME'        => 'John',
        'MIDDLENAME'       => 'A.',
        'LASTNAME'         => 'Doe',
        'TIME_REGISTERED'  => '2020-01-01 00:00:00',
        'TIME_MODIFIED'    => '2024-06-01 00:00:00',
        'VALID'            => 1,
    ];

    private function setCacheEntry(int $uid, array $row): void
    {
        $ref = new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache');
        $ref->setAccessible(true);
        $cache = $ref->getValue(null);
        $cache[$uid] = $row;
        $ref->setValue(null, $cache);
    }

    protected function tearDown(): void
    {
        $ref = new ReflectionProperty(Ccsd_User_Models_UserMapper::class, '_cache');
        $ref->setAccessible(true);
        $ref->setValue(null, []);
    }

    // -------------------------------------------------------------------------
    // find() served from cache — no DB connection required
    // -------------------------------------------------------------------------

    public function testFindFromCachePopulatesUserObject(): void
    {
        $this->setCacheEntry(123, self::$sampleRow);

        $mapper = new Ccsd_User_Models_UserMapper();
        $user   = new Ccsd_User_Models_User();
        $result = $mapper->find(123, $user);

        $this->assertNotNull($result);
        $this->assertSame('jdoe', $user->getUsername());
        $this->assertSame('jdoe@example.com', $user->getEmail());
        $this->assertSame('John', $user->getFirstname());
        $this->assertSame('Doe', $user->getLastname());
    }

    public function testFindFromCacheReturnsTruthyValue(): void
    {
        $this->setCacheEntry(123, self::$sampleRow);

        $mapper = new Ccsd_User_Models_UserMapper();
        $result = $mapper->find(123);

        $this->assertNotNull($result);
        $this->assertTrue((bool) $result);
    }

    public function testFindFromCacheReturnedObjectHasUsernameProperty(): void
    {
        $this->setCacheEntry(123, self::$sampleRow);

        $mapper = new Ccsd_User_Models_UserMapper();
        $result = $mapper->find(123);

        $this->assertSame('jdoe', $result->USERNAME);
    }

    public function testFindFromCacheWorksWithoutUserParam(): void
    {
        $this->setCacheEntry(123, self::$sampleRow);

        $mapper = new Ccsd_User_Models_UserMapper();
        $result = $mapper->find(123);

        $this->assertNotNull($result);
    }

    public function testFindFromCacheHandlesStringUid(): void
    {
        $row = array_merge(self::$sampleRow, ['UID' => 456, 'USERNAME' => 'asmith']);
        $this->setCacheEntry(456, $row);

        $mapper = new Ccsd_User_Models_UserMapper();
        $result = $mapper->find('456');

        $this->assertNotNull($result);
        $this->assertSame('asmith', $result->USERNAME);
    }

    public function testActivateAccountByUidRestrictsUpdateToPendingStatus(): void
    {
        $table = $this->createMock(\Ccsd_User_Models_DbTable_User::class);
        $table->expects($this->once())
            ->method('update')
            ->with(
                ['VALID' => 1],
                ['UID = ?' => 123, 'VALID = ?' => 0]
            )
            ->willReturn(0);

        $mapper = new Ccsd_User_Models_UserMapper();
        $mapper->setDbTable($table);

        $this->expectException(\Zend_Db_Adapter_Exception::class);
        $mapper->activateAccountByUid(123);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsThatCannotBeStored(): iterable
    {
        yield 'emoji' => ["ada\u{1F52C}"];
        yield 'rare CJK character in the domain' => ["ada@\u{20BB7}.example"];
        yield 'malformed UTF-8' => ["ada\u{1F52C}\xFF"];
    }

    /**
     * @dataProvider textsThatCannotBeStored
     */
    public function testATextThatCannotBeStoredMatchesNoAccountWithoutQuery(string $text): void
    {
        $table = $this->createMock(Zend_Db_Table_Abstract::class);
        $table->expects($this->never())->method('select');
        $table->expects($this->never())->method('fetchRow');
        $table->expects($this->never())->method('fetchAll');
        $mapper = new Ccsd_User_Models_UserMapper();
        $mapper->setDbTable($table);

        $this->assertNull($mapper->findByUsernameIncludingInactive($text));
        $this->assertNull($mapper->findLoginByEmail($text));
        $this->assertFalse($mapper->usernameExists($text));
    }
}
