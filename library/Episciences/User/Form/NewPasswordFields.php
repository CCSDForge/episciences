<?php

declare(strict_types=1);

namespace Episciences\User\Form;

use Episciences\User\PasswordPolicy;
use Episciences\User\Validate\NewPassword;
use Zend_Form;
use Zend_Form_Decorator_Abstract;
use Zend_Form_Element;

/**
 * Fields of a new password (PASSWORD, confirmed by PASSWORD_VERIFY) and, when there is one, of the current password
 * (PREVIOUS_PASSWORD): the password policy, the autofill hints of browsers and password managers, and the help and
 * error messages tied to each field (WCAG 1.3.1, 3.3.1).
 */
final class NewPasswordFields
{
    public const PASSWORD = 'PASSWORD';
    public const PASSWORD_VERIFY = 'PASSWORD_VERIFY';
    public const PREVIOUS_PASSWORD = 'PREVIOUS_PASSWORD';

    /** Fields with a show/hide button (see public/js/user/password-visibility.js) */
    public const TOGGLE_ATTRIBUTE = 'data-password-toggle';

    /** Rules of the new password, for the live strength meter (see assets/password-strength.js) */
    public const RULES_ATTRIBUTE = 'data-password-rules';

    /** Login and e-mail address of a known account, refused inside its password */
    public const IDENTIFIERS_ATTRIBUTE = 'data-password-identifiers';

    private function __construct()
    {
    }

    /**
     * On account creation, the login and the e-mail address are read from the submitted form (see NewPassword)
     */
    public static function configure(Zend_Form $form): void
    {
        $password = $form->getElement(self::PASSWORD);
        if ($password instanceof Zend_Form_Element) {
            $password->removeValidator('StringLength');
            $password->addValidator(new NewPassword());
            $password->setDescription(sprintf(self::translate($form, 'Au moins %d caractères. Une phrase de plusieurs mots est facile à retenir.'), PasswordPolicy::MIN_LENGTH));
            self::describe($password, 'new-password');
            $password->setAttrib(self::RULES_ATTRIBUTE, self::json([
                'minLength' => PasswordPolicy::MIN_LENGTH,
                'minScore' => PasswordPolicy::MIN_SCORE,
                'scoredLength' => PasswordPolicy::SCORED_LENGTH,
                'siteName' => PasswordPolicy::SITE_NAME,
            ]));
        }

        foreach ([self::PASSWORD_VERIFY => 'new-password', self::PREVIOUS_PASSWORD => 'current-password'] as $name => $autocomplete) {
            $element = $form->getElement($name);
            if ($element instanceof Zend_Form_Element) {
                self::describe($element, $autocomplete);
            }
        }
    }

    /**
     * The login and e-mail address of the account, which cannot be its new password
     * @param list<?string> $identifiers
     */
    public static function setIdentifiers(Zend_Form $form, array $identifiers): void
    {
        $password = $form->getElement(self::PASSWORD);
        if ($password instanceof Zend_Form_Element) {
            // validators are keyed by class: this one replaces the previous one
            $password->addValidator(new NewPassword($identifiers));
            // the account of the page: the user already knows its login and address
            $password->setAttrib(self::IDENTIFIERS_ATTRIBUTE, self::json(array_values(array_filter(
                $identifiers,
                static fn(?string $identifier): bool => $identifier !== null && $identifier !== ''
            ))));
        }
    }

    /**
     * Flags the password fields in error, which then also refer to their error messages; to call after validation
     */
    public static function flagErrors(Zend_Form $form): void
    {
        foreach ([self::PASSWORD, self::PASSWORD_VERIFY, self::PREVIOUS_PASSWORD] as $name) {
            $element = $form->getElement($name);
            if ($element instanceof Zend_Form_Element && $element->hasErrors()) {
                $element->setAttrib('aria-invalid', 'true');
                $element->setAttrib('aria-describedby', self::helpId($element) . ' ' . self::errorsId($element));
            }
        }
    }

    public static function helpId(Zend_Form_Element $element): string
    {
        return $element->getName() . '-help';
    }

    public static function errorsId(Zend_Form_Element $element): string
    {
        return $element->getName() . '-errors';
    }

    private static function describe(Zend_Form_Element $element, string $autocomplete): void
    {
        $element->setAttribs([
            'autocomplete' => $autocomplete,
            'spellcheck' => 'false',
            'autocapitalize' => 'off',
            'aria-describedby' => self::helpId($element),
            self::TOGGLE_ATTRIBUTE => '1',
        ]);
        $element->setAttrib('maxlength', (string)PasswordPolicy::MAX_LENGTH);

        $description = $element->getDecorator('Description');
        if ($description instanceof Zend_Form_Decorator_Abstract) {
            $description->setOption('id', self::helpId($element));
        }

        $errors = $element->getDecorator('Errors');
        if ($errors instanceof Zend_Form_Decorator_Abstract) {
            $errors->setOption('id', self::errorsId($element));
        }
    }

    /**
     * JSON of an attribute value (escaped as HTML by the view helper)
     * @param array<mixed> $value
     */
    private static function json(array $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function translate(Zend_Form $form, string $message): string
    {
        $translator = $form->getTranslator();

        return $translator === null ? $message : (string)$translator->translate($message);
    }
}
