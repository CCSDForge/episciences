<?php

declare(strict_types=1);

namespace Episciences\Crossref\Enqueue;

use Episciences\AppRegistry;
use Episciences\Crossref\AutoUpdateTarget;
use Episciences\Crossref\CrossrefEnvironment;
use Episciences\Crossref\Messenger\CrossrefDepositTransport;
use Episciences\Messenger\Dbal\DbalConnectionFactory;
use Episciences\Messenger\Enqueue\DispatcherFactory;
use Throwable;
use Zend_Db_Table_Abstract;

/**
 * Static facade over CrossrefDepositQueuePort for the trigger call sites (metadata
 * changes of a published paper), which have no constructor-injection seam of their own.
 * Mirrors Episciences\Next\RevalidationService: lazy build, memoized port, setPort()
 * for the tests.
 *
 * A no-op unless DOI.AUTO_UPDATE_ENABLED is on in config/pwd.json. Never throws: a
 * failure to build the port is logged, the change that triggered the call is already saved.
 */
final class CrossrefDeposit
{
    private static ?CrossrefDepositQueuePort $port = null;

    /** Replaces DOI.AUTO_UPDATE_ENABLED for the tests (null: the configuration is read). */
    private static ?bool $enabled = null;

    /**
     * Queues a Crossref metadata update of the paper, when its DOI is registered at Crossref.
     */
    public static function enqueueUpdate(int $paperId): void
    {
        if (!(self::$enabled ?? CrossrefEnvironment::autoUpdateEnabled())) {
            return;
        }

        self::tryGetPort()?->enqueueUpdate($paperId);
    }

    private static function tryGetPort(): ?CrossrefDepositQueuePort
    {
        try {
            return self::getPort();
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->error(sprintf('Could not build the Crossref deposit queue port: %s', $e->getMessage()));
            return null;
        }
    }

    public static function getPort(): CrossrefDepositQueuePort
    {
        if (self::$port === null) {
            $logger = AppRegistry::getMonoLogger();
            $connection = DbalConnectionFactory::fromZendAdapter(Zend_Db_Table_Abstract::getDefaultAdapter());
            $dispatcher = DispatcherFactory::create(
                $connection,
                CrossrefDepositTransport::config(),
                CrossrefDepositTransport::messageClasses(),
                new DbalCrossrefFailureStore($connection),
                $logger
            );
            $resolver = CrossrefEnvironment::createAutoUpdateResolver();

            self::setPort(new CrossrefDepositQueuePort(
                $dispatcher,
                static fn(int $paperId): bool => $resolver->resolve($paperId) instanceof AutoUpdateTarget,
                $logger
            ));
        }

        return self::$port;
    }

    public static function setPort(?CrossrefDepositQueuePort $port): void
    {
        self::$port = $port;
    }

    /**
     * For the tests of the call sites: turns automatic updates on or off whatever the
     * configuration (null: DOI.AUTO_UPDATE_ENABLED is read again).
     */
    public static function setEnabled(?bool $enabled): void
    {
        self::$enabled = $enabled;
    }
}
