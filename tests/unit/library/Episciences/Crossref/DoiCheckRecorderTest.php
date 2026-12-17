<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Api\CrossrefDiagnosticResult;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiDepositOperation;
use Episciences_Paper_DoiQueue;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CrossrefTestFixtures.php';
require_once __DIR__ . '/InMemoryDoiDepositRepository.php';

final class DoiCheckRecorderTest extends TestCase
{
    private TestHandler $logs;
    private InMemoryDoiDepositRepository $repository;

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
        $this->repository = new InMemoryDoiDepositRepository(null, null);
    }

    private function record(string $currentStatus, CrossrefDiagnosticResult $result, bool $dryRun = false): string|false|null
    {
        return (new DoiCheckRecorder($this->repository, new Logger('test', [$this->logs])))
            ->record(CrossrefTestFixtures::PAPER_ID, CrossrefTestFixtures::DOI, $currentStatus, $result, $dryRun);
    }

    private static function diagnosticResult(string $doiStatus, string $doiMsg = '', bool $doiFound = true, string $batchStatus = 'completed'): CrossrefDiagnosticResult
    {
        return new CrossrefDiagnosticResult($batchStatus, $doiFound, $doiStatus, $doiMsg, 0, 0, 0);
    }

    /** @return iterable<string, array{string}> */
    public static function pendingStatuses(): iterable
    {
        yield 'registration' => [Episciences_Paper_DoiQueue::STATUS_REQUESTED];
        yield 'update' => [Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING];
    }

    /** @dataProvider pendingStatuses */
    public function testAnAcceptedDepositMakesTheDoiPublicAndClearsTheLastError(string $currentStatus): void
    {
        $status = $this->record($currentStatus, self::diagnosticResult('Success', 'Successfully added'));

        self::assertSame(Episciences_Paper_DoiQueue::STATUS_PUBLIC, $status);
        self::assertSame([[CrossrefTestFixtures::PAPER_ID, $currentStatus, Episciences_Paper_DoiQueue::STATUS_PUBLIC]], $this->repository->transitions);
        self::assertSame([['last_error' => null]], $this->repository->trackings);
    }

    public function testARejectedRegistrationFails(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('Failure', 'Invalid ISSN'));

        self::assertSame(Episciences_Paper_DoiQueue::STATUS_FAILED, $status);
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_REQUESTED, Episciences_Paper_DoiQueue::STATUS_FAILED]],
            $this->repository->transitions
        );
        self::assertSame([['last_error' => 'Invalid ISSN', 'last_deposit_hash' => null]], $this->repository->trackings);
        self::assertTrue($this->logs->hasErrorThatContains('Paper #42: deposit rejected by Crossref, DOI status is now failed: Invalid ISSN'));
        self::assertTrue(DoiCheckRecorder::isRejection($status));
    }

    public function testARejectedUpdateFailsWithoutLosingTheRegistration(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING, self::diagnosticResult('Failure', 'Timestamp too old'));

        self::assertSame(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED, $status);
        self::assertSame([['last_error' => 'Timestamp too old', 'last_deposit_hash' => null]], $this->repository->trackings);
        self::assertTrue($this->logs->hasErrorThatContains('DOI status is now update-failed: Timestamp too old'));
        self::assertTrue(DoiCheckRecorder::isRejection($status));
        // The journal still sees a registered DOI
        self::assertSame(Episciences_Paper_DoiQueue::STATUS_PUBLIC, Episciences_Paper_DoiQueue::getJournalDisplayStatus($status));
    }

    public function testADoiMissingFromTheAnswerLeavesTheStatusUnchanged(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('', doiFound: false));

        self::assertNull($status);
        self::assertSame([], $this->repository->transitions);
        self::assertTrue($this->logs->hasWarningThatContains('not found in the Crossref answer'));
    }

    public function testABatchNotProcessedYetLeavesTheStatusUnchanged(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('', doiFound: false, batchStatus: 'queued'));

        self::assertNull($status);
        self::assertSame([], $this->repository->transitions);
    }

    public function testAnotherRecordStatusLeavesTheStatusUnchanged(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('Warning', 'Possible duplicate'));

        self::assertNull($status);
        self::assertSame([], $this->repository->transitions);
    }

    public function testDryRunWritesNothing(): void
    {
        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('Failure', 'Invalid ISSN'), dryRun: true);

        self::assertSame(Episciences_Paper_DoiQueue::STATUS_FAILED, $status);
        self::assertSame([], $this->repository->transitions);
        self::assertTrue(
            $this->logs->hasErrorThatContains('[dry-run] Paper #42: deposit rejected by Crossref, DOI status would become failed: Invalid ISSN'),
            'A rejection needs a fix, also when found in dry-run mode'
        );
    }

    public function testOnlyTheFailedStatusesAreRejections(): void
    {
        self::assertFalse(DoiCheckRecorder::isRejection(null));
        self::assertFalse(DoiCheckRecorder::isRejection(Episciences_Paper_DoiQueue::STATUS_PUBLIC));
        self::assertTrue(DoiCheckRecorder::isRejection(Episciences_Paper_DoiQueue::STATUS_FAILED));
        self::assertTrue(DoiCheckRecorder::isRejection(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED));
    }

    public function testAStatusChangedByAnotherProcessIsReported(): void
    {
        $this->repository->transitionSucceeds = false;

        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('Success'));

        self::assertFalse($status);
        self::assertTrue($this->logs->hasErrorThatContains('not saved'));
    }

    public function testARejectionThatCannotBeSavedIsReported(): void
    {
        $this->repository->transitionSucceeds = false;

        $status = $this->record(Episciences_Paper_DoiQueue::STATUS_REQUESTED, self::diagnosticResult('Failure', 'Invalid ISSN'));

        self::assertFalse($status);
        self::assertTrue($this->logs->hasErrorThatContains('"requested" -> "failed" not saved'));
    }

    public function testAFailedDepositIsSentAgainWithTheMatchingOperation(): void
    {
        self::assertSame(DoiDepositOperation::RegistrationRetry, DoiDepositOperation::retryOf(Episciences_Paper_DoiQueue::STATUS_FAILED));
        self::assertSame(DoiDepositOperation::Update, DoiDepositOperation::retryOf(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED));
        self::assertNull(DoiDepositOperation::retryOf(Episciences_Paper_DoiQueue::STATUS_REQUESTED));
    }
}
