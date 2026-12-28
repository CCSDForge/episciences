<?php

declare(strict_types=1);

namespace Episciences\Tca;

use Closure;
use Episciences\Log\LoggerFactory;
use Episciences\Messenger\Dbal\DbalConnectionFactory;
use Episciences\Messenger\Bus\BusFactory;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Messenger\Transport\TransportFactory;
use Episciences\Tca\Config\JournalSettingsRepository;
use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Enqueue\DbalTcaEnqueueFailureStore;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Log\RedactionProcessor;
use Episciences\Tca\Maintenance\FileMaintenanceSwitch;
use Episciences\Tca\Maintenance\MaintenanceSwitch;
use Episciences\Tca\Manuscript\RepositoryManuscriptSource;
use Episciences\Tca\Messenger\FailedCheckListener;
use Episciences\Tca\Messenger\Handler\CheckSimilarityHandler;
use Episciences\Tca\Messenger\Handler\HandlerContext;
use Episciences\Tca\Messenger\Handler\PdfStatusHandler;
use Episciences\Tca\Messenger\Handler\SimilarityCompletedHandler;
use Episciences\Tca\Messenger\Handler\SubmissionCompletedHandler;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Messenger\TcaTransport;
use Episciences\Tca\Operations\CheckPurger;
use Episciences\Tca\Operations\CheckRetrier;
use Episciences\Tca\Operations\CheckStarter;
use Episciences\Tca\Operations\PendingChecksPoller;
use Episciences\Tca\Operations\RunLock;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\Repository\DefaultDbAdapter;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\WebhookEventRepository;
use Episciences\Tca\Submission\ChiefEditorDirectory;
use Episciences\Tca\Submission\PaperSubmissionRequestBuilder;
use Episciences\Tca\Webhook\WebhookReceiver;
use Episciences\Tca\Webhook\WebhookSignature;
use InvalidArgumentException;
use LogicException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Zend_Db_Adapter_Abstract;

/**
 * The Turnitin services of the platform, built once from the configuration.
 *
 * Episciences has no dependency injection container: the console commands, the Messenger handlers and the webhook
 * controller all get their services from one instance of this class, so the wiring lives in one place and a test
 * replaces it with a single object (a MockHandler, a TestHandler logger, an in-memory cache).
 */
final class TcaServices
{
    /** Log channel, and name of the daily log file (tca-YYYY-MM-DD.log). */
    public const string LOG_CHANNEL = 'tca';
    public const string CACHE_NAMESPACE = 'tca';

    private ?Client $client = null;
    private ?FeatureDiscovery $featureDiscovery = null;
    private ?SubmissionRepository $submissions = null;
    private ?WebhookEventRepository $webhookEvents = null;
    private ?HandlerContext $handlerContext = null;
    private ?CacheItemPoolInterface $featuresCache = null;

    /**
     * @param LoggerInterface|null $logger defaults to the rotating TCA log, with the configured secrets masked
     * @param callable|null $handler Guzzle handler, replaced by a MockHandler in tests
     * @param CacheItemPoolInterface|null $cache defaults to the application file cache
     * @param Zend_Db_Adapter_Abstract|null $db defaults to the application database
     * @param TcaQueue|null $queue defaults to the "tca" Messenger transport of the application database
     * @param MaintenanceSwitch|null $maintenance defaults to the flag file of the application cache
     * @param JournalFilesReportStorage|null $reportStorage defaults to the journal files of the application
     */
    public function __construct(
        private readonly TcaConfig $config,
        private ?LoggerInterface $logger = null,
        private readonly mixed $handler = null,
        private readonly ?RetryPolicy $retryPolicy = null,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly ?Zend_Db_Adapter_Abstract $db = null,
        private ?TcaQueue $queue = null,
        private ?MaintenanceSwitch $maintenance = null,
        private ?JournalFilesReportStorage $reportStorage = null
    ) {
    }

    /**
     * @param RetryPolicy|null $retryPolicy e.g. a single attempt for a command that must answer quickly
     * @throws InvalidArgumentException the TCA section of pwd.json is missing or invalid
     */
    public static function fromConstants(?RetryPolicy $retryPolicy = null): self
    {
        return new self(TcaConfig::fromConstants(), retryPolicy: $retryPolicy);
    }

    public function config(): TcaConfig
    {
        return $this->config;
    }

    public function logger(): LoggerInterface
    {
        if (!$this->logger instanceof LoggerInterface) {
            $logger = LoggerFactory::rotating(self::LOG_CHANNEL);
            $logger->pushProcessor(new RedactionProcessor([$this->config->apiKey, $this->config->webhookSecret]));
            $this->logger = $logger;
        }

        return $this->logger;
    }

    public function client(): Client
    {
        return $this->client ??= Client::create(
            $this->config,
            $this->logger(),
            is_callable($this->handler) ? $this->handler : null,
            $this->retryPolicy
        );
    }

    public function featureDiscovery(): FeatureDiscovery
    {
        return $this->featureDiscovery ??= new FeatureDiscovery($this->client(), $this->featuresCache(), $this->logger());
    }

    /** License as last cached, never fetched from Turnitin: for the web pages (journal settings). */
    public function cachedFeatures(): ?FeaturesEnabled
    {
        return FeatureDiscovery::fromCache($this->featuresCache(), $this->logger());
    }

    private function featuresCache(): CacheItemPoolInterface
    {
        return $this->featuresCache ??= $this->cache
            ?? new FilesystemAdapter(self::CACHE_NAMESPACE, FeatureDiscovery::CACHE_TTL, self::cacheDirectory());
    }

    public function submissions(): SubmissionRepository
    {
        return $this->submissions ??= new SubmissionRepository($this->db);
    }

    /** Lock of the cron commands that must not overlap (tca:check-pending). */
    public function runLock(): RunLock
    {
        return new RunLock($this->db);
    }

    public function webhookEvents(): WebhookEventRepository
    {
        return $this->webhookEvents ??= new WebhookEventRepository($this->db);
    }

    public function queue(): TcaQueue
    {
        return $this->queue ??= $this->createQueue();
    }

    /**
     * @throws LogicException the application cache directory is unknown: falling back to a per-host temporary
     *                        directory would let the web servers and the workers disagree on the switch
     */
    public function maintenance(): MaintenanceSwitch
    {
        if (!$this->maintenance instanceof MaintenanceSwitch) {
            $directory = self::cacheDirectory() ?? throw new LogicException('CACHE_PATH_METADATA is not defined: no place for the Turnitin maintenance flag.');
            $this->maintenance = new FileMaintenanceSwitch(rtrim($directory, '/') . '/' . FileMaintenanceSwitch::FILE_NAME);
        }

        return $this->maintenance;
    }

    /**
     * The handlers of the "tca" queue, for the worker (TcaProfile).
     *
     * @return array<class-string, list<callable>>
     */
    public function handlers(): array
    {
        $context = $this->handlerContext();

        return [
            CheckSimilarityMessage::class => [new CheckSimilarityHandler(
                $context,
                // The manuscript service logs to the same, redacted, Turnitin log
                RepositoryManuscriptSource::create($this->logger()),
                new PaperSubmissionRequestBuilder(new ChiefEditorDirectory($this->db)),
                $this->journalSettings()
            )],
            SubmissionCompletedMessage::class => [new SubmissionCompletedHandler($context, $this->featureDiscovery(), $this->journalSettings())],
            SimilarityCompletedMessage::class => [new SimilarityCompletedHandler($context)],
            PdfStatusMessage::class => [new PdfStatusHandler($context, $this->reportStorage())],
        ];
    }

    /** Similarity check settings of the journals (journal settings page). */
    public function journalSettings(): JournalSettingsRepository
    {
        return new JournalSettingsRepository($this->db);
    }

    public function reportStorage(): JournalFilesReportStorage
    {
        return $this->reportStorage ??= new JournalFilesReportStorage();
    }

    /** Polling backstop (tca:check-pending, tca:status --refresh). */
    public function poller(): PendingChecksPoller
    {
        return new PendingChecksPoller($this->client(), $this->submissions(), $this->webhookEvents(), $this->logger());
    }

    /**
     * tca:submit, and the button of the editorial interface (Lot 2).
     *
     * @param (Closure(int): ?array{paperId: int, rvId: int, authorUid: int})|null $papers replaced by tests
     */
    public function checkStarter(?Closure $papers = null): CheckStarter
    {
        return new CheckStarter($this->submissions(), $this->queue(), $this->maintenance(), $this->journalSettings(), $papers);
    }

    /** tca:retry */
    public function retrier(): CheckRetrier
    {
        return new CheckRetrier($this->submissions(), $this->queue(), $this->poller(), $this->logger());
    }

    /** GDPR and retention purges. */
    public function purger(): CheckPurger
    {
        return new CheckPurger($this->client(), $this->submissions(), $this->webhookEvents(), $this->reportStorage(), $this->logger());
    }

    /** The webhook endpoint (portal TcaController). */
    public function webhookReceiver(): WebhookReceiver
    {
        return new WebhookReceiver(
            new WebhookSignature($this->config->webhookSigningKey()),
            $this->webhookEvents(),
            $this->queue(),
            $this->logger()
        );
    }

    /**
     * Runs the handler of a message at once, in this process (tca:status --refresh), instead of queuing it.
     */
    public function handleNow(TcaMessage $message): void
    {
        foreach ($this->handlers()[$message::class] ?? [] as $handler) {
            $handler($message);
        }
    }

    public function failedCheckListener(): FailedCheckListener
    {
        return new FailedCheckListener($this->submissions(), $this->webhookEvents(), $this->logger());
    }

    /**
     * The "tca" transport of the application database. Built by hand rather than with DispatcherFactory::create(): the
     * queue also needs the send bus itself, for send() and defer().
     */
    private function createQueue(): TcaQueue
    {
        $connection = DbalConnectionFactory::fromZendAdapter($this->db ?? DefaultDbAdapter::adapter());
        $config = TcaTransport::config();
        $sendBus = BusFactory::createSendBus($config->name, TransportFactory::createTransport($connection, $config), TcaTransport::messageClasses());

        return new TcaQueue(new BoundedRetryDispatcher($sendBus, new DbalTcaEnqueueFailureStore($connection), $this->logger()), $sendBus);
    }

    private function handlerContext(): HandlerContext
    {
        return $this->handlerContext ??= new HandlerContext(
            $this->submissions(),
            $this->webhookEvents(),
            $this->client(),
            $this->queue(),
            $this->maintenance(),
            $this->logger()
        );
    }

    /** The application cache directory (CACHE_PATH_METADATA), shared by the Symfony caches of the application. */
    public static function cacheDirectory(): ?string
    {
        // Same cache directory as the other Symfony caches of the application; system temp dir otherwise
        $directory = defined('CACHE_PATH_METADATA') ? (string)constant('CACHE_PATH_METADATA') : '';

        return $directory !== '' ? $directory : null;
    }
}
