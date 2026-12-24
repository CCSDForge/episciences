<?php

use Episciences\User\Form\AccountFieldsAccessibility;
use Episciences\User\Validate\HttpUrl;
use Episciences\User\Validate\SocialMediaHandle;
use Episciences\User\Validate\SupportedCharacters;

class Episciences_User_Form_Create extends Ccsd_User_Form_Accountcreate
{
    /**
     * @return $this
     * @throws Zend_Form_Exception
     */
    public function init()
    {
        parent::init();
        try {
            $formConfig = new Zend_Config_Ini(__DIR__ . '/../config/account.ini', 'episciences-account');
            $this->addElements($formConfig->elements->toArray());
        } catch (Zend_Config_Exception $zend_Config_Exception) {
            trigger_error($zend_Config_Exception->getMessage());
        }

        SupportedCharacters::attach($this);
        $webSites = $this->getElement('WEB_SITES');
        if ($webSites instanceof Zend_Form_Element) {
            $webSites->addValidator(new HttpUrl());
        }
        $this->getElement('SOCIAL_MEDIAS')?->addValidator(new SocialMediaHandle());

        AccountFieldsAccessibility::configure($this);

        $this->addDisplayGroup(
            ['USERNAME', 'PASSWORD', 'FIRSTNAME', 'LASTNAME', 'EMAIL'],
            'account_info',
            [
                'legend' => 'Informations du compte',
                'decorators' => [
                    'FormElements',
                    ['Fieldset', ['class' => 'account-fieldset']],
                ],
            ]
        );

        $this->addDisplayGroup(
            ['SCREEN_NAME', 'ORCID', 'AFFILIATIONS', 'SOCIAL_MEDIAS', 'WEB_SITES', 'BIOGRAPHY', 'LANGUEID'],
            'public_profile',
            [
                'legend' => 'Profil public (facultatif)',
                'decorators' => [
                    'FormElements',
                    ['Fieldset', ['class' => 'account-fieldset']],
                ],
            ]
        );

        return $this;
    }
}
