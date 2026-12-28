<?php

declare(strict_types=1);

namespace Episciences\Tca\Ui;

/**
 * Answer to a button of the similarity check panel: done or refused, with the message shown to the editor (French
 * source string of the translation catalogs).
 */
final readonly class ActionOutcome
{
    private function __construct(public bool $done, public string $message)
    {
    }

    public static function done(string $message): self
    {
        return new self(true, $message);
    }

    public static function refused(string $message): self
    {
        return new self(false, $message);
    }
}
