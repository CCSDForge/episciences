<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences\Paper\Visits\BotDetector;
use GeoIp2\Database\Reader;
use GeoIp2\Model\City;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessStatTempCommand;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../../../scripts/ProcessStatTempCommand.php';

/**
 * Batches of stats:process: every visit is counted once and only once, even after an error.
 * The command opens its own transactions: the rows, on a day no other data uses, are deleted after each test.
 */
final class ProcessStatTempBatchesTest extends TestCase
{
    private const DAY = '1999-01-05';
    private const MONTH = '1999-01-01';
    private const HUMAN = 'Mozilla/5.0 Firefox/140.0';
    private const IP = '8.8.8.8';
    /** The stub gives this address a country code too long for PAPER_STAT.COUNTRY */
    private const REFUSED_IP = '8.8.4.4';

    private Zend_Db_Adapter_Abstract $db;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;
        $this->deleteRows();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->deleteRows();
        }
    }

    /**
     * @return iterable<string, array{int<1, max>}>
     */
    public static function batchSizeProvider(): iterable
    {
        yield 'one visit per batch' => [1];
        yield 'incomplete last batch' => [2];
        yield 'exact batch' => [5];
        yield 'single batch' => [500];
    }

    /**
     * @param int<1, max> $batchSize
     */
    #[DataProvider('batchSizeProvider')]
    public function testVisitsOfTheSameSecondAreCountedOnce(int $batchSize): void
    {
        foreach (range(1, 5) as $docId) {
            $this->insertVisit($docId);
        }

        self::assertSame(['processed' => 5, 'ignored' => 0, 'robots' => 0, 'errors' => 0], $this->process($batchSize));
        self::assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1], $this->counters());
        self::assertSame([], $this->pendingDocIds());
    }

    public function testVisitsOfTheSamePaperAreAddedUp(): void
    {
        $this->insertVisit(1);
        $this->insertVisit(1);
        $this->insertVisit(1);

        $this->process(2);

        self::assertSame([1 => 3], $this->counters());
    }

    public function testAVisitInErrorIsKeptAndTheOthersAreCountedOnce(): void
    {
        $this->insertVisit(1);
        $this->insertVisit(2, self::REFUSED_IP);
        $this->insertVisit(3);
        $this->insertVisit(4);

        self::assertSame(['processed' => 3, 'ignored' => 0, 'robots' => 0, 'errors' => 1], $this->process(2));
        self::assertSame([1 => 1, 3 => 1, 4 => 1], $this->counters());
        self::assertSame([2], $this->pendingDocIds());

        // Next run: only the visit in error is read again
        self::assertSame(['processed' => 0, 'ignored' => 0, 'robots' => 0, 'errors' => 1], $this->process(2));
        self::assertSame([1 => 1, 3 => 1, 4 => 1], $this->counters());
    }

    public function testRobotsAreDeletedWithoutBeingCounted(): void
    {
        $this->insertVisit(1, self::IP, '');
        $this->insertVisit(2);

        self::assertSame(['processed' => 1, 'ignored' => 0, 'robots' => 1, 'errors' => 0], $this->process(500));
        self::assertSame([2 => 1], $this->counters());
        self::assertSame([], $this->pendingDocIds());
    }

    public function testVisitsOfAnotherDayAreLeft(): void
    {
        $this->insertVisit(1);
        $this->insertVisit(2, self::IP, self::HUMAN, '1999-01-06 00:00:00');

        $this->process(1);

        self::assertSame([1 => 1], $this->counters());
        self::assertSame([2], $this->pendingDocIds());
    }

    /**
     * @param int<1, max> $batchSize
     * @return array{processed: int, ignored: int, robots: int, errors: int}
     */
    private function process(int $batchSize): array
    {
        $reader = $this->createStub(Reader::class);
        $reader->method('city')->willReturnCallback(static fn(string $ip): City => new City(
            ['country' => ['iso_code' => $ip === self::REFUSED_IP ? str_repeat('X', 101) : 'FR']]
        ));

        $command = new ProcessStatTempCommand();
        // As --no-dns, read by execute(): no network access in the tests
        (new ReflectionProperty($command, 'noDns'))->setValue($command, true);

        return $command->runInsertBatches(
            $this->db,
            false,
            self::DAY,
            false,
            $reader,
            new BotDetector('/nonexistent'),
            new Logger('test', [new NullHandler()]),
            new SymfonyStyle(new ArrayInput([]), new NullOutput()),
            $batchSize
        );
    }

    private function insertVisit(int $docId, string $ip = self::IP, string $userAgent = self::HUMAN, string $date = self::DAY . ' 10:00:00'): void
    {
        $this->db->insert('STAT_TEMP', [
            'DOCID' => $docId,
            'IP' => ip2long($ip),
            'HTTP_USER_AGENT' => $userAgent,
            'DHIT' => $date,
            'CONSULT' => 'notice',
        ]);
    }

    /**
     * @return array<int, int> counter by DOCID
     */
    private function counters(): array
    {
        return array_map(intval(...), $this->db->fetchPairs('SELECT DOCID, SUM(COUNTER) FROM PAPER_STAT WHERE HIT = ? GROUP BY DOCID ORDER BY DOCID', [self::MONTH]));
    }

    /**
     * @return list<int>
     */
    private function pendingDocIds(): array
    {
        return array_map(intval(...), array_values($this->db->fetchCol('SELECT DOCID FROM STAT_TEMP WHERE DHIT < ? ORDER BY VISITID', ['2000-01-01'])));
    }

    private function deleteRows(): void
    {
        $this->db->delete('STAT_TEMP', ['DHIT < ?' => '2000-01-01']);
        $this->db->delete('PAPER_STAT', ['HIT = ?' => self::MONTH]);
    }
}
