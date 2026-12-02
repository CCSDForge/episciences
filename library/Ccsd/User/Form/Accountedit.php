<?php

use Episciences\User\Form\MultiTextErrors;

/**
 * Formulaire d'édition des données utilisateur
 * @author rtournoy
 *
 */
class Ccsd_User_Form_Accountedit extends Ccsd_Form
{
  
    public function init ()
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountedit.ini', 'ccsd-account-edit'));
        $this->configureElementsAccessibility($this);
    }

    /**
     * Ties each visible field to its help text and error container (WCAG 1.3.1, 3.3.1)
     * and exposes HTML5 required semantics.
     */
    protected function configureElementsAccessibility(Zend_Form $form): void
    {
        foreach ($form->getElements() as $element) {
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
     * Flags all fields in error (including subforms) with aria-invalid, aria-describedby and has-error.
     */
    protected function flagFormErrors(Zend_Form $form): void
    {
        foreach ($form->getElements() as $element) {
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

        foreach ($form->getSubForms() as $subForm) {
            $this->flagFormErrors($subForm);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function isValid($data): bool
    {
        $valid = parent::isValid($data);
        $this->flagFormErrors($this);

        return $valid;
    }
    
}



