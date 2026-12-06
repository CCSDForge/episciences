<?php

declare(strict_types=1);

namespace unit\scripts\Command;

use Episciences_Paper;
use Episciences_Repositories;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use scripts\Command\BackfillVersionLicensesCommand;
use Zend_Db_Adapter_Abstract;

require_once __DIR__ . '/../../../../scripts/Command/Bootstrapper.php';
require_once __DIR__ . '/../../../../scripts/Command/AbstractCommand.php';
require_once __DIR__ . '/../../../../scripts/Command/BackfillVersionLicensesCommand.php';

/**
 * @coversDefaultClass \scripts\Command\BackfillVersionLicensesCommand
 */
final class BackfillVersionLicensesCommandTest extends TestCase
{
    private ?BackfillVersionLicensesCommand $command = null;

    protected function setUp(): void
    {
        $this->command = new BackfillVersionLicensesCommand();
    }

    public function testCommandDefinition(): void
    {
        $definition = $this->command->getDefinition();

        self::assertSame('papers:backfill-licenses', $this->command->getName());
        self::assertFalse($definition->getOption('dry-run')->acceptValue());
        self::assertTrue($definition->getOption('rvcode')->isValueRequired());
        self::assertTrue($definition->getOption('docid')->isArray());
    }

    /**
     * @covers ::buildCandidatesQuery
     */
    public function testCandidatesAreTheVersionsWithoutAnyLicense(): void
    {
        $sql = (string)BackfillVersionLicensesCommand::buildCandidatesQuery($this->adapter());

        // Neither a raw license nor an SPDX code: a license chosen by the journal is never selected
        self::assertStringContainsString('LEFT JOIN "' . T_PAPER_LICENCES . '" AS "pl" ON pl.docid = p.DOCID', $sql);
        self::assertStringContainsString('LEFT JOIN "' . T_PAPER_LICENSE_CODE . '" AS "plc" ON plc.docid = p.DOCID', $sql);
        self::assertStringContainsString('(pl.docid IS NULL) AND (plc.docid IS NULL)', $sql);
        // An obsolete tmp version is kept for the next tmp version, which copies its license
        self::assertStringContainsString(
            '((p.STATUS NOT IN (' . implode(', ', BackfillVersionLicensesCommand::excludedStatuses()) . ')'
            . ' OR (p.REPOID = 0 AND p.STATUS = ' . Episciences_Paper::STATUS_OBSOLETE . ')))',
            $sql
        );
        self::assertStringNotContainsString('r.CODE =', $sql);
        self::assertStringNotContainsString('p.DOCID IN', $sql);
        self::assertStringEndsWith('ORDER BY "p"."DOCID" ASC', $sql);
    }

    /**
     * @covers ::buildCandidatesQuery
     */
    public function testCandidatesFilteredByJournalAndDocIds(): void
    {
        $sql = (string)BackfillVersionLicensesCommand::buildCandidatesQuery($this->adapter(), ' DEV ', [12, 34]);

        self::assertStringContainsString("(r.CODE = 'dev')", $sql);
        self::assertStringContainsString('(p.DOCID IN (12, 34))', $sql);
    }

    /**
     * @covers ::excludedStatuses
     */
    public function testObsoleteVersionsAreExcluded(): void
    {
        self::assertContains(Episciences_Paper::STATUS_OBSOLETE, BackfillVersionLicensesCommand::excludedStatuses());
        self::assertNotContains(Episciences_Paper::STATUS_CE_AUTHOR_SOURCES_DEPOSED, BackfillVersionLicensesCommand::excludedStatuses());
        self::assertNotContains(Episciences_Paper::STATUS_PUBLISHED, BackfillVersionLicensesCommand::excludedStatuses());
    }

    /**
     * @covers ::actionFor
     */
    public function testActionFor(): void
    {
        self::assertSame(BackfillVersionLicensesCommand::ACTION_PREVIOUS_VERSION, BackfillVersionLicensesCommand::actionFor(0));
        self::assertSame(
            BackfillVersionLicensesCommand::ACTION_REPOSITORY,
            BackfillVersionLicensesCommand::actionFor((int)Episciences_Repositories::HAL_REPO_ID)
        );
        self::assertSame(
            BackfillVersionLicensesCommand::ACTION_NONE,
            BackfillVersionLicensesCommand::actionFor((int)Episciences_Repositories::BIO_RXIV_ID)
        );
    }

    /**
     * @covers ::backfill
     */
    public function testBackfillImportsThenChecksEachVersion(): void
    {
        $imported = [];
        $import = static function (int $docId) use (&$imported): void {
            $imported[] = $docId;
        };
        // The repository has a license for 19078 only
        $hasLicense = static fn(int $docId): bool => $docId === 19078;

        $results = $this->command->backfill($this->rows(), false, $import, $hasLicense);

        // The version of a repository without license API is not imported
        self::assertSame([19078, 19080, 19081], $imported);
        self::assertSame(
            [
                [19078, BackfillVersionLicensesCommand::ACTION_REPOSITORY, BackfillVersionLicensesCommand::RESULT_FILLED],
                [19079, BackfillVersionLicensesCommand::ACTION_NONE, BackfillVersionLicensesCommand::RESULT_SKIPPED],
                [19080, BackfillVersionLicensesCommand::ACTION_PREVIOUS_VERSION, BackfillVersionLicensesCommand::RESULT_STILL_MISSING],
                [19081, BackfillVersionLicensesCommand::ACTION_REPOSITORY, BackfillVersionLicensesCommand::RESULT_STILL_MISSING],
            ],
            array_map(static fn(array $result): array => [$result['docid'], $result['action'], $result['result']], $results)
        );
        self::assertSame(
            ['docid' => 19078, 'paperid' => 18310, 'version' => '2', 'rvcode' => 'dev'],
            array_slice($results[0], 0, 4)
        );
    }

    /**
     * @covers ::backfill
     */
    public function testDryRunNeitherImportsNorChecks(): void
    {
        $import = static function (): void {
            self::fail('A dry run must not store any license');
        };
        $hasLicense = static function (): bool {
            self::fail('A dry run must not check any license');
        };

        $results = $this->command->backfill($this->rows(), true, $import, $hasLicense);

        self::assertSame(
            [
                BackfillVersionLicensesCommand::RESULT_DRY_RUN,
                BackfillVersionLicensesCommand::RESULT_SKIPPED,
                BackfillVersionLicensesCommand::RESULT_DRY_RUN,
                BackfillVersionLicensesCommand::RESULT_DRY_RUN,
            ],
            array_column($results, 'result')
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return [
            ['DOCID' => '19078', 'PAPERID' => '18310', 'VERSION' => '2', 'REPOID' => Episciences_Repositories::HAL_REPO_ID, 'RVCODE' => 'dev'],
            ['DOCID' => '19079', 'PAPERID' => '18400', 'VERSION' => '1', 'REPOID' => Episciences_Repositories::BIO_RXIV_ID, 'RVCODE' => 'dev'],
            ['DOCID' => '19080', 'PAPERID' => '18310', 'VERSION' => '3', 'REPOID' => '0', 'RVCODE' => 'dev'],
            ['DOCID' => '19081', 'PAPERID' => '18500', 'VERSION' => '2', 'REPOID' => Episciences_Repositories::ARXIV_REPO_ID, 'RVCODE' => 'dev'],
        ];
    }

    /**
     * Adapter without connection: only builds the SQL
     */
    private function adapter(): Zend_Db_Adapter_Abstract
    {
        /** @var Zend_Db_Adapter_Abstract&MockObject $db */
        $db = $this->getMockBuilder(Zend_Db_Adapter_Abstract::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();

        return $db;
    }
}
