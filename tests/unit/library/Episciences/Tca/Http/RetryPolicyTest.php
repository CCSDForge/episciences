<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Http;

use DateTimeImmutable;
use Episciences\Tca\Http\RetryPolicy;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\Http\RetryPolicy
 */
final class RetryPolicyTest extends TestCase
{
    /**
     * @dataProvider backoffProvider
     */
    public function testBackoffDoublesFromTenSecondsUpToTenMinutes(int $attempt, float $min, float $max): void
    {
        $low = new RetryPolicy(random: static fn(): float => 0.0);
        $high = new RetryPolicy(random: static fn(): float => 0.999999);

        self::assertEqualsWithDelta($min, $low->delay($attempt), 0.001);
        self::assertEqualsWithDelta($max, $high->delay($attempt), 0.01);
    }

    /** @return array<string, array{int, float, float}> */
    public static function backoffProvider(): array
    {
        return [
            'first failure: never before 10 s' => [1, 10.0, 12.5],
            'second failure' => [2, 20.0, 25.0],
            'fourth failure' => [4, 80.0, 100.0],
            'capped' => [8, 600.0, 600.0],
        ];
    }

    public function testRetryAfterInSecondsWins(): void
    {
        $policy = new RetryPolicy(random: static fn(): float => 0.0);

        self::assertSame(42.0, $policy->delay(1, new Response(429, ['Retry-After' => '42'])));
    }

    public function testRetryAfterAsAnHttpDate(): void
    {
        $policy = new RetryPolicy();
        $now = new DateTimeImmutable('2026-11-24T10:00:00Z');

        self::assertSame(
            90.0,
            $policy->delay(1, new Response(503, ['Retry-After' => 'Tue, 24 Nov 2026 10:01:30 GMT']), $now)
        );
    }

    public function testRetryAfterIsCappedAndAPastDateMeansNow(): void
    {
        $policy = new RetryPolicy();
        $now = new DateTimeImmutable('2026-11-24T10:00:00Z');

        self::assertSame(600.0, $policy->delay(1, new Response(429, ['Retry-After' => '86400']), $now));
        self::assertSame(0.0, $policy->delay(1, new Response(429, ['Retry-After' => 'Tue, 24 Nov 2026 09:00:00 GMT']), $now));
        self::assertTrue($policy->waitsBeyondMaxDelay(new Response(503, ['Retry-After' => '601']), $now));
        self::assertTrue($policy->waitsBeyondMaxDelay(new Response(503, ['Retry-After' => 'Tue, 24 Nov 2026 11:00:00 GMT']), $now));
        self::assertFalse($policy->waitsBeyondMaxDelay(new Response(503, ['Retry-After' => '600']), $now));
        self::assertFalse($policy->waitsBeyondMaxDelay(new Response(503), $now));
    }

    public function testAnInvalidRetryAfterFallsBackToTheBackoff(): void
    {
        $policy = new RetryPolicy(random: static fn(): float => 0.0);

        self::assertSame(10.0, $policy->delay(1, new Response(429, ['Retry-After' => 'soon'])));
    }

    public function testFiveAttemptsAtMost(): void
    {
        $policy = new RetryPolicy();

        self::assertTrue($policy->canRetry(4));
        self::assertFalse($policy->canRetry(5));
    }

    /**
     * @dataProvider statusProvider
     */
    public function testRetryableStatuses(int $status, bool $idempotent, bool $expected): void
    {
        self::assertSame($expected, (new RetryPolicy())->isRetryableStatus($status, $idempotent));
    }

    /** @return array<string, array{int, bool, bool}> */
    public static function statusProvider(): array
    {
        return [
            'throttled' => [429, true, true],
            'server error' => [500, true, true],
            'unavailable' => [503, true, true],
            '400 never' => [400, true, false],
            '404 never' => [404, true, false],
            '409 never' => [409, true, false],
            '451 never' => [451, true, false],
            'non-idempotent 429' => [429, false, true],
            'non-idempotent 503' => [503, false, true],
            'non-idempotent 500' => [500, false, false],
            'non-idempotent 504' => [504, false, false],
        ];
    }

    public function testTransportErrorsOfIdempotentCallsAreRetried(): void
    {
        $error = new RequestException('reset', new Request('GET', 'x'));

        self::assertTrue((new RetryPolicy())->isRetryableError($error, true));
    }

    /**
     * @dataProvider curlErrorProvider
     */
    public function testNonIdempotentCallsAreRetriedOnlyWhenNothingWasSent(int $errno, bool $expected): void
    {
        $error = new ConnectException('cURL error', new Request('POST', 'x'), null, ['errno' => $errno]);

        self::assertSame($expected, (new RetryPolicy())->isRetryableError($error, false));
    }

    /** @return array<string, array{int, bool}> */
    public static function curlErrorProvider(): array
    {
        return [
            'host not resolved' => [6, true],
            'connection refused' => [7, true],
            'TLS handshake' => [35, true],
            'timeout after sending' => [28, false],
            'empty reply' => [52, false],
        ];
    }

    public function testClassifiesStatusesForBothRetryLevels(): void
    {
        self::assertTrue(RetryPolicy::isTransientStatus(429));
        self::assertTrue(RetryPolicy::isTransientStatus(504));
        self::assertFalse(RetryPolicy::isTransientStatus(409));
        self::assertTrue(RetryPolicy::isNotProcessedStatus(503));
        self::assertFalse(RetryPolicy::isNotProcessedStatus(500));
    }

    public function testOtherErrorsOfNonIdempotentCallsAreNotRetried(): void
    {
        $error = new RequestException('reset', new Request('POST', 'x'));

        self::assertFalse((new RetryPolicy())->isRetryableError($error, false));
    }
}
