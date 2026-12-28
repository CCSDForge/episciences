<?php

declare(strict_types=1);

namespace Episciences\Tca\Log;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Removes secrets and personal data from every Turnitin log record before it is written (spec §4.10).
 *
 * Redacted:
 * - values of sensitive keys anywhere in the context and extra (API key, signing secret, bearer token, viewer URL,
 *   the email, given_name and family_name of the group_context owners, and the manuscript file names and paths,
 *   chosen by the authors and often holding their names);
 * - in every string, message included: the configured secrets, "Bearer <token>", JWT-like tokens, and the value of
 *   token-like URL parameters (the viewer URL carries its bearer token in one, whatever its format);
 * - exceptions and stringable objects of the context: turned into redacted text, since Monolog would otherwise write
 *   their message (which may quote a URL or a response) as is; JSON-serializable objects: their data, redacted; any
 *   other object (whose public properties Monolog would write as they are): its class name only. Dates and enums are
 *   kept.
 *
 * Monolog 3 processors receive and return a LogRecord, not an array.
 */
final readonly class RedactionProcessor implements ProcessorInterface
{
    public const string MASK = '[REDACTED]';

    /** Keys whose value is always masked, compared case-insensitively. */
    private const array SENSITIVE_KEYS = [
        'authorization',
        'api_key',
        'apikey',
        'signing_secret',
        'webhook_secret',
        'secret',
        'token',
        'viewer_url',
        'email',
        'given_name',
        'family_name',
        // Manuscript file names are chosen by the authors and often hold their names; paths hold them too
        'file_name',
        'filename',
        'path',
    ];

    private const string BEARER_PATTERN = '/Bearer\s+[^\s"\']+/i';
    private const string JWT_PATTERN = '/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/';
    private const string URL_TOKEN_PATTERN = '/([?&](?:token|jwt|access_token|id_token|auth|signature|sig|key)=)[^&#\s"\']+/i';

    /** @var list<string> */
    private array $secrets;

    /**
     * @param list<string> $secrets literal values to mask wherever they appear (API key, signing secret)
     */
    public function __construct(array $secrets = [])
    {
        // Masks the longest secrets first, so that one containing another is fully hidden
        $secrets = array_values(array_filter($secrets, static fn(string $secret): bool => strlen($secret) >= 8));
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->secrets = $secrets;
    }

    #[\Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactString($record->message),
            context: $this->redactArray($record->context),
            extra: $this->redactArray($record->extra)
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)
                ? self::MASK
                : $this->redactValue($value);
        }

        return $data;
    }

    private function redactValue(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => $this->redactArray($value),
            is_string($value) => $this->redactString($value),
            $value instanceof Throwable => $this->redactThrowable($value),
            $value instanceof Stringable => $this->redactString((string)$value),
            $value instanceof JsonSerializable => $this->redactValue($value->jsonSerialize()),
            $value instanceof DateTimeInterface, $value instanceof UnitEnum => $value,
            // The formatter would write its public properties as they are: only its class is logged
            is_object($value) => '[object ' . $value::class . ']',
            default => $value,
        };
    }

    /**
     * An exception as text: class, redacted message and origin, then the same for its previous exceptions.
     * The stack trace is left out: its arguments may hold anything.
     */
    private function redactThrowable(Throwable $e): string
    {
        $lines = [];

        for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
            $lines[] = sprintf(
                '%s: %s at %s:%d',
                $current::class,
                $this->redactString($current->getMessage()),
                $current->getFile(),
                $current->getLine()
            );
        }

        return implode(' <- ', $lines);
    }

    private function redactString(string $value): string
    {
        if ($this->secrets !== []) {
            $value = str_replace($this->secrets, self::MASK, $value);
        }

        $value = (string)preg_replace(self::BEARER_PATTERN, 'Bearer ' . self::MASK, $value);
        $value = (string)preg_replace(self::URL_TOKEN_PATTERN, '$1' . self::MASK, $value);

        return (string)preg_replace(self::JWT_PATTERN, self::MASK, $value);
    }
}
