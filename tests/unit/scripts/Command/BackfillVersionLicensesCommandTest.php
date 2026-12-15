<?php

declare(strict_types=1);

namespace unit\scripts\Command;

use Episciences_Paper;
use Episciences_Paper_LicenceManager;
use Episciences_Repositories;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use scripts\Command\BackfillVersionLicensesCommand;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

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
        self::assertStringContainsString("(r.STATUS = '1') AND (pl.docid IS NULL) AND (plc.docid IS NULL)", $sql);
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
        // The repository has a license for 19078, and only the HAL copyright notice for 19081
        $resultOf = static fn(int $docId): string => match ($docId) {
            19078 => BackfillVersionLicensesCommand::RESULT_FILLED,
            19081 => BackfillVersionLicensesCommand::RESULT_ALL_RIGHTS_RESERVED,
            default => BackfillVersionLicensesCommand::RESULT_STILL_MISSING,
        };

        $results = $this->command->backfill($this->rows(), false, $import, $resultOf);

        // The version of a repository without license API is not imported
        self::assertSame([19078, 19080, 19081], $imported);
        self::assertSame(
            [
                [19078, BackfillVersionLicensesCommand::ACTION_REPOSITORY, BackfillVersionLicensesCommand::RESULT_FILLED],
                [19079, BackfillVersionLicensesCommand::ACTION_NONE, BackfillVersionLicensesCommand::RESULT_SKIPPED],
                [19080, BackfillVersionLicensesCommand::ACTION_PREVIOUS_VERSION, BackfillVersionLicensesCommand::RESULT_STILL_MISSING],
                [19081, BackfillVersionLicensesCommand::ACTION_REPOSITORY, BackfillVersionLicensesCommand::RESULT_ALL_RIGHTS_RESERVED],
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
        $resultOf = static function (): string {
            self::fail('A dry run must not check any license');
        };

        $results = $this->command->backfill($this->rows(), true, $import, $resultOf);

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
     * @covers ::resultOf
     */
    public function testResultOfReadsWhatIsStored(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($db === null) {
            self::markTestSkipped('No database adapter.');
        }

        // DOCIDs outside the range of the test data
        $license = 2000000051;
        $copyrightNotice = 2000000052;
        $noLicense = 2000000053;
        $nothing = 2000000054;
        $where = $db->quoteInto('docid IN (?)', [$license, $copyrightNotice, $noLicense, $nothing]);

        $db->beginTransaction();

        try {
            $db->delete(T_PAPER_LICENCES, $where);
            $db->delete(T_PAPER_LICENSE_CODE, $where);
            $db->insert(T_PAPER_LICENCES, ['licence' => 'https://creativecommons.org/licenses/by/4.0', 'docid' => $license, 'source_id' => 1]);
            $db->insert(T_PAPER_LICENCES, ['licence' => 'https://hal.science/licences/copyright/', 'docid' => $copyrightNotice, 'source_id' => 1]);
            // "No license" copied from the previous version, chosen by the journal
            $db->insert(T_PAPER_LICENCES, [
                'licence' => Episciences_Paper_LicenceManager::NO_LICENSE,
                'docid' => $noLicense,
                'source_id' => 1,
                'uid' => 42,
            ]);

            self::assertSame(BackfillVersionLicensesCommand::RESULT_FILLED, BackfillVersionLicensesCommand::resultOf($license));
            self::assertSame(BackfillVersionLicensesCommand::RESULT_ALL_RIGHTS_RESERVED, BackfillVersionLicensesCommand::resultOf($copyrightNotice));
            self::assertSame(BackfillVersionLicensesCommand::RESULT_ALL_RIGHTS_RESERVED, BackfillVersionLicensesCommand::resultOf($noLicense));
            self::assertSame(BackfillVersionLicensesCommand::RESULT_STILL_MISSING, BackfillVersionLicensesCommand::resultOf($nothing));
        } finally {
            $db->rollBack();
        }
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
