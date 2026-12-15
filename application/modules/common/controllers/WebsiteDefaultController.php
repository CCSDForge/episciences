<?php

use Episciences\Http\PositiveId;
use Episciences\Security\AccessLog;
use Episciences\Upload\PublicFileStore;
use Episciences\Upload\UploadChecker;

class WebsiteDefaultController extends Episciences_Controller_Action
{
    protected $_session = null;

    public function init()
    {
        //Session courante
        $this->_session = new Zend_Session_Namespace(SESSION_NAMESPACE);

        // Initialisation du jeton CSRF
        if (!isset($this->_session->csrfToken)) {
            $this->_session->csrfToken = bin2hex(random_bytes(32));
        }
        $this->view->csrfToken = $this->_session->csrfToken;
    }

    /**
     * Liste des sous menus du controller
     */
    public function indexAction()
    {
        $this->view->title = "Site Web";
        $this->renderScript('index/submenu.phtml');
    }

    /**
     * Configuration générale (langue)
     */
    public function commonAction()
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        $common = new Ccsd_Website_Common(RVID, ['languages' => Episciences_Translation_Plugin::getAvailableLanguages()]);
        $form = $common->getForm();
        Episciences_Csrf_Helper::addSessionTokenElement($form);
        if ($this->getRequest()->isPost() && !$this->_validateCsrf()) {
            $this->addCsrfError();
        } elseif ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $common->save($form->getValues());
            unset($this->_session->website);
            Zend_Registry::set('languages', $form->getValue('languages'));
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage("Les modifications ont bien été enregistrées.");
            $this->redirect($this->url(['controller' => 'website', 'action' => 'common']));
        }
        $this->view->form = $form;
    }

    protected function newStyle(): Episciences_Website_Style
    {
        return new Episciences_Website_Style();
    }

    /**
     * Personnalisation du style du site
     */
    public function styleAction()
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        $styles = $this->newStyle();
        Episciences_Csrf_Helper::addSessionTokenElement($styles->getForm());
        if ($this->getRequest()->isPost()) {
            if (!$this->_validateCsrf()) {
                $this->addCsrfError();
            } else {
                $uploadError = Ccsd_Website_Style::validateBackgroundImageUpload($_FILES['bg_img_file'] ?? null);
                if ($uploadError !== null) {
                    AccessLog::denied(AccessLog::UNSAFE_PATH, 'style_image_not_allowed');
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage(htmlspecialchars($uploadError, ENT_QUOTES));
                } elseif ($styles->getForm()->isValid($this->getRequest()->getPost())) {
                    if ($styles->save($styles->getForm()->getValues())) {
                        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage("Les modifications ont bien été enregistrées.");
                    } else {
                        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage('Format de fichier non pris en charge.');
                    }
                }
            }
        }
        $styles->populate();
        $this->view->form = $styles->getForm();
    }

    /**
     * Modification de l'en-tête d'un site
     */
    public function headerAction()
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        $isSubmitted = $this->getRequest()->isPost() && $this->getRequest()->getPost('header') !== null;
        if ($isSubmitted && !$this->_validateCsrf()) {
            // The submitted values are not shown again: they may come from another site
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage("Les modifications n'ont pas été enregistrées car le formulaire a expiré. Veuillez les saisir à nouveau.");
            $this->redirect($this->url(['controller' => 'website', 'action' => 'header']));
            return;
        }

        $header = $this->newHeader();
        if ($isSubmitted) {
            $isValid = $header->isValid($this->getRequest()->getPost(), $_FILES);
            if (true === $isValid) { //Formulaire valide
                $header->save($this->getRequest()->getPost(), $_FILES);
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage("Les modifications ont bien été enregistrées.");
            } else {
                $this->view->errors = $isValid;
                $header->setHeader($this->getRequest()->getPost(), $_FILES);
                $this->view->forms = $header->getForms(false);
            }
        }
        if (!isset($this->view->forms)) {
            $this->view->forms = $header->getForms();
        }
    }

    /**
     * Header of the current journal, edited by headerAction()
     */
    protected function newHeader(): Episciences_Website_Header
    {
        return new Episciences_Website_Header();
    }

    /**
     * Modification de l'en-tête d'un site
     */
    public function ajaxheaderAction()
    {
        $this->_helper->layout()->disableLayout();
        if (!$this->allowSiteManagers()) {
            return;
        }

        $header = new Episciences_Website_Header();
        $this->view->form = $header->getLogoForm($this->getRequest()->getParam('id', '0'));
        $this->render('header-logo-form');
    }

    /**
     * Affichage des ressources publiques d'un site
     */
    public function publicAction(): void
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        $dir = REVIEW_PATH . 'public/';
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $dir));
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $params = $request->getParams();

        try {
            $translator = Zend_Registry::get('Zend_Translate');
        } catch (Zend_Exception $e) {
            error_log($e->getMessage());
            $translator = null;
        }

        if (isset($params['method']) && $request->isPost()) {
            if (!$this->_validateCsrf()) {
                $this->addCsrfError();
                $this->_helper->redirector->goToUrl($request->getRequestUri());
                return;
            }

            if ($params['method'] === 'remove') {
                //Suppression d'un fichier
                // Keep only the file name so the removal stays within $dir.
                $fileToRemove = isset($params['name']) ? basename((string)$params['name']) : '';
                if ($fileToRemove !== '' && is_file($dir . $fileToRemove)) {
                    unlink($dir . $fileToRemove);
                }
            } else if (isset($_FILES['file']['tmp_name']) && $_FILES['file']['tmp_name'] !== '') {

                //Ajout d'un fichier

                $uploadError = UploadChecker::firstPublicFileError(
                    (string)$_FILES['file']['tmp_name'],
                    (string)($_FILES['file']['name'] ?? ''),
                    (int)($_FILES['file']['error'] ?? UPLOAD_ERR_OK)
                );

                if ($uploadError !== null) {
                    // Flash messages are displayed as HTML and the message contains the name sent by the browser
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage(htmlspecialchars($uploadError, ENT_QUOTES));
                    $this->_helper->redirector->goToUrl($request->getRequestUri());
                    return;
                }

                $isOverwritten = isset($params['overwriteFile']) && $params['overwriteFile'] === 'on';

                preg_match('/[^a-z0-9_\.-\/\\\\]/i', $_FILES['file']['name'], $matches);

                $renamedFile = PublicFileStore::uniqueSanitizedName(PublicFileStore::storedName((string)$_FILES['file']['name']), $dir, !$isOverwritten);

                copy($_FILES['file']['tmp_name'], $dir . $renamedFile);

                $message = $translator->translate('Le fichier a été déposé.');

                if ($renamedFile !== $_FILES['file']['name']) {
                    $message = $translator->translate('Le fichier a été téléchargé et a été renommé');
                    $message .= ' "';
                    $message .= $renamedFile;
                    $message .= '"';
                    $message .= ' ';
                    $message .= $translator->translate('car');
                    $message .= ' "';
                    $message .= htmlspecialchars((string)$_FILES['file']['name'], ENT_QUOTES);
                    $message .= '" ';
                    $message .= empty($matches) ? $translator->translate('existe déjà.') : $translator->translate('contient des caractères non valides');
                }

                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage($message);
                //Prevent the file from being saved repeatedly each time the page is refreshed.
                $this->_helper->redirector->goToUrl($request->getRequestUri());
            }
        }

        $files = $this->getFileCollectionForUser($dir);
        $this->view->files = $files;
    }

    /**
     * The site settings are managed by the secretaries (which include administrators, chief
     * editors and root) and the webmasters: other users get a 403, logged in the security log,
     * and nothing is rendered.
     */
    private function allowSiteManagers(): bool
    {
        if (Episciences_Auth::isSecretary() || Episciences_Auth::isWebmaster()) {
            return true;
        }

        AccessLog::denied(AccessLog::ACL_DENIED, 'role_check');
        $this->getResponse()->setHttpResponseCode(403);
        $this->_helper->viewRenderer->setNoRender();

        return false;
    }

    /**
     * Guard of the AJAX changes of the site pages: the role first, then the request token
     * (a refused token is logged by Episciences_Csrf_Helper). Nothing is rendered unless the
     * action asks for it.
     */
    private function allowAjaxSiteChange(): bool
    {
        $this->_helper->layout()->disableLayout();
        if (!$this->allowSiteManagers()) {
            return false;
        }

        $this->_helper->viewRenderer->setNoRender();
        if (!$this->_validateCsrf()) {
            $this->getResponse()->setHttpResponseCode(403);
            return false;
        }

        return true;
    }

    /**
     * The navigation being edited, kept in session until it is saved or reset
     *
     * @return Episciences_Website_Navigation
     */
    private function sessionNavigation()
    {
        if (!isset($this->_session->website)) {
            //Récupération de la navigation du portail ou d'un journal
            $this->_session->website = new Episciences_Website_Navigation(['languages' => Zend_Registry::get('languages'), 'sid' => RVID]);
            $this->_session->website->load();
        }

        return $this->_session->website;
    }

    /**
     * Flash the message shown when a form is submitted with a missing or wrong token
     */
    private function addCsrfError(): void
    {
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage(Zend_Registry::get('Zend_Translate')->translate('Votre session a expiré, veuillez réessayer.'));
    }

    /**
     * Valide le jeton CSRF pour les requêtes AJAX et POST
     * @return bool
     */
    protected function _validateCsrf()
    {
        return Episciences_Csrf_Helper::validateRequestToken($this->getRequest());
    }

    /**
     * Gestion des pages du site
     */
    public function menuAction(): void
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // Si ce n'est pas une requête AJAX ou POST (donc un accès direct en GET)
        // On force le rechargement depuis la base de données
        if (!$request->isXmlHttpRequest() && !$request->isPost()) {
            unset($this->_session->website);
        }

        $this->sessionNavigation();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $isMenuSubmission = $request->isPost() && !$request->getPost('lang');

        if ($isMenuSubmission && !$this->_validateCsrf()) {
            $this->addCsrfError();
        } elseif ($isMenuSubmission) {
            $valid = true;
            $pagesDisplay = [];
            $hasPermalienError = false;
            // New permalinks rename the files of their page: applied once the whole menu is valid
            $newPermaliens = [];

            foreach ($request->getPost() as $id => $options) {

                if (!str_starts_with($id, 'pages_')) {
                    continue;
                }

                $pageid = str_replace('pages_', '', $id);

                // The file of a page only comes from an upload, never from a field of the form
                unset($options['src']);

                if (isset($_FILES[$id]['name']) && is_array($_FILES[$id]['name'])) {
                    $options = array_merge($options, $_FILES[$id]['name']);
                }

                //Cas particulier des filtres
                if (isset($options['filter']) && is_array($options['filter'])) {
                    $options['filter'] = implode(';', $options['filter']);
                }

                // The class of the page stored in session decides, never the type sent by the browser
                $currentPage = $this->_session->website->getPage($pageid);
                $isFilePage = $currentPage instanceof Episciences_Website_Navigation_Page_File;
                $uploadError = $isFilePage ? Episciences_Website_Navigation_Page_File::validateUpload($_FILES[$id] ?? null) : null;

                if ($uploadError !== null) {
                    // Keep the file that was already attached to the page
                    unset($options['src']);
                }

                // Validate permalink before setPage() to avoid file renaming on error
                if ($currentPage instanceof Episciences_Website_Navigation_Page_Custom && isset($options['permalien'])) {
                    $permalienError = $this->findPermalienError($currentPage, $options['permalien']);
                    if ($permalienError !== null) {
                        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                            ->addMessage($permalienError);
                        $pagesDisplay[$pageid] = true;
                        $valid = false;
                        $hasPermalienError = true;
                        // Keep the other fields, the files of the page keep their name
                        unset($options['permalien']);
                    }
                }

                // Predefined page titles are managed by translations, ignore any submitted labels
                $isPredefinedPage = $currentPage instanceof Episciences_Website_Navigation_Page_Predefined;
                if ($isPredefinedPage) {
                    unset($options['labels']);
                }

                $pageOptions = $options;
                if ($this->isNewPermalien($currentPage, $options)) {
                    $newPermaliens[$pageid] = $options['permalien'];
                    unset($pageOptions['permalien']);
                }

                $this->_session->website->setPage($pageid, $pageOptions);
                $this->_session->website->getPage($pageid)->initForm();

                // Skip form validation for File pages and Predefined pages (labels are managed via translations)
                if ($uploadError !== null) {
                    $this->_session->website->getPage($pageid)->setUploadError($uploadError);
                    $pagesDisplay[$pageid] = true;
                    $valid = false;
                } elseif (!$isFilePage && !$isPredefinedPage && !$this->_session->website->getPage($pageid)->getForm($pageid)->isValid($options)) {
                    $pagesDisplay[$pageid] = true;
                    $valid = false;
                } else {
                    $pagesDisplay[$pageid] = false;
                }
            }

            if ($valid) {
                //Tous les elements sont valides
                foreach ($newPermaliens as $pageid => $permalien) {
                    $this->_session->website->setPage($pageid, ['permalien' => $permalien]);
                }
                //Enregistrement du menu

                $this->_session->website->save();
                //Création de la navigation du site et des ACL
                $this->_session->website->createNavigation(REVIEW_PATH . 'config/' . 'navigation.json');
                if (is_file(REVIEW_PATH . 'config/' . 'acl.ini')) {
                    unlink(REVIEW_PATH . 'config/' . 'acl.ini');
                }
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage("Les modifications ont bien été enregistrées.");
                $this->redirect($this->url(['controller' => 'website', 'action' => 'menu']));
            } elseif (!$hasPermalienError) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage("Error while saving, please try again, it might be a temporary problem");
            }
            $this->view->pagesDisplay = $pagesDisplay;
        }
        $pageTypes = $this->_session->website->getPageTypes(true);
        $groupedPageTypes = $this->processPageTypes($pageTypes);
        $predefinedPageTypes = $this->getPredefinedPageTypes($pageTypes);
        $this->view->pages = $this->_session->website->getPages();
        $this->view->order = $this->_session->website->getOrder();
        $this->view->pageTypes = $pageTypes;
        $this->view->groupedPageTypes = $groupedPageTypes;
        $this->view->predefinedPageTypes = $predefinedPageTypes;

    }

    private function processPageTypes(array $pageTypes = []): array
    {

        $journal = Episciences_ReviewsManager::find(RVCODE);
        // Unknown journal: keep the flat list of the old sites
        $isSwitched = $journal instanceof Episciences_Review && $journal->isNewFrontSwitched();

        $processed = [];

        if (!$isSwitched) { // old sites
            //Flat mode
            $processed[''] = array_keys($pageTypes);
        } else {
            // Group mode
            $typeToGroup = [];
            foreach (Episciences_Website_Navigation::$groupedPages as $group => $gTypes) {
                foreach ($gTypes as $t) {
                    $typeToGroup[$t] = $group;
                }
            }

            foreach ($pageTypes as $type => $label) {
                if (!isset($typeToGroup[$type])) {
                    continue;
                }
                $group = $typeToGroup[$type];
                $processed[$group][] = $type;
            }
        }
        $this->sort($processed);

        return $processed;
    }

    private function sort(array &$processed): void
    {
        foreach ($processed as $group => $types) {
            asort($types, SORT_STRING); // ordered values, keys retained
            $processed[$group] = $types;
        }

        ksort($processed, SORT_STRING); //  Sort groups by their key
    }

    /**
     * Identifie les types de pages prédéfinies
     * @param array $pageTypes
     * @return array Tableau avec les types comme clés et true si prédéfini
     */
    private function getPredefinedPageTypes(array $pageTypes = []): array
    {
        $predefined = [];
        foreach ($pageTypes as $type => $label) {
            $className = sprintf('Episciences_Website_Navigation_Page_%s', ucfirst($type));
            $predefined[$type] = class_exists($className) && is_a($className, 'Episciences_Website_Navigation_Page_Predefined', true);
        }
        return $predefined;
    }

    /**
     * Whether the options give a custom page another permalink (which renames the files of the page)
     *
     * @param array<array-key, mixed> $options
     */
    private function isNewPermalien(mixed $page, array $options): bool
    {
        return $page instanceof Episciences_Website_Navigation_Page_Custom
            && isset($options['permalien'])
            && $options['permalien'] !== $page->getPermalien();
    }

    /**
     * Message refusing the permalink submitted for a custom page, null when it is accepted
     */
    private function findPermalienError(Episciences_Website_Navigation_Page_Custom $page, mixed $permalien): ?string
    {
        $formatMessage = "Le permalien '%s' n'est pas valide : utilisez des lettres minuscules sans accent, des chiffres et des tirets (100 caractères au plus).";
        if (!is_string($permalien)) {
            return sprintf($this->view->translate($formatMessage), '');
        }

        $message = null;
        $isChanged = $permalien !== $page->getPermalien();
        if (Episciences_Website_Navigation_Page_Predefined::isPredefinedPage($permalien)) {
            $message = "Le permalien '%s' est réservé aux pages prédéfinies. Veuillez choisir un autre permalien.";
        } elseif ($isChanged && !Episciences_Website_Navigation_Page_Custom::isValidPermalien($permalien)) {
            // A permalink saved in another format is kept, a new one follows the format
            $message = $formatMessage;
        } elseif ($isChanged && Episciences_Page_Manager::findByCodeAndPageCode(RVCODE, $permalien)->getId() > 0) {
            $message = "Le permalien '%s' est déjà utilisé par une autre page. Veuillez choisir un autre permalien.";
        }

        return $message === null ? null : sprintf($this->view->translate($message), $this->view->escape($permalien));
    }

    /**
     * Ajout d'une nouvelle page
     */
    public function ajaxformpageAction()
    {
        if (!$this->allowAjaxSiteChange()) {
            return;
        }

        $request = $this->getRequest();
        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            return;
        }

        $params = $request->getPost();
        $type = $params['type'] ?? null;
        $navigation = $this->sessionNavigation();
        if (!Ccsd_Website_Navigation::isAllowedPageTypeFor($navigation, $type)) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'navigation_page_type');
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $this->view->i = $navigation->addPage($type);
        $this->view->page = $navigation->getPage($this->view->i);
        $this->render('menu-page-form');
    }

    /**
     * Modification de l'ordre des pages
     */
    public function ajaxorderAction()
    {
        if (!$this->allowAjaxSiteChange()) {
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $params = $request->getPost();
        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            return;
        }

        if (!isset($params['page']) || !is_array($params['page'])) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        foreach ($params['page'] as $parentValue) {
            if (!is_string($parentValue) && !is_int($parentValue)) {
                $this->getResponse()->setHttpResponseCode(400);
                return;
            }
        }

        $this->sessionNavigation()->changeOrder($params['page']);
    }

    /**
     * Suppression d'une page du site
     */
    public function ajaxrmpageAction(): void
    {
        if (!$this->allowAjaxSiteChange()) {
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $params = $request->getPost();
        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            return;
        }

        $idx = $params['idx'] ?? null;
        if (!is_int($idx) && (!is_string($idx) || !ctype_digit($idx))) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }
        $pageIdx = (int)$idx;
        if ($pageIdx < 0) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        if (isset($params['page_id']) && !is_string($params['page_id'])) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $nav = $this->sessionNavigation();
        $pageCodeToRemove = !empty($params['page_id']) ? $params['page_id'] : null;
        $nav->deletePage($pageIdx, $pageCodeToRemove);
    }

    /**
     * Réinitialisation du menu
     */
    public function resetAction()
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender(true);
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        if (!$this->_validateCsrf()) {
            $this->addCsrfError();
            $this->redirect($this->url(['controller' => 'website', 'action' => 'menu']));
            return;
        }

        unset($this->_session->website);
        $this->redirect($this->url(['controller' => 'website', 'action' => 'menu']));
    }

    protected function newNews(): Episciences_News
    {
        return new Episciences_News();
    }

    /**
     * News management — add, edit, delete.
     */
    public function newsAction(): void
    {
        if (!$this->allowSiteManagers()) {
            return;
        }

        $newsObj = $this->newNews();
        $newsid  = (int) $this->getRequest()->getParam('newsid', 0);

        if ($this->getRequest()->isPost()) {
            if (!$this->_validateCsrf()) {
                $this->_helper->FlashMessenger
                    ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                    ->addMessage("Requête invalide.");
                $this->redirect($this->url(['controller' => 'website', 'action' => 'news']));
                return;
            }

            $post = $this->getRequest()->getPost();

            // Delete
            if ($this->getRequest()->getPost('action') === 'delete') {
                $delId = PositiveId::from($post['newsid'] ?? null) ?? 0;
                if ($newsObj->delete($delId)) {
                    Episciences_JournalNews::deleteByLegacyId($delId);
                    $this->_helper->FlashMessenger
                        ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)
                        ->addMessage("L'actualité a été supprimée.");
                } else {
                    $this->_helper->FlashMessenger
                        ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                        ->addMessage("Actualité introuvable.");
                }
                $this->redirect($this->url(['controller' => 'website', 'action' => 'news']));
                return;
            }

            // Add / edit
            $rawNewsid = $post['newsid'] ?? null;
            if ($rawNewsid === null || $rawNewsid === '' || $rawNewsid === '0' || $rawNewsid === 0) {
                $newsid = 0;
            } else {
                $newsid = PositiveId::from($rawNewsid);
                if ($newsid === null || !$newsObj->belongsToSite($newsid)) {
                    $this->_helper->FlashMessenger
                        ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                        ->addMessage("Actualité introuvable.");
                    $this->redirect($this->url(['controller' => 'website', 'action' => 'news']));
                    return;
                }
            }
            $registeredLanguages = Zend_Registry::isRegistered('languages') ? Zend_Registry::get('languages') : [];
            $allowedLanguages = is_array($registeredLanguages) ? array_values(array_filter($registeredLanguages, 'is_string')) : [];
            if (!self::hasJournalNewsLanguagesOnly($post, $allowedLanguages)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'news_language_not_allowed');
                $this->_helper->FlashMessenger
                    ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)
                    ->addMessage("Les modifications n'ont pas abouti !");
                $this->redirect($this->url(['controller' => 'website', 'action' => 'news']));
                return;
            }

            $form   = $newsObj->getForm($newsid);
            if ($form->isValid($post)) {
                $newsObj->save(array_merge($form->getValues(), ['newsid' => $newsid, 'uid' => Episciences_Auth::getUid()]));
                $this->_helper->FlashMessenger
                    ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)
                    ->addMessage("Les modifications ont bien été enregistrées.");
                $this->redirect($this->url(['controller' => 'website', 'action' => 'news']));
                return;
            }

            $this->view->editNewsid  = $newsid;
            $this->view->editNews    = $newsObj->getNews($newsid);
            $this->view->formValues  = $post;
        } elseif ($newsid > 0) {
            $this->view->editNewsid = $newsid;
            $this->view->editNews   = $newsObj->getNews($newsid);
        }

        $this->view->news      = $newsObj->getListNews(false);
        $this->view->languages = Zend_Registry::get('languages');
    }

    /**
     * @param string $dir
     * @return array
     */
    private function getFileCollectionForUser(string $dir): array
    {
        $files = [];
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $fileInfo) {
            if ($fileInfo->isFile() && $fileInfo->getFilename() !== 'style.css') {
                $files[$fileInfo->getFilename()] = $fileInfo->getPathname();
            }
        }
        return $files;
    }

    /**
     * @param array<string, mixed> $post
     * @param list<string> $allowedLanguages
     */
    private static function hasJournalNewsLanguagesOnly(array $post, array $allowedLanguages): bool
    {
        foreach (['title', 'content'] as $field) {
            if (!array_key_exists($field, $post) || $post[$field] === null || $post[$field] === '') {
                continue;
            }
            if (!is_array($post[$field])) {
                return false;
            }
            foreach ($post[$field] as $lang => $text) {
                if (!is_string($lang) || !in_array($lang, $allowedLanguages, true) || !is_string($text)) {
                    return false;
                }
            }
        }

        return true;
    }
}

