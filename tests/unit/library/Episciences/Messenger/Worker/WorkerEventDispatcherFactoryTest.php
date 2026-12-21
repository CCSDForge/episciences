<?php

declare(strict_types=1);

namespace unit\library\Episciences\Messenger\Worker;

use Episciences\Messenger\Worker\WorkerEventDispatcherFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

final class WorkerEventDispatcherFactoryTest extends TestCase
{
    public function testFailureTransportReceivesErrorDetailsStampWhenNotRetried(): void
    {
        $sentToFailure = null;

        $transport = $this->createMock(DoctrineTransport::class);
        $transport->expects(self::never())->method('send');

        $failureTransport = $this->createMock(DoctrineTransport::class);
        $failureTransport->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function (Envelope $envelope) use (&$sentToFailure): Envelope {
                $sentToFailure = $envelope;

                return $envelope;
            });

        $retryStrategy = $this->createMock(RetryStrategyInterface::class);
        $retryStrategy->method('isRetryable')->willReturn(false);

        $dispatcher = WorkerEventDispatcherFactory::create(
            'solr_index',
            $transport,
            $failureTransport,
            $retryStrategy,
        );

        $envelope = new Envelope(new stdClass());
        $failure = new HandlerFailedException($envelope, [
            'IndexPaperMessageHandler::__invoke' => new RuntimeException('Solr HTTP 400'),
        ]);

        $dispatcher->dispatch(new WorkerMessageFailedEvent($envelope, 'solr_index', $failure));

        self::assertInstanceOf(Envelope::class, $sentToFailure);

        $errorStamp = $sentToFailure->last(ErrorDetailsStamp::class);
        self::assertInstanceOf(ErrorDetailsStamp::class, $errorStamp);
        self::assertSame(RuntimeException::class, $errorStamp->getExceptionClass());
        self::assertSame('Solr HTTP 400', $errorStamp->getExceptionMessage());

        $failureStamp = $sentToFailure->last(SentToFailureTransportStamp::class);
        self::assertInstanceOf(SentToFailureTransportStamp::class, $failureStamp);
        self::assertSame('solr_index', $failureStamp->getOriginalReceiverName());
    }

    public function testRetryTransportReceivesErrorDetailsStampWhenRetried(): void
    {
        $sentForRetry = null;

        $transport = $this->createMock(DoctrineTransport::class);
        $transport->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function (Envelope $envelope) use (&$sentForRetry): Envelope {
                $sentForRetry = $envelope;

                return $envelope;
            });

        $failureTransport = $this->createMock(DoctrineTransport::class);
        $failureTransport->expects(self::never())->method('send');

        $retryStrategy = $this->createMock(RetryStrategyInterface::class);
        $retryStrategy->method('isRetryable')->willReturn(true);
        $retryStrategy->method('getWaitingTime')->willReturn(5000);

        $dispatcher = WorkerEventDispatcherFactory::create(
            'solr_index',
            $transport,
            $failureTransport,
            $retryStrategy,
        );

        $envelope = new Envelope(new stdClass());
        $failure = new RuntimeException('Temporary Solr timeout');

        $dispatcher->dispatch(new WorkerMessageFailedEvent($envelope, 'solr_index', $failure));

        self::assertInstanceOf(Envelope::class, $sentForRetry);

        $errorStamp = $sentForRetry->last(ErrorDetailsStamp::class);
        self::assertInstanceOf(ErrorDetailsStamp::class, $errorStamp);
        self::assertSame(RuntimeException::class, $errorStamp->getExceptionClass());
        self::assertSame('Temporary Solr timeout', $errorStamp->getExceptionMessage());

        $delayStamp = $sentForRetry->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delayStamp);
        self::assertSame(5000, $delayStamp->getDelay());

        $redeliveryStamp = $sentForRetry->last(RedeliveryStamp::class);
        self::assertInstanceOf(RedeliveryStamp::class, $redeliveryStamp);
        self::assertSame(1, $redeliveryStamp->getRetryCount());
    }
}
