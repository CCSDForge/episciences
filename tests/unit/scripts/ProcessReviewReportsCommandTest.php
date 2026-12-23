<?php

declare(strict_types=1);

namespace unit\scripts;

use Closure;
use Episciences\ReviewReport\ProcessingStep;
use Episciences\ReviewReport\ReportProcessor;
use Episciences\ReviewReport\ReviewReport;
use Episciences_Review;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessReviewReportsCommand;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use unit\library\Episciences\ReviewReport\ReviewReportFixtures;

require_once __DIR__ . '/../../../scripts/ProcessReviewReportsCommand.php';
require_once __DIR__ . '/../library/Episciences/ReviewReport/ReviewReportFixtures.php';

/**
 * Options, journals and summary of the command; the steps are tested by ReportProcessorTest
 */
final class ProcessReviewReportsCommandTest extends TestCase
{
    private const CODES = ['unknown-report-a', 'unknown-report-b'];

    private int $currentReviewId = 0;

    protected function setUp(): void
    {
        $this->currentReviewId = Episciences_Review::getCurrentReviewId();
    }

    protected function tearDown(): void
    {
        Episciences_Review::setCurrentReviewId($this->currentReviewId);

        foreach (self::CODES as $code) {
            @unlink(CACHE_PATH_METADATA . $code . '/review_reports_process.lock');
            @rmdir(CACHE_PATH_METADATA . $code);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidOptions')]
    public function testASingleTargetIsRequired(array $options): void
    {
        $tester = new CommandTester($this->command([]));

        self::assertSame(Command::FAILURE, $tester->execute($options));
        self::assertStringContainsString('Provide either', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'none' => [[]];
        yield 'both' => [['--all' => true, '--rvcode' => 'x']];
    }

    public function testAnUnknownJournalIsAnError(): void
    {
        self::assertSame(Command::FAILURE, (new CommandTester($this->command([])))->execute(['--rvcode' => 'unknown']));
    }

    public function testAJournalThatDisabledTheDepositsIsProcessed(): void
    {
        $processed = [];
        $tester = new CommandTester($this->command([self::journal(0)], static function (ReviewReport $report, Episciences_Review $journal, bool $dryRun) use (&$processed): bool {
            $processed[] = [$journal->getCode(), $dryRun];

            return true;
        }));

        self::assertSame(Command::SUCCESS, $tester->execute(['--rvcode' => self::CODES[0], '--dry-run' => true]));
        self::assertSame([[self::CODES[0], true]], $processed);
    }

    public function testAFailingJournalDoesNotStopTheNextOnes(): void
    {
        $processed = [];
        $tester = new CommandTester($this->command([self::journal(0), self::journal(1)], static function (ReviewReport $report, Episciences_Review $journal) use (&$processed): bool {
            $processed[] = $journal->getCode();

            return $journal->getCode() === self::CODES[1] ? true : throw new RuntimeException('broken');
        }));

        self::assertSame(Command::FAILURE, $tester->execute(['--all' => true]));
        self::assertSame(self::CODES, $processed);
    }

    public function testThePapersToUpdateByHandAreListed(): void
    {
        $tester = new CommandTester($this->command([self::journal(0)], null));

        self::assertSame(Command::SUCCESS, $tester->execute(['--all' => true]));
        self::assertStringContainsString('doi:manage --rvcode=unknown-report-a --update --paperid=999310', $tester->getDisplay());
    }

    public function testAJournalBeingProcessedIsSkipped(): void
    {
        $directory = CACHE_PATH_METADATA . self::CODES[0];
        @mkdir($directory, 0755, true);
        $lock = fopen($directory . '/review_reports_process.lock', 'c');
        self::assertIsResource($lock);
        flock($lock, LOCK_EX);

        $tester = new CommandTester($this->command([self::journal(0)], static fn(): never => self::fail('processed twice')));

        self::assertSame(Command::FAILURE, $tester->execute(['--all' => true]));
        fclose($lock);
    }

    private static function journal(int $index): Episciences_Review
    {
        $journal = new Episciences_Review();
        $journal->setRvid(999990 + $index);
        $journal->setCode(self::CODES[$index]);

        return $journal;
    }

    /**
     * @param list<Episciences_Review> $journals
     * @param (Closure(ReviewReport, Episciences_Review, bool): bool)|null $process null to report a manual update
     */
    private function command(array $journals, ?Closure $process = null): ProcessReviewReportsCommand
    {
        return new class ($journals, $process) extends ProcessReviewReportsCommand {
            /**
             * @param list<Episciences_Review> $journals
             */
            public function __construct(private readonly array $journals, private readonly ?Closure $process)
            {
                parent::__construct();
            }

            protected function bootstrap(): void
            {
            }

            protected function hasJournalConstants(): bool
            {
                return false;
            }

            protected function findJournal(int|string $identifier): ?Episciences_Review
            {
                return $this->journals[0] ?? null;
            }

            protected function journalsInProgress(): array
            {
                return $this->journals;
            }

            protected function createLogger(SymfonyStyle $io): Logger
            {
                return new Logger('test', [new NullHandler()]);
            }

            protected function createProcessor(LoggerInterface $logger): ReportProcessor
            {
                $manual = $this->addManualUpdate($logger);
                $process = $this->process ?? static function (ReviewReport $report, Episciences_Review $journal) use ($manual): bool {
                    $manual($journal->getCode(), $report->paperId);

                    return true;
                };

                return new ReportProcessor([new class ($process) implements ProcessingStep {
                    public function __construct(private readonly Closure $process)
                    {
                    }

                    public function pending(int $rvid): array
                    {
                        return [ReviewReport::fromRow(ReviewReportFixtures::row())];
                    }

                    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool
                    {
                        return ($this->process)($report, $journal, $dryRun);
                    }
                }], $logger);
            }
        };
    }
}
