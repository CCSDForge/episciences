<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use InvalidArgumentException;

/**
 * HAL accounts owning a deposit made by the account of the API (On-Behalf-Of header)
 */
final readonly class OnBehalfOf
{
    /**
     * @param non-empty-list<string> $owners
     */
    private function __construct(private array $owners)
    {
    }

    public static function uid(int $uid): self
    {
        if ($uid < 1) {
            throw new InvalidArgumentException('Invalid HAL UID');
        }

        return new self(['uid|' . $uid]);
    }

    public static function login(string $login): self
    {
        return self::ofType('login', $login);
    }

    public static function idHal(string $idHal): self
    {
        return self::ofType('idhal', $idHal);
    }

    public static function orcid(string $orcid): self
    {
        if (preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/D', $orcid) !== 1) {
            throw new InvalidArgumentException('Invalid ORCID');
        }

        return new self(['orcid|' . $orcid]);
    }

    /**
     * Several owners for the same deposit
     */
    public function and(self $other): self
    {
        return new self(array_values(array_unique([...$this->owners, ...$other->owners])));
    }

    public function toHeader(): string
    {
        return implode(';', $this->owners);
    }

    /**
     * "|" and ";" separate the types and the owners, a control character would add a header
     */
    private static function ofType(string $type, string $value): self
    {
        if ($value === '' || preg_match('/[|;\s\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid HAL %s', $type));
        }

        return new self([$type . '|' . $value]);
    }
}
