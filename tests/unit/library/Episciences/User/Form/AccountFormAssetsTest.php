<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Form;

use Ccsd_Form_SubForm;
use Ccsd_User_Form_Accountchangepassword;
use Ccsd_User_Form_Accountlostlogin;
use Episciences\User\Form\AccountFormAssets;
use PHPUnit\Framework\TestCase;
use Zend_Form;

/**
 * Scripts of the account forms, read from their fields
 */
final class AccountFormAssetsTest extends TestCase
{
    public function testEveryAccountFormGetsTheSharedScriptOnly(): void
    {
        $form = new Ccsd_User_Form_Accountlostlogin();

        self::assertSame([AccountFormAssets::FORM_SCRIPT], AccountFormAssets::scripts($form));
        self::assertSame([], AccountFormAssets::webpackEntries($form));
    }

    public function testAPasswordFieldBringsItsShowHideButtonAndStrengthMeter(): void
    {
        $form = new Ccsd_User_Form_Accountchangepassword();

        self::assertSame(
            [AccountFormAssets::FORM_SCRIPT, AccountFormAssets::PASSWORD_VISIBILITY_SCRIPT],
            AccountFormAssets::scripts($form)
        );
        self::assertSame([AccountFormAssets::PASSWORD_STRENGTH_ENTRY], AccountFormAssets::webpackEntries($form));
    }

    public function testAPasswordFieldOfASubFormIsFound(): void
    {
        $form = new Zend_Form();
        $subForm = new Ccsd_Form_SubForm();
        $subForm->setElements((new Ccsd_User_Form_Accountchangepassword())->getElements());
        $form->addSubForm($subForm, 'account');

        self::assertContains(AccountFormAssets::PASSWORD_VISIBILITY_SCRIPT, AccountFormAssets::scripts($form));
    }

    public function testTheAltchaWidgetBringsItsScript(): void
    {
        $form = new Ccsd_User_Form_Accountlostlogin();
        $form->addElement('hidden', AccountFormAssets::ALTCHA_ELEMENT);

        self::assertSame([AccountFormAssets::ALTCHA_ENTRY], AccountFormAssets::webpackEntries($form));
    }
}
