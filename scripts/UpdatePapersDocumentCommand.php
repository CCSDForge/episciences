<?php
declare(strict_types=1);

require_once __DIR__ . '/../library/Episciences/Trait/Tools.php';

use Episciences\Console\ProgressAwareStreamHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Symfony Console command: update the DOCUMENT JSON column in the PAPERS table.
 *
 * Replaces: scripts/UpdatePapersNewJsonFieldDocument.php (JournalScript)
 */
#[AsCommand(name: 'papers:update-document', description: 'Update the DOCUMENT JSON column in the PAPERS table from Paper::toJson().')]
class UpdatePapersDocumentCommand extends Command
{
    use Episciences\Trait\Tools;

    public const DEFAULT_BUFFER = 500;

    private const TABLE        = 'PAPERS';
    private const DOCUMENT_COL = 'DOCUMENT';

    /** By journal; a version comes before the temporary versions made from it */
    private const array PAPERS_ORDER = ['RVID ASC', 'DOCID ASC'];

    protected function configure(): void
    {
        $this
            ->addOption('docid',         null, InputOption::VALUE_REQUIRED, 'Process only this DOCID.')
            ->addOption('sqlwhere',      null, InputOption::VALUE_REQUIRED, "SQL WHERE clause to filter DOCIDs (e.g. 'DOCID > 1000'). TRUSTED INPUT ONLY — passed as-is to the query.")
            ->addOption('buffer',        null, InputOption::VALUE_REQUIRED, 'Number of papers to process per page.', self::DEFAULT_BUFFER)
            ->addOption('update-record', null, InputOption::VALUE_NONE,     'Refresh the RECORD column from the repository before updating DOCUMENT.')
            ->addOption('notify',        null, InputOption::VALUE_NONE,     'Send COAR notifications after processing each paper.')
            ->addOption('json',          null, InputOption::VALUE_NONE,     'Output each paper JSON to stdout (one per line, compatible with jq).')
            ->addOption('dry-run',       null, InputOption::VALUE_NONE,     'Build SQL but do not execute it.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $isJsonOutput    = (bool) $input->getOption('json');
        $isDryRun        = (bool) $input->getOption('dry-run');
        $shouldUpdateRec = (bool) $input->getOption('update-record');
        $shouldNotify    = (bool) $input->getOption('notify');
        $buffer          = $this->validateBuffer($input->getOption('buffer'));

        if (!$isJsonOutput) {
            $io->title('Updating PAPERS.DOCUMENT column');
        }

        $this->bootstrap();

        $logger = new Logger('updatePapersDocument');
        $logger->pushHandler(new StreamHandler(
            EPISCIENCES_LOG_PATH . 'updatePapersDocument_' . date('Y-m-d') . '.log',
            Level::Info
        ));

        // In JSON mode stdout must stay clean for piping to jq — log to stderr only.
        $stdoutHandler = null;
        if (!$io->isQuiet() && !$io->isSilent()) {
            $handle = $isJsonOutput ? 'php://stderr' : 'php://stdout';
            $stdoutHandler = new ProgressAwareStreamHandler($handle, Level::Info);
            $logger->pushHandler($stdoutHandler);
        }

        // bootstrap() skips $application->bootstrap(), so AppRegistry's 'appLogger' is never
        // registered here. Without it, Episciences_BibliographicalsReferencesTools::getClient()
        // falls back to a NullLogger and swallows biblioref API failures silently — register
        // this command's logger so those errors surface in updatePapersDocument_*.log.
        \Episciences\AppRegistry::set('appLogger', $logger);

        $db = \Zend_Db_Table_Abstract::getDefaultAdapter();

        if ($db === null) {
            $io->error('Database adapter not initialized.');
            return Command::FAILURE;
        }

        try {
            $this->assertDocumentColumnExists($db);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $params = [
            'docid'    => $input->getOption('docid'),
            'sqlwhere' => $input->getOption('sqlwhere'),
        ];

        $filterMsg = $params['docid'] !== null ? sprintf(' for DOCID %d', (int) $params['docid']) : '';
        $docIds    = $this->findDocIds($db, $params);
        $count     = count($docIds);

        if ($count === 0) {
            $logger->info(sprintf('No papers to process%s.', $filterMsg));
            return Command::SUCCESS;
        }

        $logger->info(sprintf('Papers to process: %d%s. Buffer: %d', $count, $filterMsg, $buffer));

        $totalPages     = (int) ceil($count / $buffer);
        $processedCount = 0;
        $failureCount   = 0;
        $totalBibRefs   = 0;

        $logger->info(sprintf('Total pages: %d', $totalPages));

        $progressBar = null;
        if (!$isJsonOutput) {
            $progressBar = $io->createProgressBar($count);
            $stdoutHandler?->setProgressBar($progressBar);
            $progressBar->start();
        }

        foreach ($this->readPages($db, $docIds, $buffer) as $page => $papers) {
            $logger->info(sprintf('Processing page %d/%d', $page, $totalPages));

            $pageStatements = [];
            $currentRvId    = 0;
            $currentJournal = null;

            foreach ($papers as $values) {
                $rvId = (int) $values['RVID'];

                if ($rvId !== $currentRvId) {
                    $currentRvId    = $rvId;
                    $currentJournal = \Episciences_ReviewsManager::find($currentRvId);

                    if (!$currentJournal instanceof \Episciences_Review) {
                        $logger->warning(sprintf('Journal RVID %d not found — skipping remaining papers for this RVID.', $currentRvId));
                        continue;
                    }

                    $logger->info(sprintf('Journal: %s (RVID %d)', $currentJournal->getCode(), $currentRvId));
                }

                if (!$currentJournal instanceof \Episciences_Review) {
                    continue;
                }

                $docId = (int) $values['DOCID'];

                try {
                    $paper = new \Episciences_Paper($values);
                } catch (\Zend_Db_Statement_Exception $e) {
                    $logger->error(sprintf('[DOCID %d] Paper instantiation failed: %s', $docId, $e->getMessage()));
                    $failureCount++;

                    if (!$isJsonOutput) {
                        $progressBar->advance();
                    }

                    continue;
                }

                if ($shouldUpdateRec) {
                    $paper = $this->processUpdateRecord($paper, $logger);
                }

                if ($shouldNotify) {
                    try {
                        $this->COARNotify($paper, $currentJournal);
                    } catch (\Exception $e) {
                        $logger->error(sprintf('[DOCID %d] COARNotify failed: %s', $docId, $e->getMessage()));
                    }
                }

                try {
                    $paperJson = $paper->toJson();

                    if ($paperJson === null) {
                        $logger->warning(sprintf('[DOCID %d] toJson() returned null — skipped.', $docId));

                        if (!$isJsonOutput) {
                            $progressBar->advance();
                        }

                        continue;
                    }

                    if ($isJsonOutput) {
                        echo $paperJson . PHP_EOL;
                    }

                    $pageStatements[] = $this->buildUpdateStatement($docId, (string) $db->quote($paperJson));
                    $bibRefCount = $this->countBibliographicReferences($paperJson);
                    $totalBibRefs += $bibRefCount;

                    if ($io->isVeryVerbose()) {
                        $logger->info(sprintf('[DOCID %d] JSON generated (%d bibliographic reference(s)).', $docId, $bibRefCount));
                    } else {
                        $logger->info(sprintf('[DOCID %d] JSON generated.', $docId));
                    }

                    $processedCount++;
                } catch (\Zend_Db_Statement_Exception|\JsonException $e) {
                    $logger->error(sprintf('[DOCID %d] toJson() failed: %s', $docId, $e->getMessage()));
                    $failureCount++;
                }

                if (!$isJsonOutput) {
                    $progressBar->advance();
                }
            }

            if (empty($pageStatements)) {
                $logger->info(sprintf('Page %d: nothing to update.', $page));
                continue;
            }

            if ($isDryRun) {
                $logger->info(sprintf('Page %d: dry-run — %d update(s) not executed.', $page, count($pageStatements)));
                continue;
            }

            try {
                $db->beginTransaction();

                foreach ($pageStatements as $sql) {
                    $db->query($sql);
                }

                $db->commit();
                $logger->info(sprintf('Page %d: %d row(s) updated.', $page, count($pageStatements)));
            } catch (\Exception $e) {
                $db->rollBack();
                $logger->error(sprintf('Page %d: transaction failed: %s', $page, $e->getMessage()));
                $failureCount++;
            }
        }

        if (!$isJsonOutput) {
            $progressBar->finish();
            $stdoutHandler?->setProgressBar(null);
            $io->newLine();
        }

        $summary = sprintf(
            'Done. Processed: %d | Failures: %d%s%s',
            $processedCount,
            $failureCount,
            $io->isVeryVerbose() ? sprintf(' | Bibliographic references: %d', $totalBibRefs) : '',
            $isDryRun ? ' (dry-run)' : ''
        );

        $logger->info($summary);

        if (!$isJsonOutput) {
            if ($failureCount > 0) {
                $io->warning($summary);
            } else {
                $io->success($summary);
            }
        }

        return $failureCount > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // Public pure helpers — testable without bootstrap or DB
    // -------------------------------------------------------------------------

    /**
     * Count the number of bibliographic references in a paper's DOCUMENT JSON.
     *
     * @param string|array<string, mixed> $json
     */
    public function countBibliographicReferences(string|array $json): int
    {
        $data = is_string($json) ? json_decode($json, true) : $json;

        if (!is_array($data)) {
            return 0;
        }

        $citation = $data['journal']['journal_article']['citation_list']['citation']
            ?? $data['conference']['conference_paper']['citation_list']['citation']
            ?? $data['body']['journal']['journal_article']['citation_list']['citation']
            ?? $data['body']['conference']['conference_paper']['citation_list']['citation']
            ?? null;

        if ($citation === null || $citation === [] || $citation === '') {
            return 0;
        }

        if (is_array($citation)) {
            if (isset($citation[0])) {
                return count($citation);
            }
            return 1;
        }

        return 0;
    }

    /**
     * Return the ordered list of columns to SELECT from PAPERS.
     * RECORD is always included: Paper::getMetadata() reads it synchronously (no lazy-load),
     * so toJson() needs it present to generate titles, abstracts and other metadata.
     *
     * @return list<string>
     */
    public function buildColumns(): array
    {
        return [
            'DOCID', 'PAPERID', 'DOI', 'RVID', 'VID', 'SID', 'UID',
            'IDENTIFIER', 'STATUS', 'VERSION', 'REPOID', 'TYPE',
            'CONCEPT_IDENTIFIER', 'FLAG', 'WHEN',
            'SUBMISSION_DATE', 'MODIFICATION_DATE', 'PUBLICATION_DATE',
            'RECORD',
        ];
    }

    /**
     * Normalise the --buffer option value.
     * Returns DEFAULT_BUFFER when the value is missing, zero, negative, or non-integer.
     */
    public function validateBuffer(mixed $value): int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        if ($int === false || $int <= 0) {
            return self::DEFAULT_BUFFER;
        }

        return $int;
    }

    /**
     * Build a single UPDATE statement for one DOCID.
     * $quotedJson must already be quoted by the DB adapter.
     */
    public function buildUpdateStatement(int $docId, string $quotedJson): string
    {
        return sprintf(
            'UPDATE `%s` SET `%s` = %s WHERE DOCID = %d;',
            self::TABLE,
            self::DOCUMENT_COL,
            $quotedJson,
            $docId
        );
    }

    /**
     * Docids of the papers to process, by journal.
     * Read once, before any update: the filter may use a column that the command updates (e.g. 'DOCUMENT IS NULL').
     *
     * @param array{docid: mixed, sqlwhere: mixed} $params
     * @return list<int>
     */
    public function findDocIds(\Zend_Db_Adapter_Abstract $db, array $params): array
    {
        $select   = $db->select()->from(T_PAPERS, ['DOCID'])->order(self::PAPERS_ORDER);
        $sqlwhere = $params['sqlwhere'];

        if ($params['docid'] !== null) {
            $select->where('DOCID = ?', (int) $params['docid']);
        } elseif ($sqlwhere !== null && $sqlwhere !== '') {
            $select->where((string) $sqlwhere);
        }

        return array_map('intval', array_values($db->fetchCol($select)));
    }

    /**
     * Reads the papers page by page, without the filter they were selected with. A page is read when it is processed.
     *
     * @param list<int> $docIds
     * @return \Generator<int, list<array<string, mixed>>> rows by page number, from 1
     */
    public function readPages(\Zend_Db_Adapter_Abstract $db, array $docIds, int $buffer): \Generator
    {
        foreach (array_chunk($docIds, max(1, $buffer)) as $index => $pageDocIds) {
            $select = $db->select()
                ->from(T_PAPERS, $this->buildColumns())
                ->where('DOCID IN (?)', $pageDocIds)
                ->order(self::PAPERS_ORDER);

            /** @var list<array<string, mixed>> $papers */
            $papers = $db->fetchAll($select);

            yield $index + 1 => $papers;
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * @throws \RuntimeException when the DOCUMENT column does not exist.
     */
    private function assertDocumentColumnExists(\Zend_Db_Adapter_Abstract $db): void
    {
        $sql    = 'SHOW COLUMNS FROM ' . $db->quoteIdentifier(self::TABLE) . ' LIKE ' . (string) $db->quote(self::DOCUMENT_COL);
        $result = $db->fetchOne($sql);

        if ($result === self::DOCUMENT_COL) {
            return;
        }

        $alter = implode(PHP_EOL, [
            'ALTER TABLE `PAPERS` ADD `DOCUMENT` JSON NULL DEFAULT NULL AFTER `RECORD`;',
            'ALTER TABLE `PAPERS` CHANGE `TYPE` `TYPE` JSON NULL DEFAULT NULL AFTER `REPOID`;',
        ]);

        throw new \RuntimeException(sprintf(
            "Column '%s' not found in table '%s'. Run:%s%s",
            self::DOCUMENT_COL,
            self::TABLE,
            PHP_EOL,
            $alter
        ));
    }

    /**
     * Handle --update-record logic for one paper.
     * For tmp papers (update-only type): propagates the type from the latest non-tmp version.
     * For regular papers: refreshes RECORD from the repository via updateRecordData().
     *
     * @return \Episciences_Paper the paper to build DOCUMENT from: read again when its RECORD was refreshed
     */
    private function processUpdateRecord(\Episciences_Paper $paper, Logger $logger): \Episciences_Paper
    {
        $docId = (int) $paper->getDocid();

        if ($paper->isTmp()) {
            try {
                $previousVersions = $paper->getPreviousVersions(false, false);

                if (empty($previousVersions)) {
                    $logger->warning(sprintf('[DOCID %d] isTmp but no previous versions found — skipped.', $docId));
                    return $paper;
                }

                /** @var \Episciences_Paper $latestRepoVersion */
                $latestRepoVersion = $previousVersions[array_key_first($previousVersions)];
                $latestRepoType    = $latestRepoVersion->getType();

                $needsDefaultTypeTitle =
                    $latestRepoVersion->isPublished()
                    && ($latestRepoType[\Episciences_Paper::TITLE_TYPE] ?? null) === \Episciences_Paper::ARTICLE_TYPE_TITLE;

                $paper->setType(
                    $needsDefaultTypeTitle
                        ? [\Episciences_Paper::TITLE_TYPE => \Episciences_Paper::DEFAULT_TYPE_TITLE]
                        : $latestRepoType
                );

                $paper->save();
                $logger->info(sprintf('[DOCID %d] isTmp: type propagated and saved.', $docId));
            } catch (\Exception $e) {
                $logger->error(sprintf('[DOCID %d] isTmp save failed: %s', $docId, $e->getMessage()));
            }

            return $paper;
        }

        try {
            $failedSteps = [];
            $affected = \Episciences_PapersManager::updateRecordData($paper, $failedSteps, refreshJsonDocument: false, syncAuthors: false); // DOCUMENT rebuilt below

            if ($failedSteps !== []) {
                // Each failure is in the PHP error log, with the step and the exception
                $logger->error(sprintf(
                    '[DOCID %d] RECORD refreshed (%d row(s) affected), failed steps: %s',
                    $docId,
                    $affected,
                    implode(', ', $failedSteps)
                ));
            } else {
                $logger->info(sprintf('[DOCID %d] RECORD refreshed (%d row(s) affected).', $docId, $affected));
            }

            // updateRecordData() writes to the database: this object still holds the previous record
            return \Episciences_PapersManager::get($docId, false) ?: $paper;
        } catch (\Exception $e) {
            $logger->error(sprintf('[DOCID %d] updateRecordData failed: %s', $docId, $e->getMessage()));
        }

        return $paper;
    }

    private function bootstrap(): void
    {
        if (!defined('APPLICATION_PATH')) {
            define('APPLICATION_PATH', realpath(__DIR__ . '/../application'));
        }

        require_once __DIR__ . '/../public/const.php';
        require_once __DIR__ . '/../public/bdd_const.php';

        defineProtocol();
        defineSimpleConstants();
        defineSQLTableConstants();
        defineApplicationConstants();
        defineJournalConstants();

        $libraries = [realpath(APPLICATION_PATH . '/../library')];
        set_include_path(implode(PATH_SEPARATOR, array_merge($libraries, [get_include_path()])));
        require_once 'Zend/Application.php';

        // Do NOT call $application->bootstrap() — APPLICATION_MODULE may be undefined
        // which causes Bootstrap::_initModule() to fail silently.
        $application = new \Zend_Application('production', APPLICATION_PATH . '/configs/application.ini');

        $autoloader = \Zend_Loader_Autoloader::getInstance();
        $autoloader->setFallbackAutoloader(true);

        $db = \Zend_Db::factory('PDO_MYSQL', $application->getOption('resources')['db']['params']);
        \Zend_Db_Table::setDefaultAdapter($db);

        \Zend_Registry::set('metadataSources', \Episciences_Paper_MetaDataSourcesManager::all(false));
        \Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));

        // Episciences_Translation_Plugin::preDispatch() normally registers this, but it
        // never runs here since we skip $application->bootstrap() (see comment above).
        // Without it, Paper::getStatusLabel() logs a "No entry is registered" notice.
        \Zend_Registry::set('Zend_Translate', \Episciences\Translation\TranslatorFactory::create(PATH_TRANSLATION, null, 'auto'));
    }
}
