<?php

declare(strict_types=1);

namespace unit\scripts\Tca;

use DateTimeImmutable;
use DateTimeZone;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\Report\JournalFilesReportStorage;
use Episciences\Tca\TcaServices;
use scripts\Command\AbstractTcaCommand;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use unit\library\Episciences\Tca\Operations\OperationsTestCase;

foreach (['TcaSubmitCommand', 'TcaStatusCommand', 'TcaRetryCommand', 'TcaCheckPendingCommand', 'TcaMaintenanceCommand', 'TcaGdprPurgeCommand', 'TcaRetentionPurgeCommand', 'TcaWebhookRegisterCommand'] as $command) {
    require_once __DIR__ . '/../../../../scripts/' . $command . '.php';
}

/**
 * The tca:* commands run on the handler test environment: real repositories on SQLite, the real client on a
 * MockHandler, a spied queue, an in-memory maintenance switch. The application is not bootstrapped.
 *
 * The services use the real clock: checks are created years ago, so that every delay is over.
 */
abstract class TcaCommandTestCase extends OperationsTestCase
{
    /** Reference secret of the spec, base64-encoded as in pwd.json. */
    protected const string WEBHOOK_SECRET = 'VHVybml0' . 'aW4yMDE4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new DateTimeImmutable('2023-01-02 10:00:00', new DateTimeZone('UTC'));
    }

    protected function services(string $webhookSecret = self::WEBHOOK_SECRET): TcaServices
    {
        return new TcaServices(
            self::tcaConfig($webhookSecret),
            $this->logger(),
            $this->recorder(),
            new RetryPolicy(maxAttempts: 1),
            new ArrayAdapter(0, false),
            $this->db(),
            self::queueOver($this->bus()),
            $this->maintenance(),
            new JournalFilesReportStorage(static fn(int $rvId): ?string => null)
        );
    }

    /** What the command printed, on one line: the boxes of SymfonyStyle wrap long messages. */
    protected static function printed(CommandTester $tester): string
    {
        return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $answers answers to the questions; none runs the command non-interactively
     */
    protected function execute(AbstractTcaCommand $command, array $input = [], array $answers = []): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute($input, ['interactive' => $answers !== []]);

        return $tester;
    }
}
