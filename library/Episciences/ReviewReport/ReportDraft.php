<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * What a user sends to HAL for a paper: stored with the report before the deposit
 */
final readonly class ReportDraft
{
    /**
     * @param int $uid user who deposits the report
     * @param array<array-key, mixed> $metadata
     * @param array<array-key, mixed> $consents
     * @param string $fileName name of the PDF in the directory of the paper
     * @param string $reportDate Y-m-d
     */
    public function __construct(
        public int $docId,
        public int $uid,
        public array $metadata,
        public array $consents,
        public string $fileName,
        public string $reportDate,
    ) {
    }
}
