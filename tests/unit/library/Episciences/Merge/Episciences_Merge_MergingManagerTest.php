<?php

declare(strict_types=1);

namespace unit\library\Episciences\Merge;

use Episciences_Merge_MergingManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Token generation, lifetime and error formatting for Episciences_Merge_MergingManager.
 */
final class Episciences_Merge_MergingManagerTest extends TestCase
{
    private ?Zend_Db_Adapter_Abstract $previousDbAdapter = null;

    protected function setUp(): void
    {
        $this->previousDbAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
    }

    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousDbAdapter);
    }

    public function testGetTokenGeneratesDistinctFortyCharHexTokens(): void
    {
        $first = (string)Episciences_Merge_MergingManager::getToken();
        $second = (string)Episciences_Merge_MergingManager::getToken();

        self::assertSame(Episciences_Merge_MergingManager::TOKEN_LENGTH, strlen($first));
        self::assertTrue(ctype_xdigit($first));
        self::assertSame(Episciences_Merge_MergingManager::TOKEN_LENGTH, strlen($second));
        self::assertTrue(ctype_xdigit($second));
        self::assertNotSame($first, $second);
    }

    public function testIsTokenAgeFreshValidatesAgeWindow(): void
    {
        $ttl = Episciences_Merge_MergingManager::TOKEN_TTL_SECONDS;

        self::assertTrue(Episciences_Merge_MergingManager::isTokenAgeFresh(0));
        self::assertTrue(Episciences_Merge_MergingManager::isTokenAgeFresh(60));
        self::assertTrue(Episciences_Merge_MergingManager::isTokenAgeFresh((string)$ttl));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenAgeFresh($ttl + 1));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenAgeFresh(-1));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenAgeFresh(''));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenAgeFresh(null));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenAgeFresh('12.5'));
    }

    public function testFindByTokenComputesTheAgeInTheDatabaseAndRejectsExpiredOrMissingAge(): void
    {
        $expiredAge = (string)(Episciences_Merge_MergingManager::TOKEN_TTL_SECONDS + 5);
        $queries = [];

        $db = (new RecordingDbAdapter())->respondTo('/FROM `USER_MERGE`/i', static function (string $sql) use ($expiredAge, &$queries): array {
            $queries[] = $sql;
            if (str_contains($sql, "'fresh-token'")) {
                return [['MID' => 5, 'MERGER_UID' => 10, 'KEEPER_UID' => 20, 'TOKEN_AGE' => '120']];
            }
            if (str_contains($sql, "'expired-token'")) {
                return [['MID' => 6, 'MERGER_UID' => 10, 'KEEPER_UID' => 20, 'TOKEN_AGE' => $expiredAge]];
            }
            if (str_contains($sql, "'missing-date-token'")) {
                return [['MID' => 7, 'MERGER_UID' => 10, 'KEEPER_UID' => 20, 'TOKEN_AGE' => null]];
            }
            return [];
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        $freshRow = Episciences_Merge_MergingManager::findByToken('fresh-token');
        self::assertIsArray($freshRow);
        self::assertSame(5, $freshRow['MID']);
        self::assertArrayNotHasKey('TOKEN_AGE', $freshRow);
        self::assertStringContainsString('TIMESTAMPDIFF(SECOND, DATE, NOW())', $queries[0] ?? '');

        self::assertFalse(Episciences_Merge_MergingManager::findByToken('expired-token'));
        self::assertFalse(Episciences_Merge_MergingManager::findByToken('missing-date-token'));
    }

    public function testShowExceptionReturnsGenericMessageAndOmitsInternalDetails(): void
    {
        $result = Episciences_Merge_MergingManager::showException(
            new RuntimeException('SQLSTATE[HY000]: General error near USER_ROLES', 42)
        );

        self::assertSame(Episciences_Merge_MergingManager::FAILED, $result['result']);
        self::assertSame(0, $result['exception']['code'] ?? null);
        self::assertSame(Episciences_Merge_MergingManager::FAILED, $result['exception']['message'] ?? null);
        self::assertStringNotContainsString('SQLSTATE', (string)json_encode($result));
        self::assertStringNotContainsString('USER_ROLES', (string)json_encode($result));
    }
}
