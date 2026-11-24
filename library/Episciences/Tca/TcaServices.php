<?php

declare(strict_types=1);

namespace Episciences\Tca;

use Episciences\Log\LoggerFactory;
use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Log\RedactionProcessor;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\WebhookEventRepository;
use InvalidArgumentException;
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

    /**
     * @param LoggerInterface|null $logger defaults to the rotating TCA log, with the configured secrets masked
     * @param callable|null $handler Guzzle handler, replaced by a MockHandler in tests
     * @param CacheItemPoolInterface|null $cache defaults to the application file cache
     * @param Zend_Db_Adapter_Abstract|null $db defaults to the application database
     */
    public function __construct(
        private readonly TcaConfig $config,
        private ?LoggerInterface $logger = null,
        private readonly mixed $handler = null,
        private readonly ?RetryPolicy $retryPolicy = null,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly ?Zend_Db_Adapter_Abstract $db = null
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
        return $this->featureDiscovery ??= new FeatureDiscovery(
            $this->client(),
            $this->cache ?? new FilesystemAdapter(self::CACHE_NAMESPACE, FeatureDiscovery::CACHE_TTL, $this->cacheDirectory()),
            $this->logger()
        );
    }

    public function submissions(): SubmissionRepository
    {
        return $this->submissions ??= new SubmissionRepository($this->db);
    }

    public function webhookEvents(): WebhookEventRepository
    {
        return $this->webhookEvents ??= new WebhookEventRepository($this->db);
    }

    private function cacheDirectory(): ?string
    {
        // Same cache directory as the other Symfony caches of the application; system temp dir otherwise
        $directory = defined('CACHE_PATH_METADATA') ? (string)constant('CACHE_PATH_METADATA') : '';

        return $directory !== '' ? $directory : null;
    }
}
