<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Episciences_Editor;
use Episciences_Section;
use Episciences_Volume;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;

/**
 * Regression tests: volume and section editor lookups must be scoped to the
 * journal of the volume/section itself, not to the global RVID constant, which
 * is not defined in CLI contexts such as solr:index.
 *
 * The bootstrap defines RVID = 1, so the objects below use another journal id
 * to tell the two sources apart.
 *
 * @covers Episciences_Volume::loadEditors
 * @covers Episciences_Volume::getAssignableEditors
 * @covers Episciences_Volume::getCopyEditors
 * @covers Episciences_Section::loadEditors
 */
final class Episciences_VolumeSectionEditorsRvidTest extends TestCase
{
    private const OWN_RVID = 42;

    private mixed $previousAdapter;
    private EditorsRvidTestAdapter $adapter;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $this->adapter = new EditorsRvidTestAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter($this->adapter);
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    public function testVolumeEditorsAreScopedToTheVolumeJournal(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);
        $volume->setRvid(self::OWN_RVID);

        $volume->loadEditors();

        self::assertCount(1, $this->adapter->fetchAssocCalls);
        self::assertStringContainsString('ur.RVID = ' . self::OWN_RVID, $this->adapter->fetchAssocCalls[0]);
        self::assertStringNotContainsString('ur.RVID = ' . RVID, $this->adapter->fetchAssocCalls[0]);
        self::assertSame([], $volume->getEditors());
    }

    public function testVolumeEditorsFallBackToTheCurrentJournalWhenRvidIsUnset(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);

        $volume->loadEditors();

        self::assertCount(1, $this->adapter->fetchAssocCalls);
        self::assertStringContainsString('ur.RVID = ' . RVID, $this->adapter->fetchAssocCalls[0]);
    }

    public function testOnlyTheValidAccountsOfTheVolumeEditorsAreAssignable(): void
    {
        $valid = new Episciences_Editor();
        $invalid = new Episciences_Editor();
        $invalid->setIs_valid(0);
        $volume = new Episciences_Volume();
        $volume->setEditors([12 => $valid, 13 => $invalid]);
        $volume->markEditorsLoaded();

        self::assertSame([12 => $valid], $volume->getAssignableEditors());
        self::assertSame([12 => $valid, 13 => $invalid], $volume->getEditors(), 'still an editor of the volume');
    }

    public function testVolumeCopyEditorsAreLoadedOnFirstRead(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);
        $volume->setRvid(self::OWN_RVID);

        self::assertSame([], $volume->getCopyEditors());

        self::assertCount(1, $this->adapter->fetchAssocCalls);
        self::assertStringContainsString("ROLEID = 'copyeditor'", $this->adapter->fetchAssocCalls[0]);
        self::assertStringContainsString('ITEMID = 7', $this->adapter->fetchAssocCalls[0]);
        self::assertStringContainsString('ur.RVID = ' . self::OWN_RVID, $this->adapter->fetchAssocCalls[0]);
    }

    public function testOnlyTheValidAccountsOfTheVolumeCopyEditorsAreLoaded(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);

        $volume->getCopyEditors();

        self::assertStringContainsString('IS_VALID = 1', $this->adapter->fetchAssocCalls[0]);
    }

    public function testVolumeCopyEditorWhoseAccountCannotBeReadIsSkipped(): void
    {
        $uid = 987654;
        $this->adapter->assignments = [$uid => ['UID' => $uid, 'STATUS' => 'active', 'WHEN' => '2026-01-01 00:00:00']];
        $volume = new Episciences_Volume();
        $volume->setVid(7);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $copyEditors = $volume->getCopyEditors();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $copyEditors);
        self::assertSame([EditorsRvidTestAdapter::STATEMENT_ERROR], $warnings);
    }

    public function testVolumeCopyEditorsAreLoadedOncePerActiveState(): void
    {
        $volume = new Episciences_Volume();
        $volume->setVid(7);

        $volume->getCopyEditors();
        $volume->getCopyEditors();
        self::assertCount(1, $this->adapter->fetchAssocCalls);

        $volume->getCopyEditors(false);
        self::assertCount(2, $this->adapter->fetchAssocCalls);
    }

    public function testSectionEditorsAreScopedToTheSectionJournal(): void
    {
        $section = new Episciences_Section();
        $section->setSid(9);
        $section->setRvid(self::OWN_RVID);

        $section->loadEditors();

        self::assertCount(1, $this->adapter->fetchAssocCalls);
        self::assertStringContainsString('ur.RVID = ' . self::OWN_RVID, $this->adapter->fetchAssocCalls[0]);
        self::assertStringNotContainsString('ur.RVID = ' . RVID, $this->adapter->fetchAssocCalls[0]);
        self::assertSame([], $section->getEditors());
    }

    public function testSectionEditorsFallBackToTheCurrentJournalWhenRvidIsUnset(): void
    {
        $section = new Episciences_Section();
        $section->setSid(9);

        $section->loadEditors();

        self::assertCount(1, $this->adapter->fetchAssocCalls);
        self::assertStringContainsString('ur.RVID = ' . RVID, $this->adapter->fetchAssocCalls[0]);
    }
}

/**
 * Minimal Zend_Db adapter stub recording the assembled SQL of every
 * fetchAssoc() call and returning $assignments (none by default, so no editor
 * is looked up in CAS); any other query fails.
 */
final class EditorsRvidTestAdapter extends Zend_Db_Adapter_Abstract
{
    public const STATEMENT_ERROR = 'Statement refused by the test adapter';

    /** @var string[] */
    public array $fetchAssocCalls = [];

    /** @var array<int, array<string, mixed>> */
    public array $assignments = [];

    public function __construct()
    {
        parent::__construct(['dbname' => 'test', 'password' => '', 'username' => 'test']);
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function fetchAssoc($sql, $bind = [])
    {
        $this->fetchAssocCalls[] = $sql instanceof Zend_Db_Select ? $sql->assemble() : (string)$sql;
        return $this->assignments;
    }

    /**
     * @return array<int, string>
     */
    public function listTables(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function describeTable($tableName, $schemaName = null): array
    {
        return [];
    }

    protected function _connect(): void {}

    public function isConnected(): bool
    {
        return true;
    }

    public function closeConnection(): void {}

    public function prepare($sql): never
    {
        throw new \Zend_Db_Statement_Exception(self::STATEMENT_ERROR);
    }

    public function lastInsertId($tableName = null, $primaryKey = null): string
    {
        return '0';
    }

    protected function _beginTransaction(): void {}

    protected function _commit(): void {}

    protected function _rollBack(): void {}

    public function setFetchMode($mode): void
    {
        $this->_fetchMode = $mode;
    }

    public function limit($sql, $count, $offset = 0): string
    {
        return $sql;
    }

    public function supportsParameters($type): bool
    {
        return false;
    }

    public function getServerVersion(): string
    {
        return 'test';
    }
}
