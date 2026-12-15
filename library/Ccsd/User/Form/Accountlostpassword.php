<?php

use Episciences\User\Form\AccountFieldsAccessibility;

/**
 * Lost password form: sends a reset link for a login
 */
class Ccsd_User_Form_Accountlostpassword extends Ccsd_Form
{
    public function init(): void
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountlostpassword.ini'));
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
