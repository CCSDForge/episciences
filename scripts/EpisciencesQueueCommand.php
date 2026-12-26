<?php

declare(strict_types=1);

require_once __DIR__ . '/Messenger/TransportProfileRegistry.php';

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Schema\Schema;
use Episciences\Messenger\Bus\BusFactory;
use Episciences\Messenger\Dbal\DbalConnectionFactory;
use Episciences\Log\LoggerFactory;
use Episciences\Messenger\Enqueue\AbstractDbalEnqueueFailureStore;
use Episciences\Messenger\Transport\TransportConfig;
use Episciences\Messenger\Transport\TransportFactory;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Minimal, hand-rolled equivalent of Symfony FrameworkBundle's
 * messenger:failed:* console commands (not available here — this app has no
 * Kernel/bundle system to auto-register them). Operates on one Messenger
 * queue, selected by --transport via TransportProfileRegistry.
 */
#[AsCommand(name: 'episciences:queue', description: 'Inspect and manage one Messenger queue (see --transport).')]
class EpisciencesQueueCommand extends Command
{
    private const int DEFAULT_LIST_LIMIT = 50;
    /** DoctrineReceiver::all() loads every row at once: keep --retry-all bounded. */
    private const int DEFAULT_RETRY_ALL_LIMIT = 500;

    protected function configure(): void
    {
        $this
            ->addOption('transport', null, InputOption::VALUE_REQUIRED, 'Which queue to operate on: ' . implode(', ', TransportProfileRegistry::names()) . '.')
            ->addOption('stats', null, InputOption::VALUE_NONE, 'Show pending and failed message counts.')
            ->addOption('list-failed', null, InputOption::VALUE_NONE, 'List failed messages.')
            ->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Retry the failed message with this id, synchronously, in this process.')
            ->addOption('retry-all', null, InputOption::VALUE_NONE, 'Retry the failed messages synchronously, in this process (at most --limit, default: 500).')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Limit for --list-failed / --list-dispatch-failures (default: 50) or --retry-all (default: 500).')
            ->addOption('setup', null, InputOption::VALUE_NONE, "Create the messenger_messages/messenger_failed tables and this transport's own dispatch-failure table if they don't exist yet (one-time, per environment and per transport).")
            ->addOption('list-dispatch-failures', null, InputOption::VALUE_NONE, 'List enqueue calls that failed even after their bounded retry (no message row was ever created for these).')
            ->addOption('retry-dispatch-failure', null, InputOption::VALUE_REQUIRED, 'Re-attempt the recorded dispatch failure with this id; removes it on success.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $transportName = $input->getOption('transport');
        if ($transportName === null) {
            $io->error('--transport is required. Known transports: ' . implode(', ', TransportProfileRegistry::names()) . '.');

            return Command::FAILURE;
        }

        try {
            $profile = TransportProfileRegistry::get((string)$transportName);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $actions = array_keys(array_filter([
            'stats' => (bool)$input->getOption('stats'),
            'list-failed' => (bool)$input->getOption('list-failed'),
            'retry' => $input->getOption('retry') !== null,
            'retry-all' => (bool)$input->getOption('retry-all'),
            'setup' => (bool)$input->getOption('setup'),
            'list-dispatch-failures' => (bool)$input->getOption('list-dispatch-failures'),
            'retry-dispatch-failure' => $input->getOption('retry-dispatch-failure') !== null,
        ]));

        if (count($actions) !== 1) {
            $io->error('Exactly one of --stats, --list-failed, --retry, --retry-all, --setup, --list-dispatch-failures or --retry-dispatch-failure is required.');

            return Command::FAILURE;
        }

        $rawLimit = $input->getOption('limit');
        $limit = null;
        if ($rawLimit !== null) {
            if (!is_string($rawLimit) && !is_int($rawLimit)) {
                $io->error('--limit must be a positive integer.');

                return Command::FAILURE;
            }
            $validatedLimit = filter_var($rawLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validatedLimit === false) {
                $io->error('--limit must be a positive integer.');

                return Command::FAILURE;
            }
            $limit = $validatedLimit;
        }

        $io->title($profile->label());

        $profile->bootstrap();
        $logger = LoggerFactory::cli($profile->logPrefix() . 'Queue', !$io->isQuiet() && !$io->isSilent());

        $connection = DbalConnectionFactory::fromZendAdapter(Zend_Db_Table_Abstract::getDefaultAdapter());
        $transportConfig = $profile->config();
        $transport = TransportFactory::createTransport($connection, $transportConfig);
        $failureTransport = TransportFactory::createFailureTransport($connection, $transportConfig);
        $dispatchFailureStore = $profile->failureStore($connection);

        return match ($actions[0]) {
            'stats' => $this->showStats($transportConfig->name, $transport, $failureTransport, $io),
            'list-failed' => $this->listFailed($failureTransport, $limit ?? self::DEFAULT_LIST_LIMIT, $io),
            'retry' => $this->retry($profile, $failureTransport, (string)$input->getOption('retry'), $io, $logger),
            'retry-all' => $this->retryAll($profile, $failureTransport, $limit ?? self::DEFAULT_RETRY_ALL_LIMIT, $io, $logger),
            'setup' => $this->setup($transport, $failureTransport, $dispatchFailureStore, $connection, $transportConfig, $io),
            'list-dispatch-failures' => $this->listDispatchFailures($profile, $dispatchFailureStore, $limit ?? self::DEFAULT_LIST_LIMIT, $io),
            'retry-dispatch-failure' => $this->retryDispatchFailure(
                $profile,
                $transportConfig->name,
                $transport,
                $dispatchFailureStore,
                (int)$input->getOption('retry-dispatch-failure'),
                $io,
                $logger
            ),
        };
    }

    /**
     * Creates the transport tables. On MySQL, the app's DB user commonly has
     * no CREATE/ALTER privilege in staging/prod (only SELECT/INSERT/UPDATE/
     * DELETE) — in that case, print the exact DDL so a DBA can run it
     * manually instead of failing with an opaque permission error.
     *
     * messenger_messages/messenger_failed are shared across every transport,
     * so --setup running once per transport must not try to re-diff/alter
     * tables a previous transport's --setup already created —
     * DoctrineTransport::setup() diffs the schema rather than "create if
     * absent", so each table is only ever set up once, guarded by
     * tablesExist().
     */
    private function setup(
        DoctrineTransport $transport,
        DoctrineTransport $failureTransport,
        AbstractDbalEnqueueFailureStore $dispatchFailureStore,
        DbalConnection $connection,
        TransportConfig $transportConfig,
        SymfonyStyle $io
    ): int {
        try {
            $schemaManager = $connection->createSchemaManager();

            if (!$schemaManager->tablesExist([$transportConfig->messagesTable])) {
                $transport->setup();
            }

            if (!$schemaManager->tablesExist([$transportConfig->failedTable])) {
                $failureTransport->setup();
            }

            $dispatchFailureStore->setup();
        } catch (Throwable $e) {
            $io->error(sprintf('Automatic table creation failed: %s', $e->getMessage()));
            $io->note('This is expected if the database user lacks CREATE/ALTER privileges (common in staging/prod). Ask a DBA to run the following SQL manually, then re-run this command to confirm:');

            foreach ([$transport, $failureTransport] as $tableTransport) {
                foreach ($this->buildCreateTableSql($tableTransport, $connection) as $sql) {
                    $io->writeln($sql . ';');
                }
                $io->newLine();
            }

            foreach ($dispatchFailureStore->buildCreateTableSql() as $sql) {
                $io->writeln($sql . ';');
            }

            return Command::FAILURE;
        }

        $io->success(sprintf(
            '%s / %s / %s tables are ready.',
            $transportConfig->messagesTable,
            $transportConfig->failedTable,
            $dispatchFailureStore->tableName()
        ));

        return Command::SUCCESS;
    }

    /**
     * Builds the DDL from the bridge's own public configureSchema() instead
     * of a hand-typed column list, so this can never drift from what
     * setup() actually creates on a symfony/doctrine-messenger version bump.
     *
     * @return list<string>
     */
    private function buildCreateTableSql(DoctrineTransport $transport, DbalConnection $connection): array
    {
        $schema = $transport->configureSchema(new Schema(), $connection, static fn () => true);
        $table = current($schema->getTables());

        return $connection->getDatabasePlatform()->getCreateTableSQL($table);
    }

    private function showStats(string $transportName, DoctrineTransport $transport, DoctrineTransport $failureTransport, SymfonyStyle $io): int
    {
        $io->table(['Queue', 'Pending messages'], [
            [$transportName, $transport->getMessageCount()],
            [$transportName . ' (failed)', $failureTransport->getMessageCount()],
        ]);

        return Command::SUCCESS;
    }

    private function listFailed(DoctrineTransport $failureTransport, int $limit, SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($failureTransport->all($limit) as $envelope) {
            $errorDetails = $envelope->last(ErrorDetailsStamp::class);
            $rows[] = [
                $envelope->last(TransportMessageIdStamp::class)?->getId(),
                $envelope->getMessage()::class,
                $errorDetails?->getExceptionClass() ?? '',
                $errorDetails?->getExceptionMessage() ?? '',
            ];
        }

        if ($rows === []) {
            $io->success('No failed messages.');

            return Command::SUCCESS;
        }

        $io->table(['ID', 'Message', 'Exception', 'Error'], $rows);

        return Command::SUCCESS;
    }

    private function retry(TransportProfileInterface $profile, DoctrineTransport $failureTransport, string $id, SymfonyStyle $io, Logger $logger): int
    {
        $envelope = $failureTransport->find($id);

        if ($envelope === null) {
            $io->error(sprintf('No failed message found with id "%s".', $id));

            return Command::FAILURE;
        }

        $handleBus = BusFactory::createHandleBus($profile->handlers());

        try {
            $handleBus->dispatch($envelope->withoutAll(ErrorDetailsStamp::class));
            $failureTransport->ack($envelope);
            $io->success(sprintf('Message "%s" retried successfully and removed from the failure queue.', $id));

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $realError = self::unwrapHandlerFailure($e);

            $logger->error(sprintf('episciences:queue --retry=%s failed again: %s', $id, $realError->getMessage()));
            $io->error(sprintf('Retry failed: %s', $realError->getMessage()));

            return Command::FAILURE;
        }
    }

    private function retryAll(TransportProfileInterface $profile, DoctrineTransport $failureTransport, int $limit, SymfonyStyle $io, Logger $logger): int
    {
        $handleBus = BusFactory::createHandleBus($profile->handlers());
        $dispatcher = new EventDispatcher();
        $profile->registerWorkerListeners($dispatcher);

        return $this->runRetryAll($failureTransport, $handleBus, $dispatcher, $profile->config()->name, $limit, $io, $logger);
    }

    private function runRetryAll(
        ListableReceiverInterface $failureTransport,
        MessageBusInterface $handleBus,
        EventDispatcherInterface $dispatcher,
        string $transportName,
        int $limit,
        SymfonyStyle $io,
        LoggerInterface $logger
    ): int {
        $succeeded = 0;
        $failed = 0;

        foreach ($failureTransport->all($limit) as $envelope) {
            $rawId = $envelope->last(TransportMessageIdStamp::class)?->getId();
            $id = is_scalar($rawId) ? (string)$rawId : '?';
            $dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, $transportName));

            try {
                $handleBus->dispatch($envelope->withoutAll(ErrorDetailsStamp::class));
                $failureTransport->ack($envelope);
                $succeeded++;
            } catch (Throwable $e) {
                $failed++;
                $realError = self::unwrapHandlerFailure($e);

                $logger->error(sprintf('episciences:queue --retry-all failed for message #%s: %s', $id, $realError->getMessage()));
                $io->writeln(sprintf('<error>Message #%s failed: %s</error>', $id, OutputFormatter::escape($realError->getMessage())));
            }
        }

        if ($succeeded + $failed === $limit) {
            $io->note(sprintf('The limit of %d message(s) was reached: more failed messages may remain. Run the command again or raise --limit.', $limit));
        }

        if ($succeeded === 0 && $failed === 0) {
            $io->success('No failed messages to retry.');

            return Command::SUCCESS;
        }

        if ($failed === 0) {
            $io->success(sprintf('Retried %d message(s) successfully.', $succeeded));

            return Command::SUCCESS;
        }

        $io->warning(sprintf('Retried %d message(s): %d succeeded, %d failed (left in the failure queue).', $succeeded + $failed, $succeeded, $failed));

        return Command::FAILURE;
    }

    /**
     * HandleMessageMiddleware wraps handler throwables in a
     * HandlerFailedException — unwrap it so the real error is logged and
     * displayed instead of the wrapper's generic message. The wrapped
     * exceptions are keyed by handler name, not by position: take the first one.
     */
    private static function unwrapHandlerFailure(Throwable $e): Throwable
    {
        if (!$e instanceof HandlerFailedException) {
            return $e;
        }

        return current($e->getWrappedExceptions()) ?: $e;
    }

    private function listDispatchFailures(TransportProfileInterface $profile, AbstractDbalEnqueueFailureStore $dispatchFailureStore, int $limit, SymfonyStyle $io): int
    {
        $rows = $dispatchFailureStore->all($limit);

        if ($rows === []) {
            $io->success('No dispatch failures.');

            return Command::SUCCESS;
        }

        $columns = $profile->dispatchFailureColumns();
        $headers = array_map(
            static fn (string $col): string => ucfirst(str_replace('_', ' ', $col)),
            $columns
        );

        $io->table(
            $headers,
            array_map(
                static fn (array $row): array => array_map(static fn (string $col) => $row[$col], $columns),
                $rows
            )
        );

        return Command::SUCCESS;
    }

    /**
     * Re-attempts a producer-side dispatch that never made it into
     * messenger_messages (see BoundedRetryDispatcher). Unlike --retry, which
     * replays an envelope that already exists in the failure transport, this
     * re-enqueues from the raw row recorded at the time of failure.
     */
    private function retryDispatchFailure(
        TransportProfileInterface $profile,
        string $transportName,
        DoctrineTransport $transport,
        AbstractDbalEnqueueFailureStore $dispatchFailureStore,
        int $id,
        SymfonyStyle $io,
        Logger $logger
    ): int {
        $row = $dispatchFailureStore->find($id);

        if ($row === null) {
            $io->error(sprintf('No dispatch failure found with id "%d".', $id));

            return Command::FAILURE;
        }

        $sendBus = BusFactory::createSendBus($transportName, $transport, $profile->messageClasses());

        try {
            $sendBus->dispatch($profile->rebuildMessage($row));
        } catch (Throwable $e) {
            $dispatchFailureStore->markRetryFailed($id, $e->getMessage());
            $logger->error(sprintf('episciences:queue --retry-dispatch-failure=%d failed again: %s', $id, $e->getMessage()));
            $io->error(sprintf('Retry failed: %s', $e->getMessage()));

            return Command::FAILURE;
        }

        $dispatchFailureStore->delete($id);
        $io->success(sprintf('Dispatch failure #%d re-enqueued successfully and removed.', $id));

        return Command::SUCCESS;
    }
}
