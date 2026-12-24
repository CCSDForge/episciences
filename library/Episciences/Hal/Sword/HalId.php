<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

use InvalidArgumentException;

/**
 * Identifier of a HAL document (hal-01234567, tel-01234567, sic_01234567...), with its version when it is known
 */
final readonly class HalId
{
    private const string PATTERN = '[a-z][a-z0-9]*(?:[-_][a-z0-9]+)*[-_]\d{5,}';

    public function __construct(
        public string $identifier,
        public ?int $version = null,
    ) {
        if (preg_match('/^' . self::PATTERN . '$/D', $identifier) !== 1) {
            throw new InvalidArgumentException('Invalid HAL identifier');
        }

        if ($version !== null && $version < 1) {
            throw new InvalidArgumentException('Invalid HAL document version');
        }
    }

    /**
     * Read "hal-01234567" or "hal-01234567v2"; null when the value is something else
     */
    public static function tryParse(string $value): ?self
    {
        if (preg_match('/^(' . self::PATTERN . ')(?:v([1-9]\d{0,5}))?$/D', strtolower(trim($value)), $matches) !== 1) {
            return null;
        }

        return new self($matches[1], isset($matches[2]) ? (int)$matches[2] : null);
    }

    /**
     * First HAL document whose URL is found in the text
     */
    public static function findInUrl(string $text): ?self
    {
        if (preg_match('#https?://[^\s"\'<>/]+/(?:[^\s"\'<>/]+/)*(' . self::PATTERN . '(?:v[1-9]\d{0,5})?)(?![a-z0-9])#i', $text, $matches) !== 1) {
            return null;
        }

        return self::tryParse($matches[1]);
    }

    public function withVersion(int $version): self
    {
        return new self($this->identifier, $version);
    }

    public function toString(): string
    {
        return $this->identifier . ($this->version === null ? '' : 'v' . $this->version);
    }
}
