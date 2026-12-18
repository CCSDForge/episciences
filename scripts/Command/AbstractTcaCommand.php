<?php

declare(strict_types=1);

namespace scripts\Command;

use Episciences\Tca\Exception\TcaApiException;
use Episciences\Tca\TcaServices;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use Zend_Application_Exception;
use Zend_Db_Exception;

/**
 * Base of the tca:* commands: application bootstrap, access to the Turnitin services, and the console report of the
 * two failures every command shares (refused value, Turnitin call failed). A command implements handle().
 *
 * Not built on AbstractCommand: its execute() is final and it creates a second, unredacted logger, while the
 * Turnitin commands log to the redacted TCA log.
 *
 * Tests give the services to the constructor: the application is then not bootstrapped.
 */
abstract class AbstractTcaCommand extends Command
{
    /**
     * @param TcaServices|null $services given by the tests (a TcaServices built on SQLite and a MockHandler)
     */
    public function __construct(private ?TcaServices $services = null)
    {
        parent::__construct();
    }

    /**
     * @throws InvalidArgumentException|TcaApiException reported by execute()
     */
    abstract protected function handle(SymfonyStyle $io, InputInterface $input): int;

    #[\Override]
    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $this->bootstrap();

            return $this->handle($io, $input);
        } catch (InvalidArgumentException | TcaApiException $e) {
            return $this->reportFailure($io, $e);
        }
    }

    /**
     * @throws Zend_Application_Exception
     * @throws Zend_Db_Exception
     */
    protected function bootstrap(): void
    {
        if (!$this->services instanceof TcaServices) {
            new Bootstrapper();
        }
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
     * A strictly positive integer typed by the operator, null otherwise: "12abc" or "42,43" are refused, never read
     * as 12 or 42 (the commands erase data or bill submissions).
     */
    final protected static function positiveInt(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value) === 1 ? (int)$value : null;
    }

    /**
     * Refuses an operator command while the maintenance mode is on (tca:maintenance, spec §4.11).
     *
     * @return bool true when the command must stop (failure)
     */
    final protected function refusedForMaintenance(SymfonyStyle $io): bool
    {
        if (!$this->services()->maintenance()->isOn()) {
            return false;
        }

        $io->error('The Turnitin maintenance mode is on (tca:maintenance --off to turn it off): nothing is sent to Turnitin.');

        return true;
    }

    /**
     * Skips a cron run while the maintenance mode is on: Turnitin is unavailable, the next run catches up.
     *
     * @return bool true when the command must stop (success)
     */
    final protected function skippedForMaintenance(SymfonyStyle $io, string $what): bool
    {
        if (!$this->services()->maintenance()->isOn()) {
            return false;
        }

        $io->note(sprintf('Turnitin maintenance mode on: nothing %s.', $what));

        return true;
    }

    /**
     * Prints a failed Turnitin call, or a refused value (configuration, stored id, argument), and returns the failure
     * exit code. The messages about the configuration name the pwd.json key to fix.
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
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        throw $e;
    }
}
