<?php

declare(strict_types=1);

namespace Episciences\Crossref\Messenger;

use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\Messenger\Handler\UpdateDoiMetadataMessageHandler;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;

/**
 * Builds the UpdateDoiMetadataMessageHandler with its real Crossref client,
 * DoiUpdater and AutoUpdateResolver (crossref_deposit worker).
 */
final class HandlerFactory
{
    public static function createUpdateDoiMetadataHandler(LoggerInterface $logger): UpdateDoiMetadataMessageHandler
    {
        $http = new Client([
            'timeout' => CrossrefDepositTransport::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => CrossrefDepositTransport::HTTP_CONNECT_TIMEOUT_SECONDS,
        ]);
        $crossrefClient = CrossrefEnvironment::createSubmissionClient($http, $logger);

        return new UpdateDoiMetadataMessageHandler(
            CrossrefEnvironment::createDoiUpdater($crossrefClient, $logger),
            CrossrefEnvironment::createAutoUpdateResolver(),
            CrossrefEnvironment::autoUpdateEnabled(...),
            $logger,
        );
    }
}
