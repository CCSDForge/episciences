<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref\Enqueue;

use Episciences\AppRegistry;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use Zend_Db_Table_Abstract;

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
        CrossrefDeposit::setEnabled(null);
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

    public function testEligiblePaperIsQueuedWhenAutomaticUpdatesAreOn(): void
    {
        $bus = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($bus, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);

        CrossrefDeposit::enqueueUpdate(42);

        self::assertCount(1, $bus->dispatched);
        self::assertInstanceOf(UpdateDoiMetadataMessage::class, $bus->dispatched[0]);
        self::assertSame(42, $bus->dispatched[0]->paperId);
    }

    /**
     * The facade is called right after a metadata change is saved: a queue that cannot be
     * built must be logged, never break the action that triggered the update.
     */
    public function testAQueuePortThatCannotBeBuiltIsLoggedWithoutThrowing(): void
    {
        $defaultAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        $hadLogger = AppRegistry::isRegistered('appLogger');
        $previousLogger = $hadLogger ? AppRegistry::get('appLogger') : null;
        $handler = new TestHandler();

        CrossrefDeposit::setPort(null);
        CrossrefDeposit::setEnabled(true);
        Zend_Db_Table_Abstract::setDefaultAdapter(null);
        AppRegistry::set('appLogger', new Logger('test', [$handler]));

        try {
            CrossrefDeposit::enqueueUpdate(42);
        } finally {
            Zend_Db_Table_Abstract::setDefaultAdapter($defaultAdapter);
            if ($hadLogger) {
                AppRegistry::set('appLogger', $previousLogger);
            } else {
                AppRegistry::getInstance()->offsetUnset('appLogger');
            }
        }

        self::assertTrue($handler->hasErrorThatContains('Could not build the Crossref deposit queue port'));
    }

    public function testTheConfigurationIsReadAgainOnceTheOverrideIsRemoved(): void
    {
        $bus = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($bus, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);
        CrossrefDeposit::setEnabled(null);

        CrossrefDeposit::enqueueUpdate(42);

        self::assertSame([], $bus->dispatched);
    }
}
