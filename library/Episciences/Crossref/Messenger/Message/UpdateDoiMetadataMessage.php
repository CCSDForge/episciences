<?php

declare(strict_types=1);

namespace Episciences\Crossref\Messenger\Message;

use InvalidArgumentException;

/**
 * Asks the crossref_deposit worker to send the metadata of a paper to Crossref again.
 *
 * Holds the paper ID only: the worker reads the paper state and generates the XML at
 * sending time, so the <timestamp> of the deposits follows the real sending order.
 */
final class UpdateDoiMetadataMessage
{
    public function __construct(public readonly int $paperId)
    {
        if ($paperId <= 0) {
            throw new InvalidArgumentException('UpdateDoiMetadataMessage requires a positive paper ID.');
        }
    }
}
