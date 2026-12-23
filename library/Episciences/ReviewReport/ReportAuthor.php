<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

/**
 * Person named as an author of the review report
 */
final readonly class ReportAuthor
{
    private const int MAX_NAME_LENGTH = 200;
    private const int MAX_AFFILIATIONS = 20;

    /**
     * @param string|null $orcid 0000-0000-0000-0000
     * @param string|null $idHal idHAL, as a text or a number
     * @param list<Affiliation> $affiliations
     */
    public function __construct(
        public string $given,
        public string $family,
        public AuthorRole $role = AuthorRole::Author,
        public ?string $orcid = null,
        public ?string $idHal = null,
        public array $affiliations = [],
    ) {
    }

    /**
     * @param mixed $data untrusted value, as given by toArray()
     * @return self|null null when the value is not a person with a family name
     */
    public static function tryFrom(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }

        $family = Text::clean($data['family'] ?? '', self::MAX_NAME_LENGTH);
        $role = is_string($data['role'] ?? null) ? AuthorRole::tryFrom($data['role']) : null;

        if ($family === '' || $role === null) {
            return null;
        }

        return new self(
            Text::clean($data['given'] ?? '', self::MAX_NAME_LENGTH),
            $family,
            $role,
            self::normalizeOrcid($data['orcid'] ?? null),
            self::normalizeIdHal($data['idHal'] ?? null),
            self::affiliations($data['affiliations'] ?? null)
        );
    }

    public function fullName(): string
    {
        return trim($this->given . ' ' . $this->family);
    }

    /**
     * @return array{given: string, family: string, role: string, orcid: string|null, idHal: string|null, affiliations: list<array{name: string, structureId: int|null, ror: string|null}>}
     */
    public function toArray(): array
    {
        return [
            'given' => $this->given,
            'family' => $this->family,
            'role' => $this->role->value,
            'orcid' => $this->orcid,
            'idHal' => $this->idHal,
            'affiliations' => array_map(static fn(Affiliation $affiliation): array => $affiliation->toArray(), $this->affiliations),
        ];
    }

    public static function normalizeOrcid(mixed $orcid): ?string
    {
        return is_string($orcid) && preg_match('~^(?:https?://orcid\.org/)?(\d{4}-\d{4}-\d{4}-\d{3}[\dX])$~Di', trim($orcid), $matches) === 1
            ? strtoupper($matches[1])
            : null;
    }

    private static function normalizeIdHal(mixed $idHal): ?string
    {
        return (is_string($idHal) || is_int($idHal)) && preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/Di', (string)$idHal) === 1
            ? (string)$idHal
            : null;
    }

    /**
     * @return list<Affiliation>
     */
    private static function affiliations(mixed $data): array
    {
        $affiliations = is_array($data) ? array_map(Affiliation::tryFrom(...), array_values($data)) : [];

        return array_slice(array_values(array_filter($affiliations)), 0, self::MAX_AFFILIATIONS);
    }
}
