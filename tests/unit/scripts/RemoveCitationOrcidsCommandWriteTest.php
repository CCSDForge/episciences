<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences_Paper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RemoveCitationOrcidsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

require_once __DIR__ . '/../../../scripts/Command/Bootstrapper.php';
require_once __DIR__ . '/../../../scripts/Command/AbstractCommand.php';
require_once __DIR__ . '/../../../scripts/RemoveCitationOrcidsCommand.php';

/**
 * Runs citations:remove-orcids against the database. The command opens its own transaction per
 * batch, so the fixture cannot be rolled back: it is committed and deleted in tearDown().
 */
final class RemoveCitationOrcidsCommandWriteTest extends TestCase
{
    private const string DATE = '2026-01-01 00:00:00';
    private const string AUTHORS_WITH_ORCID = 'Lovelace, Ada, 0000-0002-1825-0097; Babbage, Charles';
    private const string AUTHORS_WITHOUT_ORCID = 'Lovelace, Ada; Babbage, Charles';

    private ?Zend_Db_Adapter_Abstract $db = null;
    private ?int $docId = null;
    private ?int $sourceId = null;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (!$db instanceof Zend_Db_Adapter_Abstract) {
            self::markTestSkipped('No database adapter available.');
        }
        $this->db = $db;

        $this->db->insert(T_PAPERS, [
            'PAPERID' => 0,
            'RVID' => RVID,
            'UID' => 1,
            'STATUS' => Episciences_Paper::STATUS_PUBLISHED,
            'IDENTIFIER' => 'remove-citation-orcids-test',
            'VERSION' => 1,
            'REPOID' => 1,
            'RECORD' => '<record/>',
            'WHEN' => self::DATE,
            'SUBMISSION_DATE' => self::DATE,
        ]);
        $this->docId = (int)$this->db->lastInsertId();

        $this->db->insert(T_PAPER_METADATA_SOURCES, [
            'name' => 'remove-citation-orcids-test', 'type' => 'metadataRepository',
            'doi_prefix' => '', 'api_url' => '', 'doc_url' => '', 'paper_url' => '',
        ]);
        $this->sourceId = (int)$this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db === null) {
            return;
        }
        if ($this->docId !== null) {
            $this->db->delete(T_PAPER_CITATIONS, ['docid = ?' => $this->docId]);
            $this->db->delete(T_PAPERS, ['DOCID = ?' => $this->docId]);
        }
        if ($this->sourceId !== null) {
            $this->db->delete(T_PAPER_METADATA_SOURCES, ['id = ?' => $this->sourceId]);
        }
    }

    public function testRemovesTheOrcidFromTheStoredAuthors(): void
    {
        $this->insertCitation(self::json(self::AUTHORS_WITH_ORCID));

        $output = new BufferedOutput();
        $status = $this->runCommand(['--docid' => (string)$this->docId], $output);

        self::assertSame(Command::SUCCESS, $status, $output->fetch());
        self::assertSame(self::json(self::AUTHORS_WITHOUT_ORCID), $this->storedCitation());
    }

    public function testDryRunWritesNothing(): void
    {
        $this->insertCitation(self::json(self::AUTHORS_WITH_ORCID));

        $output = new BufferedOutput();
        $status = $this->runCommand(['--docid' => (string)$this->docId, '--dry-run' => true], $output);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Would be modified: 1 citation row(s) of 1 paper(s)', $output->fetch());
        self::assertSame(self::json(self::AUTHORS_WITH_ORCID), $this->storedCitation());
    }

    public function testRowRewrittenSinceItWasReadIsNotOverwritten(): void
    {
        $this->insertCitation(self::json(self::AUTHORS_WITH_ORCID));
        // Written by the enrichment between the read and the write of the clean-up
        $newerJson = self::json('Hopper, Grace');

        $output = new BufferedOutput();
        $status = $this->runCommand(['--docid' => (string)$this->docId], $output, $newerJson);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Changed meanwhile, skipped: 1', $output->fetch());
        self::assertSame($newerJson, $this->storedCitation());
    }

    public function testInvalidJsonIsLeftAsIsAndReported(): void
    {
        // Matches the shortlist REGEXP, but cannot be decoded
        $this->insertCitation('{"0":{"author":"Lovelace, Ada, 0000-0002-1825-0097"');

        $status = $this->runCommand(['--docid' => (string)$this->docId], new BufferedOutput());

        self::assertSame(Command::FAILURE, $status);
        self::assertSame('{"0":{"author":"Lovelace, Ada, 0000-0002-1825-0097"', $this->storedCitation());
    }

    public function testNonNumericDocIdIsRefused(): void
    {
        $output = new BufferedOutput();
        $status = $this->runCommand(['--docid' => 'abc'], $output);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('--docid must be a positive integer', $output->fetch());
    }

    private static function json(string $authors): string
    {
        return json_encode(
            [['author' => $authors, 'title' => 'On the Analytical Engine']],
            JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }

    private function insertCitation(string $json): void
    {
        $this->db()->insert(T_PAPER_CITATIONS, ['docid' => $this->docId, 'citation' => $json, 'source_id' => $this->sourceId]);
    }

    private function storedCitation(): string
    {
        return (string)$this->db()->fetchOne(
            $this->db()->select()->from(T_PAPER_CITATIONS, ['citation'])->where('docid = ?', $this->docId)
        );
    }

    /**
     * @param array<string, bool|string> $parameters
     * @param string|null $rewriteAfterRead citation JSON written to the rows once they are read, as a concurrent enrichment would
     */
    private function runCommand(array $parameters, OutputInterface $output, ?string $rewriteAfterRead = null): int
    {
        $command = new class ($this->db(), $rewriteAfterRead) extends RemoveCitationOrcidsCommand {
            public function __construct(
                private readonly Zend_Db_Adapter_Abstract $testDb,
                private readonly ?string $rewriteAfterRead
            ) {
                parent::__construct();
            }

            public function runWithoutBootstrap(InputInterface $input, OutputInterface $output): int
            {
                $this->io = new SymfonyStyle($input, $output);
                $this->db = $this->testDb;
                $this->logger = new NullLogger();
                $this->logFile = 'citations_remove-orcids.log';
                $this->env = 'testing';

                return $this->runLogic($input, $output);
            }

            public function computeUpdates(array $rows): array
            {
                $result = parent::computeUpdates($rows);

                if ($this->rewriteAfterRead !== null) {
                    foreach (array_keys($result['updates']) as $id) {
                        $this->testDb->update(T_PAPER_CITATIONS, ['citation' => $this->rewriteAfterRead], ['id = ?' => $id]);
                    }
                }

                return $result;
            }
        };

        $input = new ArrayInput($parameters, $command->getDefinition());
        $input->setInteractive(false);

        return $command->runWithoutBootstrap($input, $output);
    }

    private function db(): Zend_Db_Adapter_Abstract
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
