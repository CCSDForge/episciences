<?php

use Episciences\User\EmailPolicy;
use Episciences\User\Validate\EmailAvailability;

/**
 *
 * edit account email form
 *
 */
class Ccsd_User_Form_AccountEditEmail extends Ccsd_Form
{
    /** Identifiers of the help and of the error messages of the address (see account_edit_email.ini) */
    private const EMAIL_HELP_ID = 'EMAIL-help';
    private const EMAIL_ERRORS_ID = 'EMAIL-errors';

    /** UID excluded from the email-availability check: the account being edited. */
    private int $_excludeUid = 0;

    /** Current address of the account being edited: the new address must differ from it. */
    private string $_currentEmail = '';

    public function setExcludeUid(int $uid): self
    {
        $this->_excludeUid = $uid;
        return $this;
    }

    public function setCurrentEmail(string $email): self
    {
        $this->_currentEmail = $email;
        return $this;
    }

    public function init (): void
    {
        parent::init();
        $this->setConfig(new Zend_Config_Ini('Ccsd/User/configs/account_edit_email.ini'));

        $email = $this->getElement('EMAIL');

        if ($email) {
            $message = Zend_Registry::get('Zend_Translate')->translate("A record matching email (%value%) was found. Use login retrieve tools");
            $validator = new EmailAvailability($this->_excludeUid, $message);
            $email->addValidator($validator);
            $email->addValidator($this->createDiffersFromCurrentValidator());
            // e-mail keyboard and autofill, no spelling correction of the address
            $email->setAttribs([
                'autocomplete' => 'email',
                'inputmode' => 'email',
                'spellcheck' => 'false',
                'autocapitalize' => 'off',
                'aria-describedby' => self::EMAIL_HELP_ID,
            ]);
        }
    }

    /**
     * Rejects the address already on the account (same comparison as the database: case and trailing spaces ignored)
     */
    private function createDiffersFromCurrentValidator(): Zend_Validate_Callback
    {
        $currentEmail = $this->_currentEmail;
        $validator = new Zend_Validate_Callback(
            static fn($value): bool => $currentEmail === ''
                || !EmailPolicy::isSameAddress(EmailPolicy::normalize((string)$value), $currentEmail)
        );
        $validator->setMessage(
            Zend_Registry::get('Zend_Translate')->translate("La nouvelle adresse e-mail doit être différente de l'adresse actuelle."),
            Zend_Validate_Callback::INVALID_VALUE
        );

        return $validator;
    }

    /**
     * An invalid address is flagged on the field, which also refers to its error messages (WCAG 3.3.1)
     * @param array<string, mixed> $data
     */
    public function isValid($data): bool
    {
        $valid = parent::isValid($data);
        $email = $this->getElement('EMAIL');

        if ($email && $email->hasErrors()) {
            $email->setAttrib('aria-invalid', 'true');
            $email->setAttrib('aria-describedby', self::EMAIL_HELP_ID . ' ' . self::EMAIL_ERRORS_ID);
        }

        return $valid;
    }

}




