<?php

declare(strict_types=1);

namespace Episciences\User;

/**
 * Result of the confirmation of a new e-mail address: the account it applies to, when the link was valid
 */
final class EmailChangeConfirmation
{
    public function __construct(
        public readonly EmailChangeStatus $status,
        public readonly ?int $uid = null
    ) {
    }
}
