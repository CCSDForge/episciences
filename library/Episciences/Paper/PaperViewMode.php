<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * What the paper page shows to the logged user.
 */
enum PaperViewMode
{
    /** The whole page, as allowed by the roles of the user */
    case FULL;
    /** The conflict of interest declaration form, until the user answers it */
    case CONFLICT_DECLARATION;
    /** What the conflict of interest declaration page shows: record, files and datasets */
    case CONFLICT_SUMMARY;
}
