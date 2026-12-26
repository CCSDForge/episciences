<?php

declare(strict_types=1);

namespace Episciences\User;

use RuntimeException;

/**
 * Thrown when an account would be created with a first or last name that the account forms refuse
 * ({@see Validate\PersonName}, {@see Validate\SupportedCharacters}).
 */
final class InvalidPersonNameException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The first or last name of the new account is not accepted');
    }
}
