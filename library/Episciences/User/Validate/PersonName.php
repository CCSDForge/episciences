<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Zend_Validate_Abstract;

/**
 * First, middle or last name typed in a form: plain text, without markup nor control characters.
 *
 * To use where a name is typed, never in the setters of the user models: they also load the existing accounts,
 * some of them created by other applications, which must keep working whatever their names.
 */
final class PersonName extends Zend_Validate_Abstract
{
    public const string INVALID_CHARACTERS = 'personNameInvalidCharacters';

    public const string MESSAGE = 'Un nom ou un prénom ne peut contenir ni les signes < et >, ni code HTML, ni caractère de contrôle.';

    /**
     * An angle bracket, a control character or an HTML character reference; a lone "&" is allowed.
     * Browsers also decode the numeric references, &lt and &gt without their final semicolon.
     */
    private const string FORBIDDEN = '/[<>\p{Cc}]|&(?:#\d|#x[0-9a-f]|[lg]t|[a-z][a-z0-9]*;)/iu';

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::INVALID_CHARACTERS => self::MESSAGE,
    ];

    #[\Override]
    public function isValid($value): bool
    {
        $this->_setValue(is_string($value) ? $value : '');

        // preg_match() returns false on invalid UTF-8: refused too
        if (!is_string($value) || preg_match(self::FORBIDDEN, $value) !== 0) {
            $this->_error(self::INVALID_CHARACTERS);
            return false;
        }

        return true;
    }
}
