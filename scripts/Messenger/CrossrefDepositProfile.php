<?php

declare(strict_types=1);

require_once __DIR__ . '/TransportProfileInterface.php';
require_once __DIR__ . '/../Crossref/BootstrapsCrossrefEnvironment.php';

use Doctrine\DBAL\Connection as DbalConnection;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\Enqueue\DbalCrossrefFailureStore;
use Episciences\Crossref\Messenger\CrossrefDepositTransport;
use Episciences\Crossref\Messenger\HandlerFactory;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Log\LoggerFactory;
use Episciences\Messenger\Enqueue\AbstractDbalEnqueueFailureStore;
use Episciences\Messenger\Transport\TransportConfig;
use Episciences\Paper\Export;
use Monolog\Logger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * Crossref deposit queue: automatic metadata updates of the DOIs already registered
 * at Crossref (never a first registration).
 */
final class CrossrefDepositProfile implements TransportProfileInterface
{
    use BootstrapsCrossrefEnvironment;

    /** Same channel as the worker logger: every deposit of the worker lands in crossrefWorker_<date>.log. */
    private const string LOG_CHANNEL = 'crossrefWorker';

    private ?Logger $logger = null;

    public function config(): TransportConfig
    {
        return CrossrefDepositTransport::config();
    }

    /** @return list<class-string> */
    public function messageClasses(): array
    {
        return CrossrefDepositTransport::messageClasses();
    }

    public function retryStrategy(): RetryStrategyInterface
    {
        return CrossrefDepositTransport::retryStrategy();
    }

    public function label(): string
    {
        return 'Crossref deposit queue';
    }

    public function logPrefix(): string
    {
        return 'crossref';
    }

    public function bootstrap(): void
    {
        $this->bootstrapCrossrefEnvironment();

        // Missing credentials are a global configuration error: every deposit would be
        // refused and dead-lettered. Failing at boot leaves the messages pending.
        if (!CrossrefEnvironment::hasCredentials()) {
            throw new InvalidArgumentException('The Crossref credentials (DOI.LOGIN, DOI.PASSWORD, DOI.API) are not defined in config/pwd.json.');
        }

        if (!CrossrefEnvironment::autoUpdateEnabled()) {
            // Not fatal: the messages queued before the switch was turned off are consumed
            // and dropped, nothing is sent to Crossref.
            $this->logger()->warning(
                'DOI.AUTO_UPDATE_ENABLED is off: this worker sends nothing to Crossref and drops the queued messages.'
            );
        }
    }

    public function handlers(): array
    {
        $handler = HandlerFactory::createUpdateDoiMetadataHandler($this->logger());

        return [
            UpdateDoiMetadataMessage::class => [$handler],
        ];
    }

    /** Requires bootstrap() (EPISCIENCES_LOG_PATH). */
    private function logger(): Logger
    {
        return $this->logger ??= LoggerFactory::cli(self::LOG_CHANNEL, false);
    }

    public function registerWorkerListeners(EventDispatcher $dispatcher): void
    {
        // Export::getCrossref() keeps the journal settings, volumes and sections in Zend_Registry:
        // cleared before every message, so a long-running worker never deposits a stale snapshot.
        // The journals also have a static cache of their own, which would give the same object again.
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static fn () => Export::clearRegistryCache());
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static fn () => Episciences_ReviewsManager::clearCache());
        // Same for the names of the volume editors, read through the static cache of Episciences_User.
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static fn () => Episciences_User::clearStaticCache());
    }

    public function failureStore(DbalConnection $connection): AbstractDbalEnqueueFailureStore
    {
        return new DbalCrossrefFailureStore($connection);
    }

    public function rebuildMessage(array $row): object
    {
        return new UpdateDoiMetadataMessage((int) $row['paperid']);
    }

    /** @return list<string> */
    public function dispatchFailureColumns(): array
    {
        return ['id', 'action', 'paperid', 'retry_attempts', 'last_error', 'created_at'];
    }
}
