<?php

declare(strict_types=1);

namespace scripts\Command;

use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\TcaServices;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use Zend_Application_Exception;
use Zend_Db_Exception;

/**
 * Base of the tca:* commands: application bootstrap, access to the Turnitin services, and the console report of the
 * two failures every command shares (configuration error, Turnitin call failed).
 *
 * Not built on AbstractCommand: its execute() is final and it creates a second, unredacted logger, while the
 * Turnitin commands log to the redacted TCA log.
 *
 * Tests override bootstrap() (no application needed) and createServices() (a TcaServices built on a MockHandler).
 */
abstract class AbstractTcaCommand extends Command
{
    private ?TcaServices $services = null;

    /**
     * @throws Zend_Application_Exception
     * @throws Zend_Db_Exception
     */
    protected function bootstrap(): void
    {
        new Bootstrapper();
    }

    /**
     * @throws InvalidArgumentException the TCA section of pwd.json is missing or invalid
     */
    protected function createServices(): TcaServices
    {
        return TcaServices::fromConstants();
    }

    /**
     * @throws InvalidArgumentException the TCA section of pwd.json is missing or invalid
     */
    final protected function services(): TcaServices
    {
        return $this->services ??= $this->createServices();
    }

    /**
     * Prints a configuration error or a failed Turnitin call and returns the failure exit code.
     * Anything else is a bug and is rethrown.
     *
     * @throws Throwable
     */
    final protected function reportFailure(SymfonyStyle $io, Throwable $e): int
    {
        if ($e instanceof TcaApiException) {
            $io->error(sprintf('Turnitin call failed (%s): %s', $e->isRetryable() ? 'temporary' : 'final', $e->getMessage()));
            return Command::FAILURE;
        }

        if ($e instanceof InvalidArgumentException) {
            $io->error('Configuration error: ' . $e->getMessage());
            return Command::FAILURE;
        }

        throw $e;
    }
}
