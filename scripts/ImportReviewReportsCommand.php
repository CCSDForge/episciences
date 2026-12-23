<?php

declare(strict_types=1);

require_once __DIR__ . '/Crossref/BootstrapsCrossrefEnvironment.php';

use Episciences\Crossref\DbDoiDepositRepository;
use Episciences\Crossref\DoiDepositRepository;
use Episciences\Hal\Sword\HalId;
use Episciences\ReviewReport\DepositFormValidator;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\ExistingReportCandidates;
use Episciences\ReviewReport\ExistingReportCheck;
use Episciences\ReviewReport\ExistingReportImporter;
use Episciences\ReviewReport\ExistingReportIssue;
use Episciences\ReviewReport\Hal\HalRecords;
use Episciences\ReviewReport\Hal\ReportRecord;
use Episciences\ReviewReport\Ineligibility;
use Episciences\ReviewReport\PaperReviewers;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReviewReportRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Finds the review reports that are already in HAL, from the linked data of the papers, so that they receive a DOI.
 * Only lists them unless --apply is given: Crossref bills each DOI. The doubtful cases are left to a person, who ties
 * them from the page of the paper.
 */
#[AsCommand(name: 'review-reports:import-existing', description: 'Give a DOI to the review reports of a journal that are already in HAL')]
class ImportReviewReportsCommand extends Command
{
    use BootstrapsCrossrefEnvironment;

    private const string READY = 'ready';
    private const string IMPORTED = 'imported';

    protected function configure(): void
    {
        $this
            ->addOption('rvcode', null, InputOption::VALUE_REQUIRED, 'Journal RV code')
            ->addOption('paperid', null, InputOption::VALUE_REQUIRED, 'Only this paper')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Import the reports found; without it, they are only listed');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rvcode = $input->getOption('rvcode');
        $paperId = $input->getOption('paperid');

        if (!is_string($rvcode) || trim($rvcode) === '') {
            $io->error('Provide --rvcode.');

            return Command::FAILURE;
        }

        if ($paperId !== null && (!is_string($paperId) || !ctype_digit($paperId) || (int)$paperId === 0)) {
            $io->error('--paperid expects a paper ID.');

            return Command::FAILURE;
        }

        $this->bootstrap();
        $journal = $this->findJournal(trim($rvcode));

        if ($journal === null) {
            $io->error(sprintf('No journal "%s".', $rvcode));

            return Command::FAILURE;
        }

        Episciences_Review::setCurrentReviewId($journal->getRvid());
        $refusal = EligibilityPolicy::isEnabled($journal) ? $this->policy()->checkJournal($journal) : Ineligibility::Disabled;

        if ($refusal !== null) {
            $io->error(sprintf('This journal cannot deposit review reports: %s', $refusal->name));

            return Command::FAILURE;
        }

        return $this->importAll($io, $journal, $paperId === null ? null : (int)$paperId, (bool)$input->getOption('apply'));
    }

    protected function bootstrap(): void
    {
        $this->bootstrapCrossrefEnvironment();
    }

    protected function findJournal(string $rvcode): ?Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find($rvcode);

        if (!$journal instanceof Episciences_Review || $journal->getRvid() <= 0) {
            return null;
        }

        $journal->loadSettings();

        return $journal;
    }

    protected function policy(): EligibilityPolicy
    {
        return EligibilityPolicy::create();
    }

    protected function papers(): DoiDepositRepository
    {
        return new DbDoiDepositRepository();
    }

    protected function readTei(HalId $document): ?string
    {
        return HalRecords::read($document);
    }

    /**
     * @return list<string> full names
     */
    protected function reviewerNames(int $paperId): array
    {
        return array_map(static function (int $uid): string {
            $user = new Episciences_User();
            $user->findWithCAS($uid);

            return trim($user->getFirstname() . ' ' . $user->getLastname());
        }, (new PaperReviewers())->uids($paperId));
    }

    private function importAll(SymfonyStyle $io, Episciences_Review $journal, ?int $paperId, bool $apply): int
    {
        $rows = [];
        $accepted = 0;
        $isComplete = true;

        foreach ((new ExistingReportCandidates())->find($journal->getRvid(), $paperId) as $id => $documents) {
            try {
                $result = $this->importOne($journal, $id, $documents, $apply);
            } catch (Throwable $e) {
                $result = sprintf('failed: %s', $e->getMessage());
                $isComplete = false;
            }

            $accepted += in_array($result, [self::READY, self::IMPORTED], true) ? 1 : 0;
            $rows[] = [$id, implode(', ', array_map(static fn(HalId $document): string => $document->toString(), $documents)), $result];
        }

        $io->table(['Paper', 'HAL', 'Result'], $rows);
        $io->writeln($apply
            ? sprintf('%d report(s) imported. review-reports:process registers their DOIs, billed by Crossref.', $accepted)
            : sprintf('%d DOI(s) to register, billed by Crossref. Run again with --apply to import the reports.', $accepted));

        if ($accepted < count($rows)) {
            $io->writeln(sprintf('%d paper(s) set aside: tie their report from the page of the paper if it is the right one.', count($rows) - $accepted));
        }

        return $isComplete ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param non-empty-list<HalId> $documents
     * @return string READY, IMPORTED, or why the paper is set aside
     */
    private function importOne(Episciences_Review $journal, int $paperId, array $documents, bool $apply): string
    {
        $paper = $this->papers()->findPublishedVersion($paperId);

        if ($paper === null) {
            throw new RuntimeException('the published version cannot be read');
        }

        $doiStatus = (string)$this->papers()->findDoiQueue($paperId)?->getDoi_status();
        $ineligibility = $this->policy()->check($journal, $paper, $doiStatus, null);

        if ($ineligibility !== null) {
            return sprintf('set aside: %s', $ineligibility->name);
        }

        if (count($documents) > 1) {
            return 'set aside: several reports';
        }

        $tei = $this->readTei($documents[0]) ?? throw new RuntimeException('HAL does not give this document');
        $record = ReportRecord::fromTei($tei) ?? throw new RuntimeException('the HAL record is incomplete');
        $issues = ExistingReportCheck::issues($record, ExistingReportImporter::titles($paper));

        if ($issues !== []) {
            return sprintf('set aside: %s', implode(', ', array_map(static fn(ExistingReportIssue $issue): string => $issue->reason(), $issues)));
        }

        // Their consent is asked on the page of the paper
        $people = array_map(static fn(ReportAuthor $author): array => $author->toArray(), $record->authors());

        if ((new DepositFormValidator($this->reviewerNames($paperId), new DateTimeImmutable('today')))->validateAuthors($people)['errors'] !== []) {
            return 'set aside: a reviewer of the paper is named';
        }

        if (!$apply) {
            return self::READY;
        }

        $isImported = (new ExistingReportImporter(new ReviewReportRepository()))->import($paper, $journal, $record, $record->authors());

        return $isImported ? self::IMPORTED : 'set aside: the paper or the document already has a report';
    }
}
