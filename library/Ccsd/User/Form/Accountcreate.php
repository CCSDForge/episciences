<?php

use Episciences\User\Form\MultiTextErrors;
use Episciences\User\Form\NewPasswordFields;
use Episciences\User\Validate\EmailAvailability;

/**
 * Formulaire de création de compte
 * @author rtournoy
 *
 */
class Ccsd_User_Form_Accountcreate extends Ccsd_Form
{

    const ACCOUNT_CREATED_SUCCESS = 'Compte créé';

    const ACCOUNT_CREATED_FAIL = 'Échec de la création du compte';

    public function init ()
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountcreate.ini'));

        $elem = $this->getElement('USERNAME');
        if ($elem) {
            $options = array(
                    'table' => 'T_UTILISATEURS',
                    'field' => 'USERNAME',
                    'adapter' => Ccsd_Db_Adapter_Cas::getAdapter()
            );
            $validator = new Zend_Validate_Db_NoRecordExists($options);
            $elem->addValidator($validator);
        }

        $email = $this->getElement('EMAIL');
        if ($email) {
            $validator = new EmailAvailability(
                0,
                EmailAvailability::DEFAULT_MESSAGE
            );
            $email->addValidator($validator);
        }

        // the password cannot be the login nor the e-mail address submitted with it
        NewPasswordFields::configure($this);
        $this->configureAccessibility();
    }

    /**
     * Ties each visible field to its help text and error container (WCAG 1.3.1, 3.3.1)
     * and exposes HTML5 required semantics.
     */
    protected function configureAccessibility(): void
    {
        foreach ($this->getElements() as $element) {
            if ($element instanceof Zend_Form_Element_Hidden || $element instanceof Zend_Form_Element_Hash) {
                continue;
            }

            if ($element->isRequired()) {
                $element->setAttrib('required', 'required');
            }

            $helpId = $element->getName() . '-help';
            $errorsId = $element->getName() . '-errors';

            $description = $element->getDecorator('Description');
            if ($description instanceof Zend_Form_Decorator_Abstract) {
                $description->setOption('id', $helpId);
            }

            $errors = $element->getDecorator('Errors');
            if ($errors instanceof Zend_Form_Decorator_Abstract) {
                $errors->setOption('id', $errorsId);
            }
            MultiTextErrors::attach($element, $errorsId);

            if ((string)$element->getDescription() !== '' && !$element->getAttrib('aria-describedby')) {
                $element->setAttrib('aria-describedby', $helpId);
            }
        }
    }

    /**
     * Flags all fields in error with aria-invalid, aria-describedby and Bootstrap has-error class.
     */
    protected function flagFieldErrors(): void
    {
        foreach ($this->getElements() as $element) {
            if (!$element->hasErrors()) {
                continue;
            }

            $element->setAttrib('aria-invalid', 'true');

            $errorsId = $element->getName() . '-errors';
            $describedBy = trim((string)$element->getAttrib('aria-describedby'));
            $ids = $describedBy === '' ? [] : (preg_split('/\s+/', $describedBy) ?: []);
            if (!in_array($errorsId, $ids, true)) {
                $ids[] = $errorsId;
            }
            $element->setAttrib('aria-describedby', implode(' ', $ids));

            $htmlTag = $element->getDecorator('HtmlTag');
            if ($htmlTag instanceof Zend_Form_Decorator_Abstract) {
                $class = (string)$htmlTag->getOption('class');
                if (!str_contains($class, 'has-error')) {
                    $htmlTag->setOption('class', trim($class . ' has-error'));
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function isValid($data): bool
    {
        $valid = parent::isValid($data);
        NewPasswordFields::flagErrors($this);
        $this->flagFieldErrors();

        return $valid;
    }
}



