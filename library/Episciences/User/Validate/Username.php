<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Zend_Validate_Abstract;

/**
 * Login of an account being created: 3 to 100 letters (of any alphabet), digits, spaces and _ - . @ +
 *
 * For account creation only, never in the setter of the user models nor on login, lost password or lost login:
 * the accounts are shared with other applications, and an existing one must keep working whatever its login.
 */
final class Username extends Zend_Validate_Abstract
{
    public const int MIN_LENGTH = 3;
    public const int MAX_LENGTH = 100;

    public const string INVALID_LENGTH = 'usernameInvalidLength';
    public const string INVALID_CHARACTERS = 'usernameInvalidCharacters';

    private const string ALLOWED = '/^[\w \-.@+]*$/Du';

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::INVALID_LENGTH => "Le nom d'utilisateur doit contenir entre 3 et 100 caractères.",
        self::INVALID_CHARACTERS => "Le nom d'utilisateur ne peut contenir que des lettres, des chiffres, des espaces et les caractères _ - . @ +",
    ];

    #[\Override]
    public function isValid($value): bool
    {
        $this->_setValue(is_string($value) ? $value : '');

        // preg_match() returns false on invalid UTF-8: refused too
        if (!is_string($value) || preg_match(self::ALLOWED, $value) !== 1) {
            $this->_error(self::INVALID_CHARACTERS);
            return false;
        }

        $length = mb_strlen($value, 'UTF-8');
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            $this->_error(self::INVALID_LENGTH);
            return false;
        }

        return true;
    }
}
