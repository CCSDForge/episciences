<?php

declare(strict_types=1);

namespace Episciences\Crossref;

use Episciences_Review;

/**
 * A paper whose Crossref metadata may be updated automatically: its journal and its DOI.
 */
final class AutoUpdateTarget
{
    public function __construct(
        public readonly Episciences_Review $journal,
        public readonly int $paperId,
        public readonly string $doi,
    ) {
    }
}
