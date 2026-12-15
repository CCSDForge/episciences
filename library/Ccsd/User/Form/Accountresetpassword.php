<?php

use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Form\NewPasswordFields;

/**
 * Password reset form (link sent by "lost password", or first password of an account created on someone's behalf)
 */
class Ccsd_User_Form_Accountresetpassword extends Ccsd_Form
{
    /** Login of the account, for password managers only: it is never read from the submission */
    public const USERNAME = 'username';

    public function init(): void
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/accountresetpassword.ini'));
        NewPasswordFields::configure($this);
        AccountFieldsAccessibility::configure($this);
    }

    /**
     * The account of the link: its login and e-mail address cannot be its password, and its login is given to
     * password managers so that they save the new password for the right account
     * @throws Zend_Form_Exception
     */
    public function setAccount(string $username, ?string $email): self
    {
        NewPasswordFields::setIdentifiers($this, [$username, $email]);

        $login = new Zend_Form_Element_Text(self::USERNAME, [
            'value' => $username,
            'ignore' => true,
            'autocomplete' => 'username',
            'readonly' => 'readonly',
            'hidden' => 'hidden',
            'aria-hidden' => 'true',
            'tabindex' => '-1',
            'decorators' => ['ViewHelper'],
        ]);
        $this->addElement($login);
        // before the password fields, as password managers expect; 0 would replace the first field
        $login->setOrder(-1);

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
