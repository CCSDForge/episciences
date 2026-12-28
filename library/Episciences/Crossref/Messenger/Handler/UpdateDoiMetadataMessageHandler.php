<?php

declare(strict_types=1);

namespace Episciences\Crossref\Messenger\Handler;

use Closure;
use Episciences\Crossref\AutoUpdateResolver;
use Episciences\Crossref\DoiDepositOperation;
use Episciences\Crossref\DoiSubmitStatus;
use Episciences\Crossref\DoiUpdater;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends the metadata update of one paper to Crossref, through DoiUpdater (which applies
 * every deposit rule right before the POST).
 *
 * - automatic updates switched off          -> ack, nothing sent
 * - paper not eligible (status, journal...) -> ack, nothing sent (the paper changed since it was queued)
 * - deposit identical to the last one sent  -> ack, nothing sent
 * - deposit sent                            -> ack (doi:manage --check confirms it)
 * - HTTP error                              -> RuntimeException: bounded retry, the XML is generated again
 * - reference API not answering            -> RuntimeException too: the update would drop the references
 * - deposit refused or invalid XML          -> UnrecoverableMessageHandlingException: straight to
 *                                              messenger_failed, a retry would give the same result
 *
 * A registration is never sent from here: the operation is always a metadata update,
 * which DoiDepositGuard only allows from public, update-pending or update-failed.
 */
final class UpdateDoiMetadataMessageHandler
{
    private const string ORIGIN = 'queue';

    /**
     * @param Closure(): bool $isEnabled automatic updates switch, read for each message
     */
    public function __construct(
        private readonly DoiUpdater $doiUpdater,
        private readonly AutoUpdateResolver $resolver,
        private readonly Closure $isEnabled,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(UpdateDoiMetadataMessage $message): void
    {
        $paperId = $message->paperId;

        if (!($this->isEnabled)()) {
            $this->logger->info(sprintf('Paper #%d: automatic Crossref updates are off, nothing sent', $paperId));
            return;
        }

        $target = $this->resolver->resolve($paperId);
        if (is_string($target)) {
            $this->logger->info(sprintf('Paper #%d: no automatic Crossref update, %s', $paperId, $target));
            return;
        }

        $result = $this->doiUpdater->submit(
            $target->journal,
            $paperId,
            $target->doi,
            DoiDepositOperation::Update,
            false,
            self::ORIGIN,
            true
        );

        $failure = sprintf('Paper #%d: Crossref update of %s not sent: %s', $paperId, $target->doi, $result->message);

        match ($result->status) {
            DoiSubmitStatus::Submitted, DoiSubmitStatus::Unchanged => null,
            DoiSubmitStatus::HttpError, DoiSubmitStatus::Busy, DoiSubmitStatus::ReferencesUnavailable => throw new RuntimeException($failure),
            DoiSubmitStatus::Refused, DoiSubmitStatus::InvalidXml => throw new UnrecoverableMessageHandlingException($failure),
            // Sent: a retry would send it again; the failed message keeps the paper visible for the reconciliation
            DoiSubmitStatus::SentNotRecorded => throw new UnrecoverableMessageHandlingException(sprintf(
                'Paper #%d: Crossref update of %s sent but its DOI status was not saved: reconcile it by hand',
                $paperId,
                $target->doi
            )),
        };
    }
}
