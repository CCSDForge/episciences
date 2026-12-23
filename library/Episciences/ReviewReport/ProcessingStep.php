<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Episciences_Review;
use Throwable;

/**
 * Something done for the reports of a journal once they are deposited (review-reports:process command)
 */
interface ProcessingStep
{
    /**
     * @return list<ReviewReport> reports this step has to process
     */
    public function pending(int $rvid): array;

    /**
     * @param bool $dryRun nothing is written, no mail is sent
     * @return bool false when the report needs someone's attention: the reason is logged by the step
     * @throws Throwable the report stays as it is, for the next run
     */
    public function process(ReviewReport $report, Episciences_Review $journal, bool $dryRun): bool;
}
