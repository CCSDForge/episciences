<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref\Messenger;

use DateTimeInterface;
use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\AutoUpdateResolver;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiUpdater;
use Episciences\Crossref\Messenger\Handler\UpdateDoiMetadataMessageHandler;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;
use Episciences_Review;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;
use unit\library\Episciences\Crossref\InMemoryDoiDepositRepository;

require_once __DIR__ . '/../CrossrefTestFixtures.php';
require_once __DIR__ . '/../InMemoryDoiDepositRepository.php';

final class UpdateDoiMetadataMessageHandlerTest extends TestCase
{
    private const DEPOSIT_URL = 'https://deposit.example/servlet/deposit';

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
     */
    private function handler(
        InMemoryDoiDepositRepository $repository,
        array $responses = [],
        bool $enabled = true,
        string $xml = ''
    ): UpdateDoiMetadataMessageHandler {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sentRequests));
        $logger = new Logger('test', [$this->logs]);
        $client = new CrossrefSubmissionApiClient(
            new Client(['handler' => $stack]),
            $logger,
            self::DEPOSIT_URL,
            'https://deposit-test.example/servlet/deposit',
            'https://query.example',
            'https://query-test.example',
            'login',
            'password'
        );
        $xml = $xml !== '' ? $xml : CrossrefTestFixtures::depositXml();
        $updater = new DoiUpdater(
            $client,
            $repository,
            $logger,
            true,
            static fn(Episciences_Paper $paper, DateTimeInterface $at): string => $xml
        );
        $resolver = new AutoUpdateResolver(
            $repository,
            new DoiDepositGuard(),
            true,
            static fn(int $rvid): Episciences_Review => CrossrefTestFixtures::journal()
        );

        return new UpdateDoiMetadataMessageHandler($updater, $resolver, static fn(): bool => $enabled, $logger);
    }

    private function repository(string $status, ?string $lastHash = null): InMemoryDoiDepositRepository
    {
        $doiQueue = CrossrefTestFixtures::doiQueue($status);
        $doiQueue->setLast_deposit_hash($lastHash);

        return new InMemoryDoiDepositRepository($doiQueue, CrossrefTestFixtures::publishedPaper());
    }

    private function message(): UpdateDoiMetadataMessage
    {
        return new UpdateDoiMetadataMessage(CrossrefTestFixtures::PAPER_ID);
    }

    public function testAPublicDoiIsSentAsAnUpdate(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        ($this->handler($repository, [new Response(200)]))($this->message());

        self::assertCount(1, $this->sentRequests);
        self::assertSame(self::DEPOSIT_URL, (string) $this->sentRequests[0]['request']->getUri());
        self::assertSame(
            [[CrossrefTestFixtures::PAPER_ID, Episciences_Paper_DoiQueue::STATUS_PUBLIC, Episciences_Paper_DoiQueue::STATUS_UPDATE_PENDING]],
            $repository->transitions
        );
        self::assertSame('update', $repository->loggedDeposits[0]['operation']);
        self::assertSame('queue', $repository->loggedDeposits[0]['origin']);
    }

    public function testNothingIsSentWhenAutomaticUpdatesAreOff(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);

        ($this->handler($repository, [new Response(200)], false))($this->message());

        self::assertSame([], $this->sentRequests);
        self::assertSame([], $repository->transitions);
        self::assertTrue($this->logs->hasInfoThatContains('automatic Crossref updates are off'));
    }

    public function testARegistrationIsNeverSentFromTheQueue(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_ASSIGNED);

        ($this->handler($repository, [new Response(200)]))($this->message());

        self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
        self::assertSame([], $repository->transitions);
        self::assertTrue($this->logs->hasInfoThatContains('no automatic Crossref update'));
    }

    public function testAFailedRegistrationIsNeverSentFromTheQueue(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_FAILED);

        ($this->handler($repository, [new Response(200)]))($this->message());

        self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
    }

    public function testADepositIdenticalToTheLastOneIsNotSent(): void
    {
        $repository = $this->repository(
            Episciences_Paper_DoiQueue::STATUS_PUBLIC,
            (new \Episciences\Crossref\CrossrefXmlInspector())->depositHash(CrossrefTestFixtures::depositXml())
        );

        ($this->handler($repository, [new Response(200)]))($this->message());

        self::assertSame([], $this->sentRequests);
        self::assertSame([], $repository->transitions);
    }

    public function testAnHttpErrorIsRetried(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_UPDATE_FAILED);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Crossref update of ' . CrossrefTestFixtures::DOI . ' not sent');

        try {
            ($this->handler($repository, [new Response(503)]))($this->message());
        } finally {
            self::assertSame([], $repository->transitions);
        }
    }

    public function testAnInvalidXmlGoesStraightToTheFailureTransport(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);
        $xmlForAnotherDoi = CrossrefTestFixtures::depositXml(['10.12345/jtest.43']);

        $this->expectException(UnrecoverableMessageHandlingException::class);

        try {
            ($this->handler($repository, [new Response(200)], true, $xmlForAnotherDoi))($this->message());
        } finally {
            self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
        }
    }

    public function testAPaperLockedByAnotherProcessIsRetried(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);
        $repository->lockAvailable = false;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('another process');

        try {
            ($this->handler($repository, [new Response(200)]))($this->message());
        } finally {
            self::assertSame([], $this->sentRequests, 'no request may reach Crossref');
        }
    }

    public function testADepositSentButNotRecordedIsNotRetried(): void
    {
        $repository = $this->repository(Episciences_Paper_DoiQueue::STATUS_PUBLIC);
        $repository->transitionSucceeds = false;

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->expectExceptionMessage('reconcile it by hand');

        try {
            ($this->handler($repository, [new Response(200)]))($this->message());
        } finally {
            self::assertCount(1, $this->sentRequests);
        }
    }
}
