<?php

declare(strict_types=1);

namespace Episciences\Tca\Messenger\Handler;

use Closure;
use DateTimeImmutable;
use Episciences\Tca\Client;
use Episciences\Tca\Enqueue\TcaQueue;
use Episciences\Tca\Maintenance\MaintenanceSwitch;
use Episciences\Tca\Repository\SubmissionRepository;
use Episciences\Tca\Repository\WebhookEventRepository;
use Psr\Log\LoggerInterface;

/**
 * What every Turnitin handler needs. Built once by TcaServices.
 */
final readonly class HandlerContext
{
    /** Delay before a message deferred by the maintenance mode is handled again. */
    public const int MAINTENANCE_DEFERRAL_SECONDS = 600;

    /** @var Closure(): DateTimeImmutable the current time; fixed by the tests */
    private Closure $clock;

    public function __construct(
        public SubmissionRepository $checks,
        public WebhookEventRepository $events,
        public Client $client,
        public TcaQueue $queue,
        public MaintenanceSwitch $maintenance,
        public LoggerInterface $logger,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }
}
