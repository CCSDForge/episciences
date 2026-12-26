<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use Episciences_Acl;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

/**
 * Sort of the mail history table (administratemail/history): the direction sent by the
 * table is restricted to ASC or DESC before it reaches the query, and malformed sort or draw
 * parameters give the default list instead of an error.
 */
final class AdministratemailControllerHistoryOrderTest extends ControllerTestCase
{
    protected function setUp(): void
    {
        self::loadController('journal', 'AdministratemailController');

        $this->givenJournal();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
        $this->db->respondTo('/^SELECT `PAPERS`\.`DOCID` FROM `PAPERS`/', [['DOCID' => 12]]);
    }

    public function testUnexpectedDirectionIsSortedAscending(): void
    {
        $result = $this->history('desc, subject');

        self::assertSame(200, $result->statusCode());
        self::assertSame(['draw' => 1, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []], $result->json());
        self::assertMatchesRegularExpression('/ORDER BY `SUBJECT` ASC\b/', $this->historySql());
        self::assertStringNotContainsString('desc, subject', strtolower($this->historySql()));
    }

    public function testDescendingDirectionIsKept(): void
    {
        $result = $this->history('desc');

        self::assertSame(200, $result->statusCode());
        self::assertMatchesRegularExpression('/ORDER BY `SUBJECT` DESC\b/', $this->historySql());
    }

    public function testMalformedOrderAndDrawGiveTheDefaultList(): void
    {
        $result = $this->dispatchHistory([
            'start' => '0',
            'length' => '10',
            'order' => 'desc',
        ]);

        self::assertSame(200, $result->statusCode());
        self::assertSame(['draw' => 1, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []], $result->json());
        foreach ($this->db->selects() as $sql) {
            self::assertStringNotContainsString('ORDER BY', $sql);
        }
    }

    private function history(string $direction): DispatchResult
    {
        return $this->dispatchHistory([
            'draw' => '1',
            'start' => '0',
            'length' => '10',
            'search' => ['value' => ''],
            'order' => [['column' => '0', 'dir' => $direction]],
        ]);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function dispatchHistory(array $post): DispatchResult
    {
        return $this->dispatch(\AdministratemailController::class, 'history', $this->xhrPostRequest($post));
    }

    private function historySql(): string
    {
        foreach ($this->db->selects() as $sql) {
            if (str_contains($sql, 'ORDER BY')) {
                return $sql;
            }
        }
        self::fail('no history query with ORDER BY was sent');
    }
}
