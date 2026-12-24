<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Zend_Validate_Abstract;

/**
 * Validates that a value only has the characters of a Mastodon, Bluesky or X handle, or of the URL of a profile:
 * letters, digits and @ . _ - : /
 */
final class SocialMediaHandle extends Zend_Validate_Abstract
{
    public const string INVALID_HANDLE = 'invalidSocialMediaHandle';

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::INVALID_HANDLE => "Cet identifiant n'est pas valide : seuls les lettres, les chiffres et les caractères @ . _ - : / sont acceptés.",
    ];

    #[\Override]
    public function isValid($value): bool
    {
        if (is_string($value) && preg_match('~^[\p{L}\p{N}@._:/-]+$~Du', trim($value)) === 1) {
            return true;
        }

        $this->_error(self::INVALID_HANDLE);

        return false;
    }
}
