<?php

use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Security\AccessLog;

class GridController extends Episciences_Controller_Action
{
    /** Id of the default grid of the journal */
    private const int DEFAULT_GRID_ID = 0;

    public function indexAction()
    {
        $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
    }

    /**
     *  Liste des grilles de notation
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function listAction()
    {
        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');

        // Récupération de la liste
        $grids = Episciences_GridsManager::getList();

        // Formulaire d'ajout de grille
        $this->view->grids = $grids;
        $this->view->unavailableGrids = self::gridsWithoutVolume($grids);

        $this->view->form = Episciences_GridsManager::getGridForm($grids);

        // Traductions
        $this->view->translator = Zend_Registry::get('Zend_Translate');
    }

    /**
     * Visualiser une grille de relecture
     * @throws Zend_Form_Exception
     */
    public function viewAction(): void
    {
        $request = $this->getRequest();
        $ajax = $request->getParam('ajax');

        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');
        if ($ajax) {
            // $this->_helper->viewRenderer->setNoRender();
            $this->_helper->getHelper('layout')->disableLayout();
        }

        $rgid = $this->gridIdOfJournal($request->getParam('rgid'));
        if ($rgid === null) {
            $this->renderNotFound();
            return;
        }

        $oGrid = new Episciences_Rating_Report();
        $oGrid->loadXML(REVIEW_GRIDS_PATH . 'grid_' . $rgid . '.xml');

        $form = Episciences_Rating_Manager::getRatingForm($oGrid);

        if ($form) {
            $form->removeElement('submitRatingForm');
            $form->removeElement('validateRating');
            $this->view->form = $form;
        }

    }

    /**
     * create a new rating grid
     */
    public function addAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->getPost('submit') && !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $message = '<strong>' . $this->view->translate('Votre session a expiré, veuillez réessayer.') . '</strong>';
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        } elseif ($request->getPost('submit')) {

            $id = $this->gridIdOfJournal($request->getPost('volume'));
            if ($id === null) {
                $this->renderNotFound();
                return;
            }
            $filename = 'grid_' . $id . '.xml';

            $grid = new Episciences_Rating_Grid;
            $grid->setFilename($filename);

            if (file_exists(REVIEW_GRIDS_PATH . $filename)) {
                $message = '<strong>' . $this->view->translate("Une grille de notation existe déjà pour ce volume.") . '</strong>';
                $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            } elseif ($grid->save()) {
                $message = '<strong>' . $this->view->translate("La nouvelle grille a bien été enregistrée.") . '</strong>';
                $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
            } else {
                $message = '<strong>' . $this->view->translate("La grille n'a pas pu être créée.") . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }
        }

        $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
    }

    /**
     *  Copie les critères d'une grille de notation vers une autre
     */
    public function copyAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $message = '<strong>' . $this->view->translate('Votre session a expiré, veuillez réessayer.') . '</strong>';
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $from = $this->gridIdOfJournal($request->getPost('from'));
        $to = $from === null ? null : $this->gridIdOfJournal($request->getPost('to'));
        if ($from === null || $to === null) {
            $this->renderNotFound();
            return;
        }

        $source_grid = new Episciences_Rating_Grid;
        if (!$source_grid->loadXML(REVIEW_GRIDS_PATH . 'grid_' . $from . '.xml')) {
            $message = '<strong>' . $this->view->translate("La grille source n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        if (empty($source_grid->getCriteria())) {
            $message = '<strong>' . $this->view->translate("La grille source est vide.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }


        $dest_grid = new Episciences_Rating_Grid;
        if (!$dest_grid->loadXML(REVIEW_GRIDS_PATH . 'grid_' . $to . '.xml')) {
            $message = '<strong>' . $this->view->translate("La grille de destination n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }


        if (!empty($dest_grid->getCriteria())) {
            $message = '<strong>' . $this->view->translate("Il n'est pas possible de fusionner la grille par défaut avec une grille déjà finalisée.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }


        $dest_grid->setCriteria(array_merge($dest_grid->getCriteria(), $source_grid->getCriteria()));

        if ($dest_grid->save()) {
            $message = '<strong>' . $this->view->translate("La grille par défaut a bien été copiée.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
        } else {
            $message = '<strong>' . $this->view->translate("La grille par défaut n'a pas pu être copiée.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        }

        $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);

    }

    /**
     * delete a rating grid
     */
    public function deleteAction(): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            echo '<strong>' . $this->view->translate('Votre session a expiré, veuillez réessayer.') . '</strong>';
            return;
        }

        $params = $request->getPost('params');
        $rgid = $this->gridIdOfJournal(is_array($params) ? ($params['rgid'] ?? null) : null);
        if ($rgid === null) {
            return;
        }

        // The default grid is kept
        if ($rgid === self::DEFAULT_GRID_ID) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $file = 'grid_' . $rgid . '.xml';

        if (!Episciences_GridsManager::gridExists($file)) {
            echo '<strong>' . $this->view->translate("Cette grille n'existe pas.") . '</strong>';
            return;
        }

        if (Episciences_GridsManager::delete($file)) {
            $message = '<strong>' . $this->view->translate("La grille a bien été supprimée.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
        } else {
            $message = '<strong>' . $this->view->translate("La grille n'a pas pu être supprimée.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        }

        // la redirection vers "/gid/list" est faite dans "js/library/es.dataTables.delete-buttons.js"
        echo true;
    }


    /**
     * add a new criterion to a rating grid
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public function addcriterionAction(): void
    {
        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');
        $this->view->jQuery()->addJavascriptFile('/js/grid/form.js');

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $rgid = $this->gridIdOfJournal($request->getParam('rgid'));
        if ($rgid === null) {
            $this->renderNotFound();
            return;
        }
        $filename = 'grid_' . $rgid . '.xml';

        $oGrid = new Episciences_Rating_Grid;
        if (!$oGrid->loadXML(REVIEW_GRIDS_PATH . $filename)) {
            $message = '<strong>' . $this->view->translate("Cette grille n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $oCriterion = new Episciences_Rating_Criterion();
        $form = Episciences_GridsManager::getCriterionForm();

        if ($request->getPost('submit')) {

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);
            $post = $request->getPost();

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && self::hasTextValues($post) && $form->isValid($post)) {

                if ($this->savecriterion($oGrid, $oCriterion, $post)) {
                    $message = '<strong>' . $this->view->translate("Le nouveau critère a bien été ajouté.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("Le nouveau critère n'a pas pu être ajouté.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
                $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
                return;

            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }
        }

        $this->view->form = $form;
    }

    /**
     * @param array<mixed> $post values of the criterion form
     * @return bool false when the criterion is not saved (values of an unexpected type included)
     */
    private function savecriterion(Episciences_Rating_Grid $oGrid, Episciences_Rating_Criterion $oCriterion, array $post, string $type = 'criterion'): bool
    {
        $cleanedDescriptions = self::cleanLabels($post['description'] ?? []);
        $cleanedLabels = self::cleanLabels($post['critere'] ?? []);
        $visibility = $post['visibility'] ?? '';
        $coef = $post['coef'] ?? '';
        $comment = $post['comment'] ?? null;
        $upload = $post['upload'] ?? null;

        if (
            $cleanedDescriptions === null || $cleanedLabels === null || !is_string($visibility) || !is_string($coef)
            || !self::isOptionalString($comment) || !self::isOptionalString($upload)
        ) {
            return false;
        }

        $subType = '';
        $options = null;

        if ($type === 'criterion') {
            $rating = Episciences_GridsManager::getCriterionRatingFromPost($post);
            $subType = $rating['subType'];
            $options = $rating['options'];
        }

        $isQuantitative = ($post['evaluation_type'] ?? null) === Episciences_Rating_Criterion::EVALUATION_TYPE_QUANTITATIVE;

        // populate criterion
        $values = [
            'type' => $type,
            'subType' => $subType,
            'labels' => $cleanedLabels,
            'descriptions' => $cleanedDescriptions,
            'visibility' => htmlspecialchars(trim($visibility), ENT_QUOTES, 'UTF-8'),
            'coefficient' => $isQuantitative ? (float)filter_var($coef, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION) : null,
            'comment_setting' => $comment,
            'attachment_setting' => $upload,
            'options' => $options
        ];
        $oCriterion->populate($values);

        if ($oCriterion->getId()) {
            // editing existing criterion: numeric id is extracted from criterion id ("item_x")
            $criterion_id = (int)filter_var($oCriterion->getId(), FILTER_SANITIZE_NUMBER_INT);
        } else {
            // creating new criterion: numeric id is created
            $criterion_id = count($oGrid->getCriteria());
        }

        $oGrid->setCriterion(filter_var($criterion_id, FILTER_SANITIZE_NUMBER_INT), $oCriterion);

        return $oGrid->save();
    }

    /**
     * Labels of the criterion form by language: trimmed, without tags, empty ones left out.
     *
     * @return array<string>|null null when the value is not a list of strings
     */
    private static function cleanLabels(mixed $labels): ?array
    {
        if (!is_array($labels)) {
            return null;
        }

        $cleaned = [];
        foreach ($labels as $lang => $label) {
            if (!is_string($label)) {
                return null;
            }
            $cleanLabel = trim(strip_tags($label));
            if ($cleanLabel !== '') {
                $cleaned[$lang] = htmlspecialchars($cleanLabel, ENT_QUOTES, 'UTF-8');
            }
        }

        return $cleaned;
    }

    /**
     * The labels and descriptions of the criterion form are lists of strings, its other fields strings.
     *
     * @param array<mixed> $post
     */
    private static function hasTextValues(array $post): bool
    {
        foreach (['critere', 'description'] as $field) {
            if (self::cleanLabels($post[$field] ?? []) === null) {
                return false;
            }
        }

        foreach (['visibility', 'coef', 'comment', 'upload', 'evaluation_type'] as $field) {
            if (!self::isOptionalString($post[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function isOptionalString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }

    /**
     * Grids whose volume is no longer a volume of the journal (a grid file left by a deleted volume):
     * they cannot be opened nor deleted, the list shows them as unavailable.
     *
     * @param array<string, Episciences_Rating_Grid> $grids grid list, keyed by file name
     * @return array<string, int> volume id, keyed like the grid list
     */
    private static function gridsWithoutVolume(array $grids): array
    {
        $vids = [];
        foreach ($grids as $key => $grid) {
            $vid = (int)$grid->getId();
            if ($vid !== self::DEFAULT_GRID_ID) {
                $vids[$key] = $vid;
            }
        }

        if ($vids === []) {
            return [];
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_VOLUMES, ['VID'])
            ->where('RVID = ?', RVID)
            ->where('VID IN (?)', array_values($vids));
        $journalVids = array_map('intval', $db->fetchCol($select));

        $unavailable = array_diff($vids, $journalVids);
        foreach ($unavailable as $key => $vid) {
            AppRegistry::getMonoLogger()?->warning('Rating grid without a volume of the journal', ['grid' => $key, 'vid' => $vid, 'rvid' => RVID]);
        }

        return $unavailable;
    }

    /**
     * Id of a grid of the journal: 0 for the default grid, otherwise the id of a volume of the journal.
     * Any other value answers 404.
     */
    private function gridIdOfJournal(mixed $rawId): ?int
    {
        if ($rawId === self::DEFAULT_GRID_ID || $rawId === (string)self::DEFAULT_GRID_ID) {
            return self::DEFAULT_GRID_ID;
        }

        $vid = PositiveId::from($rawId);
        if ($vid === null) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'grid_volume_not_in_journal', ['rgid' => is_scalar($rawId) ? (string)$rawId : '']);
            $this->getResponse()->setHttpResponseCode(404);
            return null;
        }

        if (!Episciences_VolumesManager::find($vid, RVID)) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'grid_volume_not_in_journal', ['vid' => $vid]);
            $this->getResponse()->setHttpResponseCode(404);
            return null;
        }

        return $vid;
    }

    private function renderNotFound(): void
    {
        $this->getResponse()->setHttpResponseCode(404);
        $this->renderScript('index/notfound.phtml');
    }

    /**
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public function addseparatorAction(): void
    {
        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $rgid = $this->gridIdOfJournal($request->getParam('rgid'));
        if ($rgid === null) {
            $this->renderNotFound();
            return;
        }
        $filename = 'grid_' . $rgid . '.xml';

        $oGrid = new Episciences_Rating_Grid;
        if (!$oGrid->loadXML(REVIEW_GRIDS_PATH . $filename)) {
            $message = '<strong>' . $this->view->translate("Cette grille n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $oCriterion = new Episciences_Rating_Criterion;
        $form = Episciences_GridsManager::getSeparatorForm();

        if ($request->getPost('submit')) {

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);
            $post = $request->getPost();

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && self::hasTextValues($post) && $form->isValid($post)) {

                if ($this->savecriterion($oGrid, $oCriterion, $post, 'separator')) {
                    $message = '<strong>' . $this->view->translate("Le nouveau séparateur a bien été ajouté.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("Le nouveau séparateur n'a pas pu être ajouté.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
                $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
                return;

            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }
        }

        $this->view->form = $form;
        $this->renderScript('/grid/addcriterion.phtml');
    }

    /**
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public function editseparatorAction(): void
    {
        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $rgid = $this->gridIdOfJournal($request->getParam('rgid'));
        $criterion_id = $request->getParam('id');
        if ($rgid === null || !is_string($criterion_id)) {
            $this->renderNotFound();
            return;
        }
        $filename = 'grid_' . $rgid . '.xml';

        if (!Episciences_GridsManager::gridExists($filename)) {
            $message = '<strong>' . $this->view->translate("Cette grille n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $oGrid = new Episciences_Rating_Grid;
        $oGrid->loadXML(REVIEW_GRIDS_PATH . $filename);
        $oCriterion = $oGrid->getCriterion(filter_var($criterion_id, FILTER_SANITIZE_NUMBER_INT));
        if (!$oCriterion instanceof Episciences_Rating_Criterion) {
            $this->renderNotFound();
            return;
        }

        $defaults = Episciences_GridsManager::getCriterionFormDefaults($oCriterion);
        $form = Episciences_GridsManager::getSeparatorForm($defaults);

        if ($request->getPost('submit')) {
            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);
            $post = $request->getPost();

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && self::hasTextValues($post) && $form->isValid($post)) {

                if ($this->savecriterion($oGrid, $oCriterion, $post, 'separator')) {
                    $message = '<strong>' . $this->view->translate("Le séparateur a bien été modifié.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("Le séparateur n'a pas pu être modifié.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
                $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
                return;

            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->view->form = $form;
            }
        }

        $this->view->form = $form;
        $this->renderScript('/grid/editcriterion.phtml');
    }

    /**
     * process form and save a grid item (criterion or separator)
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public function editcriterionAction(): void
    {
        $this->view->headMeta()->appendHttpEquiv('robots', 'noindex, nofollow');
        $this->view->jQuery()->addJavascriptFile('/js/grid/form.js');

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $gridId = $this->gridIdOfJournal($request->getParam('rgid'));
        $rawCriterionId = $request->getParam('id');
        if ($gridId === null || !is_string($rawCriterionId)) {
            $this->renderNotFound();
            return;
        }
        $criterionId = filter_var($rawCriterionId, FILTER_SANITIZE_NUMBER_INT);

        $filename = 'grid_' . $gridId . '.xml';

        if (!Episciences_GridsManager::gridExists($filename)) {
            $message = '<strong>' . $this->view->translate("Cette grille n'existe pas.") . '</strong>';
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $oGrid = new Episciences_Rating_Grid();
        $oGrid->loadXML(REVIEW_GRIDS_PATH . $filename);
        $oCriterion = $oGrid->getCriterion($criterionId);
        if (!$oCriterion instanceof Episciences_Rating_Criterion) {
            $this->renderNotFound();
            return;
        }

        $defaults = Episciences_GridsManager::getCriterionFormDefaults($oCriterion);
        $form = Episciences_GridsManager::getCriterionForm($defaults);

        if ($request->getPost('submit')) {

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);
            $post = $request->getPost();

            // A refused request does not fill the form: its values may come from another site
            if ($isTokenValid && self::hasTextValues($post) && $form->isValid($post)) {

                if ($this->savecriterion($oGrid, $oCriterion, $post)) {
                    $message = '<strong>' . $this->view->translate("Le critère a bien été modifié.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("Le critère n'a pas pu être modifié.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
                $this->_helper->redirector('list', 'grid', null, [PREFIX_ROUTE => RVCODE]);
                return;

            } else {
                $message = '<strong>' . ($isTokenValid ? $this->view->translate("Ce formulaire comporte des erreurs.") : $this->view->translate('Votre session a expiré, veuillez réessayer.')) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->view->form = $form;
            }
        }

        $this->view->form = $form;
    }

    public function deletecriterionAction(): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            echo $this->view->translate('Votre session a expiré, veuillez réessayer.');
            return;
        }

        $params = $request->getPost('params');
        $rgid = $this->gridIdOfJournal(is_array($params) ? ($params['rgid'] ?? null) : null);
        if ($rgid === null) {
            return;
        }

        $item_id = $params['id'] ?? null;
        if (!is_string($item_id)) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $filename = 'grid_' . $rgid . '.xml';

        if (!Episciences_GridsManager::gridExists($filename)) {
            echo $this->view->translate("Cette grille n'existe pas.");
            return;
        }

        $oGrid = new Episciences_Rating_Grid;
        $oGrid->loadXML(REVIEW_GRIDS_PATH . $filename);
        $oGrid->removeCriterion($item_id);
        $oGrid->save();
        // la redirection vers "grid/list" est faite dans "js/library/es.dataTables.delete-buttons.js"
        $message = '<strong>' . $this->view->translate("La modification a été effectuée avec succès.") . '</strong>';
        $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);

        echo true;

    }

    public function sortcriterionAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $rgid = $this->gridIdOfJournal($request->getPost('rgid'));
        if ($rgid === null) {
            return;
        }

        $sorted = $request->getPost('sorted');
        if (!is_array($sorted) || array_filter($sorted, 'is_string') !== $sorted) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (!Episciences_GridsManager::sortCriterion(['rgid' => $rgid, 'sorted' => $sorted, 'rvid' => RVID])) {
            // the page does not list the current criteria of the grid
            $this->getResponse()->setHttpResponseCode(409);
            return;
        }

        echo true;
    }

}
