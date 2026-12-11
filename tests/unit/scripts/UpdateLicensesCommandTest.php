<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences\Paper\Spdx\LicenseCode;
use Episciences\Paper\Spdx\LicenseManager;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences_Paper_LicenceManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use UpdateLicensesCommand;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../../../scripts/Command/Bootstrapper.php';
require_once __DIR__ . '/../../../scripts/Command/AbstractCommand.php';
require_once __DIR__ . '/../../../scripts/UpdateLicensesCommand.php';

/**
 * Runs `papers:licenses --resolve` against the test database, on a paper license inserted by the test.
 * The command logic runs without its bootstrap, which opens its own connection and writes to the log directory.
 */
class UpdateLicensesCommandTest extends TestCase
{
    /** DOCID outside the range of the test data */
    private const DOCID = 2000000001;
    private const NO_LICENSE_DOCID = 2000000002;
    private const COPYRIGHT_DOCID = 2000000003;
    private const NEW_LICENSE = 'CC-BY-4.0';

    private ?Zend_Db_Adapter_Abstract $db = null;
    private bool $isInTransaction = false;

    protected function setUp(): void
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($this->db === null) {
            $this->markTestSkipped('No database adapter.');
        }

        // Rolled back in tearDown(): rows already stored for this DOCID are restored, the fixture is removed
        $this->db->beginTransaction();
        $this->isInTransaction = true;

        $where = $this->db->quoteInto('docid IN (?)', [self::DOCID, self::NO_LICENSE_DOCID, self::COPYRIGHT_DOCID]);
        $this->db->delete(T_PAPER_LICENCES, $where);
        $this->db->delete(T_PAPER_LICENSE_CODE, $where);

        // A code is resolved or accepted only if the license table lists it (empty in the CI database)
        $this->listLicenses($this->db);

        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => 'http://arxiv.org/licenses/nonexclusive-distrib/1.0/',
            'docid' => self::DOCID,
            'source_id' => 1,
        ]);

        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => Episciences_Paper_LicenceManager::NO_LICENSE,
            'docid' => self::NO_LICENSE_DOCID,
            'source_id' => 0,
            'uid' => 1,
        ]);

        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => 'http://hal.archives-ouvertes.fr/licences/copyright/',
            'docid' => self::COPYRIGHT_DOCID,
            'source_id' => 1,
        ]);

        LicenseManager::clearCache();
    }

    protected function tearDown(): void
    {
        if ($this->isInTransaction) {
            $this->db?->rollBack();
        }

        LicenseManager::clearCache();
    }

    public function testResolveShowsTheRepositoryUrlAsReferenceOfACodeOutsideTheSpdxList(): void
    {
        $output = new BufferedOutput();

        $status = $this->runCommand(
            ['--resolve' => true, '--document' => (string)self::DOCID, '--dry-run' => true],
            $output
        );

        $display = $output->fetch();

        $this->assertSame(0, $status, $display);
        $this->assertStringContainsString(LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_URL, $display);
        $this->assertStringNotContainsString(
            LicenseSpdxResolver::SPDX_LICENSE_LIST_URL . LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE,
            $display
        );
        $this->assertStringContainsString(LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE, $display);

        // Dry run: no code stored
        $this->assertFalse($this->db?->fetchOne(
            $this->db->select()->from(T_PAPER_LICENSE_CODE, ['code'])->where('docid = ?', self::DOCID)
        ));
    }

    /**
     * No license, chosen by the journal: nothing to normalize, not reported as an unresolved license
     */
    public function testResolveIgnoresNoLicense(): void
    {
        $output = new BufferedOutput();

        $status = $this->runCommand(
            ['--resolve' => true, '--document' => (string)self::NO_LICENSE_DOCID, '--dry-run' => true],
            $output
        );

        $display = $output->fetch();

        $this->assertSame(0, $status, $display);
        $this->assertStringNotContainsString((string)self::NO_LICENSE_DOCID, $display);
        $this->assertStringContainsString('No results found', $display);
    }

    /**
     * The HAL copyright notice is read as no license: nothing to normalize, not reported as an unresolved license
     */
    public function testResolveIgnoresTheHalCopyrightNotice(): void
    {
        $output = new BufferedOutput();

        $status = $this->runCommand(
            ['--resolve' => true, '--document' => (string)self::COPYRIGHT_DOCID, '--dry-run' => true],
            $output
        );

        $display = $output->fetch();

        $this->assertSame(0, $status, $display);
        $this->assertStringNotContainsString('licences/copyright', $display);
        $this->assertStringContainsString('No results found', $display);
    }

    /**
     * "No license" is a choice of the journal: --update leaves it untouched without --force
     */
    public function testUpdateWithoutForceLeavesNoLicenseUntouched(): void
    {
        $output = new BufferedOutput();

        $status = $this->runCommand($this->updateParameters(['--dry-run' => true]), $output);

        $display = $output->fetch();

        $this->assertSame(0, $status, $display);
        $this->assertStringContainsString('Nothing to update', $display);
    }

    /**
     * --update --force replaces "No license" like any other choice of the journal: the code is stored and the raw
     * license NONE is replaced with the reference of the code, so that the paper is no longer read as without license
     */
    public function testUpdateWithForceReplacesNoLicense(): void
    {
        $db = $this->db;
        $this->assertNotNull($db);

        // The command opens its own transaction: run it outside the one of setUp(), and remove the fixture afterwards
        $db->rollBack();
        $this->isInTransaction = false;
        $where = $db->quoteInto('docid = ?', self::NO_LICENSE_DOCID);
        // Rolled back with the transaction of setUp(): listed again, removed afterwards
        $listedCodes = $this->listLicenses($db);

        try {
            $db->insert(T_PAPER_LICENCES, [
                'licence' => Episciences_Paper_LicenceManager::NO_LICENSE,
                'docid' => self::NO_LICENSE_DOCID,
                'source_id' => 0,
                'uid' => 1,
            ]);

            $output = new BufferedOutput();
            $status = $this->runCommand($this->updateParameters(['--force' => true]), $output);
            $display = $output->fetch();

            $this->assertSame(0, $status, $display);
            $this->assertSame(self::NEW_LICENSE, $db->fetchOne(
                $db->select()->from(T_PAPER_LICENSE_CODE, ['code'])->where('docid = ?', self::NO_LICENSE_DOCID)
            ));
            $this->assertSame((new LicenseCode(['code' => self::NEW_LICENSE]))->getReference(), $db->fetchOne(
                $db->select()->from(T_PAPER_LICENCES, ['licence'])->where('docid = ?', self::NO_LICENSE_DOCID)
            ));
        } finally {
            $db->delete(T_PAPER_LICENCES, $where);
            $db->delete(T_PAPER_LICENSE_CODE, $where);

            if ($listedCodes !== []) {
                $db->delete(T_LICENSE, $db->quoteInto('code IN (?)', $listedCodes));
            }
        }
    }

    /**
     * Lists in the license table the codes used by the tests, if missing
     *
     * @return list<string> the codes inserted
     */
    private function listLicenses(Zend_Db_Adapter_Abstract $db): array
    {
        $licenses = [
            LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE => 'arXiv.org - Non-exclusive license to distribute',
            self::NEW_LICENSE => 'Creative Commons Attribution 4.0 International',
        ];
        $inserted = [];

        foreach ($licenses as $code => $name) {
            if (!$db->fetchOne($db->select()->from(T_LICENSE, ['code'])->where('code = ?', $code))) {
                $db->insert(T_LICENSE, ['code' => $code, 'name' => $name, 'recommended' => 0]);
                $inserted[] = $code;
            }
        }

        LicenseManager::clearCache();

        return $inserted;
    }

    /**
     * @param array<string, bool|string> $extra
     * @return array<string, bool|string>
     */
    private function updateParameters(array $extra): array
    {
        return [
            '--update' => true,
            '--document' => (string)self::NO_LICENSE_DOCID,
            '--license' => Episciences_Paper_LicenceManager::NO_LICENSE,
            '--new-license' => self::NEW_LICENSE,
        ] + $extra;
    }

    /**
     * @param array<string, bool|string> $parameters
     */
    private function runCommand(array $parameters, OutputInterface $output): int
    {
        $command = new class ($this->db) extends UpdateLicensesCommand {
            public function __construct(private readonly ?Zend_Db_Adapter_Abstract $testDb)
            {
                parent::__construct();
            }

            public function runWithoutBootstrap(InputInterface $input, OutputInterface $output): int
            {
                $this->io = new SymfonyStyle($input, $output);
                $this->db = $this->testDb;
                $this->logger = new NullLogger();
                $this->logFile = 'papers_licenses.log';
                $this->env = 'testing';

                return $this->runLogic($input, $output);
            }
        };

        // --verbose is an option of the console application, not of the command
        $definition = clone $command->getDefinition();
        $definition->addOption(new InputOption('verbose', 'v', InputOption::VALUE_NONE));

        $input = new ArrayInput($parameters, $definition);
        $input->setInteractive(false);

        return $command->runWithoutBootstrap($input, $output);
    }
}
