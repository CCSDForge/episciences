<?php
declare(strict_types=1);

namespace Episciences\Console;

use Episciences\Api\CrossrefSubmissionApiClient;
use Episciences\Crossref\DoiCheckRecorder;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Crossref\DoiUpdater;
use GuzzleHttp\Client;
use Monolog\Logger;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Per-run dependencies and flags shared by every journal processed by the doi:manage command.
 */
final readonly class DoiCommandContext
{
    public function __construct(
        public SymfonyStyle                $io,
        public Logger                      $logger,
        public Client                      $http,
        public CrossrefSubmissionApiClient $crossrefClient,
        public DoiUpdater                  $doiUpdater,
        public DoiCheckRecorder            $checkRecorder,
        /** Rules of the deposits not sent through DoiUpdater: proceedings volume DOIs */
        public DoiDepositGuard             $depositGuard,
        public bool                        $hasCredentials,
        public bool                        $dryRun = false,
        public bool                        $force = false,
        public ?ProgressAwareStreamHandler $stdoutHandler = null,
    ) {
    }
}
