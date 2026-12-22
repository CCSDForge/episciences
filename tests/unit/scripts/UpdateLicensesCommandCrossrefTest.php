<?php

declare(strict_types=1);

namespace unit\scripts;

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Crossref\Enqueue\CrossrefDepositQueuePort;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences_Paper;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use unit\library\Episciences\Messenger\Enqueue\RestoresStaticQueuePort;
use unit\library\Episciences\Messenger\Enqueue\SpyEnqueueFailureStore;
use unit\library\Episciences\Messenger\Enqueue\SpyMessageBus;
use unit\modules\support\RecordingDbAdapter;
use UpdateLicensesCommand;

require_once __DIR__ . '/../../../scripts/Command/Bootstrapper.php';
require_once __DIR__ . '/../../../scripts/Command/AbstractCommand.php';
require_once __DIR__ . '/../../../scripts/UpdateLicensesCommand.php';
require_once __DIR__ . '/../library/Episciences/Messenger/Enqueue/SpyMessageBus.php';
require_once __DIR__ . '/../library/Episciences/Messenger/Enqueue/SpyEnqueueFailureStore.php';
require_once __DIR__ . '/../library/Episciences/Messenger/Enqueue/RestoresStaticQueuePort.php';

/**
 * The license is part of the Crossref metadata: once the license codes are saved, the published
 * papers whose code changed are queued for a Crossref metadata update.
 */
final class UpdateLicensesCommandCrossrefTest extends TestCase
{
    use RestoresStaticQueuePort;

    private SpyMessageBus $crossrefQueue;
    private RecordingDbAdapter $db;

    protected function setUp(): void
    {
        $this->captureStaticQueuePort(CrossrefDeposit::class);
        $this->crossrefQueue = new SpyMessageBus();
        CrossrefDeposit::setPort(new CrossrefDepositQueuePort(
            new BoundedRetryDispatcher($this->crossrefQueue, new SpyEnqueueFailureStore()),
            static fn(int $paperId): bool => true
        ));
        CrossrefDeposit::setEnabled(true);
        $this->db = new RecordingDbAdapter();
    }

    protected function tearDown(): void
    {
        $this->restoreStaticQueuePort(CrossrefDeposit::class);
        CrossrefDeposit::setEnabled(null);
    }

    /**
     * @param list<int> $docIds
     */
    private function enqueueCrossrefUpdates(array $docIds): void
    {
        $command = new UpdateLicensesCommand();
        (new ReflectionProperty($command, 'db'))->setValue($command, $this->db);
        (new ReflectionMethod($command, 'enqueueCrossrefUpdates'))->invoke($command, $docIds);
    }

    /**
     * @return list<int>
     */
    private function crossrefUpdatedPapers(): array
    {
        return array_values(array_map(
            static fn(UpdateDoiMetadataMessage $message): int => $message->paperId,
            array_filter($this->crossrefQueue->dispatched, static fn(object $message): bool => $message instanceof UpdateDoiMetadataMessage)
        ));
    }

    public function testThePublishedPapersOfTheChangedDocumentsAreQueued(): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', [['PAPERID' => '10'], ['PAPERID' => '20']]);

        $this->enqueueCrossrefUpdates([11, 21]);

        self::assertSame([10, 20], $this->crossrefUpdatedPapers());
        $sql = $this->db->selects()[0];
        self::assertStringContainsString('DOCID IN (11, 21)', $sql);
        self::assertStringContainsString('STATUS = ' . Episciences_Paper::STATUS_PUBLISHED, $sql);
    }

    public function testAFailedPaperLookupIsLoggedWithoutThrowing(): void
    {
        $this->db->respondTo('/FROM `PAPERS`/', static fn(): array => throw new RuntimeException('connection lost'));
        $logger = new Logger('test', [$handler = new TestHandler()]);

        $command = new UpdateLicensesCommand();
        (new ReflectionProperty($command, 'db'))->setValue($command, $this->db);
        (new ReflectionProperty($command, 'logger'))->setValue($command, $logger);
        (new ReflectionMethod($command, 'enqueueCrossrefUpdates'))->invoke($command, [11]);

        self::assertSame([], $this->crossrefUpdatedPapers());
        self::assertTrue($handler->hasWarningThatContains('connection lost'));
    }

    public function testNothingChangedQueuesNothing(): void
    {
        $this->enqueueCrossrefUpdates([]);

        self::assertSame([], $this->db->queries());
        self::assertSame([], $this->crossrefUpdatedPapers());
    }
}
