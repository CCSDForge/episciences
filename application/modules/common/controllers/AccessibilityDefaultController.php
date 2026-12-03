<?php

use Episciences\Accessibility\AccessibilityStatement;

/**
 * Accessibility statement page (/accessibility), linked from the footer.
 */
class AccessibilityDefaultController extends Zend_Controller_Action
{
    public function indexAction(): void
    {
        $statement = new AccessibilityStatement();
        $language = $statement->languageFor(Episciences_Tools::getLocale());

        $this->view->statementLanguage = $language;
        $this->view->statementHtml = $statement->toHtml(
            $language,
            $this->view->translate('(ouvre dans un nouvel onglet)')
        );
    }
}
