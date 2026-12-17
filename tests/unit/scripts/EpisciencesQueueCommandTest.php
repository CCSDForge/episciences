<?php

namespace unit\scripts;

use EpisciencesQueueCommand;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Throwable;

require_once __DIR__ . '/../../../scripts/EpisciencesQueueCommand.php';

/**
 * Unit tests for EpisciencesQueueCommand's option validation (--transport,
 * exactly-one-action), all of which runs before bootstrap() and is
 * therefore testable without a DB.
 */
class EpisciencesQueueCommandTest extends TestCase
{
    private Command $command;
    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $application = new Application();
        $application->addCommand(new EpisciencesQueueCommand());
        $this->command = $application->find('episciences:queue');
        $this->commandTester = new CommandTester($this->command);
    }

    public function testCommandName(): void
    {
        self::assertSame('episciences:queue', $this->command->getName());
    }

    public function testHasExpectedOptions(): void
    {
        $definition = $this->command->getDefinition();
        self::assertInstanceOf(InputDefinition::class, $definition);

        foreach (['transport', 'stats', 'list-failed', 'retry', 'retry-all', 'limit', 'setup', 'list-dispatch-failures', 'retry-dispatch-failure'] as $option) {
            self::assertTrue($definition->hasOption($option), "Missing option --{$option}");
        }
    }

    public function testFailsWhenTransportOptionIsMissing(): void
    {
        $this->commandTester->execute(['--stats' => true]);

        self::assertSame(1, $this->commandTester->getStatusCode());
        self::assertStringContainsString('--transport is required', $this->commandTester->getDisplay());
    }

    public function testFailsWhenTransportIsUnknown(): void
    {
        $this->commandTester->execute(['--transport' => 'not_a_real_transport', '--stats' => true]);

        self::assertSame(1, $this->commandTester->getStatusCode());
        self::assertStringContainsString('Unknown transport "not_a_real_transport"', $this->commandTester->getDisplay());
    }

    public function testFailsWhenNoActionProvided(): void
    {
        $this->commandTester->execute(['--transport' => 'solr_index']);

        self::assertSame(1, $this->commandTester->getStatusCode());
        // SymfonyStyle word-wraps long error messages onto multiple lines, so
        // normalise whitespace before the substring check instead of
        // asserting on the terminal's wrapped output verbatim.
        self::assertStringContainsString(
            'Exactly one of --stats, --list-failed, --retry, --retry-all, --setup, --list-dispatch-failures or --retry-dispatch-failure',
            preg_replace('/\s+/', ' ', $this->commandTester->getDisplay()) ?? ''
        );
    }

    public function testFailsWhenMultipleActionsProvided(): void
    {
        $this->commandTester->execute(['--transport' => 'solr_index', '--stats' => true, '--list-failed' => true]);

        self::assertSame(1, $this->commandTester->getStatusCode());
        self::assertStringContainsString(
            'Exactly one of --stats, --list-failed, --retry, --retry-all, --setup, --list-dispatch-failures or --retry-dispatch-failure',
            preg_replace('/\s+/', ' ', $this->commandTester->getDisplay()) ?? ''
        );
    }

    public function testFailsWhenLimitIsNotAPositiveInteger(): void
    {
        foreach (['0', '-5', 'abc'] as $invalidLimit) {
            $this->commandTester->execute(['--transport' => 'solr_index', '--retry-all' => true, '--limit' => $invalidLimit]);

            self::assertSame(1, $this->commandTester->getStatusCode());
            self::assertStringContainsString('--limit must be a positive integer', $this->commandTester->getDisplay());
        }
    }

    public function testUnwrapHandlerFailureReturnsTheErrorKeyedByHandlerName(): void
    {
        $handlerError = new RuntimeException('Solr is down');
        $wrapper = new HandlerFailedException(
            new Envelope(new stdClass()),
            ['App\\Handler\\IndexPaperHandler::__invoke' => $handlerError]
        );

        self::assertSame($handlerError, $this->unwrapHandlerFailure($wrapper));
    }

    public function testUnwrapHandlerFailureReturnsTheFirstOfSeveralHandlerErrors(): void
    {
        $firstError = new RuntimeException('first');
        $wrapper = new HandlerFailedException(
            new Envelope(new stdClass()),
            ['FirstHandler' => $firstError, 'SecondHandler' => new RuntimeException('second')]
        );

        self::assertSame($firstError, $this->unwrapHandlerFailure($wrapper));
    }

    public function testUnwrapHandlerFailureKeepsOtherErrors(): void
    {
        $error = new RuntimeException('connection refused');

        self::assertSame($error, $this->unwrapHandlerFailure($error));
    }

    public function testRunRetryAllHandlesEmptyFailureQueue(): void
    {
        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects(self::once())->method('all')->with(500)->willReturn([]);
        $receiver->expects(self::never())->method('ack');

        $handleBus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([]))]);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $status = $this->invokeRunRetryAll($receiver, $handleBus, new EventDispatcher(), 'solr_index', 500, $io, new NullLogger());

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('No failed messages to retry.', $output->fetch());
    }

    public function testRunRetryAllSucceedsAndStripsErrorDetailsStampAndDispatchesWorkerEvent(): void
    {
        $msg1 = (object) ['docId' => 101];
        $msg2 = (object) ['docId' => 102];

        $env1 = (new Envelope($msg1))->with(
            new TransportMessageIdStamp(11),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'Old error 1'),
        );
        $env2 = (new Envelope($msg2))->with(
            new TransportMessageIdStamp(12),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'Old error 2'),
        );

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects(self::once())->method('all')->with(10)->willReturn([$env1, $env2]);

        $acked = [];
        $receiver->expects(self::exactly(2))
            ->method('ack')
            ->willReturnCallback(static function (Envelope $envelope) use (&$acked): void {
                $acked[] = $envelope->last(TransportMessageIdStamp::class)?->getId();
            });

        $handled = [];
        $handler = static function (stdClass $message) use (&$handled): void {
            $handled[] = $message->docId;
        };

        $dispatcher = new EventDispatcher();
        $receivedEvents = [];
        $dispatcher->addListener(
            WorkerMessageReceivedEvent::class,
            static function (WorkerMessageReceivedEvent $event) use (&$receivedEvents): void {
                $receivedEvents[] = [
                    'transport' => $event->getReceiverName(),
                    'id' => $event->getEnvelope()->last(TransportMessageIdStamp::class)?->getId(),
                ];
            }
        );

        $dispatchedEnvelopes = [];
        $recordingMiddleware = new class ($dispatchedEnvelopes) implements MiddlewareInterface {
            /** @param list<Envelope> $dispatchedEnvelopes */
            public function __construct(private array &$dispatchedEnvelopes)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->dispatchedEnvelopes[] = $envelope;

                return $stack->next()->handle($envelope, $stack);
            }
        };

        $handleBus = new MessageBus([
            $recordingMiddleware,
            new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$handler]])),
        ]);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $status = $this->invokeRunRetryAll($receiver, $handleBus, $dispatcher, 'solr_index', 10, $io, new NullLogger());

        self::assertSame(Command::SUCCESS, $status);
        self::assertCount(2, $dispatchedEnvelopes);
        self::assertNull($dispatchedEnvelopes[0]->last(ErrorDetailsStamp::class));
        self::assertNull($dispatchedEnvelopes[1]->last(ErrorDetailsStamp::class));
        self::assertSame([101, 102], $handled);
        self::assertSame([11, 12], $acked);
        self::assertSame([
            ['transport' => 'solr_index', 'id' => 11],
            ['transport' => 'solr_index', 'id' => 12],
        ], $receivedEvents);
        $display = $output->fetch();
        self::assertStringContainsString('Retried 2 message(s) successfully.', $display);
        self::assertStringNotContainsString('The limit of', $display);
    }

    public function testRunRetryAllContinuesOnFailureAndLeavesFailedMessageUnacked(): void
    {
        $msgOk = (object) ['docId' => 201, 'fail' => false];
        $msgFail = (object) ['docId' => 202, 'fail' => true];

        $envOk = (new Envelope($msgOk))->with(
            new TransportMessageIdStamp(21),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'Previous error'),
        );
        $envFail = (new Envelope($msgFail))->with(
            new TransportMessageIdStamp(22),
            new ErrorDetailsStamp(RuntimeException::class, 0, 'Previous error'),
        );

        $receiver = $this->createMock(ListableReceiverInterface::class);
        $receiver->expects(self::once())->method('all')->with(2)->willReturn([$envOk, $envFail]);

        $acked = [];
        $receiver->expects(self::once())
            ->method('ack')
            ->willReturnCallback(static function (Envelope $envelope) use (&$acked): void {
                $acked[] = $envelope->last(TransportMessageIdStamp::class)?->getId();
            });

        $handler = static function (stdClass $message): void {
            if ($message->fail) {
                throw new RuntimeException('Bad <xml> value');
            }
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('episciences:queue --retry-all failed for message #22: Bad <xml> value');

        $handleBus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [$handler]]))]);
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);

        $status = $this->invokeRunRetryAll($receiver, $handleBus, new EventDispatcher(), 'solr_index', 2, $io, $logger);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame([21], $acked);
        $display = preg_replace('/\s+/', ' ', $output->fetch()) ?? '';
        self::assertStringContainsString('Message #22 failed: Bad <xml> value', $display);
        self::assertStringContainsString('Retried 2 message(s): 1 succeeded, 1 failed (left in the failure queue).', $display);
        self::assertStringContainsString('The limit of 2 message(s) was reached', $display);
    }

    private function invokeRunRetryAll(
        ListableReceiverInterface $failureTransport,
        MessageBus $handleBus,
        EventDispatcher $dispatcher,
        string $transportName,
        int $limit,
        SymfonyStyle $io,
        LoggerInterface $logger
    ): int {
        $command = new EpisciencesQueueCommand();
        $method = new ReflectionMethod(EpisciencesQueueCommand::class, 'runRetryAll');

        return $method->invoke($command, $failureTransport, $handleBus, $dispatcher, $transportName, $limit, $io, $logger);
    }

    private function unwrapHandlerFailure(Throwable $e): Throwable
    {
        $method = new ReflectionMethod(EpisciencesQueueCommand::class, 'unwrapHandlerFailure');

        return $method->invoke(null, $e);
    }
}
