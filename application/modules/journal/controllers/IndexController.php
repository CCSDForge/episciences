<?php


class IndexController extends Episciences_Controller_Action
{
    use Episciences\Notify\Headers;

    /**
     * Page d'accueil du site
     */
    public function indexAction()
    {
        $this->addInboxAutodiscoveryHeader();

        if ($this->getFrontController()->getRequest()->getHeader('Accept') === Episciences_Settings::MIME_LD_JSON) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()
                ->setHeader('Content-Type', Episciences_Settings::MIME_LD_JSON, true)
                ->setBody($this->addInboxAutodiscoveryLDN());
            return;
        }
        $this->view->controller = 'index';
        $this->forward('index', 'page', $this->getRequest()->getParams());
    }

    public function notfoundAction()
    {
        $this->getResponse()?->setHttpResponseCode(404);
    }
}
