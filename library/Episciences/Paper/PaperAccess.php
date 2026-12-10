<?php

declare(strict_types=1);

namespace Episciences\Paper;

/**
 * What the logged user wants to do with a paper of the editorial workflow: the refusals
 * that apply depend on it.
 */
enum PaperAccess
{
    /** Management partials and forms: a deleted or removed paper may still be read */
    case READ;

    /** Changes: every refusal applies */
    case MANAGE;

    public function refuses(ManagementRefusal $refusal): bool
    {
        return match ($this) {
            self::MANAGE => true,
            self::READ => $refusal !== ManagementRefusal::DELETED_OR_REMOVED,
        };
    }
}
