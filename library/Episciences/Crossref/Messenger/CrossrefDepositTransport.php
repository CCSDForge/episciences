<?php

declare(strict_types=1);

namespace Episciences\Crossref\Messenger;

use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Transport\TransportConfig;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * Describes the Crossref deposit queue transport (automatic metadata updates).
 *
 * The backoff is long, like SolrIndexTransport's: Crossref limits the deposit rate and
 * an update sent hours later is still useful. A retry is safe: the XML is generated
 * again at each attempt, with a later <timestamp>.
 */
final class CrossrefDepositTransport
{
    public const NAME = 'crossref_deposit';

    // A deposit POST times out after HTTP_TIMEOUT_SECONDS: a message held longer
    // than this belongs to a crashed worker.
    private const REDELIVER_TIMEOUT_SECONDS = 900;

    private const RETRY_MAX_RETRIES = 5;
    private const RETRY_DELAY_MS = 60_000;
    private const RETRY_MULTIPLIER = 3.0;
    // 1 min -> 3 min -> 9 min -> 27 min -> 1 h, then messenger_failed. Messenger applies
    // a +/-10% jitter to each delay (MultiplierRetryStrategy default since Symfony 7.1).
    private const RETRY_MAX_DELAY_MS = 3_600_000;

    /** Guzzle timeouts of the deposit POST sent by the worker. */
    public const HTTP_TIMEOUT_SECONDS = 120;
    public const HTTP_CONNECT_TIMEOUT_SECONDS = 10;

    public static function config(): TransportConfig
    {
        return new TransportConfig(self::NAME, self::REDELIVER_TIMEOUT_SECONDS);
    }

    /** @return list<class-string> */
    public static function messageClasses(): array
    {
        return [UpdateDoiMetadataMessage::class];
    }

    public static function retryStrategy(): RetryStrategyInterface
    {
        return new MultiplierRetryStrategy(
            self::RETRY_MAX_RETRIES,
            self::RETRY_DELAY_MS,
            self::RETRY_MULTIPLIER,
            self::RETRY_MAX_DELAY_MS,
        );
    }
}
