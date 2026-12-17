<?php

declare(strict_types=1);

namespace Episciences\User\Form;

use Zend_Form;
use Zend_Form_Element;

/**
 * Scripts of an account form, read from its fields (see user/account_form.phtml): every account form gets the
 * shared enhancements, the password fields their show/hide button and strength meter, the ALTCHA widget its script.
 */
final class AccountFormAssets
{
    /** Hidden element that renders the ALTCHA widget (see UserDefaultController::addAltchaWidgetToForm()) */
    public const ALTCHA_ELEMENT = 'a-fake-element';

    /** Marks the forms enhanced by FORM_SCRIPT */
    public const FORM_ATTRIBUTE = 'data-account-form';

    public const FORM_SCRIPT = '/js/user/account-form.js';
    public const PASSWORD_VISIBILITY_SCRIPT = '/js/user/password-visibility.js';

    public const PASSWORD_STRENGTH_ENTRY = 'password-strength';
    public const ALTCHA_ENTRY = 'altcha';

    private function __construct()
    {
    }

    /**
     * Static scripts (public/js) of the form
     * @return list<string>
     */
    public static function scripts(Zend_Form $form): array
    {
        $scripts = [self::FORM_SCRIPT];
        if (self::hasPasswordField($form)) {
            $scripts[] = self::PASSWORD_VISIBILITY_SCRIPT;
        }

        return $scripts;
    }

    /**
     * Webpack entries of the form
     * @return list<string>
     */
    public static function webpackEntries(Zend_Form $form): array
    {
        $entries = [];
        if (self::hasPasswordField($form)) {
            $entries[] = self::PASSWORD_STRENGTH_ENTRY;
        }
        if ($form->getElement(self::ALTCHA_ELEMENT) instanceof Zend_Form_Element) {
            $entries[] = self::ALTCHA_ENTRY;
        }

        return $entries;
    }

    /**
     * A field configured by NewPasswordFields, subforms included
     */
    private static function hasPasswordField(Zend_Form $form): bool
    {
        foreach ($form->getElements() as $element) {
            if ($element instanceof Zend_Form_Element && $element->getAttrib(NewPasswordFields::TOGGLE_ATTRIBUTE)) {
                return true;
            }
        }
        foreach ($form->getSubForms() as $subForm) {
            if (self::hasPasswordField($subForm)) {
                return true;
            }
        }

        return false;
    }
}
