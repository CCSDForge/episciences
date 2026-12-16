<?php

use Episciences\AppRegistry;
use Episciences\Http\LocalPath;
use Episciences\Http\PositiveId;
use Episciences\Security\AccessLog;
use Episciences\Upload\UploadChecker;
use Episciences\Volume\CrossrefVolumeExporter;
use Episciences\Volume\DoiQueue;
use Episciences\Volume\DoiQueueManager;
use Episciences\Volume\ProceedingsDoiLock;
use Episciences\Volume\ProceedingsValidator;

class VolumeController extends Zend_Controller_Action
{
    public const JSON_MIMETYPE = 'application/json';
    public const MIN_VOLUME_DATE = '1950';

    public function indexAction()
    {
        $this->_helper->redirector('list');
    }

    public function listAction()
    {
        if ($this->_helper->getHelper('FlashMessenger')->getMessages()) {
            $this->view->flashMessages = $this->_helper->getHelper('FlashMessenger')->getMessages();
        }

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $this->view->review = $review;
        $volumes = $review->getVolumes();
        if (!empty($volumes)) {
            Episciences_VolumesManager::loadSettingsForVolumes($volumes);
            Episciences_VolumesManager::loadEditorsForVolumes($volumes);
        }
        $this->view->volumes = $volumes;
    }

    /**
     * Add a new volume
     */
    public function addAction()
    {
        $request = $this->getRequest();
        $form = Episciences_VolumesManager::getForm();
        $journal = Episciences_ReviewsManager::find(Episciences_Review::getCurrentReviewId());
        $journal->loadSettings();
        $journalPrefixDoi = $journal->getDoiSettings()->getDoiPrefix();
        if ($request->isPost() && array_key_exists('submit', $request->getPost())) {
            $post = $request->getPost();

            $isTokenValid = Episciences_Csrf_Helper::validateRequestToken($request);
            // Held until the DOI is queued: no concurrent save can take the same DOI
            $doiLock = $isTokenValid ? ProceedingsDoiLock::acquire(RVID) : null;

            // A refused request does not fill the form: its values may come from another site
            // Both validations run, so that every error is shown at once
            $isFormValid = $isTokenValid && $form->isValid($post);
            if ($doiLock !== null && $this->validateProceedings($form, $post, null, $journalPrefixDoi, null) && $isFormValid) {

                $oVolume = new Episciences_Volume();

                if (!$this->checkValidateDate($post['year'], $request)) {
                    $doiLock->release();
                    return;
                }
                $resVol = $oVolume->save($form->getValues(), null, $post, $journalPrefixDoi, false);
                $oVolume->saveVolumeMetadata($post);

                if ($resVol) {
                    $this->syncProceedingsDoiQueue($oVolume, false);
                    $doiLock->release();
                    $message = '<strong>' . $this->view->translate("Le nouveau volume a bien été créé.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                } else {
                    $message = '<strong>' . $this->view->translate("Le nouveau volume n'a pas pu être créé.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }

                $doiLock->release();
                $this->_helper->redirector('index', 'volume');
            } else {
                $doiLock?->release();
                $message = '<strong>' . $this->view->translate(self::getRefusedFormMessage($isTokenValid, $doiLock !== null)) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->view->form = $form;
            }
        }

        $this->view->form = $form;
        $this->view->metadataForm = Episciences_VolumesManager::getMetadataForm();
    }

    /**
     * @param mixed $year
     * @return bool false when the year is refused: the form page is shown again
     */
    private function checkValidateDate($year, Zend_Controller_Request_Http $request): bool
    {
        if ($year !== '' && is_string($year)) {
            $maxDate = date('Y', strtotime('+ 5 years'));
            if (!($year >= self::MIN_VOLUME_DATE && $year <= $maxDate)) {
                $message = '<strong>' . $this->view->translate("L'année du volume est incorrecte veuillez saisir entre: ") . self::MIN_VOLUME_DATE . ' ' . $this->view->translate('et') . ' ' . $maxDate . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                // Back to the form, on this site only
                $this->_helper->redirector->gotoUrl(LocalPath::from($request->getRequestUri()) ?? $this->_helper->url('list', 'volume'));
                return false;
            }
        }

        return true;
    }

    /**
     * Delete a volume
     */
    public function deleteAction()
    {
        $request = $this->getRequest();

        if ($request->isPost() && Episciences_Csrf_Helper::validateRequestToken($request)) {
            $params = $request->getPost('params');
            $rawId = (is_array($params) ? ($params['id'] ?? null) : null) ?: ($request->getQuery('id') ?: $request->getParam('id'));
            $id = is_scalar($rawId) && ctype_digit((string) $rawId) ? (int) $rawId : 0;

            // Only volumes of the current journal can be deleted
            $respond = ($id > 0 && Episciences_VolumesManager::find($id, RVID)) ? Episciences_VolumesManager::delete($id) : false;
        } else {
            // Shown by the delete button as the reason of the failure
            $respond = $this->view->translate('Votre session a expiré, veuillez réessayer.');
        }

        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();
        echo $respond;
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

        if (!$request->isXmlHttpRequest() || !$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $params = $request->getPost();
        $params['rvid'] = RVID;

        Episciences_VolumesAndSectionsManager::sort($params);
    }

    // Affiche le formulaire d'assignation de rédacteurs à un volume
    // (utilisé dans un popover en ajax)
    /**
     * @throws Zend_Form_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function editorsformAction(): void
    {
        $this->_helper->layout->disableLayout();
        $request = $this->getRequest();
        $vid = PositiveId::from($request->getPost('vid'));

        if ($vid === null) {
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $volume = $this->findVolumeOfJournal($vid);
        if (!$volume) {
            $this->_helper->viewRenderer->setNoRender();
            return;
        }
        $currentEditors = $volume->getEditors();
        $formData = Episciences_VolumesManager::getEditorsForm($currentEditors);

        if ($formData) {
            $this->view->editorsForm = $formData['form'];
            $this->view->unavailableEditors = $formData['unavailableEditors'];
        } else {
            $this->view->editorsForm = false;
            $this->view->unavailableEditors = [];
        }
    }

    // Assignation de rédacteurs à un volume
    public function saveeditorsAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if ($request->isPost() && Episciences_Csrf_Helper::validateRequestToken($request)) {

            $vid = PositiveId::from($request->getPost('vid') ?: $request->getParam('vid'));
            // Rédacteurs nouvellement assignés
            $editors = self::submittedEditors($request->getPost('editors'));

            if ($vid === null || $editors === null) {
                $this->getResponse()->setHttpResponseCode(403);
                return;
            }

            // Rédacteurs déjà assignés
            $volume = $this->findVolumeOfJournal($vid);
            if (!$volume) {
                return;
            }

            if (!self::areOfferedEditors($editors)) {
                $this->getResponse()->setHttpResponseCode(403);
                return;
            }
            $currentEditors = ($volume->getEditors()) ? array_keys($volume->getEditors()) : [];

            // Tri des rédacteurs ajoutés des rédacteurs supprimés
            $added = array_diff($editors, $currentEditors);
            $removed = array_diff($currentEditors, $editors);

            if ($added) {

                // Enregistrement des nouveaux rédacteurs
                $volume->assign($added);

                // Envoi des mails ?
                // Voir AdministratepaperController l.670
            }

            if ($removed) {
                // Enregistrement des suppressions de rédacteurs
                $volume->unassign($removed);
            }

            echo true;
            return;
        }

        $this->getResponse()->setHttpResponseCode(403);
    }

    /**
     * Editors posted for a volume: a list of user ids, none when nothing is checked.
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
     * Whether the users are among those offered by the editors form (editors and guest editors of the journal).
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
            ->where('ROLEID IN (?)', [Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_GUEST_EDITOR])
            ->where('u.UID IN (?)', $uids);

        return count($db->fetchCol($select)) === count($uids);
    }

    /**
     * Volume of the current journal; otherwise answers "not found"
     */
    private function findVolumeOfJournal(int $vid): Episciences_Volume|false
    {
        $volume = Episciences_VolumesManager::find($vid, RVID);
        if (!$volume) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'volume_not_in_journal', ['vid' => $vid]);
            $this->getResponse()->setHttpResponseCode(404);
            return false;
        }

        return $volume;
    }

    // Rendu partiel
    // Affiche les rédacteurs d'un volume (vid en post)
    public function displayeditorsAction(): void
    {
        $request = $this->getRequest();
        $vid = PositiveId::from($request->getPost('vid'));

        if ($vid === null) {
            $this->_helper->layout->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $volume = $this->findVolumeOfJournal($vid);
        if (!$volume) {
            $this->_helper->layout->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            return;
        }
        $editors = $volume->getEditors();

        $this->view->editors = $editors;
        $this->renderScript('volume/editors_list.phtml');
        $this->_helper->layout->disableLayout();
    }


    /**
     *  Upload des fichiers d'une métadonné
     * @throws Zend_File_Transfer_Exception
     */
    public function addfileAction()
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        // Volume management is reserved to editorial staff (secretary / admin).
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!Episciences_Auth::isSecretary() || !$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $upload = new Zend_File_Transfer_Adapter_Http();
        $file = $upload->getFileInfo();

        $error = UploadChecker::firstPublicFileError(
            (string)($file[0]['tmp_name'] ?? ''),
            (string)($file[0]['name'] ?? ''),
            (int)($file[0]['error'] ?? UPLOAD_ERR_NO_FILE)
        );

        if ($error !== null) {
            $this->getResponse()->setHttpResponseCode(422);
            echo Zend_Json::encode(['error' => 1, 'message' => $error]);
            return;
        }

        $response = ['file' => $file[0]];
        $newpath = tempnam(REVIEW_TMP_PATH, 'md_');
        if (!rename($file[0]['tmp_name'], $newpath)) {
            $response['error'] = 1;
        } else {
            $response['file']['tmp_name'] = $newpath;
        }

        echo Zend_Json::encode($response);

    }

    public function viewAction()
    {
        $request = $this->getRequest();
        $vid = PositiveId::from($request->getParam('id'));
        $errorMessage = false;
        $volume = false;
        $arrayOfVolumesOrSections = [];

        if ($vid === null) {
            $errorMessage = "Identifiant du volume absent ou incorrect.";
        }

        if (!$errorMessage) {
            $volume = Episciences_VolumesManager::find($vid, RVID);
            if (!$volume) {
                $errorMessage = "Ce volume n'existe pas.";
            } else {
                $volume->loadMetadatas();
            }
        }


        if ($this->getFrontController()->getRequest()->getHeader('Accept') === self::JSON_MIMETYPE) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            if ($volume) {
                try {
                    $arrayOfVolumesOrSections = Episciences_Volume::volumesOrSectionsToPublicArray([$volume->getVid() => $volume], 'Episciences_Volume');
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
            $this->redirect('/browse/volumes');
            return;
        }


        try {
            $volume->loadIndexedPapers();
        } catch (Exception $exception) {
            trigger_error($exception->getMessage(), E_USER_WARNING);
        }

        $this->view->volume = $volume;
    }

    /**
     * @throws Exception
     */
    public function allAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getFrontController()->getRequest();

        if ($request->getHeader('Accept') !== self::JSON_MIMETYPE) {

            $request->getParam('id') ?
                $this->redirect('/volume/edit?id=' . $this->getRequest()->getParam('id'))
                :
                $this->redirect('/volume/list');

            return;
        }

        $this->editAction();

    }

    /**
     * Edit a volume
     * @throws Exception
     */
    public function editAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $vid = (int)$request->getParam('id');
        $docId = (int)$request->getParam('docid');
        $from = $request->getParam('from');

        if (!empty($from) && $from === 'view' && !empty($docId)) {
            $referer = '/administratepaper/view?id=' . $docId;
        } elseif ($from === 'list') {
            $referer = '/administratepaper/list'; // papers list
        } else {
            $referer = '/volume/list';
        }

        $volume = Episciences_VolumesManager::find($vid, RVID);

        if (!$volume) {
            $message = sprintf("<strong>%s</strong>", $this->view->translate("Le volume n'a pas été trouvé"));
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($this->_helper->url('list', 'volume'));
            return;
        }

        $sorted_papers = $volume->getSortedPapersFromVolume();

        // Check if volume has published papers to restrict title editing
        // Title editing is blocked only if:
        // Volume has published papers and Journal setting does not allow editing titles with published papers
        $volumeHasPublishedPapers = Episciences_VolumesManager::isPublishedPapersInVolume($vid);
        $journal = Episciences_ReviewsManager::find(Episciences_Review::getCurrentReviewId());
        $journal->loadSettings();
        $allowEditWithPublished = (bool)$journal->getSetting(Episciences_Review::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES);

        $hasPublishedPapers = $volumeHasPublishedPapers && !$allowEditWithPublished;

        if ($request->getHeader('Accept') === self::JSON_MIMETYPE && $request->getActionName() === 'all') {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            $arrayOfVolumesOrSections = [];
            try {
                $arrayOfVolumesOrSections = Episciences_Volume::volumesOrSectionsToPublicArray([$volume->getVid() => $volume], 'Episciences_Volume');
                $sorted_papersForJson = [];

                if (!empty($sorted_papers)) {
                    foreach ($sorted_papers as $papersForJson) {
                        unset($papersForJson['needsToBeSaved']);
                        $papersForJson['statusLabel'] = $this->view->translate(Episciences_Paper::$_statusLabel[$papersForJson['status']], 'en');
                        $sorted_papersForJson[] = $papersForJson;
                    }
                    // add papers to volume array
                    $arrayOfVolumesOrSections[$volume->getVid()]['papers'] = $sorted_papersForJson;
                }

            } catch (Zend_Exception $exception) {
                trigger_error($exception->getMessage(), E_USER_WARNING);
                // $arrayOfVolumesOrSections default value
            }

            $this->getResponse()->setHeader('Content-type', self::JSON_MIMETYPE);
            $this->getResponse()->setBody(json_encode($arrayOfVolumesOrSections));
            return;
        }


        $sorted_papersToBeSaved = [];
        $needsToToBeSaved = false;

        foreach ($sorted_papers as $position => $paper) {
            $sorted_papersToBeSaved[$position] = $paper['paperid'];
            if (($paper[Episciences_Volume::PAPER_POSITION_NEEDS_TO_BE_SAVED]) && (!$needsToToBeSaved)) {
                $needsToToBeSaved = true;
            }
        }

        if (!empty($sorted_papersToBeSaved) && $needsToToBeSaved) {
            Episciences_VolumesManager::savePaperPositionsInVolume($vid, $sorted_papersToBeSaved);
        }

        $gaps = Episciences_Volume::findGapsInPaperOrders($sorted_papers);
        $this->view->gapsInOrderingPapers = $gaps;

        $isSubmitted = $request->isPost() && array_key_exists('submit', $request->getPost());
        $isTokenValid = $isSubmitted && Episciences_Csrf_Helper::validateRequestToken($request);
        // Held from the DOI status read until the DOI is queued: a deposit cannot claim the DOI
        // meanwhile, and no concurrent save can take the same DOI
        $doiLock = $isTokenValid ? ProceedingsDoiLock::acquire(RVID) : null;
        // Read once: the form, the validation, the save and the queue all depend on it
        $doiQueue = DoiQueueManager::findByVid($vid);
        $form = Episciences_VolumesManager::getForm($referer, $volume, $hasPublishedPapers, $doiQueue);
        $journalPrefixDoi = $journal->getDoiSettings()->getDoiPrefix();
        $isPostedFormInvalid = false;
        if ($isSubmitted) {
            $post = $request->getPost();

            // A refused request does not fill the form: its values may come from another site
            // Both validations run, so that every error is shown at once
            $isFormValid = $isTokenValid && $form->isValid($post);
            $isPostedFormInvalid = $isTokenValid;
            if ($doiLock !== null && $this->validateProceedings($form, $post, $volume, $journalPrefixDoi, $doiQueue) && $isFormValid) {
                $isPostedFormInvalid = false;
                // Backend protection: Restore original titles if volume has published papers
                if ($hasPublishedPapers) {
                    $originalTitles = $volume->getTitles();
                    $languages = Episciences_Tools::getLanguages();

                    foreach ($languages as $languageCode => $language) {
                        $titleKey = 'title_' . $languageCode;
                        if (isset($originalTitles[$languageCode])) {
                            $post[$titleKey] = $originalTitles[$languageCode];
                        }
                    }
                }

                if (!$this->checkValidateDate($post['year'], $request)) {
                    $doiLock->release();
                    return;
                }
                $resVol = $volume->save($form->getValues(), $vid, $post, $journalPrefixDoi, $doiQueue->isLocked());

                $volume->saveVolumeMetadata($request->getPost());

                if ($resVol) {
                    $this->syncProceedingsDoiQueue($volume, $doiQueue->isLocked());
                    $doiLock->release();
                    $message = '<strong>' . $this->view->translate("Vos modifications ont bien été prises en compte.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);

                    if ($volumeHasPublishedPapers) {
                        $publishedPapers = Episciences_PapersManager::getList(
                            ['is' => ['vid' => $vid, 'status' => Episciences_Paper::STATUS_PUBLISHED]]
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

                $doiLock->release();
                $this->_helper->redirector->gotoUrl($referer);

            } else {
                $doiLock?->release();
                $message = '<strong>' . $this->view->translate(self::getRefusedFormMessage($isTokenValid, $doiLock !== null)) . '</strong>';
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }
        }
        // After a refused submit, the form keeps what was posted
        $defaults = $isPostedFormInvalid ? [] : Episciences_VolumesManager::getFormDefaults($volume);

        if ($defaults) {
            $form->setDefaults($defaults);
        }

        $this->view->form = $form;
        $this->view->paperList = $sorted_papers;
        $this->view->hasPublishedPapers = $hasPublishedPapers;

        $this->view->volume = $volume;
        $this->view->metadataForm = Episciences_VolumesManager::getMetadataForm();
    }

    /**
     * Message of a refused volume form (untranslated).
     */
    private static function getRefusedFormMessage(bool $isTokenValid, bool $isDoiLockAcquired): string
    {
        return match (true) {
            !$isTokenValid => 'Votre session a expiré, veuillez réessayer.',
            !$isDoiLockAcquired => 'Les DOI des volumes sont en cours de traitement, veuillez réessayer dans quelques instants.',
            default => 'Ce formulaire comporte des erreurs.',
        };
    }

    /**
     * Server-side rules of the proceedings fields, errors attached to the fields.
     *
     * @param array<string, mixed> $post
     * @param DoiQueue|null $doiQueue queue entry of the volume DOI, null for a new volume
     */
    private function validateProceedings(Ccsd_Form $form, array $post, ?Episciences_Volume $volume, string $doiPrefix, ?DoiQueue $doiQueue): bool
    {
        $vid = $volume !== null ? (int)$volume->getVid() : null;
        $isDoiLocked = $doiQueue?->isLocked() ?? false;
        $errors = (new ProceedingsValidator())->validate($post, $doiPrefix, RVCODE, RVID, $vid, $isDoiLocked);

        $doiError = null;
        foreach ($errors as $field => $message) {
            $translated = $this->view->translate($message);
            if ($field === Episciences_Volume::VOLUME_CONFERENCE_DOI) {
                $doiError = $translated;
                continue;
            }
            $form->getElement($field)?->addError($translated);
        }

        $form->getDecorator('ViewScript')->setOption(
            Episciences_VolumesManager::PROCEEDINGS_DOI_VIEW_OPTION,
            Episciences_VolumesManager::getProceedingsDoiViewData(
                $volume,
                $doiPrefix,
                trim((string)($post[Episciences_Volume::VOLUME_CONFERENCE_DOI] ?? '')),
                $doiError,
                $doiQueue
            )
        );

        return $errors === [];
    }

    /**
     * Queue the DOI of a saved proceedings volume for the deposit, or forget a failed one
     * that is no longer wanted. A locked DOI (assigned, requested, registered) is left alone.
     *
     * @param bool $isDoiLocked status read before the save: the save keeps a locked DOI as is
     */
    private function syncProceedingsDoiQueue(Episciences_Volume $volume, bool $isDoiLocked): void
    {
        $vid = (int)$volume->getVid();

        if ($vid === 0 || $isDoiLocked) {
            return;
        }

        if ($volume->isProceeding() && (string)$volume->getSetting(Episciences_Volume::VOLUME_CONFERENCE_DOI) !== '') {
            DoiQueueManager::add(new DoiQueue($vid, DoiQueue::STATUS_ASSIGNED));
            return;
        }

        DoiQueueManager::removeFailed($vid);
    }

    public function exportAction()
    {
        $request = $this->getRequest();
        $vid = $request->getParam('id');
        
        if (!$vid || !is_numeric($vid)) {
            $errorMessage = "Identifiant du volume absent ou incorrect.";
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage('<strong>' . $this->view->translate($errorMessage) . '</strong>');
            $this->redirect('/browse/volumes');
            return;
        }

        $volume = Episciences_VolumesManager::find($vid, RVID);



        if (!$volume) {
            $errorMessage = "Ce volume n'existe pas.";
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage('<strong>' . $this->view->translate($errorMessage) . '</strong>');
            $this->redirect('/browse/volumes');
            return;
        }



        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        try {
            $xml = (new CrossrefVolumeExporter())->export($volume, $journal);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            AppRegistry::getMonoLogger()?->warning(sprintf('Crossref export of volume #%d refused: %s', $volume->getVid(), $exception->getMessage()));
            $errorMessage = match (true) {
                !$volume->isProceeding() => "Type de volume non pris en charge pour l'export Crossref.",
                $exception instanceof InvalidArgumentException => "Le DOI, le nom de la conférence ou le titre du volume manque : complétez le volume avant l'export Crossref.",
                default => "Le XML Crossref du volume n'a pas pu être généré.",
            };
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage('<strong>' . $this->view->translate($errorMessage) . '</strong>');
            $this->redirect('/browse/volumes');
            return;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $this->getResponse()
            ->setHeader('Content-Type', 'text/xml; charset=UTF-8', true)
            ->setBody($xml);
    }

}

