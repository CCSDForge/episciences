<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences\Hal\Sword\SwordAuthenticationException;
use Episciences\Hal\Sword\SwordUnavailableException;
use Episciences_Review;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the steps one after the other on the reports of a journal: a report leaving a step is taken by the next ones
 * in the same run. A failure on a report does not stop the other ones.
 */
final readonly class ReportProcessor
{
    /**
     * @param list<ProcessingStep> $steps
     */
    public function __construct(private array $steps, private LoggerInterface $logger)
    {
    }

    /**
     * @return int number of failures
     */
    public function process(Episciences_Review $journal, bool $dryRun): int
    {
        $failures = 0;

        foreach ($this->steps as $step) {
            $failures += $this->runStep($step, $journal, $dryRun);
        }

        return $failures;
    }

    private function runStep(ProcessingStep $step, Episciences_Review $journal, bool $dryRun): int
    {
        $failures = 0;

        foreach ($step->pending($journal->getRvid()) as $report) {
            try {
                $failures += $step->process($report, $journal, $dryRun) ? 0 : 1;
            } catch (SwordUnavailableException | SwordAuthenticationException $e) {
                // The answer would be the same for the other reports
                $this->logger->error(sprintf('HAL cannot be queried, next try at the next run: %s', $e->getMessage()));

                return $failures + 1;
            } catch (Throwable $e) {
                $failures++;
                $this->logger->error(
                    sprintf('Review report of paper #%d: %s: %s', $report->paperId, $e::class, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }

        return $failures;
    }
}
