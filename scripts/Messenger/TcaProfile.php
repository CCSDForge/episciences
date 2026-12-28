<?php

declare(strict_types=1);

require_once __DIR__ . '/TransportProfileInterface.php';
require_once __DIR__ . '/../Solr/BootstrapsSolrEnvironment.php';

use Doctrine\DBAL\Connection as DbalConnection;
use Episciences\Messenger\Enqueue\AbstractDbalEnqueueFailureStore;
use Episciences\Messenger\Transport\TransportConfig;
use Episciences\Tca\Enqueue\DbalTcaEnqueueFailureStore;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Messenger\TcaTransport;
use Episciences\Tca\TcaServices;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * The Turnitin similarity check queue (spec §3.3, D4):
 *   php scripts/console.php episciences:worker --transport=tca
 *
 * The handlers build Episciences_Paper objects of any journal, like the Solr indexing ones: the same full domain
 * bootstrap is used (BootstrapsSolrEnvironment), not the light one of the Next.js profile.
 */
final class TcaProfile implements TransportProfileInterface
{
    use BootstrapsSolrEnvironment;

    private ?TcaServices $services = null;

    #[\Override]
    public function config(): TransportConfig
    {
        return TcaTransport::config();
    }

    /** @return list<class-string> */
    #[\Override]
    public function messageClasses(): array
    {
        return TcaTransport::messageClasses();
    }

    #[\Override]
    public function retryStrategy(): RetryStrategyInterface
    {
        return TcaTransport::retryStrategy();
    }

    #[\Override]
    public function label(): string
    {
        return 'Turnitin similarity check queue';
    }

    #[\Override]
    public function logPrefix(): string
    {
        return 'tca';
    }

    /**
     * A missing or invalid TCA configuration is fatal at boot: every message would fail and burn its retries, while
     * failing here leaves them pending and lets the supervisor report the worker down.
     *
     * @throws InvalidArgumentException the TCA section of pwd.json is missing or invalid
     */
    #[\Override]
    public function bootstrap(): void
    {
        $this->bootstrapSolrEnvironment();
        $this->services = TcaServices::fromConstants();
    }

    #[\Override]
    public function handlers(): array
    {
        return $this->services()->handlers();
    }

    /** Marks a check FAILED when its message gives up after its last retry. */
    #[\Override]
    public function registerWorkerListeners(EventDispatcher $dispatcher): void
    {
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $this->services()->failedCheckListener());
    }

    #[\Override]
    public function failureStore(DbalConnection $connection): AbstractDbalEnqueueFailureStore
    {
        return new DbalTcaEnqueueFailureStore($connection);
    }

    #[\Override]
    public function rebuildMessage(array $row): object
    {
        return TcaQueue::rebuild($row);
    }

    /** @return list<string> */
    #[\Override]
    public function dispatchFailureColumns(): array
    {
        return ['id', 'action', 'check_id', 'docid', 'submission_id', 'pdf_id', 'status', 'retry_attempts', 'last_error', 'created_at'];
    }

    private function services(): TcaServices
    {
        return $this->services ?? throw new LogicException('bootstrap() must run first.');
    }
}
