<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * Why an editor may not reassign a paper to another editor.
 */
enum ReassignmentRefusal
{
    /** Journal or special-issue volume settings do not allow editor reassignment */
    case NOT_ALLOWED_BY_SETTINGS;

    /** Acting user is neither an assigned editor of the paper nor a secretary, or is the paper's contributor */
    case NOT_AUTHORIZED_ON_PAPER;

    /** Requested target editor is not an eligible editor of the paper's volume */
    case INVALID_TARGET_EDITOR;
}
