<?php

class DoiController extends Zend_Controller_Action
{
    public function indexAction()
    {
        $this->renderScript('index/submenu.phtml');
    }


    public function settingsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $journalDoiSettings = Episciences_Review_DoiSettingsManager::findByJournal(RVID);
        $savedValues = $journalDoiSettings->__toArray();
        // a format never saved is shown as the default one (doi/doi_format.phtml)
        if (empty($savedValues[Episciences_Review_DoiSettings::SETTING_DOI_FORMAT])) {
            $savedValues[Episciences_Review_DoiSettings::SETTING_DOI_FORMAT] = Episciences_Review_DoiSettings::SETTING_DOI_DEFAULT_DOI_FORMAT;
        }

        $isSubmitted = $request->isPost() && array_key_exists('submit', $request->getPost());

        if ($isSubmitted && !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $message = sprintf('<strong>%s</strong>', $this->view->translate('Votre session a expiré, veuillez réessayer.'));
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $url = $this->_helper->url($request->getActionName(), $request->getControllerName());
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        if ($isSubmitted) {
            $defaults = $request->getPost();
        } else {
            $defaults = $journalDoiSettings->__toArray();
        }

        $form = Episciences_Review_DoiSettingsManager::getSettingsForm();

        if ($isSubmitted) {
            if ($form->isValid($request->getPost())) {
                $journalDoiSettings->setOptions($form->getValues());


                if (Episciences_Review_DoiSettingsManager::save($journalDoiSettings, RVID)) {
                    $message = sprintf("<strong>%s</strong>", $this->view->translate("Les modifications ont bien été enregistrées."));
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                    $url = $this->_helper->url($this->getRequest()->getActionName(), $this->getRequest()->getControllerName());
                    $this->_helper->redirector->gotoUrl($url);
                    return;
                } else {
                    $message = sprintf("<strong>%s</strong>", $this->view->translate("Les modifications n'ont pas pu être enregistrées."));
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
            } else {
                $message = sprintf("<strong>%s</strong>", $this->view->translate("Le formulaire comporte des erreurs."));
                $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            }
        }

        if ($defaults) {
            $form->setDefaults($defaults);
        }

        if ($isSubmitted) {
            // refused: the form shows the posted values, the unsaved changes are those from the saved ones
            \Episciences\Form\SavedValues::set($form, $savedValues);
        }
        \Episciences\Form\FieldDescriptions::link($form);
        $this->view->form = $form;
    }
}
