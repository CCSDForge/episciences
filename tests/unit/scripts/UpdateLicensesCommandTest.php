<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences\Paper\Spdx\LicenseManager;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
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
    private const COPYRIGHT_DOCID = 2000000003;

    private ?Zend_Db_Adapter_Abstract $db = null;

    protected function setUp(): void
    {
        $this->db = Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($this->db === null) {
            $this->markTestSkipped('No database adapter.');
        }

        // Rolled back in tearDown(): rows already stored for this DOCID are restored, the fixture is removed
        $this->db->beginTransaction();

        $where = $this->db->quoteInto('docid IN (?)', [self::DOCID, self::COPYRIGHT_DOCID]);
        $this->db->delete(T_PAPER_LICENCES, $where);
        $this->db->delete(T_PAPER_LICENSE_CODE, $where);

        // The code is resolved only if the license table lists it (migration of the repository licenses)
        $isListed = (bool)$this->db->fetchOne(
            $this->db->select()->from(T_LICENSE, ['code'])
                ->where('code = ?', LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE)
        );

        if (!$isListed) {
            $this->db->insert(T_LICENSE, [
                'code' => LicenseSpdxResolver::ARXIV_NONEXCLUSIVE_CODE,
                'name' => 'arXiv.org - Non-exclusive license to distribute',
                'recommended' => 0,
            ]);
        }

        $this->db->insert(T_PAPER_LICENCES, [
            'licence' => 'http://arxiv.org/licenses/nonexclusive-distrib/1.0/',
            'docid' => self::DOCID,
            'source_id' => 1,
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
        $this->db?->rollBack();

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
