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

    public function testIsTokenFreshValidatesAgeWindow(): void
    {
        $now = 1700000000;

        self::assertTrue(Episciences_Merge_MergingManager::isTokenFresh(date('Y-m-d H:i:s', $now - 60), $now));
        self::assertTrue(Episciences_Merge_MergingManager::isTokenFresh(date('Y-m-d H:i:s', $now - Episciences_Merge_MergingManager::TOKEN_TTL_SECONDS), $now));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenFresh(date('Y-m-d H:i:s', $now - Episciences_Merge_MergingManager::TOKEN_TTL_SECONDS - 1), $now));
        self::assertTrue(Episciences_Merge_MergingManager::isTokenFresh(date('Y-m-d H:i:s', $now + 60), $now));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenFresh(date('Y-m-d H:i:s', $now + 61), $now));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenFresh('', $now));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenFresh(null, $now));
        self::assertFalse(Episciences_Merge_MergingManager::isTokenFresh('not-a-date', $now));
    }

    public function testFindByTokenAcceptsFreshRowAndRejectsExpiredOrMissingDateRow(): void
    {
        $freshDate = date('Y-m-d H:i:s', time() - 120);
        $expiredDate = date('Y-m-d H:i:s', time() - Episciences_Merge_MergingManager::TOKEN_TTL_SECONDS - 5);

        $db = (new RecordingDbAdapter())->respondTo('/FROM `USER_MERGE`/i', static function (string $sql) use ($freshDate, $expiredDate): array {
            if (str_contains($sql, "'fresh-token'")) {
                return [['MID' => 5, 'MERGER_UID' => 10, 'KEEPER_UID' => 20, 'DATE' => $freshDate]];
            }
            if (str_contains($sql, "'expired-token'")) {
                return [['MID' => 6, 'MERGER_UID' => 10, 'KEEPER_UID' => 20, 'DATE' => $expiredDate]];
            }
            if (str_contains($sql, "'missing-date-token'")) {
                return [['MID' => 7, 'MERGER_UID' => 10, 'KEEPER_UID' => 20]];
            }
            return [];
        });
        Zend_Db_Table_Abstract::setDefaultAdapter($db);

        $freshRow = Episciences_Merge_MergingManager::findByToken('fresh-token');
        self::assertIsArray($freshRow);
        self::assertSame(5, $freshRow['MID']);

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
