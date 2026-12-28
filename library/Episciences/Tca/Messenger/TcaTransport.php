<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger;

use Episciences\Messenger\Transport\TransportConfig;
use Episciences\Tca\Messenger\Message\CheckSimilarityMessage;
use Episciences\Tca\Messenger\Message\PdfStatusMessage;
use Episciences\Tca\Messenger\Message\SimilarityCompletedMessage;
use Episciences\Tca\Messenger\Message\SubmissionCompletedMessage;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;

/**
 * Describes the Turnitin queue transport (spec §3.3, §4.8).
 *
 * Message-level retries cover 8 hours, the longest documented Turnitin maintenance window: 1, 2, 4, 8, 16, 32 minutes,
 * then every hour (13 retries, ~8 h 03 min), with Messenger's ±10 % jitter. After that the message goes to the failure
 * transport (episciences:queue --transport=tca --list-failed) and its check is marked FAILED, to be resumed with
 * tca:retry. The HTTP retries of the client (up to 5 attempts) happen inside each delivery.
 *
 * redeliver_timeout is 4 hours: longer than the longest legitimate handling, so that a message still being handled is
 * never redelivered to a second worker. Worst case of CheckSimilarityMessage: 15 minutes to fetch the manuscript,
 * then the creation (5 attempts of up to 60 s, 4 waits of up to 10 min when Turnitin sends Retry-After) and the upload
 * (5 attempts of up to 15 min, 4 waits of up to 10 min): about 2 h 55.
 */
final class TcaTransport
{
    public const string NAME = 'tca';

    private const int REDELIVER_TIMEOUT_SECONDS = 14_400;
    private const int RETRY_MAX_RETRIES = 13;
    private const int RETRY_DELAY_MS = 60_000;
    private const float RETRY_MULTIPLIER = 2.0;
    private const int RETRY_MAX_DELAY_MS = 3_600_000;

    public static function config(): TransportConfig
    {
        return new TransportConfig(self::NAME, self::REDELIVER_TIMEOUT_SECONDS);
    }

    /** @return list<class-string<\Episciences\Tca\Messenger\Message\TcaMessage>> */
    public static function messageClasses(): array
    {
        return [
            CheckSimilarityMessage::class,
            SubmissionCompletedMessage::class,
            SimilarityCompletedMessage::class,
            PdfStatusMessage::class,
        ];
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
