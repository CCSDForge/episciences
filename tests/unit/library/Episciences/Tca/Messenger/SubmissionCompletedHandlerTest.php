<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Messenger;

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Exception\SubmissionNotReadyException;
use Episciences\Tca\FeatureDiscovery;
use Episciences\Tca\Messenger\Handler\SubmissionCompletedHandler;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @covers \Episciences\Tca\Messenger\Handler\SubmissionCompletedHandler
 * @covers \Episciences\Tca\Messenger\Handler\AbstractTcaHandler
 * @covers \Episciences\Tca\Messenger\Message\SubmissionCompletedMessage
 */
final class SubmissionCompletedHandlerTest extends HandlerTestCase
{
    public function testRequestsTheReportExcludingThePreviousVersions(): void
    {
        $previous = $this->checkInState(SubmissionState::PDF_REQUESTED, 5000, 'previous-version');
        self::assertTrue($this->checks()->markComplete($previous, 'pdf-1', 'tca/report.pdf'));
        $failed = $this->checkInState(SubmissionState::CREATED, 5001, 'failed-version');
        $this->checks()->markError($failed, 'PROCESSING_ERROR');
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $eventId = $this->events()->record('SUBMISSION_COMPLETE', self::SUBMISSION_ID, '{"id":1}')->id;
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(202));

        $this->handle($this->completed(['SIMILARITY', 'VIEWER'], $eventId));

        self::assertSame(['GET /api/v1/features-enabled', 'PUT /api/v1/submissions/' . self::SUBMISSION_ID . '/similarity'], $this->calls());
        $body = json_decode($this->sentBodies[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['previous-version'], $body['generation_settings']['submission_auto_excludes']);
        self::assertTrue($body['view_settings']['exclude_preprints']);
        self::assertFalse($body['indexing_settings']['add_to_index'], 'a journal that never saved its settings keeps the defaults');
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId));
        self::assertSame('PROCESSED', $this->eventStatus($eventId));
    }

    public function testTheReportFollowsTheSettingsOfTheJournalOfTheCheck(): void
    {
        $this->journalSetting(3, JournalSettings::EXCLUDE_PREPRINTS, '0');
        $this->journalSetting(3, JournalSettings::EXCLUDE_SMALL_MATCHES, '12');
        $this->journalSetting(3, JournalSettings::ADD_TO_INDEX, '1');
        $this->journalSetting(4, JournalSettings::EXCLUDE_QUOTES, '0');
        $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(202));

        $this->handle($this->completed());

        $body = json_decode($this->sentBodies[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['exclude_preprints' => false, 'exclude_bibliography' => true, 'exclude_quotes' => true, 'exclude_small_matches' => 12],
            $body['view_settings']
        );
        self::assertTrue($body['indexing_settings']['add_to_index']);
    }

    public function testASubmissionDeletedForWantOfManuscriptIsNotExcluded(): void
    {
        $withoutManuscript = $this->checkInState(SubmissionState::CREATED, 5000, 'deleted-submission');
        $this->checks()->markError($withoutManuscript, 'MANUSCRIPT_UNAVAILABLE');
        $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(202));

        $this->handle($this->completed());

        $body = json_decode($this->sentBodies[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('submission_auto_excludes', $body['generation_settings']);
    }

    public function testAnEventOfAPurgedCheckIsDeleted(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->checks()->markPurged($checkId, self::SUBMISSION_ID);
        $eventId = $this->events()->record('SUBMISSION_COMPLETE', self::SUBMISSION_ID, '{"id":4}')->id;

        $this->handle(new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE', null, ['SIMILARITY'], $eventId));

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::PURGED, $this->stateOf($checkId));
        self::assertSame('0', (string)$this->db()->fetchOne('SELECT COUNT(*) FROM tca_webhook_events WHERE id = ?', [$eventId]));
    }

    public function testKeepsOnlyTheLicensedRepositories(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $license = self::licenseJson(['similarity' => ['generation_settings' => ['search_repositories' => ['INTERNET', 'CROSSREF']]]]);
        $this->turnitinAnswers(new Response(200, [], $license), new Response(202));

        $this->handle($this->completed());

        $body = json_decode($this->sentBodies[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['INTERNET', 'CROSSREF'], $body['generation_settings']['search_repositories']);
        self::assertTrue($this->logs()->hasWarningThatContains('does not cover'));
    }

    public function testTheWebhookMayOvertakeTheWorker(): void
    {
        $checkId = $this->checkInState(SubmissionState::CREATED);
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(202));

        $this->handle($this->completed());

        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId));
    }

    public function testRecordsTheTurnitinErrorCode(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $this->handle(new SubmissionCompletedMessage(self::SUBMISSION_ID, 'ERROR', 'TOO_LITTLE_TEXT'));

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::ERROR, $this->stateOf($checkId));
        self::assertSame('TOO_LITTLE_TEXT', $this->checks()->get($checkId)->errorCode);
    }

    /** Seen on the sandbox: a code Turnitin does not document, after a 500 on the upload. */
    public function testLogsACheckEndedInErrorForTheSupport(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $this->handle(new SubmissionCompletedMessage(self::SUBMISSION_ID, 'ERROR', 'Internal Server Error'));
        // Event sent again: the check is already closed, nothing more is logged
        $this->handle(new SubmissionCompletedMessage(self::SUBMISSION_ID, 'ERROR', 'Internal Server Error'));

        $warnings = array_values(array_filter(
            $this->logs()->getRecords(),
            static fn(LogRecord $record): bool => $record->message === 'Turnitin check ended in error'
        ));
        self::assertCount(1, $warnings);
        self::assertSame(Level::Warning, $warnings[0]->level);
        self::assertSame(
            ['error_code' => 'InternalServerError', 'check_id' => $checkId, 'docid' => 5678, 'submission_id' => self::SUBMISSION_ID, 'state' => 'ERROR'],
            $warnings[0]->context
        );
    }

    public function testASubmissionWithoutTheSimilarityCapabilityEndsInError(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $this->handle($this->completed(['INDEX']));

        self::assertSame([], $this->calls());
        self::assertSame('PROCESSING_ERROR', $this->checks()->get($checkId)->errorCode);
    }

    public function testASubmissionStillProcessingChangesNothing(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $this->handle(new SubmissionCompletedMessage(self::SUBMISSION_ID, 'PROCESSING'));

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
    }

    public function testAnEventAlreadyHandledIsOnlyAcknowledged(): void
    {
        $checkId = $this->checkInState(SubmissionState::REPORT_REQUESTED);
        $eventId = $this->events()->record('SUBMISSION_COMPLETE', self::SUBMISSION_ID, '{"id":2}')->id;

        $this->handle($this->completed(['SIMILARITY'], $eventId));

        self::assertSame([], $this->calls());
        self::assertSame(SubmissionState::REPORT_REQUESTED, $this->stateOf($checkId));
        self::assertSame('PROCESSED', $this->eventStatus($eventId));
    }

    public function testAnEventOfAnUnknownSubmissionIsIgnored(): void
    {
        $eventId = $this->events()->record('SUBMISSION_COMPLETE', 'other', '{"id":3}')->id;

        $this->handle(new SubmissionCompletedMessage('other', 'COMPLETE', null, ['SIMILARITY'], $eventId));

        self::assertSame([], $this->calls());
        self::assertSame('IGNORED', $this->eventStatus($eventId));
    }

    public function testAReportRequestedTooEarlyIsRetriedByMessenger(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(409));

        try {
            $this->handle($this->completed());
            self::fail('The 409 must reach Messenger.');
        } catch (SubmissionNotReadyException) {
        }

        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));
    }

    public function testARefusedReportRequestBlocksTheCheck(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);
        $this->turnitinAnswers(new Response(200, [], self::licenseJson()), new Response(400));

        $this->handle($this->completed());

        self::assertSame(SubmissionState::FAILED, $this->stateOf($checkId));
        self::assertSame('PUT /submissions/{id}/similarity: HTTP 400', $this->checks()->get($checkId)->lastError);
    }

    public function testDefersTheMessageInMaintenanceMode(): void
    {
        $this->checkInState(SubmissionState::UPLOADED);
        $this->maintenance()->turnOn();

        $this->handle($this->completed());

        self::assertSame([], $this->calls());
        self::assertCount(1, $this->bus()->dispatched);
    }

    /** @param list<string> $capabilities */
    private function completed(array $capabilities = ['SIMILARITY'], ?int $eventId = null): SubmissionCompletedMessage
    {
        return new SubmissionCompletedMessage(self::SUBMISSION_ID, 'COMPLETE', null, $capabilities, $eventId);
    }

    private function handle(SubmissionCompletedMessage $message): void
    {
        $context = $this->context();
        $features = new FeatureDiscovery($context->client, new ArrayAdapter(0, false), new Logger('tca', [$this->logs()]));
        (new SubmissionCompletedHandler($context, $features, new JournalSettingsRepository($this->db())))($message);
    }
}
