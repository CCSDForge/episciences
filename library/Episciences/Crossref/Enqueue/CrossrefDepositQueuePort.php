<?php

declare(strict_types=1);

namespace Episciences\Crossref\Enqueue;

use Closure;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Messenger\Enqueue\BoundedRetryDispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The single entry point used to queue an automatic Crossref metadata update, through
 * the Episciences\Crossref\Enqueue\CrossrefDeposit facade.
 *
 * Only an eligible paper is queued (DOI registered at Crossref, published, journal set
 * up for Crossref): the worker checks it again before sending. A paper is queued once
 * for the lifetime of this instance, however many times it is updated in the same
 * request or batch: the worker reads the paper state at sending time anyway.
 *
 * Never throws: queueing is a best-effort side effect of a change already saved.
 * A failure of the eligibility check is logged and the paper is not queued;
 * BoundedRetryDispatcher already catches every dispatch failure.
 */
final class CrossrefDepositQueuePort
{
    /** Bounds $seen in a long-running process (batch script updating many papers). */
    private const MAX_SEEN = 500;

    /** @var array<int, true> */
    private array $seen = [];

    /**
     * @param Closure(int): bool $isEligible whether the metadata of the paper may be updated automatically
     */
    public function __construct(
        private readonly BoundedRetryDispatcher $dispatcher,
        private readonly Closure $isEligible,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function enqueueUpdate(int $paperId): void
    {
        if ($paperId <= 0 || isset($this->seen[$paperId])) {
            return;
        }

        if (count($this->seen) >= self::MAX_SEEN) {
            $this->seen = [];
        }
        $this->seen[$paperId] = true;

        if (!$this->isEligible($paperId)) {
            return;
        }

        $this->dispatcher->dispatch(new UpdateDoiMetadataMessage($paperId), 'update', ['paperid' => $paperId]);
    }

    private function isEligible(int $paperId): bool
    {
        try {
            return ($this->isEligible)($paperId);
        } catch (Throwable $e) {
            $this->logger?->error(sprintf(
                'Paper #%d: automatic Crossref update not queued, eligibility check failed: %s',
                $paperId,
                $e->getMessage()
            ));
            return false;
        }
    }
}
