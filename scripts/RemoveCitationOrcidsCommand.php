<?php

declare(strict_types=1);

use scripts\Command\AbstractCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remove the ORCID identifiers appended to the author names of the citing works stored in
 * PAPER_CITATIONS ("Cited by"): "Doe, John, 0000-0001-2345-678X" becomes "Doe, John".
 *
 * Companion to the enrichment, which no longer stores them (@see \Episciences\Api\OpenAlexApiClient::formatAuthors()),
 * and to the display, which hides them (@see \Episciences_Paper_Citations_ViewFormatter::removeOrcids()):
 * the same removeOrcids() is applied to the existing rows.
 *
 * PAPERS.DOCUMENT copies the citations under "cited_by": regenerate it for the modified papers
 * with --update-document, or with papers:update-document afterwards.
 *
 * Usage:
 *   php scripts/console.php citations:remove-orcids --dry-run
 *   php scripts/console.php citations:remove-orcids [--docid=123] [--buffer=500] [--update-document]
 */
#[AsCommand(
    name: 'citations:remove-orcids',
    description: 'Remove the ORCID of the authors of the citing works stored in PAPER_CITATIONS ("Cited by").'
)]
class RemoveCitationOrcidsCommand extends AbstractCommand
{
    public const DEFAULT_BUFFER = 500;

    /** Loose MySQL shortlist: rows holding something shaped like an ORCID. removeOrcids() makes the final decision. */
    public const SHORTLIST_REGEXP = '[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9Xx]';

    /** Same flags as Episciences_Paper_Citations_EnrichmentService::persist(), so that only the authors change. */
    private const JSON_ENCODE_FLAGS = JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

    /** DOCIDs per delegated papers:update-document call, to keep the IN () list short. */
    private const DOCUMENT_CHUNK = 1000;

    protected function configure(): void
    {
        $this
            ->addOption('docid', null, InputOption::VALUE_REQUIRED, 'Process only this DOCID.')
            ->addOption('buffer', null, InputOption::VALUE_REQUIRED, 'Number of citation rows loaded per batch.', self::DEFAULT_BUFFER)
            ->addOption('update-document', null, InputOption::VALUE_NONE, 'Regenerate PAPERS.DOCUMENT for the modified papers by delegating to papers:update-document.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would change without writing anything.');
    }

    protected function runLogic(InputInterface $input, OutputInterface $output): int
    {
        $isDryRun = (bool)$input->getOption('dry-run');
        $buffer = $this->validateBuffer($input->getOption('buffer'));
        $docIdOption = $input->getOption('docid');
        $docIdFilter = null;

        if ($docIdOption !== null) {
            $docIdFilter = filter_var($docIdOption, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($docIdFilter === false) {
                $this->io->error('--docid must be a positive integer.');
                return Command::INVALID;
            }
        }

        if ($this->db === null) {
            $this->io->error('Database adapter not initialized.');
            return Command::FAILURE;
        }

        $this->io->title('Removing the ORCID of the citing authors in PAPER_CITATIONS' . ($isDryRun ? ' (dry-run)' : ''));

        ['docIds' => $modifiedDocIds, 'rows' => $modifiedRows, 'failures' => $failures, 'skipped' => $skipped] =
            $this->processRows($this->db, $buffer, $docIdFilter, $isDryRun);

        if (!$isDryRun && $modifiedDocIds !== []) {
            $failures += $this->refreshDocuments($modifiedDocIds, (bool)$input->getOption('update-document'), $output);
        }

        $summary = sprintf(
            '%s: %d citation row(s) of %d paper(s) | Changed meanwhile, skipped: %d | Failures: %d',
            $isDryRun ? 'Would be modified' : 'Modified',
            $modifiedRows,
            count($modifiedDocIds),
            $skipped,
            $failures
        );

        if ($failures > 0) {
            $this->io->warning($summary);
            return Command::FAILURE;
        }

        $this->io->success($summary);
        return Command::SUCCESS;
    }

    /**
     * Clean the shortlisted rows batch by batch.
     *
     * @return array{docIds: list<int>, rows: int, failures: int, skipped: int}
     */
    private function processRows(Zend_Db_Adapter_Abstract $db, int $buffer, ?int $docIdFilter, bool $isDryRun): array
    {
        $docIds = [];
        $modifiedRows = 0;
        $failures = 0;
        $skipped = 0;
        $lastId = 0;

        // Keyset pagination: a cleaned row leaves the shortlist, an OFFSET would skip rows
        do {
            $rows = $db->fetchAll($this->buildBatchQuery($db, $lastId, $buffer, $docIdFilter));

            if ($rows === []) {
                break;
            }

            $lastId = (int)$rows[array_key_last($rows)]['id'];
            $batch = $this->computeUpdates($rows);
            $failures += count($batch['invalid']);

            foreach ($batch['invalid'] as $id) {
                $this->logger->error(sprintf('[citation id %d] invalid JSON: left as is.', $id));
            }

            if ($batch['updates'] === []) {
                continue;
            }

            if ($isDryRun) {
                $modifiedRows += count($batch['updates']);
                $docIds = array_merge($docIds, array_column($batch['updates'], 'docid'));
                continue;
            }

            $writtenIds = $this->writeBatch($db, $batch['updates'], $lastId);

            if ($writtenIds === null) {
                $failures += count($batch['updates']);
                continue;
            }

            $written = array_intersect_key($batch['updates'], array_flip($writtenIds));
            $modifiedRows += count($written);
            $skipped += count($batch['updates']) - count($written);
            $docIds = array_merge($docIds, array_column($written, 'docid'));
        } while (count($rows) === $buffer);

        return [
            'docIds' => array_values(array_unique($docIds)),
            'rows' => $modifiedRows,
            'failures' => $failures,
            'skipped' => $skipped,
        ];
    }

    /**
     * Remove the ORCID from the authors of a batch of PAPER_CITATIONS rows.
     *
     * @param array<int, array<string, mixed>> $rows rows holding id, docid and citation
     * @return array{updates: array<int, array{docid: int, citation: string, original: string}>, invalid: list<int>}
     *         new and original citation JSON by row id, and the ids whose JSON could not be decoded
     */
    public function computeUpdates(array $rows): array
    {
        $updates = [];
        $invalid = [];

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $original = (string)($row['citation'] ?? '');

            try {
                $cleaned = $this->cleanCitationJson($original);
            } catch (JsonException) {
                $invalid[] = $id;
                continue;
            }

            if ($cleaned !== null) {
                $updates[$id] = ['docid' => (int)$row['docid'], 'citation' => $cleaned, 'original' => $original];
            }
        }

        return ['updates' => $updates, 'invalid' => $invalid];
    }

    /**
     * Remove the ORCID from the "author" field of every citing work of a citation JSON.
     *
     * @return string|null the new JSON, or null when no author held an ORCID
     * @throws JsonException
     */
    public function cleanCitationJson(string $json): ?string
    {
        $citations = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($citations)) {
            return null;
        }

        $changed = false;

        foreach ($citations as $key => $citation) {
            if (!is_array($citation) || !is_string($citation['author'] ?? null)) {
                continue;
            }

            $author = Episciences_Paper_Citations_ViewFormatter::removeOrcids($citation['author']);

            if ($author !== $citation['author']) {
                $citations[$key]['author'] = $author;
                $changed = true;
            }
        }

        return $changed ? json_encode($citations, self::JSON_ENCODE_FLAGS) : null;
    }

    /**
     * Normalize the --buffer option value: DEFAULT_BUFFER when missing, zero, negative or non-integer.
     */
    public function validateBuffer(mixed $value): int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int <= 0) ? self::DEFAULT_BUFFER : $int;
    }

    /**
     * Write a batch in one transaction. A row is only rewritten if its citation JSON is still the one read:
     * a row rewritten meanwhile (enrichment:citations) is left as is, its new JSON is not overwritten.
     * The DOCIDs of the written rows are logged with each batch, so that PAPERS.DOCUMENT can be
     * regenerated for them even if a later batch stops the command.
     *
     * @param array<int, array{docid: int, citation: string, original: string}> $updates
     * @return list<int>|null ids of the rewritten rows, null when the transaction failed
     */
    private function writeBatch(Zend_Db_Adapter_Abstract $db, array $updates, int $lastId): ?array
    {
        $writtenIds = [];

        try {
            $db->beginTransaction();

            foreach ($updates as $id => $update) {
                $affected = $db->update(
                    T_PAPER_CITATIONS,
                    ['citation' => $update['citation']],
                    ['id = ?' => $id, 'citation = ?' => $update['original']]
                );

                if ($affected > 0) {
                    $writtenIds[] = $id;
                } else {
                    $this->logger->warning(sprintf('[citation id %d] changed since it was read: left as is.', $id));
                }
            }

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            $this->logger->error(sprintf('Batch up to id %d: transaction failed: %s', $lastId, $e->getMessage()));
            return null;
        }

        $docIds = array_unique(array_map(static fn(int $id): int => $updates[$id]['docid'], $writtenIds));
        $this->logger->info(sprintf(
            '%d citation row(s) cleaned, up to id %d, DOCID: %s',
            count($writtenIds),
            $lastId,
            implode(',', $docIds)
        ));

        return $writtenIds;
    }

    /**
     * Regenerate PAPERS.DOCUMENT ("cited_by") for the modified papers, or tell how to do it.
     *
     * @param list<int> $docIds
     * @return int number of failed chunks
     */
    private function refreshDocuments(array $docIds, bool $shouldUpdate, OutputInterface $output): int
    {
        if (!$shouldUpdate) {
            // A re-run cannot catch up: the cleaned rows no longer match the shortlist
            $docIdList = implode(',', $docIds);
            $this->logger->warning(sprintf('PAPERS.DOCUMENT not regenerated, DOCID: %s', $docIdList));
            $this->io->warning(sprintf(
                "PAPERS.DOCUMENT still holds the ORCID under \"cited_by\" for %d paper(s). Run:\n  php scripts/console.php papers:update-document --sqlwhere='DOCID IN (%s)'",
                count($docIds),
                count($docIds) <= 50 ? $docIdList : '... see the DOCID list in ' . $this->logFile
            ));
            return 0;
        }

        try {
            $command = $this->getApplication()?->find('papers:update-document');
        } catch (Throwable $e) {
            $command = null;
            $this->logger->error('papers:update-document not found: ' . $e->getMessage());
        }

        if ($command === null) {
            $this->logger->error(sprintf('PAPERS.DOCUMENT not regenerated, DOCID: %s', implode(',', $docIds)));
            return 1;
        }

        $failures = 0;

        foreach (array_chunk($docIds, self::DOCUMENT_CHUNK) as $index => $chunk) {
            $sqlwhere = sprintf('DOCID IN (%s)', implode(',', $chunk));

            try {
                $exitCode = $command->run(new ArrayInput(['--sqlwhere' => $sqlwhere]), $output);
            } catch (Throwable $e) {
                $this->logger->error(sprintf('papers:update-document failed for %s: %s', $sqlwhere, $e->getMessage()));
                $failures++;
                continue;
            }

            if ($exitCode !== Command::SUCCESS) {
                $this->logger->error(sprintf('papers:update-document exited with code %d for %s.', $exitCode, $sqlwhere));
                $failures++;
            }
        }

        return $failures;
    }

    private function buildBatchQuery(Zend_Db_Adapter_Abstract $db, int $afterId, int $buffer, ?int $docId): Zend_Db_Select
    {
        $query = $db->select()
            ->from(T_PAPER_CITATIONS, ['id', 'docid', 'citation'])
            ->where('id > ?', $afterId)
            ->where('citation REGEXP ?', self::SHORTLIST_REGEXP)
            ->order('id ASC')
            ->limit($buffer);

        if ($docId !== null) {
            $query->where('docid = ?', $docId);
        }

        return $query;
    }
}
