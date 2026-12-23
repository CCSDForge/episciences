<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Affiliation of an author: a structure of AuréHAL, or an organization described by its name and its ROR
 */
final readonly class Affiliation
{
    private const int MAX_NAME_LENGTH = 500;

    private function __construct(
        public string $name,
        public ?int $structureId = null,
        public ?string $ror = null,
    ) {
    }

    public static function structure(int $id, string $name): self
    {
        return new self($name, $id);
    }

    public static function organization(string $name, ?string $ror = null): self
    {
        return new self($name, null, $ror);
    }

    /**
     * @param mixed $data untrusted value: {name, structureId?, ror?}
     * @return self|null null when the value is not an affiliation
     */
    public static function tryFrom(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }

        $name = Text::clean($data['name'] ?? '', self::MAX_NAME_LENGTH);
        $structureId = filter_var($data['structureId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (is_int($structureId)) {
            return self::structure($structureId, $name);
        }

        return $name === '' ? null : self::organization($name, self::normalizeRor($data['ror'] ?? null));
    }

    /**
     * @return array{name: string, structureId: int|null, ror: string|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'structureId' => $this->structureId, 'ror' => $this->ror];
    }

    private static function normalizeRor(mixed $ror): ?string
    {
        return is_string($ror) && preg_match('~^(?:https?://ror\.org/)?(0[a-z0-9]{6}\d{2})$~Di', trim($ror), $matches) === 1
            ? 'https://ror.org/' . strtolower($matches[1])
            : null;
    }
}
