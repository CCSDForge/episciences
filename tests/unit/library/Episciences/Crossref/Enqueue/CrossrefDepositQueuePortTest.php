<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref\Enqueue;

use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;

require_once __DIR__ . '/../../Messenger/Enqueue/SpyMessageBus.php';
require_once __DIR__ . '/../../Messenger/Enqueue/SpyEnqueueFailureStore.php';

final class CrossrefDepositQueuePortTest extends TestCase
{
    private SpyMessageBus $bus;

    protected function setUp(): void
    {
        $this->bus = new SpyMessageBus();
    }

    private function port(\Closure $isEligible, ?Logger $logger = null): CrossrefDepositQueuePort
    {
        return new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->bus, new SpyEnqueueFailureStore()),
            $isEligible,
            $logger
        );
    }

    public function testAnEligiblePaperIsQueued(): void
    {
        $this->port(static fn(int $paperId): bool => true)->enqueueUpdate(42);

        self::assertCount(1, $this->bus->dispatched);
        self::assertInstanceOf(UpdateDoiMetadataMessage::class, $this->bus->dispatched[0]);
        self::assertSame(42, $this->bus->dispatched[0]->paperId);
    }

    public function testAPaperNotEligibleIsNotQueued(): void
    {
        $this->port(static fn(int $paperId): bool => false)->enqueueUpdate(42);

        self::assertSame([], $this->bus->dispatched);
    }

    public function testAPaperIsQueuedOnceByPortInstance(): void
    {
        $checks = 0;
        $port = $this->port(static function (int $paperId) use (&$checks): bool {
            $checks++;
            return true;
        });

        $port->enqueueUpdate(42);
        $port->enqueueUpdate(42);
        $port->enqueueUpdate(43);

        self::assertCount(2, $this->bus->dispatched);
        self::assertSame(2, $checks);
    }

    public function testANonPositivePaperIdIsIgnored(): void
    {
        $this->port(static fn(int $paperId): bool => true)->enqueueUpdate(0);

        self::assertSame([], $this->bus->dispatched);
    }

    public function testAFailingEligibilityCheckIsLoggedAndThePaperIsQueuedForTheWorkerToCheck(): void
    {
        $logs = new TestHandler();
        $port = $this->port(
            static fn(int $paperId): bool => throw new RuntimeException('database unavailable'),
            new Logger('test', [$logs])
        );

        $port->enqueueUpdate(42);

        self::assertCount(1, $this->bus->dispatched);
        self::assertSame(42, $this->bus->dispatched[0]->paperId);
        self::assertTrue($logs->hasWarningThatContains('database unavailable'));
    }

    public function testAPaperNotEligibleIsCheckedAgainAtItsNextChange(): void
    {
        $eligible = false;
        $port = $this->port(static function (int $paperId) use (&$eligible): bool {
            return $eligible;
        });

        $port->enqueueUpdate(42);
        $eligible = true;
        $port->enqueueUpdate(42);

        self::assertCount(1, $this->bus->dispatched);
    }
}
