<?php

declare(strict_types=1);

namespace Episciences\User\Validate;

use Zend_Form;
use Zend_Form_Element;
use Zend_Validate_Abstract;

/**
 * Validates that a value only has characters that the account tables can store: their columns are in utf8mb3,
 * without the characters beyond U+FFFF (e.g. emoji).
 */
final class SupportedCharacters extends Zend_Validate_Abstract
{
    public const string UNSUPPORTED = 'unsupportedCharacters';

    /** Fields of the account forms saved in these columns */
    private const array FIELDS = ['USERNAME', 'CIV', 'FIRSTNAME', 'MIDDLENAME', 'LASTNAME', 'SCREEN_NAME'];

    /** @var array<string, string> */
    protected $_messageTemplates = [
        self::UNSUPPORTED => 'Ce champ contient des caractères non pris en charge (un emoji, par exemple).',
    ];

    /**
     * Adds the validator to the fields of the form that need it. The next validators are skipped when it fails:
     * to call before adding those that look for the value in the database.
     */
    public static function attach(Zend_Form $form): void
    {
        foreach (self::FIELDS as $name) {
            $element = $form->getElement($name);
            if ($element instanceof Zend_Form_Element) {
                $element->addValidator(new self(), true);
            }
        }
    }

    #[\Override]
    public function isValid($value): bool
    {
        if (is_string($value)
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value) === 0) {
            return true;
        }

        $this->_error(self::UNSUPPORTED);

        return false;
    }
}
