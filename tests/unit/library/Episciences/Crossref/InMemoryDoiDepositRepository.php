<?php

declare(strict_types=1);

namespace unit\library\Episciences\Crossref;

use Episciences\Crossref\DoiDepositRepository;
use Episciences_Paper;
use Episciences_Paper_DoiQueue;

/**
 * In-memory DoiDepositRepository: the doi_queue row and the published version of one paper.
 */
final class InMemoryDoiDepositRepository implements DoiDepositRepository
{
    /** @var list<array{int, string, string}> */
    public array $transitions = [];
    /** @var list<array<string, string|null>> tracking columns written with each transition */
    public array $trackings = [];
    /** @var list<array<string, string>> */
    public array $loggedDeposits = [];
    /** @var list<string> lock calls, in order: "acquire" / "release" */
    public array $lockCalls = [];
    public bool $lockAvailable = true;

    public function __construct(
        public ?Episciences_Paper_DoiQueue $doiQueue,
        public ?Episciences_Paper $publishedVersion,
        public bool $transitionSucceeds = true,
    ) {
    }

    public function acquireDepositLock(int $paperId): bool
    {
        $this->lockCalls[] = 'acquire';
        return $this->lockAvailable;
    }

    public function releaseDepositLock(int $paperId): void
    {
        $this->lockCalls[] = 'release';
    }

    public function findDoiQueue(int $paperId): ?Episciences_Paper_DoiQueue
    {
        return $this->doiQueue;
    }

    public function findPublishedVersion(int $paperId): ?Episciences_Paper
    {
        return $this->publishedVersion;
    }

    public function transitionStatus(int $paperId, string $fromStatus, string $toStatus, array $tracking = []): bool
    {
        $this->transitions[] = [$paperId, $fromStatus, $toStatus];
        $this->trackings[] = $tracking;
        return $this->transitionSucceeds;
    }

    public function logDeposit(Episciences_Paper $publishedVersion, array $detail): void
    {
        $this->loggedDeposits[] = $detail;
    }
}
