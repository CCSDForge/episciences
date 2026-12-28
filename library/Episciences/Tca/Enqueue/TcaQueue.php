<?php

declare(strict_types=1);

namespace Episciences\Tca\Enqueue;

use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Messenger\TcaTransport;
use InvalidArgumentException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * The single entry point to put a message in the Turnitin queue: tca:submit, tca:retry, the polling backstop, the
 * webhook endpoint and the handlers themselves (maintenance deferral).
 *
 * dispatch() never throws, like the other enqueue ports: BoundedRetryDispatcher retries briefly, then records the
 * message in the dispatch-failure store, from where it can be replayed (rebuild()).
 * send() and defer() do throw: the webhook endpoint lets Turnitin send the event again, and a handler must not
 * acknowledge its message unless the deferred copy is durably queued.
 */
final readonly class TcaQueue
{
    /** Columns of the dispatch-failure store, null unless the message fills them. */
    private const array FAILURE_COLUMNS = [
        'check_id' => null,
        'docid' => null,
        'submission_id' => null,
        'pdf_id' => null,
        'status' => null,
        'error_code' => null,
        'capabilities' => null,
        'webhook_event_id' => null,
    ];

    public function __construct(private BoundedRetryDispatcher $dispatcher, private MessageBusInterface $sendBus)
    {
    }

    public function dispatch(TcaMessage $message): void
    {
        $this->dispatcher->dispatch($message, $message::action(), self::payload($message));
    }

    /**
     * Queues the message or throws, for a caller that has a better fallback than the dispatch-failure store: the
     * webhook endpoint answers 500, and Turnitin sends the event again.
     *
     * @throws Throwable the message could not be queued
     */
    public function send(TcaMessage $message): void
    {
        $this->sendBus->dispatch($message);
    }

    /**
     * Puts the message back in the queue to be handled after the delay, without using up any of its retries
     * (maintenance mode: messages are kept, spec §4.11).
     *
     * @throws Throwable the message could not be queued: the handler fails, and its message is retried instead
     */
    public function defer(TcaMessage $message, int $delaySeconds): void
    {
        $this->sendBus->dispatch(new Envelope($message, [new DelayStamp($delaySeconds * 1000)]));
    }

    /**
     * Columns of the dispatch-failure store (DbalTcaEnqueueFailureStore).
     *
     * @return array<string, int|string|null>
     */
    public static function payload(TcaMessage $message): array
    {
        return $message->failureRow() + self::FAILURE_COLUMNS;
    }

    /**
     * The message of a dispatch-failure row, to replay it.
     *
     * @param array<string, mixed> $row
     * @throws InvalidArgumentException unknown action
     */
    public static function rebuild(array $row): TcaMessage
    {
        foreach (TcaTransport::messageClasses() as $class) {
            if (is_subclass_of($class, TcaMessage::class) && $class::action() === ($row['action'] ?? null)) {
                return $class::fromFailureRow($row);
            }
        }

        throw new InvalidArgumentException(sprintf('Unknown Turnitin dispatch-failure action "%s".', is_scalar($row['action'] ?? null) ? $row['action'] : ''));
    }
}
