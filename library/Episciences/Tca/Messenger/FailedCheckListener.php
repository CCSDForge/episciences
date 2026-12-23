<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger;

use Episciences\Tca\Messenger\Message\TcaMessage;
use Episciences\Tca\Repository\SubmissionRecord;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\WebhookEventRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/**
 * When a Turnitin message has used up its retries (8 hours, spec §4.8) and goes to the failure transport, its check is
 * marked FAILED, so that tca:status shows it and tca:retry resumes it, and its webhook event is marked FAILED.
 * The polling backstop does not pick up FAILED checks: an operator decides.
 */
final readonly class FailedCheckListener
{
    public function __construct(
        private SubmissionRepository $checks,
        private WebhookEventRepository $events,
        private LoggerInterface $logger
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if ($event->willRetry() || !$message instanceof TcaMessage) {
            return;
        }

        $cause = $this->cause($event->getThrowable());

        try {
            $this->block($message, $cause);
        } catch (Throwable $e) {
            // Often the very reason the message failed (database down): never stop the worker for it, the message
            // still goes to the failure transport and the check is found by tca:check-pending later
            $this->logger->error('Turnitin check could not be marked FAILED', [
                'message' => $message::class,
                'submission_id' => $message->submissionId(),
                'error' => $e::class,
            ]);
        }
    }

    private function block(TcaMessage $message, Throwable $cause): void
    {
        $check = $this->checkOf($message);

        if ($check instanceof SubmissionRecord) {
            $this->checks->markFailed($check->id, $cause);
        }

        $eventId = $message->webhookEventId();

        if ($eventId !== null) {
            $this->events->markFailed($eventId);
        }

        $this->logger->warning('Turnitin message gave up after its retries; check blocked until tca:retry', [
            'message' => $message::class,
            'check_id' => $check?->id,
            'submission_id' => $message->submissionId(),
            'reason' => SubmissionRepository::reason($cause),
        ]);
    }

    private function checkOf(TcaMessage $message): ?SubmissionRecord
    {
        $checkId = $message->checkId();

        if ($checkId !== null) {
            return $this->checks->find($checkId);
        }

        $submissionId = $message->submissionId();

        return $submissionId !== null ? $this->checks->findBySubmissionId($submissionId) : null;
    }

    /** The exception thrown by the handler, unwrapped from Messenger's HandlerFailedException. */
    private function cause(Throwable $throwable): Throwable
    {
        if ($throwable instanceof HandlerFailedException) {
            $wrapped = $throwable->getWrappedExceptions();

            return $wrapped !== [] ? reset($wrapped) : ($throwable->getPrevious() ?? $throwable);
        }

        return $throwable;
    }
}
