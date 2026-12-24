<?php

use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Form\NewPasswordFields;
use Episciences\User\Validate\EmailAvailability;
use Episciences\User\Validate\SupportedCharacters;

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
        SupportedCharacters::attach($this);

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



