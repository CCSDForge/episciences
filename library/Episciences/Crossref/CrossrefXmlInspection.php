<?php

declare(strict_types=1);

namespace Episciences\Crossref;

/**
 * What CrossrefXmlInspector found in a Crossref deposit XML.
 */
final class CrossrefXmlInspection
{
    /**
     * @param list<string> $articleDois      <doi> of every journal_article/doi_data
     * @param list<string> $articleResources <resource> of every journal_article/doi_data
     */
    public function __construct(
        public readonly ?string $error,
        public readonly int $articleCount = 0,
        public readonly array $articleDois = [],
        public readonly array $articleResources = [],
    ) {
    }

    public function isWellFormed(): bool
    {
        return $this->error === null;
    }
}
