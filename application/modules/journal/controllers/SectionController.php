<?php

use Episciences\Http\PositiveId;
use Episciences\Section\SectionHasPapersException;
use Episciences\Security\AccessLog;

class SectionController extends Zend_Controller_Action
{
    public const JSON_MIMETYPE = 'application/json';

    /** Papers listed at most when a section cannot be deleted */
    public const MAX_LISTED_ATTACHED_PAPERS = 10;

    public function indexAction()
    {
        $this->_helper->redirector('list');
    }

    public function listAction()
    {
        if ($this->_helper->getHelper('FlashMessenger')->getMessages()) {
            $this->view->flashMessages = $this->_helper->getHelper('FlashMessenger')->getMessages();
        }

        $sections = Episciences_SectionsManager::getList();
        /** @var Episciences_Section $section */
        foreach ($sections as &$section) {
            $section->loadSettings();
        }

        unset($section);

        $this->view->sections = $sections;
    }

    public function addAction()
    {
        $request = $this->getRequest();
        $form = Episciences_SectionsManager::getForm();

        if ($request->isPost() && array_key_exists('submit', $request->getPost())) {

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && $form->isValid($request->getPost())) {

                $formValues = $form->getValues();
                $section = new Episciences_Section($formValues);
                $section->setSetting('status', $form->getValue('status'));

                // Convert the data
                $titles = Episciences_SectionsManager::revertSectionTitleToTextArray($formValues) ?? null;
                $descriptions = Episciences_SectionsManager::revertSectionDescriptionToTextareaArray($formValues) ?? null;
                // Update the properties of the object
                $section->setTitles($titles);
                $section->setDescriptions($descriptions);


                if ($section->save()) {
                    $message = '<strong>' . $this->view->translate("La nouvelle rubrique a bien été créée.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("La nouvelle rubrique n'a pas pu être créée.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }

                $this->_helper->redirector('index', 'section');
            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->view->form = $form;
                return;
            }
        }

        $this->view->form = $form;
    }

    /**
     * @return void
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */

    public function editAction()
    {
        $request = $this->getRequest();
        $id = $request->getQuery('id');

        $section = Episciences_SectionsManager::find($id, RVID);
        if (!$section) {
            $message = sprintf("<strong>%s</strong>", $this->view->translate("La section n'a pas été trouvée"));
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($this->_helper->url('list', 'section'));
            return;
        }
        $section->loadSettings();
        $defaults = $section->getFormDefaults($section);
        $form = Episciences_SectionsManager::getForm($defaults);

        if ($request->isPost() && array_key_exists('submit', $request->getPost())) {

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && $form->isValid($request->getPost())) {

                $values = $form->getValues();
                $section->setOptions($values);
                $section->setSetting('status', $form->getValue('status'));

                // Convert the data
                $titles = Episciences_SectionsManager::revertSectionTitleToTextArray($values) ?? null;
                $descriptions = Episciences_SectionsManager::revertSectionDescriptionToTextareaArray($values) ?? null;
                // Update the properties of the object
                $section->setTitles($titles);
                $section->setDescriptions($descriptions);


                if ($section->save()) {

                    $message = '<strong>' . $this->view->translate("Vos modifications ont bien été prises en compte.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);

                    if (Episciences_SectionsManager::isPublishedPapersInSection((int)$id)) {
                        $publishedPapers = Episciences_PapersManager::getList(
                            ['is' => ['sid' => (int)$id, 'status' => Episciences_Paper::STATUS_PUBLISHED]]
                        );
                        foreach ($publishedPapers as $publishedPaper) {
                            try {
                                \Episciences\Solr\Indexing\Enqueue\SolrIndexing::enqueueIndex($publishedPaper->getDocid());
                            } catch (Exception $e) {
                                trigger_error($e->getMessage());
                            }
                        }
                    }
                } else {
                    $message = '<strong>' . $this->view->translate("Les modifications n'ont pas pu être enregistrées.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }

                $this->_helper->redirector('index', 'section');
            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->view->form = $form;
            }
        }

        $this->view->form = $form;

    }

    /**
     * @return void
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     */

    public function deleteAction(): void
    {
        $respond = false;
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $isAjax = $request->isPost() && $request->getPost('ajax');

        if ($isAjax && !Episciences_Csrf_Helper::validateRequestToken($request)) {
            // Shown by the delete button as the reason of the failure
            $respond = $this->view->translate('Votre session a expiré, veuillez réessayer.');
        } elseif ($isAjax){
            $params = $request->getPost('params');
            $rawId = (is_array($params) ? ($params['id'] ?? null) : null) ?: $request->getQuery('id');
            $id = is_scalar($rawId) && ctype_digit((string)$rawId) ? (int)$rawId : 0;
            // Only sections of the current journal can be deleted
            if ($id > 0 && Episciences_SectionsManager::find($id, RVID)) {
                try {
                    $respond = Episciences_SectionsManager::delete($id);
                } catch (SectionHasPapersException $e) {
                    // Shown by the delete button as the reason of the failure
                    $respond = $this->attachedPapersMessage($e->getPaperIds());
                }
            }
        }

        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();
        echo $respond;
    }

    /**
     * @param list<int> $paperIds
     * @return string
     */
    private function attachedPapersMessage(array $paperIds): string
    {
        $listed = '#' . implode(', #', array_slice($paperIds, 0, self::MAX_LISTED_ATTACHED_PAPERS));
        $others = count($paperIds) - self::MAX_LISTED_ATTACHED_PAPERS;

        if ($others <= 0) {
            return sprintf($this->view->translate('Des articles (%s) sont rattachés à cette rubrique.'), $listed);
        }

        return sprintf(
            $this->view->translate('Des articles (%1$s et %2$d autres) sont rattachés à cette rubrique.'),
            $listed,
            $others
        );
    }

    /**
     * @return void
     * @throws Zend_Db_Adapter_Exception
     */
    public function sortAction()
    {
        $request = $this->getRequest();
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $params = $request->getPost();
        $params['rvid'] = RVID;

        Episciences_VolumesAndSectionsManager::sort($params, 'SID');
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();
    }

    // Affiche le formulaire d'assignation de rédacteurs à une rubrique
    // (utilisé dans un popover en ajax) 
    public function editorsformAction(): void
    {
        $this->_helper->layout->disableLayout();
        $request = $this->getRequest();
        $sid = PositiveId::from($request->getPost('sid'));

        if ($sid === null) {
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $section = $this->findSectionOfJournal($sid);
        if (!$section) {
            $this->_helper->viewRenderer->setNoRender();
            return;
        }
        $currentEditors = $section->getEditors();
        $this->view->editorsForm = Episciences_SectionsManager::getEditorsForm($currentEditors);
    }

    // Assignation de rédacteurs à une rubrique
    public function saveeditorsAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if ($request->isPost() && Episciences_Csrf_Helper::validateRequestToken($request)) {

            $sid = PositiveId::from($request->getPost('sid') ?: $request->getParam('sid'));
            // Rédacteurs nouvellement assignés
            $editors = self::submittedEditors($request->getPost('editors'));

            if ($sid === null || $editors === null) {
                $this->getResponse()->setHttpResponseCode(403);
                return;
            }

            // Rédacteurs déjà assignés
            $section = $this->findSectionOfJournal($sid);
            if (!$section) {
                return;
            }

            if (!self::areOfferedEditors($editors)) {
                $this->getResponse()->setHttpResponseCode(403);
                return;
            }
            $currentEditors = ($section->getEditors()) ? array_keys($section->getEditors()) : [];

            // Tri des rédacteurs ajoutés des rédacteurs supprimés
            $added = array_diff($editors, $currentEditors);
            $removed = array_diff($currentEditors, $editors);

            if ($added) {

                // Enregistrement des nouveaux rédacteurs
                $section->assign($added);

                // Envoi des mails ?
                // Voir AdministratepaperController l.670
            }

            if ($removed) {
                // Enregistrement des suppressions de rédacteurs
                $section->unassign($removed);
            }

            echo true;
            return;
        }

        $this->getResponse()->setHttpResponseCode(403);
    }

    /**
     * Editors posted for a section: a list of user ids, none when nothing is checked.
     *
     * @return list<int>|null null when a value is not a user id
     */
    private static function submittedEditors(mixed $submitted): ?array
    {
        if ($submitted === null || $submitted === '' || $submitted === []) {
            return [];
        }

        if (!is_array($submitted)) {
            return null;
        }

        $uids = [];
        foreach ($submitted as $value) {
            $uid = PositiveId::from($value);
            if ($uid === null) {
                return null;
            }
            $uids[$uid] = $uid;
        }

        return array_values($uids);
    }

    /**
     * Whether the users are among those offered by the editors form (editors of the journal).
     *
     * @param list<int> $uids
     */
    private static function areOfferedEditors(array $uids): bool
    {
        if ($uids === []) {
            return true;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->distinct()
            ->from(['u' => T_USERS], ['UID'])
            ->joinUsing(T_USER_ROLES, 'UID', [])
            ->where('IS_VALID = ?', Episciences_UsersManager::VALID_USER)
            ->where('RVID = ?', RVID)
            ->where('ROLEID IN (?)', [Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR])
            ->where('u.UID IN (?)', $uids);

        return count($db->fetchCol($select)) === count($uids);
    }

    /**
     * Section of the current journal; otherwise answers "not found"
     */
    private function findSectionOfJournal(int $sid): Episciences_Section|false
    {
        $section = Episciences_SectionsManager::find($sid, RVID);
        if (!$section) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'section_not_in_journal', ['sid' => $sid]);
            $this->getResponse()->setHttpResponseCode(404);
            return false;
        }

        return $section;
    }

    /**
     * Render section's editors
     * @return void
     */
    public function displayeditorsAction(): void
    {
        $request = $this->getRequest();
        $sid = PositiveId::from($request->getPost('sid'));

        if ($sid === null) {
            $this->_helper->layout->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $section = $this->findSectionOfJournal($sid);
        if (!$section) {
            $this->_helper->layout->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            return;
        }
        $editors = $section->getEditors();

        $this->view->editors = $editors;
        $this->renderScript('section/editors_list.phtml');
        $this->_helper->layout->disableLayout();
    }

    /**
     * Render Section info as HTML or JSON
     * @return void
     * @throws Zend_Controller_Exception
     */
    public function viewAction()
    {
        $request = $this->getRequest();
        $sid = PositiveId::from($request->getParam('id'));
        $errorMessage = false;
        $section = false;
        $arrayOfVolumesOrSections = [];

        if ($sid === null) {
            $errorMessage = "Identifiant de la rubrique absent ou incorrect.";
        }

        if (!$errorMessage) {
            $section = Episciences_SectionsManager::find($sid, RVID);
            if (!$section) {
                $errorMessage = "Cette rubrique n'existe pas.";
            } else {
                $section->getEditors();
            }
        }


        if ($this->getFrontController()->getRequest()->getHeader('Accept') === self::JSON_MIMETYPE) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            if ($section) {
                try {
                    $arrayOfVolumesOrSections = Episciences_Volume::volumesOrSectionsToPublicArray([$section->getSid() => $section], 'Episciences_Section');
                } catch (Zend_Exception $exception) {
                    trigger_error($exception->getMessage(), E_USER_WARNING);
                    // $arrayOfVolumesOrSections default value
                }
            }
            $this->getResponse()->setHeader('Content-type', self::JSON_MIMETYPE);
            $this->getResponse()->setBody(json_encode($arrayOfVolumesOrSections));
            return;
        }

        if ($errorMessage !== false) {
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage('<strong>' . $this->view->translate($errorMessage) . '</strong>');
            $this->redirect('/browse/section');
            return;
        }

        try {
            $section->loadIndexedPapers();
        } catch (Exception $exception) {
            trigger_error($exception->getMessage(), E_USER_WARNING);
        }


        $this->view->section = $section;
    }

}