<?php

declare(strict_types=1);

namespace Episciences\Repositories;

/**
 * For a hooks class whose repository pages cannot be built by putting the
 * identifier in the URL template of the repository (metadata_sources.doc_url).
 */
interface DocumentPageInterface
{
    /**
     * @param string $identifier identifier of the paper, as stored
     * @param string $record metadata record stored with the paper, empty when it is not known
     */
    public static function getDocumentPageUrl(string $identifier, string $record = ''): string;
}
