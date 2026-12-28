<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Repository;

use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\SubmissionState;
use PHPUnit\Framework\Assert;

/**
 * Moves a QUEUED check to a running state through the real transitions, for the tests of the repository and of the
 * handlers.
 */
trait ChecksInState
{
    protected static function advance(SubmissionRepository $checks, int $id, SubmissionState $state, string $submissionId, string $pdfId): void
    {
        $steps = [
            SubmissionState::CREATING->value => static fn(): bool => $checks->markCreating($id),
            SubmissionState::CREATED->value => static fn(): bool => $checks->markCreated($id, $submissionId),
            SubmissionState::UPLOADED->value => static fn(): bool => $checks->markUploaded($id),
            SubmissionState::REPORT_REQUESTED->value => static fn(): bool => $checks->markReportRequested($id),
            SubmissionState::PDF_REQUESTED->value => static fn(): bool => $checks->markPdfRequested($id, $pdfId),
        ];

        foreach ($steps as $target => $step) {
            if ($checks->get($id)->state === $state) {
                break;
            }

            Assert::assertTrue($step(), 'Transition to ' . $target);
        }

        Assert::assertSame($state, $checks->get($id)->state);
    }
}
