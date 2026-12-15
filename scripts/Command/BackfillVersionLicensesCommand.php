<?php

declare(strict_types=1);

namespace scripts\Command;

use Episciences\Paper\Spdx\NewVersionLicense;
use Episciences_Paper;
use Episciences_Paper_LicenceManager;
use Episciences_PapersManager;
use Episciences_Review;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Select;

/**
 * Stores the license of the paper versions saved without one (no raw license, no SPDX code),
 * like a new version gets it since NewVersionLicense: from the repository, or copied from the previous
 * version for a tmp version. Versions saved before NewVersionLicense existed got no license.
 *
 * A license chosen by the journal is never replaced: only versions without any license are selected.
 * The versions of a repository without license API are listed, not changed: their license comes from the enrichment.
 *
 * Examples:
 *   php scripts/console.php papers:backfill-licenses --dry-run
 *   php scripts/console.php papers:backfill-licenses --rvcode dev
 *   php scripts/console.php papers:backfill-licenses --docid 123 --docid 456
 */
#[AsCommand(
    name: 'papers:backfill-licenses',
    description: 'Store the license of the paper versions saved without one, from their repository (or the previous version for a tmp version)'
)]
class BackfillVersionLicensesCommand extends AbstractCommand
{
    public const string ACTION_REPOSITORY = 'repository';
    public const string ACTION_PREVIOUS_VERSION = 'previous version';
    public const string ACTION_NONE = 'none (no license API)';

    public const string RESULT_FILLED = 'filled';
    public const string RESULT_STILL_MISSING = 'still missing';
    public const string RESULT_ALL_RIGHTS_RESERVED = 'all rights reserved';
    public const string RESULT_DRY_RUN = 'dry run';
    public const string RESULT_SKIPPED = 'skipped';

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the versions to process without calling the repositories nor writing')
            ->addOption('rvcode', null, InputOption::VALUE_REQUIRED, 'Restrict processing to one journal (RV code)')
            ->addOption('docid', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict processing to these DOCIDs');
    }

    protected function runLogic(InputInterface $input, OutputInterface $output): int
    {
        if ($this->db === null) {
            $this->io->error('No database connection.');
            return Command::FAILURE;
        }

        $isDryRun = (bool)$input->getOption('dry-run');
        $rvCode = $input->getOption('rvcode');
        $docIds = array_values(array_filter(array_map('intval', (array)$input->getOption('docid')), static fn(int $id): bool => $id > 0));

        $this->io->title('Backfill of the missing paper licenses' . ($isDryRun ? ' (dry run)' : ''));

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->fetchAll(self::buildCandidatesQuery($this->db, is_string($rvCode) ? $rvCode : null, $docIds));

        if ($rows === []) {
            $this->io->success('No paper version without license.');
            return Command::SUCCESS;
        }

        $import = static function (int $docId): void {
            $paper = Episciences_PapersManager::get($docId, false);

            if ($paper instanceof Episciences_Paper) {
                // Never throws: on failure the version stays without license (reported as still missing)
                (new NewVersionLicense())->import($paper);
            }
        };
        $results = $this->backfill($rows, $isDryRun, $import, self::resultOf(...));

        foreach ($isDryRun ? [] : $results as $result) {
            $this->logger->info(sprintf('License of docid %d (%s): %s', $result['docid'], $result['action'], $result['result']));
        }

        $this->io->table(['DOCID', 'PAPERID', 'VERSION', 'JOURNAL', 'SOURCE', 'RESULT'], array_map(
            static fn(array $result): array => [$result['docid'], $result['paperid'], $result['version'], $result['rvcode'], $result['action'], $result['result']],
            $results
        ));

        $this->summarize($results);

        return Command::SUCCESS;
    }

    /**
     * Versions whose license does not matter any more.
     * Not a constant: the console registers the command before the application classes can be loaded.
     *
     * @return list<int>
     */
    public static function excludedStatuses(): array
    {
        return [
            Episciences_Paper::STATUS_OBSOLETE,
            Episciences_Paper::STATUS_DELETED,
            Episciences_Paper::STATUS_REMOVED,
            Episciences_Paper::STATUS_REFUSED,
            Episciences_Paper::STATUS_ABANDONED,
        ];
    }

    /**
     * Paper versions of the enabled journals without raw license nor SPDX code, oldest first: a tmp version copies
     * the license of the previous version, which must be stored before
     *
     * @param list<int> $docIds empty: all versions
     */
    public static function buildCandidatesQuery(Zend_Db_Adapter_Abstract $db, ?string $rvCode = null, array $docIds = []): Zend_Db_Select
    {
        $select = $db->select()
            ->from(['p' => T_PAPERS], ['DOCID', 'PAPERID', 'VERSION', 'REPOID'])
            ->join(['r' => T_REVIEW], 'r.RVID = p.RVID', ['RVCODE' => 'CODE'])
            // Enabled journals only
            ->where('r.STATUS = ?', Episciences_Review::ENABLED)
            ->joinLeft(['pl' => T_PAPER_LICENCES], 'pl.docid = p.DOCID', [])
            ->joinLeft(['plc' => T_PAPER_LICENSE_CODE], 'plc.docid = p.DOCID', [])
            ->where('pl.docid IS NULL')
            ->where('plc.docid IS NULL')
            // An obsolete tmp version is kept: the next tmp version copies its license (oldest first)
            ->where(sprintf(
                '(%s OR (p.REPOID = 0 AND %s))',
                $db->quoteInto('p.STATUS NOT IN (?)', self::excludedStatuses()),
                $db->quoteInto('p.STATUS = ?', Episciences_Paper::STATUS_OBSOLETE)
            ))
            ->order('p.DOCID ASC');

        $rvCode = $rvCode !== null ? strtolower(trim($rvCode)) : '';

        if ($rvCode !== '') {
            $select->where('r.CODE = ?', $rvCode);
        }

        if ($docIds !== []) {
            $select->where('p.DOCID IN (?)', $docIds);
        }

        return $select;
    }

    /**
     * Source of the license of a version: a tmp version (no repository) copies the previous version
     */
    public static function actionFor(int $repoId): string
    {
        if ($repoId === 0) {
            return self::ACTION_PREVIOUS_VERSION;
        }

        return Episciences_Paper_LicenceManager::hasLicenceApi($repoId) ? self::ACTION_REPOSITORY : self::ACTION_NONE;
    }

    /**
     * Result of a processed version, read from what is stored now. A repository statement that grants
     * no license (HAL copyright notice) or a "No license" copied from the previous version is no license:
     * reported apart from the versions still without anything.
     */
    public static function resultOf(int $docId): string
    {
        if (Episciences_Paper_LicenceManager::isAllRightsReserved($docId)) {
            return self::RESULT_ALL_RIGHTS_RESERVED;
        }

        return Episciences_Paper_LicenceManager::getLicenceByDocId($docId) !== '' ? self::RESULT_FILLED : self::RESULT_STILL_MISSING;
    }

    /**
     * @param list<array<string, mixed>> $rows candidates (see buildCandidatesQuery())
     * @param callable(int): void $import stores the license of a version
     * @param callable(int): string $resultOf result of a processed version (see resultOf())
     * @return list<array{docid: int, paperid: int, version: string, rvcode: string, action: string, result: string}>
     */
    public function backfill(array $rows, bool $isDryRun, callable $import, callable $resultOf): array
    {
        $results = [];

        foreach ($rows as $row) {
            $docId = (int)$row['DOCID'];
            $action = self::actionFor((int)$row['REPOID']);

            if ($action === self::ACTION_NONE) {
                $result = self::RESULT_SKIPPED;
            } elseif ($isDryRun) {
                $result = self::RESULT_DRY_RUN;
            } else {
                $import($docId);
                $result = $resultOf($docId);
            }

            $results[] = [
                'docid' => $docId,
                'paperid' => (int)$row['PAPERID'],
                'version' => (string)$row['VERSION'],
                'rvcode' => (string)$row['RVCODE'],
                'action' => $action,
                'result' => $result,
            ];
        }

        return $results;
    }

    /**
     * @param list<array{result: string}> $results
     */
    private function summarize(array $results): void
    {
        $counts = array_count_values(array_column($results, 'result'));
        ksort($counts);

        $this->io->definitionList(...array_map(
            static fn(string $result, int $count): array => [$result => $count],
            array_keys($counts),
            array_values($counts)
        ));

        if (isset($counts[self::RESULT_STILL_MISSING])) {
            $this->io->note('The repository has no license for the versions still missing one: the journal can set it.');
        }

        if (isset($counts[self::RESULT_ALL_RIGHTS_RESERVED])) {
            $this->io->note('All rights reserved: the repository grants no license (HAL copyright notice; the missing license alert stays, the journal can set a license or choose "No license"), or the journal chose "No license" for the previous version.');
        }

        if (isset($counts[self::RESULT_SKIPPED])) {
            $this->io->note('Skipped versions: their repository has no license API, their license comes from the enrichment.');
        }
    }
}
