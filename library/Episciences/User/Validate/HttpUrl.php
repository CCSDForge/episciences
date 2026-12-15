<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Episciences_Tools;
use Zend_Validate_Abstract;

/**
 * Validates that a value is a well-formed HTTP or HTTPS URL (same rule as Episciences_User::setWebSites()).
 */
final class HttpUrl extends Zend_Validate_Abstract
{
    public const INVALID_URL = 'invalidHttpUrl';

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::INVALID_URL => "'%value%' n'est pas une URL valide (doit commencer par http:// ou https://).",
    ];

    public function isValid($value): bool
    {
        if (!is_string($value)) {
            $this->_error(self::INVALID_URL);
            return false;
        }

        $trimmed = trim($value);
        $this->_setValue($trimmed);

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false || !Episciences_Tools::isHttpUrl($trimmed)) {
            $this->_error(self::INVALID_URL);
            return false;
        }

        return true;
    }
}
