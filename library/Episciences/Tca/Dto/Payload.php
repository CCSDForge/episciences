<?php

declare(strict_types=1);

namespace Episciences\Tca\Dto;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

/**
 * Tolerant reader of a decoded Turnitin JSON object (spec §3.7).
 *
 * Turnitin adds fields and enum values without notice, so the reader never fails on what it does not know:
 * unknown fields are ignored, an optional field with an unexpected type reads as null.
 * It only fails (InvalidArgumentException) when a structural field the integration cannot work without is missing.
 *
 * Documented quirks handled here:
 * - RFC 3339 timestamps with or without fractional seconds, with "Z" or an offset;
 * - plain dates (submitted_date of the top matches) as opposed to full timestamps;
 * - percentages sent as integers or floats;
 * - counters (page_count, word_count) that are null until the submission is COMPLETE.
 */
final readonly class Payload
{
    /** RFC 3339 date-time; the fraction may be longer than the 6 digits PHP keeps. */
    private const string TIMESTAMP_PATTERN = '/^(\d{4}-\d{2}-\d{2})[Tt ](\d{2}:\d{2}:\d{2})(?:\.(\d+))?([Zz]|[+-]\d{2}:?\d{2})$/';

    /** @param array<array-key, mixed> $data */
    public function __construct(private array $data)
    {
    }

    /**
     * @throws InvalidArgumentException the body is not a JSON object
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($data)) {
            throw new InvalidArgumentException('A JSON object or array was expected.');
        }

        return new self($data);
    }

    /** @return array<array-key, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data) && $this->data[$key] !== null;
    }

    /**
     * @throws InvalidArgumentException the field is missing or is not a non-empty string
     */
    public function requiredString(string $key): string
    {
        $value = $this->optionalString($key);

        if ($value === null || $value === '') {
            throw new InvalidArgumentException(sprintf('Missing mandatory field "%s".', $key));
        }

        return $value;
    }

    public function optionalString(string $key): ?string
    {
        $value = $this->data[$key] ?? null;

        if (is_string($value)) {
            return $value;
        }

        // An identifier sent as a number (e.g. "submission_id": 123312 in a documented example)
        return is_int($value) ? (string)$value : null;
    }

    public function optionalInt(string $key): ?int
    {
        $value = $this->data[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (int)$value;
        }

        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int)$value : null;
    }

    /** Percentages are documented as numbers but sent as integers or floats. */
    public function optionalFloat(string $key): ?float
    {
        $value = $this->data[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            return (float)$value;
        }

        return is_string($value) && is_numeric($value) ? (float)$value : null;
    }

    public function optionalBool(string $key): ?bool
    {
        $value = $this->data[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /** RFC 3339 timestamp, null when missing or unparsable. */
    public function optionalTimestamp(string $key): ?DateTimeImmutable
    {
        $value = $this->optionalString($key);

        return $value === null ? null : self::parseTimestamp($value);
    }

    /** Plain date such as "2021-05-05", at midnight UTC; a full timestamp is accepted too. */
    public function optionalDate(string $key): ?DateTimeImmutable
    {
        $value = $this->optionalString($key);

        if ($value === null) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

            return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
        }

        return self::parseTimestamp($value);
    }

    /** @return list<string> the string items of a list, other items skipped */
    public function stringList(string $key): array
    {
        $value = $this->data[$key] ?? null;

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }

    /** Nested object, empty when missing or not an object. */
    public function object(string $key): self
    {
        $value = $this->data[$key] ?? null;

        return new self(is_array($value) ? $value : []);
    }

    /** @return list<self> the object items of a list, other items skipped */
    public function objectList(string $key): array
    {
        $value = $this->data[$key] ?? null;

        if (!is_array($value)) {
            return [];
        }

        $objects = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $objects[] = new self($item);
            }
        }

        return $objects;
    }

    /** @return list<self> when the payload itself is a JSON list of objects (GET /webhooks) */
    public function items(): array
    {
        return array_values(array_map(
            static fn(array $item): self => new self($item),
            array_filter($this->data, is_array(...))
        ));
    }

    /**
     * Parses an RFC 3339 timestamp: "2017-11-06T01:42:56.017Z", "2017-08-30T22:13:41Z", "...+02:00".
     * Fractions longer than microseconds are truncated. Returns null rather than failing on anything else.
     */
    public static function parseTimestamp(string $value): ?DateTimeImmutable
    {
        if (preg_match(self::TIMESTAMP_PATTERN, trim($value), $m) !== 1) {
            return null;
        }

        // An absent optional group is captured as an empty string, since the offset group follows it
        $fraction = $m[3] !== '' ? '.' . substr(str_pad($m[3], 6, '0'), 0, 6) : '';
        $offset = strtoupper($m[4]) === 'Z' ? '+00:00' : $m[4];

        try {
            return new DateTimeImmutable($m[1] . 'T' . $m[2] . $fraction . $offset);
        } catch (Exception) {
            return null;
        }
    }
}
