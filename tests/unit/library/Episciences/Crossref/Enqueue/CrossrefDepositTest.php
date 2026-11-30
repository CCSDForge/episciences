<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref\Enqueue;

use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;

require_once __DIR__ . '/../../Messenger/Enqueue/SpyMessageBus.php';
require_once __DIR__ . '/../../Messenger/Enqueue/SpyEnqueueFailureStore.php';
require_once __DIR__ . '/../../Messenger/Enqueue/RestoresStaticQueuePort.php';

/**
 * DOI.AUTO_UPDATE_ENABLED is not set in the test configuration: public/bdd_const.php
 * defines DOI_AUTO_UPDATE_ENABLED as false.
 */
final class CrossrefDepositTest extends TestCase
{
    use RestoresStaticQueuePort;

    protected function setUp(): void
    {
        $this->captureStaticQueuePort(CrossrefDeposit::class);
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
    }

    public function testAutomaticUpdatesAreOffByDefault(): void
    {
        self::assertFalse(CrossrefEnvironment::autoUpdateEnabled());
    }

    public function testNothingIsQueuedWhenAutomaticUpdatesAreOff(): void
    {
        $bus = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($bus, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));

        CrossrefDeposit::enqueueUpdate(42);

        self::assertSame([], $bus->dispatched);
    }
}
