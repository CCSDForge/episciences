<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences\Mail\HistoryScope;
use Episciences_Review;
use PHPUnit\Framework\TestCase;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;
use Zend_Db_Table_Abstract;

/**
 * The mail history needs the document ids of the whole journal, not the papers themselves:
 * hydrating every paper (record XML included) exhausted the memory on journals with many papers.
 */
final class AdministratemailControllerAllDocIdsTest extends TestCase
{
    private Zend_Db_Adapter_Abstract $previousAdapter;

    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
    }

    public function testOnlyTheDocIdsOfTheJournalAreSelected(): void
    {
        $sql = null;
        $adapter = $this->getMockBuilder($this->previousAdapter::class)
            ->setConstructorArgs([$this->previousAdapter->getConfig()])
            ->onlyMethods(['fetchCol', 'fetchAssoc', 'fetchAll'])
            ->getMock();
        $adapter->expects(self::never())->method('fetchAssoc');
        $adapter->expects(self::never())->method('fetchAll');
        $adapter->method('fetchCol')->willReturnCallback(static function ($select) use (&$sql) {
            $sql = $select instanceof Zend_Db_Select ? $select->assemble() : (string)$select;

            return ['12', '7', '30'];
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($adapter);

        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getRvid')->willReturn(3);

        self::assertSame([12, 7, 30], HistoryScope::allDocIds($journal));
        self::assertNotNull($sql);
        self::assertMatchesRegularExpression('/^SELECT\s+`?papers`?\.?`?DOCID`?\s+FROM|^SELECT\s+`?DOCID`?\s+FROM/i', $sql, 'only the DOCID column');
        self::assertMatchesRegularExpression('/\bRVID = 3\b/', $sql);
    }
}
