<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Log;

use DateTimeImmutable;
use Episciences\Tca\Log\RedactionProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\Log\RedactionProcessor
 */
final class RedactionProcessorTest extends TestCase
{
    private const string API_KEY = 'test-api-key-of-the-redaction-tests';
    private const string SECRET = 'VHVybml0' . 'aW4yMDE4';

    public function testMasksSensitiveKeysAtAnyDepth(): void
    {
        $record = $this->process('Creating a submission', [
            'body' => [
                'metadata' => [
                    'group_context' => [
                        'owners' => [['id' => '3', 'given_name' => 'Ada', 'family_name' => 'Lovelace', 'email' => 'ada@example.org']],
                    ],
                ],
            ],
            'signing_secret' => 'anything',
            'Authorization' => 'Bearer xyz',
            'viewer_url' => 'https://tenant.turnitin.com/viewer',
        ]);

        $owner = $record->context['body']['metadata']['group_context']['owners'][0];
        self::assertSame(['id' => '3', 'given_name' => '[REDACTED]', 'family_name' => '[REDACTED]', 'email' => '[REDACTED]'], $owner);
        self::assertSame('[REDACTED]', $record->context['signing_secret']);
        self::assertSame('[REDACTED]', $record->context['Authorization']);
        self::assertSame('[REDACTED]', $record->context['viewer_url']);
    }

    public function testMasksTheConfiguredSecretsInEveryString(): void
    {
        $record = $this->process('Key ' . self::API_KEY . ' refused', [
            'error' => 'secret ' . self::SECRET . ' invalid',
        ], ['extra' => self::API_KEY]);

        self::assertSame('Key [REDACTED] refused', $record->message);
        self::assertSame('secret [REDACTED] invalid', $record->context['error']);
        self::assertSame('[REDACTED]', $record->extra['extra']);
    }

    public function testMasksBearerTokensAndJwts(): void
    {
        $record = $this->process('Header was Authorization: Bearer abc.def-123', [
            'url' => 'https://tenant.turnitin.com/viewer?token=' . implode('.', ['eyJhbGciOiJIUzI1NiJ9', 'eyJzdWIiOiI3In0', 'c2ln-bmF0_dXJl']) . '&x=1',
        ]);

        self::assertSame('Header was Authorization: Bearer [REDACTED]', $record->message);
        self::assertSame('https://tenant.turnitin.com/viewer?token=[REDACTED]&x=1', $record->context['url']);
    }

    public function testMasksTokenParametersWhateverTheirFormat(): void
    {
        $record = $this->process('Launch https://tenant.turnitin.com/viewer?lang=fr&token=opaque123&x=1', [
            'redirect' => 'https://tenant.turnitin.com/viewer?access_token=abc#top',
        ]);

        self::assertSame('Launch https://tenant.turnitin.com/viewer?lang=fr&token=[REDACTED]&x=1', $record->message);
        self::assertSame('https://tenant.turnitin.com/viewer?access_token=[REDACTED]#top', $record->context['redirect']);
    }

    public function testRedactsExceptionsOfTheContext(): void
    {
        $previous = new \RuntimeException('reset while sending ' . self::API_KEY);
        $record = $this->process('failed', ['exception' => new \LogicException('call to https://t.example/v?token=opaque9 failed', 0, $previous)]);

        $text = $record->context['exception'];
        self::assertIsString($text);
        self::assertStringContainsString('LogicException: call to https://t.example/v?token=[REDACTED] failed', $text);
        self::assertStringContainsString('RuntimeException: reset while sending [REDACTED]', $text);
        self::assertStringNotContainsString('opaque9', $text);
    }

    public function testRedactsStringableValues(): void
    {
        $value = new class implements \Stringable {
            public function __toString(): string
            {
                return 'Bearer abc123';
            }
        };

        self::assertSame('Bearer [REDACTED]', $this->process('x', ['value' => $value])->context['value']);
    }

    public function testRedactsObjectsOfTheContext(): void
    {
        $serializable = new class implements \JsonSerializable {
            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                return ['email' => 'ada@example.org', 'id' => 7];
            }
        };
        $plain = new class {
            public string $email = 'ada@example.org';
        };
        $date = new \DateTimeImmutable('2026-11-24');

        $context = $this->process('x', ['owner' => $serializable, 'editor' => $plain, 'at' => $date])->context;

        self::assertSame(['email' => '[REDACTED]', 'id' => 7], $context['owner']);
        self::assertStringStartsWith('[object class@anonymous', $context['editor']);
        self::assertStringNotContainsString('ada@', (string)json_encode($context));
        self::assertSame($date, $context['at']);
    }

    public function testLeavesTheRestUntouched(): void
    {
        $context = ['endpoint' => 'GET /submissions/{id}', 'http_status' => 200, 'submission_id' => 's1', 'ok' => true];

        self::assertSame($context, $this->process('Turnitin call', $context)->context);
    }

    public function testIgnoresTooShortSecrets(): void
    {
        // An empty or tiny secret would otherwise mask every occurrence of common text
        $processor = new RedactionProcessor(['', 'abc']);
        $record = $processor(new LogRecord(new DateTimeImmutable(), 'tca', Level::Info, 'abc def'));

        self::assertSame('abc def', $record->message);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $extra
     */
    private function process(string $message, array $context, array $extra = []): LogRecord
    {
        $processor = new RedactionProcessor([self::API_KEY, self::SECRET]);

        return $processor(new LogRecord(new DateTimeImmutable(), 'tca', Level::Info, $message, $context, $extra));
    }
}
