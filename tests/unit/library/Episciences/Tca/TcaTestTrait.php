<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca;

use Episciences\Tca\Config\TcaConfig;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\TcaServices;
use GuzzleHttp\Handler\MockHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Fixtures shared by the Turnitin tests: configuration, license answer, services built on a MockHandler.
 * Nothing here reaches the network nor the local pwd.json.
 */
trait TcaTestTrait
{
    private static string $tcaApiKey = 'test-api-key-of-the-tca-tests';
    private static string $tcaTenant = 'https://tenant.turnitin.com';

    private static function tcaConfig(string $webhookSecret = ''): TcaConfig
    {
        return new TcaConfig(self::$tcaTenant, self::$tcaApiKey, $webhookSecret, '9f8e7d6');
    }

    /**
     * Answer of GET /features-enabled on the test tenant (2026-11-24), every option licensed.
     *
     * @param array<string, mixed> $overrides merged recursively, e.g. ['tenant' => ['require_eula' => true]]
     */
    private static function licenseJson(array $overrides = []): string
    {
        $license = [
            'similarity' => [
                'viewer_modes' => ['match_overview' => true, 'all_sources' => true],
                'generation_settings' => [
                    'search_repositories' => ['INTERNET', 'PUBLICATION', 'CROSSREF', 'CROSSREF_POSTED_CONTENT', 'SUBMITTED_WORK'],
                    'submission_auto_excludes' => true,
                ],
                'view_settings' => [
                    'exclude_bibliography' => true,
                    'exclude_quotes' => true,
                    'exclude_preprints' => true,
                    'exclude_small_matches' => true,
                    'exclude_methods' => true,
                ],
            ],
            'tenant' => ['require_eula' => false],
            'product_name' => 'Crossref',
            'access_options' => ['CORE_API', 'NATIVE'],
            'capability' => [],
        ];

        return json_encode(array_replace_recursive($license, $overrides), JSON_THROW_ON_ERROR);
    }

    /**
     * Services answering from the given queue, with a single attempt per call and an in-memory cache.
     *
     * @param list<ResponseInterface|\Throwable> $queue
     */
    private static function tcaServices(array $queue, ?LoggerInterface $logger = null): TcaServices
    {
        return new TcaServices(
            self::tcaConfig(),
            $logger ?? new NullLogger(),
            new MockHandler($queue),
            new RetryPolicy(maxAttempts: 1),
            new ArrayAdapter(0, false)
        );
    }
}
