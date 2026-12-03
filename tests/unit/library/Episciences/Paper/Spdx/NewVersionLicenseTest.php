<?php

declare(strict_types=1);

namespace unit\library\Episciences\Paper\Spdx;

use Episciences\Paper\Spdx\NewVersionLicense;
use Episciences_Paper;
use Episciences_Repositories;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Statement_Interface;
use Zend_Db_Table_Abstract;

/**
 * A new version gets its license from the repository only; a tmp version keeps the license of the
 * version it comes from
 *
 * @coversDefaultClass \Episciences\Paper\Spdx\NewVersionLicense
 */
final class NewVersionLicenseTest extends TestCase
{
    private const string CC_BY = 'https://creativecommons.org/licenses/by/4.0';
    private const int PAPER_ID = 5;
    private const int PREVIOUS_DOCID = 10;
    private const int TMP_DOCID = 12;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    /** @var list<string> database calls, in order */
    private array $calls = [];

    private string $lastQuery = '';

    /** @var array<string, mixed> SPDX code write parameters */
    private array $codeWritten = [];

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    /**
     * @covers ::import
     */
    public function testRepositoryWithoutLicenseApiLeftToTheEnrichment(): void
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('isTmp')->willReturn(false);
        $paper->method('getRepoid')->willReturn((int)Episciences_Repositories::BIO_RXIV_ID);
        // The repository is not called, nothing is copied from the previous version
        $paper->expects(self::never())->method('getIdentifier');
        $paper->expects(self::never())->method('getPaperid');

        (new NewVersionLicense())->import($paper);
    }

    /**
     * @covers ::import
     */
    public function testTmpVersionKeepsTheLicenseOfThePreviousVersion(): void
    {
        $this->useAdapter(['licence' => self::CC_BY, 'docid' => self::PREVIOUS_DOCID, 'source_id' => 1, 'uid' => 42], 'CC-BY-4.0');

        (new NewVersionLicense())->import($this->tmpVersion());

        // The license and the code of the previous version are read in the transaction of the copy
        self::assertSame(['read', 'beginTransaction', 'read', 'read', 'query', 'prepare', 'commit'], $this->calls);
        // The uid is copied too: the journal choice stays protected
        self::assertStringContainsString("('" . self::CC_BY . "', " . self::TMP_DOCID . ', 1,42)', $this->lastQuery);
        self::assertSame([':docId' => self::TMP_DOCID, ':code' => 'CC-BY-4.0'], $this->codeWritten);
    }

    /**
     * @covers ::import
     */
    public function testTmpVersionWithoutPreviousLicenseGetsNone(): void
    {
        $this->useAdapter(null, false);

        (new NewVersionLicense())->import($this->tmpVersion());

        self::assertSame(['read', 'beginTransaction', 'read', 'read', 'commit'], $this->calls);
    }

    private function tmpVersion(): Episciences_Paper
    {
        $paper = $this->createMock(Episciences_Paper::class);
        $paper->method('isTmp')->willReturn(true);
        $paper->method('getRepoid')->willReturn((int)Episciences_Repositories::EPISCIENCES_REPO_ID);
        $paper->method('getPaperid')->willReturn(self::PAPER_ID);
        $paper->method('getDocid')->willReturn(self::TMP_DOCID);

        return $paper;
    }

    /**
     * @param array<string, mixed>|null $previousLicence row of the raw license of the previous version
     * @param string|false $previousCode SPDX code of the previous version
     */
    private function useAdapter(?array $previousLicence, string|false $previousCode): void
    {
        $connection = $this->createMock(PDO::class);
        $connection->method('inTransaction')->willReturn(false);

        /** @var Zend_Db_Adapter_Abstract&MockObject $db */
        $db = $this->getMockBuilder(Zend_Db_Adapter_Abstract::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConnection', 'beginTransaction', 'commit', 'rollBack', 'query', 'prepare', 'fetchOne', 'fetchAll', 'lastInsertId'])
            ->getMockForAbstractClass();
        $db->method('getConnection')->willReturn($connection);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(function () use ($method, $db): Zend_Db_Adapter_Abstract {
                $this->calls[] = $method;
                return $db;
            });
        }

        // MAX(DOCID) of the previous version, then its SPDX code
        $fetchOne = [(string)self::PREVIOUS_DOCID, $previousCode];
        $db->method('fetchOne')->willReturnCallback(function () use (&$fetchOne): string|false {
            $this->calls[] = 'read';
            return array_shift($fetchOne) ?? false;
        });
        $db->method('fetchAll')->willReturnCallback(function () use ($previousLicence): array {
            $this->calls[] = 'read';
            return $previousLicence === null ? [] : [$previousLicence];
        });

        $statement = $this->createMock(Zend_Db_Statement_Interface::class);
        $statement->method('rowCount')->willReturn(1);
        $statement->method('execute')->willReturnCallback(function (array $params): bool {
            $this->codeWritten = $params;
            return true;
        });

        $db->method('query')->willReturnCallback(function (string $sql) use ($statement): Zend_Db_Statement_Interface {
            $this->calls[] = 'query';
            $this->lastQuery = $sql;
            return $statement;
        });
        $db->method('prepare')->willReturnCallback(function () use ($statement): Zend_Db_Statement_Interface {
            $this->calls[] = 'prepare';
            return $statement;
        });

        Zend_Db_Table_Abstract::setDefaultAdapter($db);
    }
}
