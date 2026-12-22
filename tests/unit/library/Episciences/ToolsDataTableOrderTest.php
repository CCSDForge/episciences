<?php

declare(strict_types=1);

namespace unit\library\Episciences;

use Episciences_Tools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sort clauses built from the DataTables "order" parameter (Episciences_Tools::dataTableOrder()):
 * only whitelisted columns, and the direction is ASC or DESC whatever the request sends.
 * Also the draw counter sent back to the table (Episciences_Tools::dataTableDraw()).
 */
final class ToolsDataTableOrderTest extends TestCase
{
    private const COLUMNS = [
        '0' => 'subject',
        '1' => ['to', 'cc', 'bcc'],
        '3' => 'when',
    ];

    public function testValidDirectionsAreKeptInUppercase(): void
    {
        self::assertSame(['subject ASC'], Episciences_Tools::dataTableOrder([['column' => '0', 'dir' => 'asc']], self::COLUMNS));
        self::assertSame(['subject DESC'], Episciences_Tools::dataTableOrder([['column' => 0, 'dir' => 'DESC']], self::COLUMNS));
        self::assertSame(['when DESC'], Episciences_Tools::dataTableOrder([['column' => '3', 'dir' => 'desc']], self::COLUMNS));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unexpectedDirections(): array
    {
        return [
            'text after the keyword' => ['DESC, subject'],
            'unknown keyword' => ['up'],
            'empty' => [''],
            'array' => [['DESC']],
            'null' => [null],
            'integer' => [1],
        ];
    }

    #[DataProvider('unexpectedDirections')]
    public function testUnexpectedDirectionFallsBackToAscending(mixed $direction): void
    {
        self::assertSame(
            ['subject ASC'],
            Episciences_Tools::dataTableOrder([['column' => '0', 'dir' => $direction]], self::COLUMNS)
        );
    }

    public function testMissingDirectionFallsBackToAscending(): void
    {
        self::assertSame(['subject ASC'], Episciences_Tools::dataTableOrder([['column' => '0']], self::COLUMNS));
    }

    public function testMultiColumnEntryGivesOneClausePerColumn(): void
    {
        self::assertSame(
            ['to DESC', 'cc DESC', 'bcc DESC'],
            Episciences_Tools::dataTableOrder([['column' => '1', 'dir' => 'desc']], self::COLUMNS)
        );
        self::assertSame(
            ['to ASC', 'cc ASC', 'bcc ASC'],
            Episciences_Tools::dataTableOrder([['column' => '1', 'dir' => 'desc; --']], self::COLUMNS)
        );
    }

    public function testSeveralEntriesAreKeptInOrder(): void
    {
        self::assertSame(
            ['when DESC', 'subject ASC'],
            Episciences_Tools::dataTableOrder([
                ['column' => '3', 'dir' => 'desc'],
                ['column' => '0', 'dir' => 'asc'],
            ], self::COLUMNS)
        );
    }

    public function testMalformedEntriesAreIgnored(): void
    {
        $order = Episciences_Tools::dataTableOrder([
            'DESC',
            null,
            ['dir' => 'desc'],
            ['column' => ['0'], 'dir' => 'desc'],
            ['column' => '2', 'dir' => 'desc'],
            ['column' => 'subject', 'dir' => 'desc'],
            ['column' => '0', 'dir' => 'desc'],
        ], self::COLUMNS);

        self::assertSame(['subject DESC'], $order);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonArrayOrders(): array
    {
        return [
            'string' => ['desc'],
            'integer' => [0],
            'null' => [null],
        ];
    }

    #[DataProvider('nonArrayOrders')]
    public function testNonArrayOrderGivesNoOrder(mixed $requestOrder): void
    {
        self::assertSame([], Episciences_Tools::dataTableOrder($requestOrder, self::COLUMNS));
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function drawCounters(): array
    {
        return [
            'numeric string' => ['3', 3],
            'integer' => [7, 7],
            'zero' => ['0', 0],
            'missing' => [null, 1],
            'text' => ['abc', 1],
            'negative' => ['-2', 1],
            'decimal' => ['1.5', 1],
            'array' => [['3'], 1],
        ];
    }

    #[DataProvider('drawCounters')]
    public function testDrawCounterIsANonNegativeInteger(mixed $draw, int $expected): void
    {
        self::assertSame($expected, Episciences_Tools::dataTableDraw($draw));
    }

    public function testNoColumnsGivesNoOrder(): void
    {
        self::assertSame([], Episciences_Tools::dataTableOrder([['column' => '0', 'dir' => 'asc']]));
        self::assertSame([], Episciences_Tools::dataTableOrder([], self::COLUMNS));
    }
}
