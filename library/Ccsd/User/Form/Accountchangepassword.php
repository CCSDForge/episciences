<?php

use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Form\NewPasswordFields;

/**
 * Password change form, from the profile
 */
class Ccsd_User_Form_Accountchangepassword extends Ccsd_Form
{
    public function init(): void
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountchangepassword.ini'));
        NewPasswordFields::configure($this);
        AccountFieldsAccessibility::configure($this);
    }

    /**
     * The logged account: its login and e-mail address cannot be its password
     */
    public function setAccount(?string $username, ?string $email): self
    {
        NewPasswordFields::setIdentifiers($this, [$username, $email]);

        return $this;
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
