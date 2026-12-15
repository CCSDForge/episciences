<?php

use Episciences\User\Form\AccountFieldsAccessibility;

/**
 * Lost login form: sends the logins of an e-mail address
 */
class Ccsd_User_Form_Accountlostlogin extends Ccsd_Form
{
    public function init(): void
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountlostlogin.ini'));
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
