<?php

use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Validate\PersonName;
use Episciences\User\Validate\SupportedCharacters;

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
        SupportedCharacters::attach($this);

        foreach (['FIRSTNAME', 'MIDDLENAME', 'LASTNAME'] as $field) {
            $this->getElement($field)?->addValidator(new PersonName());
        }

        AccountFieldsAccessibility::configure($this);
    }


    /**
     * @param array<string, mixed> $data
     */
    public function isValid($data): bool
    {
        $valid = parent::isValid($data);
        AccountFieldsAccessibility::flagErrors($this);

        return $valid;
    }
    
}



