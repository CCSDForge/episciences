<?php

declare(strict_types=1);

namespace Episciences\Controller;

use Ccsd_View_Helper_Message;
use Episciences_Csrf_Helper;
use Zend_Controller_Request_Http;

/**
 * Shared handling of a form submitted with a missing or invalid session request token.
 *
 * The failure itself is written to the security log by Episciences_Csrf_Helper::validateRequestToken().
 *
 * Requirements for the using class: a Zend_Controller_Action (provides $this->_helper and $this->view).
 *
 * @phpstan-require-extends \Zend_Controller_Action
 */
trait RequestTokenTrait
{
    /**
     * The submitted values are dropped by the redirect, so the message says that nothing was saved.
     */
    private const REJECTED_REQUEST_TOKEN_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, les paramètres n'ont pas été enregistrés. Merci de recommencer.";

    /**
     * Reject a POST submission whose session request token is missing or invalid:
     * flash a session-expired error and redirect back to the current action.
     *
     * @return bool true if the submission was rejected (the caller must stop), false otherwise
     */
    private function rejectInvalidRequestToken(Zend_Controller_Request_Http $request): bool
    {
        if (Episciences_Csrf_Helper::validateRequestToken($request)) {
            return false;
        }

        $message = sprintf('<strong>%s</strong>', $this->view->translate(self::REJECTED_REQUEST_TOKEN_MESSAGE));
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        $url = $this->_helper->url($request->getActionName(), $request->getControllerName());
        $this->_helper->redirector->gotoUrl($url);

        return true;
    }
}
