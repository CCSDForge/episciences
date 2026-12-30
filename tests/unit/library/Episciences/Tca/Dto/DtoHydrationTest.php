<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Dto;

use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Dto\PdfStatus;
use Episciences\Tca\Dto\SimilarityReport;
use Episciences\Tca\Dto\SimilarityStatus;
use Episciences\Tca\Dto\Submission;
use Episciences\Tca\Dto\SubmissionErrorCode;
use Episciences\Tca\Dto\SubmissionStatus;
use Episciences\Tca\Dto\Webhook;
use Episciences\Tca\Dto\WebhookEventType;
use Episciences\Tca\Request\SimilarityRequest;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Tca\TcaTestTrait;

/**
 * Hydration of the DTOs from documented payloads, and robustness against what Turnitin may add (spec §3.7).
 *
 * @covers \Episciences\Tca\Dto\Submission
 * @covers \Episciences\Tca\Dto\SubmissionStatus
 * @covers \Episciences\Tca\Dto\SubmissionErrorCode
 * @covers \Episciences\Tca\Dto\SimilarityReport
 * @covers \Episciences\Tca\Dto\SimilarityStatus
 * @covers \Episciences\Tca\Dto\TopMatch
 * @covers \Episciences\Tca\Dto\FeaturesEnabled
 * @covers \Episciences\Tca\Dto\Webhook
 * @covers \Episciences\Tca\Dto\WebhookEventType
 * @covers \Episciences\Tca\Dto\PdfStatus
 */
final class DtoHydrationTest extends TestCase
{
    use TcaTestTrait;

    public function testHydratesASubmissionCompleteWebhookBody(): void
    {
        $submission = Submission::fromPayload(Payload::fromJson(<<<'JSON'
            {"id":"e884f478-9757-41c7-80da-37b94ebb2838","owner":"42","title":"Essay","status":"COMPLETE",
             "content_type":"application/pdf","page_count":3,"word_count":145,"character_count":760,
             "created_time":"2017-08-30T22:13:41Z","capabilities":["INDEX","VIEWER","SIMILARITY"],
             "metadata":{"custom":"{\"paperid\":1234,\"docid\":5678,\"rvcode\":\"jtcam\"}"}}
            JSON));

        self::assertSame('e884f478-9757-41c7-80da-37b94ebb2838', $submission->id);
        self::assertSame(SubmissionStatus::COMPLETE, $submission->status);
        self::assertSame(3, $submission->pageCount);
        self::assertSame(145, $submission->wordCount);
        self::assertSame('2017-08-30', $submission->createdTime?->format('Y-m-d'));
        self::assertSame('{"paperid":1234,"docid":5678,"rvcode":"jtcam"}', $submission->custom);
        self::assertSame(['INDEX', 'VIEWER', 'SIMILARITY'], $submission->capabilities);
        self::assertTrue($submission->canGenerateReport());
        self::assertNull($submission->knownErrorCode());
    }

    public function testACompleteSubmissionWithoutTheSimilarityCapabilityCannotHaveAReport(): void
    {
        $submission = Submission::fromPayload(Payload::fromJson('{"id":"s1","status":"COMPLETE","capabilities":["INDEX"]}'));

        self::assertFalse($submission->canGenerateReport());
    }

    public function testCountersStayNullBeforeCompletion(): void
    {
        $submission = Submission::fromPayload(Payload::fromJson('{"id":"s1","status":"CREATED","created_time":"2017-11-06T01:42:56.017Z"}'));

        self::assertSame(SubmissionStatus::CREATED, $submission->status);
        self::assertNull($submission->pageCount);
        self::assertNull($submission->wordCount);
        self::assertNull($submission->custom);
    }

    public function testAnUnknownStatusAndUnknownFieldsDoNotFail(): void
    {
        $submission = Submission::fromPayload(Payload::fromJson('{"id":"s1","status":"QUARANTINED","brand_new_field":{"x":1}}'));

        self::assertSame(SubmissionStatus::UNKNOWN, $submission->status);
    }

    public function testASubmissionWithoutIdIsInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Submission::fromPayload(Payload::fromJson('{"status":"COMPLETE"}'));
    }

    /**
     * @dataProvider errorCodeProvider
     */
    public function testMapsEveryDocumentedErrorCode(string $code): void
    {
        $submission = Submission::fromPayload(new Payload(['id' => 's1', 'status' => 'ERROR', 'error_code' => $code]));

        self::assertSame($code, $submission->errorCode);
        self::assertSame(SubmissionErrorCode::from($code), $submission->knownErrorCode());
    }

    /** @return array<string, array{string}> */
    public static function errorCodeProvider(): array
    {
        $codes = [];

        foreach (SubmissionErrorCode::cases() as $case) {
            $codes[$case->value] = [$case->value];
        }

        return $codes;
    }

    public function testAnUnknownErrorCodeIsKeptAndHandledAsAProcessingError(): void
    {
        $submission = Submission::fromPayload(new Payload(['id' => 's1', 'status' => 'ERROR', 'error_code' => 'NEW_CODE']));

        self::assertSame('NEW_CODE', $submission->errorCode);
        self::assertSame(SubmissionErrorCode::PROCESSING_ERROR, $submission->knownErrorCode());
    }

    public function testHydratesASimilarityCompleteWebhookBody(): void
    {
        $report = SimilarityReport::fromPayload(Payload::fromJson(<<<'JSON'
            {"submission_id":"e884f478","overall_match_percentage":15,"internet_match_percentage":12.5,
             "publication_match_percentage":10,"submitted_works_match_percentage":null,"status":"COMPLETE",
             "time_requested":"2017-11-06T19:14:31.828Z","time_generated":"2017-11-06T19:14:45.993Z",
             "top_source_largest_matched_word_count":193,
             "top_matches":[{"percentage":100.0,"submission_id":"883fbb3a","source_type":"SUBMITTED_WORK",
               "matched_word_count_total":598,"submitted_date":"2021-05-05","institution_name":"Test Tenant",
               "name":"Test Tenant on 2021-05-05","new_field":true}],
             "metadata":{"custom":"{\"docid\":5678}"}}
            JSON));

        self::assertTrue($report->isComplete());
        self::assertSame(15.0, $report->overallMatchPercentage);
        self::assertSame(12.5, $report->internetMatchPercentage);
        self::assertNull($report->submittedWorksMatchPercentage);
        self::assertSame(193, $report->topSourceLargestMatchedWordCount);
        self::assertSame('2017-11-06T19:14:45', $report->timeGenerated?->format('Y-m-d\TH:i:s'));
        self::assertSame('{"docid":5678}', $report->custom);
        self::assertCount(1, $report->topMatches);
        self::assertSame([
            'percentage' => 100.0,
            'submission_id' => '883fbb3a',
            'source_type' => 'SUBMITTED_WORK',
            'matched_word_count_total' => 598,
            'submitted_date' => '2021-05-05',
            'institution_name' => 'Test Tenant',
            'name' => 'Test Tenant on 2021-05-05',
        ], $report->topMatches[0]->toArray());
    }

    public function testAReportStillProcessingHasNoScores(): void
    {
        $report = SimilarityReport::fromPayload(Payload::fromJson('{"submission_id":"s1","status":"PROCESSING"}'));

        self::assertFalse($report->isComplete());
        self::assertSame(SimilarityStatus::PROCESSING, $report->status);
        self::assertNull($report->overallMatchPercentage);
        self::assertSame([], $report->topMatches);
    }

    public function testAnUnknownReportStatusDoesNotFail(): void
    {
        $report = SimilarityReport::fromPayload(Payload::fromJson('{"submission_id":"s1","status":"REGENERATING"}'));

        self::assertSame(SimilarityStatus::UNKNOWN, $report->status);
    }

    public function testHydratesTheSandboxFeatures(): void
    {
        $features = FeaturesEnabled::fromPayload(Payload::fromJson(self::licenseJson(['similarity' => ['view_settings' => ['exclude_methods' => false]]])));

        self::assertFalse($features->requireEula);
        self::assertSame('Crossref', $features->productName);
        self::assertSame(['CORE_API', 'NATIVE'], $features->accessOptions);
        self::assertTrue($features->supportsRepository('CROSSREF_POSTED_CONTENT'));
        self::assertFalse($features->supportsRepository('SOMETHING_ELSE'));
        self::assertTrue($features->supportsViewSetting('exclude_preprints'));
        self::assertFalse($features->supportsViewSetting('exclude_methods'));
        self::assertFalse($features->supportsViewSetting('exclude_unknown'));
    }

    public function testListsWhatTheLicenseDoesNotCover(): void
    {
        $features = FeaturesEnabled::fromPayload(Payload::fromJson('{"similarity":{"generation_settings":{"search_repositories":["INTERNET","CROSSREF"]},"view_settings":{"exclude_bibliography":true,"exclude_quotes":true,"exclude_preprints":false}}}'));

        self::assertSame(
            ['repository PUBLICATION', 'repository CROSSREF_POSTED_CONTENT', 'repository SUBMITTED_WORK', 'exclude_preprints', 'exclude_small_matches'],
            $features->unsupportedOptions(new SimilarityRequest())
        );
    }

    public function testNothingIsUnsupportedUnderTheFullLicense(): void
    {
        self::assertSame([], FeaturesEnabled::fromPayload(Payload::fromJson(self::licenseJson()))->unsupportedOptions(new SimilarityRequest()));
    }

    public function testAMissingEulaFlagIsReadAsRequired(): void
    {
        self::assertTrue(FeaturesEnabled::fromPayload(Payload::fromJson('{}'))->requireEula);
    }

    public function testHydratesAWebhook(): void
    {
        $webhook = Webhook::fromPayload(Payload::fromJson(<<<'JSON'
            {"id":"f3852140","url":"https://manager.episciences.org/tca/webhook","description":"Episciences",
             "created_time":"2017-10-19T16:08:00.908Z","event_types":["SIMILARITY_COMPLETE","SUBMISSION_COMPLETE","FUTURE_EVENT"],
             "allow_insecure":false}
            JSON));

        self::assertSame('https://manager.episciences.org/tca/webhook', $webhook->url);
        self::assertTrue($webhook->subscribesTo(WebhookEventType::SUBMISSION_COMPLETE));
        self::assertFalse($webhook->subscribesTo(WebhookEventType::PDF_STATUS));
        self::assertContains('FUTURE_EVENT', $webhook->eventTypes);
    }

    public function testEnumsFallBackOnUnknownValues(): void
    {
        self::assertSame(WebhookEventType::UNKNOWN, WebhookEventType::fromApi('NEW_EVENT'));
        self::assertSame(WebhookEventType::UNKNOWN, WebhookEventType::fromApi(null));
        self::assertSame(PdfStatus::UNKNOWN, PdfStatus::fromApi('QUEUED'));
        self::assertSame(PdfStatus::SUCCESS, PdfStatus::fromApi('SUCCESS'));
    }

    public function testTheWebhookSubscribesToThreeEvents(): void
    {
        self::assertSame(
            [WebhookEventType::SUBMISSION_COMPLETE, WebhookEventType::SIMILARITY_COMPLETE, WebhookEventType::PDF_STATUS],
            WebhookEventType::subscribed()
        );
    }
}
