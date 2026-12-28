<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use DateTimeInterface;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\CrossrefXmlInspector;
use Episciences\Crossref\DoiDepositOperation;
use Episciences\Crossref\DoiSubmitStatus;
use Episciences\Crossref\DoiUpdater;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/CrossrefTestFixtures.php';
require_once __DIR__ . '/InMemoryDoiDepositRepository.php';

final class DoiUpdaterTest extends TestCase
{
    private const DEPOSIT_URL = 'https://deposit.example/servlet/deposit';
    private const DEPOSIT_TEST_URL = 'https://deposit-test.example/servlet/deposit';

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sentRequests = [];
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->sentRequests = [];
        $this->logs = new TestHandler();
    }

    /**
     * @param list<Response|\Throwable> $responses
     * @param (\Closure(Episciences_Paper, DateTimeInterface): string)|null $xmlBuilder
     */
    private function updater(
        InMemoryDoiDepositRepository $repository,
        array $responses = [],
        ?\Closure $xmlBuilder = null,
        bool $hasCredentials = true
    ): DoiUpdater {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sentRequests));
        $logger = new Logger('test', [$this->logs]);

        $client = new CrossrefSubmissionApiClient(
            new Client(['handler' => $stack]),
            $logger,
            self::DEPOSIT_URL,
            self::DEPOSIT_TEST_URL,
            'https://query.example',
            'https://query-test.example',
            'login',
            'password'
        );

        return new DoiUpdater(
            $client,
            $repository,
            $logger,
            $hasCredentials,
            $xmlBuilder ?? static fn(Episciences_Paper $paper, DateTimeInterface $at): string => CrossrefTestFixtures::depositXml()
        );
    }

    private function repository(string $status = Episciences_Paper_DoiQueue::STATUS_ASSIGNED): InMemoryDoiDepositRepository
    {
        return new InMemoryDoiDepositRepository(
            CrossrefTestFixtures::doiQueue($status),
            CrossrefTestFixtures::publishedPaper()
        );
    }

    private function submit(DoiUpdater $updater, DoiDepositOperation $operation = DoiDepositOperation::Registration, bool $dryRun = false): \Episciences\Crossref\DoiSubmitResult
    {
        return $updater->submit(
            CrossrefTestFixtures::journal(),
            CrossrefTestFixtures::PAPER_ID,
            CrossrefTestFixtures::DOI,
            $operation,
            $dryRun,
            'cli'
        );
    }

    public function testRegistrationPostsTheXmlAndMovesTheStatusToRequested(): void
    {
        $repository = $this->repository();

        $result = $this->submit($this->updater($repository, [new Response(200, [], 'queued')]));

        self::assertSame(DoiSubmitStatus::Submitted, $result->status);
        self::assertCount(1, $this->sentRequests);
        $request = $this->sentRequests[0]['request'];
        self::assertSame(self::DEPOSIT_URL, (string) $request->getUri());
        $body = (string) $request->getBody();
        self::assertStringContainsString('filename="jtest-42.xml"', $body);
        self::assertStringContainsString('<doi>' . CrossrefTestFixtures::DOI . '</doi>', $body);
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_ASSIGNED, Episciences_Paper_DoiQueue::STATUS_REQUESTED]],
            $repository->transitions
        );
        self::assertSame('registration', $repository->loggedDeposits[0]['operation']);
        self::assertSame(CrossrefTestFixtures::DOI, $repository->loggedDeposits[0]['doi']);
        self::assertSame('cli', $repository->loggedDeposits[0]['origin']);
        self::assertSame($result->xmlHash, $repository->loggedDeposits[0]['hash']);
    }

    public function testUpdateMovesThePublicStatusToUpdatePending(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertTrue($result->isSubmitted());
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_PUBLIC, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING]],
            $repository->transitions
        );
    }

    public function testTheHashOfTheDepositSentIsSavedWithTheStatus(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertNotNull($result->xmlHash);
        self::assertSame([['last_deposit_hash' => $result->xmlHash]], $repository->trackings);
    }

    public function testARegistrationRetryMovesTheFailedStatusBackToRequested(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_FAILED);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::RegistrationRetry);

        self::assertTrue($result->isSubmitted());
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_FAILED, Episciences_Paper_DoiQueue::STATUS_REQUESTED]],
            $repository->transitions
        );
        self::assertSame('registration-retry', $repository->loggedDeposits[0]['operation']);
    }

    public function testAnUpdateMovesTheUpdateFailedStatusBackToUpdatePending(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertTrue($result->isSubmitted());
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING]],
            $repository->transitions
        );
    }

    public function testAFailedRegistrationIsNotSentAgainByAPlainRegistration(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_FAILED);

        $result = $this->submit($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testAFailedRegistrationIsNeverSentAsAnUpdate(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_FAILED);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testARegistrationRetryIsRefusedForARegisteredDoi(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::RegistrationRetry);

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testDryRunUsesTheTestApiAndWritesNothing(): void
    {
        $repository = $this->repository();

        $result = $this->submit($this->updater($repository, [new Response(200)]), dryRun: true);

        self::assertTrue($result->isSubmitted());
        self::assertSame(self::DEPOSIT_TEST_URL, (string) $this->sentRequests[0]['request']->getUri());
        self::assertSame([], $repository->transitions);
        self::assertSame([], $repository->loggedDeposits);
    }

    public function testTheXmlIsBuiltFromThePublishedVersionAtSendingTime(): void
    {
        $repository = $this->repository();
        $received = null;
        $builder = static function (Episciences_Paper $paper, DateTimeInterface $at) use (&$received): string {
            $received = [$paper, $at];
            return CrossrefTestFixtures::depositXml();
        };

        $before = new \DateTimeImmutable('-1 second');
        $this->submit($this->updater($repository, [new Response(200)], $builder));

        self::assertSame($repository->publishedVersion, $received[0]);
        self::assertGreaterThanOrEqual($before, $received[1]);
    }

    public function testARefusedPaperSendsNothing(): void
    {
        $repository = $this->repository();
        $repository->publishedVersion = null;

        $result = $this->submit($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        self::assertStringContainsString('no published version', $result->message);
        $this->assertNothingSent($repository);
        self::assertTrue($this->logs->hasErrorThatContains('deposit refused, nothing sent to Crossref'));
    }

    public function testMissingCredentialsSendNothing(): void
    {
        $repository = $this->repository();

        $result = $this->submit($this->updater($repository, [new Response(200)], hasCredentials: false));

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testTheXmlBuilderIsNotCalledWhenThePaperIsRefused(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);
        $builder = static function (): string {
            throw new RuntimeException('must not be called: Export::getCrossref() creates a DOI when there is none');
        };

        $result = $this->submit($this->updater($repository, [new Response(200)], $builder));

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testAFailingXmlBuilderSendsNothing(): void
    {
        $repository = $this->repository();
        $builder = static function (): string {
            throw new RuntimeException('view rendering failed');
        };

        $result = $this->submit($this->updater($repository, [new Response(200)], $builder));

        self::assertSame(DoiSubmitStatus::InvalidXml, $result->status);
        $this->assertNothingSent($repository);
        self::assertTrue($this->logs->hasErrorThatContains('view rendering failed'));
    }

    public function testAnXmlForAnotherDoiSendsNothing(): void
    {
        $repository = $this->repository();
        $builder = static fn(): string => CrossrefTestFixtures::depositXml(['10.12345/jtest.43']);

        $result = $this->submit($this->updater($repository, [new Response(200)], $builder));

        self::assertSame(DoiSubmitStatus::InvalidXml, $result->status);
        self::assertStringContainsString('differs from the expected DOI', $result->message);
        $this->assertNothingSent($repository);
    }

    public function testAnHttpErrorLeavesTheStatusUnchanged(): void
    {
        $repository = $this->repository();

        $result = $this->submit($this->updater($repository, [new Response(500, [], 'down')]));

        self::assertSame(DoiSubmitStatus::HttpError, $result->status);
        self::assertCount(1, $this->sentRequests);
        self::assertSame([], $repository->transitions);
        self::assertSame([], $repository->loggedDeposits);
    }

    public function testAnUpdateIsHeldBackWhenTheReferencesAreUnavailable(): void
    {
        $repository = $this->repositoryWithoutReferences(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertSame(DoiSubmitStatus::ReferencesUnavailable, $result->status);
        $this->assertNothingSent($repository);
    }

    public function testARegistrationIsSentWhenTheReferencesAreUnavailable(): void
    {
        $repository = $this->repositoryWithoutReferences(Episciences_Paper_DoiQueue::STATUS_ASSIGNED);

        self::assertTrue($this->submit($this->updater($repository, [new Response(200)]))->isSubmitted());
    }

    private function repositoryWithoutReferences(string $status): InMemoryDoiDepositRepository
    {
        $paper = CrossrefTestFixtures::publishedPaper();
        (new \ReflectionProperty(Episciences_Paper::class, 'bibRefUnavailable'))->setValue($paper, true);

        return new InMemoryDoiDepositRepository(CrossrefTestFixtures::doiQueue($status), $paper);
    }

    public function testAStatusThatCannotBeSavedIsReportedAsSentNotRecorded(): void
    {
        $repository = $this->repository();
        $repository->transitionSucceeds = false;

        $result = $this->submit($this->updater($repository, [new Response(200)]));

        // Crossref has the deposit, but the paper keeps its former status: neither a plain
        // success nor an unsent failure, so the operator reconciles it before the next run.
        self::assertSame(DoiSubmitStatus::SentNotRecorded, $result->status);
        self::assertFalse($result->isSubmitted());
        self::assertTrue($result->isSentNotRecorded());
        self::assertCount(1, $this->sentRequests);
        self::assertTrue($this->logs->hasCriticalThatContains('was not saved'));
    }

    public function testAPaperLockedByAnotherProcessSendsNothing(): void
    {
        $repository = $this->repository();
        $repository->lockAvailable = false;

        $result = $this->submit($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Busy, $result->status);
        self::assertStringContainsString('another process', $result->message);
        self::assertSame(['acquire'], $repository->lockCalls);
        $this->assertNothingSent($repository);
    }

    public function testTheLockIsHeldUntilTheStatusIsRecorded(): void
    {
        $repository = $this->repository();

        $this->submit($this->updater($repository, [new Response(200)]));

        self::assertSame(['acquire', 'release'], $repository->lockCalls);
        self::assertCount(1, $repository->transitions);
    }

    public function testTheLockIsReleasedWhenThePaperIsRefused(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        $result = $this->submit($this->updater($repository));

        self::assertSame(DoiSubmitStatus::Refused, $result->status);
        self::assertSame(['acquire', 'release'], $repository->lockCalls);
    }

    private function assertNothingSent(InMemoryDoiDepositRepository $repository): void
    {
        self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
        self::assertSame([], $repository->transitions);
        self::assertSame([], $repository->loggedDeposits);
    }

    private function repositoryWithLastHash(string $status, ?string $lastHash): InMemoryDoiDepositRepository
    {
        $doiQueue = CrossrefTestFixtures::doiQueue($status);
        $doiQueue->setLast_deposit_hash($lastHash);

        return new InMemoryDoiDepositRepository($doiQueue, CrossrefTestFixtures::publishedPaper());
    }

    private function submitSkippingUnchanged(DoiUpdater $updater): \Episciences\Crossref\DoiSubmitResult
    {
        return $updater->submit(
            CrossrefTestFixtures::journal(),
            CrossrefTestFixtures::PAPER_ID,
            CrossrefTestFixtures::DOI,
            DoiDepositOperation::Update,
            false,
            'queue',
            true
        );
    }

    public function testADepositIdenticalToTheLastOneSentIsSkippedWhenAsked(): void
    {
        // Same metadata, later <timestamp>: the hash ignores the timestamp and the batch ID
        $lastHash = (new CrossrefXmlInspector())->depositHash(CrossrefTestFixtures::depositXml(timestamp: '20250101000000000'));
        $repository = $this->repositoryWithLastHash(Episciences_Paper_DoiQueue::STATUS_PUBLIC, $lastHash);

        $result = $this->submitSkippingUnchanged($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Unchanged, $result->status);
        self::assertSame($lastHash, $result->xmlHash);
        self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
        self::assertSame([], $repository->transitions);
        self::assertSame([], $repository->loggedDeposits);
    }

    public function testADepositWithOtherMetadataIsSentWhenSkippingUnchanged(): void
    {
        $repository = $this->repositoryWithLastHash(Episciences_Paper_DoiQueue::STATUS_PUBLIC, str_repeat('a', 64));

        $result = $this->submitSkippingUnchanged($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Submitted, $result->status);
        self::assertCount(1, $this->sentRequests);
        self::assertSame([['last_deposit_hash' => $result->xmlHash]], $repository->trackings);
        self::assertSame('queue', $repository->loggedDeposits[0]['origin']);
    }

    public function testADepositWithoutAPreviousHashIsSentWhenSkippingUnchanged(): void
    {
        $repository = $this->repositoryWithLastHash(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED, null);

        $result = $this->submitSkippingUnchanged($this->updater($repository, [new Response(200)]));

        self::assertSame(DoiSubmitStatus::Submitted, $result->status);
        self::assertCount(1, $this->sentRequests);
    }

    public function testTheConsoleCommandSendsAnIdenticalDepositAnyway(): void
    {
        $lastHash = (new CrossrefXmlInspector())->depositHash(CrossrefTestFixtures::depositXml());
        $repository = $this->repositoryWithLastHash(Episciences_Paper_DoiQueue::STATUS_PUBLIC, $lastHash);

        $result = $this->submit($this->updater($repository, [new Response(200)]), DoiDepositOperation::Update);

        self::assertSame(DoiSubmitStatus::Submitted, $result->status);
        self::assertCount(1, $this->sentRequests);
    }
}
