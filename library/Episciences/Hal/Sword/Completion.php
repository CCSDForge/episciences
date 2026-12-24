<?php

declare(strict_types=1);

namespace Episciences\Hal\Sword;

/**
 * Metadata HAL may complete by itself (X-Allow-Completion header)
 */
enum Completion: string
{
    /** From the identifiers of the document (DOI, arXiv...) */
    case Identifiers = 'idext';
    /** From the PDF, read by GROBID */
    case Grobid = 'grobid';
    /** Affiliations of the authors, from AuréHAL */
    case Affiliation = 'affiliation';
}
