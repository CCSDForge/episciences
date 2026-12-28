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
     * Browsers also decode the numeric references without their final semicolon.
     */
    private const string FORBIDDEN = '/[<>\p{Cc}]|&(?:#\d|#x[0-9a-f]|[a-z][a-z0-9]*;)/iu';

    /**
     * The named references that browsers decode without their final semicolon, even before other letters
     * (HTML standard, "Named character references"). Case-sensitive: "&reg" is one, "&Regan" is not.
     * Same list in public/js/administratepaper/invitereviewer-modal.js
     */
    private const string LEGACY_REFERENCES = 'Aacute|aacute|Acirc|acirc|acute|AElig|aelig|Agrave|agrave|AMP|amp|Aring|aring|Atilde|atilde|'
        . 'Auml|auml|brvbar|Ccedil|ccedil|cedil|cent|COPY|copy|curren|deg|divide|Eacute|eacute|Ecirc|ecirc|'
        . 'Egrave|egrave|ETH|eth|Euml|euml|frac12|frac14|frac34|GT|gt|Iacute|iacute|Icirc|icirc|iexcl|'
        . 'Igrave|igrave|iquest|Iuml|iuml|laquo|LT|lt|macr|micro|middot|nbsp|not|Ntilde|ntilde|Oacute|'
        . 'oacute|Ocirc|ocirc|Ograve|ograve|ordf|ordm|Oslash|oslash|Otilde|otilde|Ouml|ouml|para|plusmn|'
        . 'pound|QUOT|quot|raquo|REG|reg|sect|shy|sup1|sup2|sup3|szlig|THORN|thorn|times|Uacute|uacute|'
        . 'Ucirc|ucirc|Ugrave|ugrave|uml|Uuml|uuml|Yacute|yacute|yen|yuml';

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::INVALID_CHARACTERS => self::MESSAGE,
    ];

    #[\Override]
    public function isValid($value): bool
    {
        $this->_setValue(is_string($value) ? $value : '');

        // preg_match() returns false on invalid UTF-8: refused too
        if (
            !is_string($value) ||
            preg_match(self::FORBIDDEN, $value) !== 0 ||
            preg_match('/&(?:' . self::LEGACY_REFERENCES . ')/', $value) !== 0
        ) {
            $this->_error(self::INVALID_CHARACTERS);
            return false;
        }

        return true;
    }
}
