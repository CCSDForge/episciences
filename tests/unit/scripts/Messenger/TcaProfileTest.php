<?php

declare(strict_types=1);

namespace unit\scripts\Messenger;

use Doctrine\DBAL\DriverManager;
use Episciences\Tca\Enqueue\DbalTcaEnqueueFailureStore;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\TcaTransport;
use PHPUnit\Framework\TestCase;
use TcaProfile;

require_once __DIR__ . '/../../../../scripts/Messenger/TcaProfile.php';

/**
 * @covers \TcaProfile
 * @covers \Episciences\Tca\Enqueue\DbalTcaEnqueueFailureStore
 */
final class TcaProfileTest extends TestCase
{
    public function testDescribesTheTurnitinQueue(): void
    {
        $profile = new TcaProfile();

        self::assertSame(TcaTransport::NAME, $profile->config()->name);
        self::assertSame(TcaTransport::messageClasses(), $profile->messageClasses());
        self::assertSame('tca', $profile->logPrefix());
        self::assertSame('Turnitin similarity check queue', $profile->label());
        self::assertTrue($profile->retryStrategy()->isRetryable(new \Symfony\Component\Messenger\Envelope(new \stdClass())));
    }

    public function testStoresAndReplaysTheDispatchFailures(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = (new TcaProfile())->failureStore($connection);
        $store->setup();

        $store->record('pdf', ['check_id' => null, 'docid' => null, 'submission_id' => 's1', 'pdf_id' => 'pdf-1', 'status' => 'SUCCESS', 'error_code' => null, 'capabilities' => null, 'webhook_event_id' => 4], 'database gone');
        $row = $store->all(10)[0];

        self::assertInstanceOf(DbalTcaEnqueueFailureStore::class, $store);
        self::assertEquals(new PdfStatusMessage('s1', 'pdf-1', 'SUCCESS', 4), (new TcaProfile())->rebuildMessage($row));
        self::assertSame([], array_diff((new TcaProfile())->dispatchFailureColumns(), array_keys($row)));
    }

    public function testNeedsTheBootstrapBeforeItsHandlers(): void
    {
        $this->expectException(\LogicException::class);

        (new TcaProfile())->handlers();
    }
}
