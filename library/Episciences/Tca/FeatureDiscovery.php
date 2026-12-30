<?php

declare(strict_types=1);

namespace Episciences\Tca;

use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\Dto\Payload;
use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\Request\SimilarityRequest;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException as CacheException;
use Psr\Log\LoggerInterface;

/**
 * Licensed features of the tenant, cached 24 hours (spec §4.3), and protection against silent downgrades:
 * Turnitin ignores the repositories and exclusions the license does not cover instead of rejecting the request,
 * so the settings sent are checked against the license and every unsupported option is logged as a warning.
 */
final readonly class FeatureDiscovery
{
    public const int CACHE_TTL = 86_400;
    public const string CACHE_KEY = 'tca_features_enabled';

    public function __construct(
        private Client $client,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Cached features; fetched from Turnitin when the cache is empty or expired.
     *
     * @throws TcaApiException
     */
    public function get(): FeaturesEnabled
    {
        return self::fromCache($this->cache, $this->logger) ?? $this->refresh();
    }

    /**
     * Cached features only, null when the cache is empty, expired or unreadable: for a web page, which must not wait
     * for Turnitin, and without building a Turnitin client. The cache is filled by the worker and by tca:health.
     */
    public static function fromCache(CacheItemPoolInterface $cache, LoggerInterface $logger): ?FeaturesEnabled
    {
        try {
            $item = $cache->getItem(self::CACHE_KEY);

            return $item->isHit() && is_array($item->get()) ? FeaturesEnabled::fromPayload(new Payload($item->get())) : null;
        } catch (CacheException $e) {
            $logger->warning('Turnitin features cache unreadable', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Fetches the features from Turnitin and stores them for 24 hours (initialization and health commands).
     *
     * @throws TcaApiException
     */
    public function refresh(): FeaturesEnabled
    {
        $features = $this->client->getFeaturesEnabled();

        try {
            $item = $this->cache->getItem(self::CACHE_KEY);
            $item->set($features->raw);
            $item->expiresAfter(self::CACHE_TTL);
            $this->cache->save($item);
        } catch (CacheException $e) {
            $this->logger->warning('Turnitin features cache not writable', ['error' => $e->getMessage()]);
        }

        if ($features->requireEula) {
            $this->logger->error('The Turnitin tenant requires the EULA (tenant.require_eula is true): not expected under the Crossref agreement');
        }

        return $features;
    }

    /**
     * Keeps the licensed repositories of the request and logs a warning listing every unsupported option.
     * Falls back to the request unchanged when the license covers none of its repositories: Turnitin requires at
     * least one, and its answer is then more useful than an empty request refused locally.
     */
    public function adapt(FeaturesEnabled $features, SimilarityRequest $request): SimilarityRequest
    {
        $unsupported = $features->unsupportedOptions($request);

        if ($unsupported !== []) {
            $this->logger->warning('Turnitin license does not cover some configured options; they are ignored by Turnitin', [
                'unsupported' => $unsupported,
            ]);
        }

        $licensed = array_values(array_filter($request->searchRepositories, $features->supportsRepository(...)));

        return $licensed === [] ? $request : $request->withRepositories($licensed);
    }
}
