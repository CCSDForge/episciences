<?php

use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Paper\NewVersionContext;
use Episciences\Paper\NewVersionPolicy;
use Episciences\Paper\RevisionAnswerContext;
use Episciences\Security\AccessLog;
use Episciences\Submit\SubmittedRecord;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';

class SubmitController extends DefaultController
{
    /**
     * Answer to a new version whose previous version is unknown, of another journal or not open to the user:
     * the same message for all, so as not to tell them apart.
     */
    private const string NEW_VERSION_REFUSED_MESSAGE = "Ce document ne peut pas être enregistré comme nouvelle version de cet article.";

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws InvalidArgumentExceptionAlias
     */

    public function indexAction(): void
    {
        $settings = Zend_Registry::get('reviewSettings');
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $isPost = $request->isPost();
        $post = $isPost ? $request->getPost() : [];

        if ($isPost && $this->isPostMaxSizeReached()) {
            $this->handlePostMaxSizeReached();
            return;
        }

        $submit = new Episciences_Submit();
        $form = $submit::getForm($settings);

        $this->prepareViewData($settings, $form);

        if ($isPost && array_key_exists('submitPaper', $post)) {
            $this->handleSubmitPaper($request, $form, $submit, $post);
        }

    }

    /**
     * Handle case when POST max size is reached.
     */
    private function handlePostMaxSizeReached(): void
    {
        $this->_helper
            ->FlashMessenger
            ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
            ->addMessage($this->buildReachedMessage());

        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'submit']));
    }

    /**
     * Handle the EPI form submission (submitPaper).
     * @param Zend_Controller_Request_Http $request
     * @param Zend_Form $form
     * @param Episciences_Submit $submit
     * @param array $post
     * @return void
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    private function handleSubmitPaper(
        Zend_Controller_Request_Http $request,
        Zend_Form                    $form,
        Episciences_Submit           $submit,
        array                        $post
    ): void
    {
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            // Keep what the user typed (uploaded files cannot be restored by the browser), but never
            // echo back the rejected token, nor the posted record: the form must keep its fresh token
            unset($post[Episciences_Submit::CSRF_TOKEN_ELEMENT_NAME], $post['xml']);
            $form->populate($post);
            $this->_helper->FlashMessenger
                ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre article n'a pas été enregistré. Les informations saisies ont été conservées, merci de sélectionner à nouveau vos fichiers puis de valider le formulaire."));
            return;
        }

        $canReplace = (bool)$request->getPost('can_replace');

        Episciences_Submit::normalizeSubmissionParameters($post);

        $this->adjustFormForReplacementOrSuggestions($request, $form, $canReplace);
        $this->setDdFileRequiredFlag($form, $post);

        if (!$this->handleCoverLetterValidation($form, $post)) {
            return;
        }

        if (!$form->isValid($post)) {
            $this->renderFormErrors($form);
            return;
        }

        $formValues = $this->mergeFormValuesWithPost($form->getValues(), $post);

        // Never trust the record (nor the concept identifier) posted by the form: use those of the searched document
        $searchDoc = (array)($formValues['search_doc'] ?? []);
        $requestedPreviousVersion = $searchDoc['newVersionOf'] ?? null;
        $latestObsoleteDocId = $this->latestObsoleteDocId($requestedPreviousVersion);

        // A refused previous version never turns the new version into an ordinary submission
        if ($latestObsoleteDocId === null && self::isPreviousVersionRequested($requestedPreviousVersion)) {
            $this->_helper->FlashMessenger
                ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate(self::NEW_VERSION_REFUSED_MESSAGE));
            return;
        }

        $document = SubmittedRecord::resolveDocument(
            (string)($searchDoc['repoId'] ?? ''),
            (string)($searchDoc['docId'] ?? ''),
            (float)($searchDoc['version'] ?? 1),
            $latestObsoleteDocId
        );

        if ($document === null) {
            $this->_helper->FlashMessenger
                ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Une erreur s'est produite pendant l'enregistrement de votre article."));
            return;
        }

        $formValues = Episciences_Submit::applySubmittedDocument($formValues, $document);

        if ($canReplace) {
            [$result, $message] = $this->handlePaperReplacement($formValues);
        } else {
            [$result, $message] = $this->handleNewSubmission($submit, $formValues);
        }

        $this->handleSubmissionResult($result, $message);
    }

    /**
     * Adjust the form depending on replacement mode or suggested editors.
     */
    private function adjustFormForReplacementOrSuggestions(
        Zend_Controller_Request_Http $request,
        Zend_Form                    $form,
        bool                         $canReplace
    ): void
    {
        if ($canReplace) {
            $form->removeElement('suggestEditors');
            $form->removeElement('sections');
            return;
        }

        if ($request->getPost('suggestEditors') && $form->getElement('suggestEditors')) {
            /** @var Zend_Form_Element_Multi|Zend_Form_Element_Select $suggestionsElement */
            $suggestionsElement = $form->getElement('suggestEditors');
            $suggestionsElement->setRegisterInArrayValidator(false);
        }
    }

    /**
     * Set Dataverse file element required flag based on POST.
     */
    private function setDdFileRequiredFlag(Zend_Form $form, array $post): void
    {
        $requiredDdKey = sprintf('%s_is_required', Episciences_Submit::DD_FILE_ELEMENT_NAME);

        if (!isset($post[$requiredDdKey])) {
            return;
        }

        $form->getElement(Episciences_Submit::DD_FILE_ELEMENT_NAME)
            ?->setRequired($post[$requiredDdKey] === 'true');
    }

    /**
     * Validate cover letter requirement.
     * When required, at least one of comment or file must be provided.
     *
     * @throws Zend_Db_Statement_Exception
     */
    private function handleCoverLetterValidation(Zend_Form $form, array $post): bool
    {
        $validation = Episciences_Submit::validateCoverLetterRequirement($post);

        if ($validation !== true) {
            $element = $form->getElement(Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME);
            if ($element) {
                $element->addError($validation);
            }

            $this->renderFormErrors($form);
            return false;
        }

        return true;
    }

    /**
     * Merge Zend_Form values with raw POST (keep unmapped inputs).
     */
    private function mergeFormValuesWithPost(array $formValues, array $post): array
    {
        foreach ($post as $input => $value) {
            if (!array_key_exists($input, $formValues)) {
                $formValues[$input] = $value;
            }
        }

        return $formValues;
    }

    /**
     * Handle the case where a paper is replaced by a new version.
     *
     * @param array $formValues
     * @return array{0: array, 1: string} [result, message]
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function handlePaperReplacement(array &$formValues): array
    {
        // The previous paper is never described by the client: load it from the database,
        // restricted to the current journal and to its owner.
        $oldDocId = PositiveId::from($formValues['old_docid'] ?? null);
        $oldPaper = $oldDocId === null ? false : Episciences_PapersManager::get($oldDocId, false, RVID);

        if (!$oldPaper instanceof Episciences_Paper || $oldPaper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $oldDocId]);
            $oldPaper = null;
        }

        $error = Episciences_Submit::getReplacementError(
            $oldPaper,
            $oldPaper?->isOwner() ?? false,
            $this->canResubmitRefusedPaper()
        );

        if ($error !== null || $oldPaper === null) {
            AppRegistry::getMonoLogger()?->warning('Paper replacement rejected', [
                'old_docid' => $formValues['old_docid'] ?? null,
                'uid' => Episciences_Auth::getUid(),
                'reason' => $error,
            ]);

            $translator = Zend_Registry::get('Zend_Translate');
            $result = ['code' => 0, 'message' => $translator->translate($error ?? Episciences_Submit::REPLACEMENT_ERROR_NOT_FOUND)];
            return [$result, '<strong>' . $result['message'] . '</strong>'];
        }

        $formValues['old_docid'] = $oldPaper->getDocid();
        $formValues['old_paperid'] = $oldPaper->getPaperid();
        $formValues['old_paper_status'] = $oldPaper->getStatus();
        $formValues['old_version'] = $oldPaper->getVersion();
        $formValues['old_paper_vid'] = $oldPaper->getVid();
        $formValues['old_paper_sid'] = $oldPaper->getSid();

        // A paper replaced in place keeps its submission date, a resubmitted refused paper gets a new one
        if ($oldPaper->canBeReplacedInPlace()) {
            $formValues['old_submissiondate'] = $oldPaper->getSubmission_date();
        } else {
            unset($formValues['old_submissiondate']);
        }

        $selfPaper = $oldPaper;

        unset(
            $formValues['old_identifier'],
            $formValues['old_repoid'],
            $formValues['old_conceptIdentifier']
        );

        $result = $selfPaper->updatePaper($formValues);
        $message = '<strong>' . $result['message'] . '</strong>';

        return [$result, $message];
    }

    /**
     * Whether the current journal accepts a new submission of a refused paper.
     */
    private function canResubmitRefusedPaper(): bool
    {
        $settings = Zend_Registry::isRegistered('reviewSettings') ? (array)Zend_Registry::get('reviewSettings') : [];

        return !empty($settings[Episciences_Review::SETTING_CAN_RESUBMIT_REFUSED_PAPER]);
    }

    /**
     * Handle the case of a brand-new submission.
     *
     * @param Episciences_Submit $submit
     * @param array $formValues
     * @return array{0: array, 1: string} [result, message]
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    private function handleNewSubmission(Episciences_Submit $submit, array $formValues): array
    {
        // Only a replaced paper provides a submission date
        unset($formValues['old_submissiondate']);

        $result = $submit->saveDoc($formValues);
        $message = $result['message'];

        return [$result, $message];
    }

    /**
     * Process the result of the submission and redirect accordingly.
     */
    private function handleSubmissionResult(array $result, string $message): void
    {
        if ($result['code'] === 0) {
            $this->_helper
                ->FlashMessenger
                ->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($message);

            $this->_helper->redirector('submitted', 'paper', null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        if (!empty($result[Episciences_Submit::RESULT_POST_SAVE_FAILURE])) {
            // Saved, but a step of the processing that follows the save failed (files, linked data, authors, enrichment):
            // the warning alone, it also says that the paper is saved
            $this->_helper
                ->FlashMessenger
                ->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)
                ->addMessage($this->view->translate(Episciences_Submit::POST_SAVE_FAILURE_MESSAGE));
        } else {
            $this->_helper
                ->FlashMessenger
                ->setNamespace('success')
                ->addMessage($message);
        }

        $docId = $result['docId'] ?? null;

        if ($docId) {
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $docId]));
        } else {
            $this->_helper->redirector('submitted', 'paper', null, [PREFIX_ROUTE => RVCODE]);
        }
    }

    /**
     * Prepare all data needed by the view.
     */
    private function prepareViewData(array $settings, Zend_Form $form): void
    {
        $this->view->form = $form;
        $examples = [];

        foreach (Episciences_Repositories::getRepositories() as $id => $repository) {
            if ((int)$id === 0) {
                continue; // skip Episciences itself
            }

            $examples[$id] = Episciences_Repositories::getIdentifierExemple($repository['id']);
        }

        $allowedRepositories = Episciences_Submit::getRepositoriesLabels($settings);
        $this->view->repositories = implode(', ', $allowedRepositories);
        $this->view->examples = Zend_Json::encode($examples);
    }


    /**
     * @return void
     * @throws Zend_Exception
     */

    public function getdocAction(): void
    {
        $this->disableViewAndLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->isAjaxPost($request)) {
            return;
        }

        $params = $this->searchParams((array)$request->getPost());

        if (is_string($params)) {
            $this->_helper->json(['status' => 0, 'error' => $params]);
            return;
        }

        $this->extractVersion($params);
        $response = $this->fetchDocument($params);

        if ($this->isValidResponse($response)) {
            $response = $this->prepareRecord($response, $params);
        }

        $this->_helper->json($response);
    }

    /**
     * The submission form calls its AJAX actions with POST requests: any other request gets a 405, in JSON.
     */
    private function isAjaxPost(Zend_Controller_Request_Http $request): bool
    {
        if ($request->isPost() && $request->isXmlHttpRequest()) {
            return true;
        }

        $this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
        $this->_helper->json(['status' => 0, 'error' => 'Invalid request']);

        return false;
    }

    /**
     * The searched document (repository and identifier), with its version and the paper it is a new version of.
     *
     * @param array<mixed> $post
     * @return array<string, mixed>|string the parameters, or the message to display when the search is incomplete
     */
    private function searchParams(array $post): array|string
    {
        $repoId = PositiveId::from($post['repoId'] ?? null);
        $docId = $post['docId'] ?? null;
        $translator = Zend_Registry::get('Zend_Translate');

        if ($repoId === null) {
            return $translator->translate('Veuillez sélectionner une archive.');
        }

        if (!is_string($docId) || trim($docId) === '') {
            return $translator->translate("Veuillez indiquer l'identifiant du document.");
        }

        $requestedPreviousVersion = $post['latestObsoleteDocId'] ?? null;
        $latestObsoleteDocId = $this->latestObsoleteDocId($requestedPreviousVersion);

        // A refused previous version is answered with an error: searching the document as an ordinary
        // submission would skip the checks against the previous version
        if ($latestObsoleteDocId === null && self::isPreviousVersionRequested($requestedPreviousVersion)) {
            return $translator->translate(self::NEW_VERSION_REFUSED_MESSAGE);
        }

        return [
            'repoId' => $repoId,
            'docId' => $docId,
            'version' => $post['version'] ?? null,
            'latestObsoleteDocId' => $latestObsoleteDocId,
        ];
    }

    /**
     * Whether a previous version was posted (the form posts an empty value for a new submission).
     */
    private static function isPreviousVersionRequested(mixed $raw): bool
    {
        return $raw !== null && $raw !== '';
    }

    /**
     * The paper of the current journal a document is a new version of; null for a new submission.
     */
    private function latestObsoleteDocId(mixed $raw): ?int
    {
        if (!self::isPreviousVersionRequested($raw)) {
            return null;
        }

        $docId = PositiveId::from($raw);
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            return null;
        }

        if (!NewVersionPolicy::mayLinkNewVersion($this->newVersionContext($paper))) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'new_version_role_required', ['docid' => $docId]);
            return null;
        }

        return $docId;
    }

    /**
     * The logged user's relation to a paper of the current journal, for the rules of its new version.
     */
    private function newVersionContext(Episciences_Paper $paper): NewVersionContext
    {
        $review = Episciences_ReviewsManager::find(RVID);
        $settings = [];
        if ($review instanceof Episciences_Review) {
            $review->loadSettings();
            $settings = $review->getSettings();
        }

        try {
            $isEditorialStaff = self::isEditorialStaff($paper, $settings);
        } catch (Zend_Db_Statement_Exception $e) {
            AppRegistry::getMonoLogger()?->warning('New version context: editorial staff check failed', [
                'docid' => $paper->getDocid(),
                'exception' => $e->getMessage(),
            ]);
            $isEditorialStaff = false;
        }

        $isOwner = $paper->isOwner();

        return new NewVersionContext(
            answer: new RevisionAnswerContext(
                isLogged: Episciences_Auth::isLogged(),
                isOwner: $isOwner,
                isSecretary: Episciences_Auth::isSecretary(),
                hasConflict: !$isOwner && $review instanceof Episciences_Review && self::isConflictDetected($paper, $review),
            ),
            isDeletedOrRemoved: $paper->isDeleted() || $paper->isRemoved(),
            isCoAuthor: !$isOwner && $paper->isCoauthor(),
            isEditorialStaffOfPaper: $isEditorialStaff,
        );
    }

    /**
     * Disable view rendering and layout.
     */
    private function disableViewAndLayout(): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();
    }

    /**
     * Extract version number or default to 1.
     */
    private function extractVersion(array &$params): void
    {
        $params['version'] = (isset($params['version']) && is_numeric($params['version']))
            ? (float)$params['version']
            : 1;
    }

    /**
     * Retrieve document data from repository.
     * @throws Zend_Exception
     */
    private function fetchDocument(array &$params): array
    {
        return Episciences_Submit::getDoc(
            $params['repoId'],
            $params['docId'],
            $params['version'],
            $params['latestObsoleteDocId']
        );

    }

    /**
     * Check if response is valid and ready for processing.
     */
    private function isValidResponse(array $response): bool
    {
        return !array_key_exists('error', $response)
            && array_key_exists('record', $response);
    }

    /**
     * Transform and clean the XML record for display.
     */
    private function prepareRecord(array $response, array $params): array
    {
        $response = SubmittedRecord::clean($response, (string)$params['repoId']);

        // The document stored at submission is this one, never the one posted back by the form,
        // which identifies it with the identifier and version given by the repository (h_doc, h_version)
        SubmittedRecord::remember(
            (string)$params['repoId'],
            (string)($response['hookId'] ?? $params['docId']),
            (float)($response['hookVersion'] ?? $params['version']),
            $response
        );

        // Determine data display options
        $response['ddOptions'] = [
            'displayDDForm' => Episciences_Repositories::isDataverse($params['repoId']),
            'isSoftware' => false
        ];

        $type = $this->extractType($response);
        if ($type) {
            $this->updateDdOptions($response['ddOptions'], strtolower($type));
        }

        // Apply XSLT transformation
        $response['xslt'] = Ccsd_Tools::xslt(
            $response['record'],
            APPLICATION_PUBLIC_PATH . '/xsl/full_paper.xsl',
            ['titleTag' => 'h2'] // shown inside the submission page
        );

        return $response;
    }

    /**
     * Extract latest type from enrichment data.
     */
    private function extractType(array $response): ?string
    {
        $enrichment = Episciences_Repositories_Common::ENRICHMENT;
        $typeKey = Episciences_Repositories_Common::RESOURCE_TYPE_ENRICHMENT;

        if (!isset($response[$enrichment][$typeKey])) {
            return null;
        }

        $types = (array)$response[$enrichment][$typeKey];
        return $types[array_key_last($types)] ?? null;
    }

    /**
     * Update DD options based on resource type.
     */
    private function updateDdOptions(array &$options, string $type): void
    {
        $isSoftware = $type === Episciences_Paper::SOFTWARE_TYPE_TITLE;
        $isDataset = $type === Episciences_Paper::DATASET_TYPE_TITLE;

        if ($isSoftware || $isDataset) {
            $options['displayDDForm'] = true;
        }

        $options['isSoftware'] = $isSoftware;
    }

    /**
     * @throws Zend_Exception
     */
    public function accesscodeAction(): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->isAjaxPost($request)) {
            return;
        }

        $code = $request->getPost('code');
        $code = is_string($code) ? trim($code) : '';

        /** @var Episciences_Review $review */
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $response['status'] = 0;
        $response['allEditorsSelected'] = (bool)Episciences_Review::DISABLED;
        $response['canPickEditor'] = (int)$review->getSetting(Episciences_Review::SETTING_CAN_PICK_EDITOR);
        $response['canChooseVolumes'] = filter_var($review->getSetting(Episciences_Review::SETTING_CAN_CHOOSE_VOLUME), FILTER_VALIDATE_BOOLEAN);
        $response['editors'] = $response['canPickEditor'] > 0 ? $this->compileEditors($review->getEditors()) : [];
        $response['volumesOptions'] = $response['canChooseVolumes'] ? $review->getVolumesOptions() : [];

        if (strlen($code) != 13) {
            $response['error'] = 'Code invalide';
        } else {

            $db = Zend_Db_Table_Abstract::getDefaultAdapter();

            $sql = $db->select()->from(array('s' => T_VOLUME_SETTINGS), array('VID'))
                ->join(array('v' => T_VOLUMES), 's.VID = v.VID')
                ->where('RVID = ?', RVID)
                ->where('SETTING = ?', Episciences_Volume::SETTING_ACCESS_CODE)
                ->where('VALUE = ?', $code);
            $vid = $db->fetchOne($sql);

            // Get Volume Name
            // Get Volume Editors

            if ($vid) {
                /** @var Episciences_Volume $volume */
                $volume = Episciences_VolumesManager::find($vid);
                $volume->loadSettings();
                $response['status'] = 1;
                $response['vid'] = $vid;
                $response['volume'] = $volume->getName();
                $response['editors'] = $this->compileEditors($volume->getAssignableEditors());
                if ($volume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE)) {
                    $response['allEditorsSelected'] = $review->getSetting(Episciences_Review::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS) == Episciences_Review::ENABLED;
                }

            }

        }

        $this->_helper->json($response);
    }

    /**
     * @param Episciences_Editor[] $editors
     * @return array
     */
    private function compileEditors(array $editors)
    {
        $cEditors = [];

        foreach ($editors as $editor) {
            // Only include editors who marked themselves as available
            $isAvailable = Episciences_UsersManager::isEditorAvailable($editor->getUid(), RVID);

            if ($isAvailable) {
                $cEditors[$editor->getUid()] = ['uid' => $editor->getUid(), 'fullname' => $editor->getFullname()];
            }
        }

        return $cEditors;
    }

    public function ajaxhashookAction(): void
    {
        $repoId = $this->ajaxRepositoryId();

        if ($repoId === null) {
            return;
        }

        $isRequiredVersion = $repoId !== (int)Episciences_Repositories::CWI_REPO_ID
            && Episciences_Repositories::isVersionRequired($repoId);

        // Kept nested: public/js/submit/index.js reads isRequiredVersion.result
        $this->echoJson(['isRequiredVersion' => ['result' => $isRequiredVersion]]);
    }

    public function ajaxisdataverseAction(): void
    {
        $repoId = $this->ajaxRepositoryId();

        if ($repoId !== null) {
            $this->echoJson(['isDataverse' => Episciences_Repositories::isDataverse($repoId)]);
        }
    }

    /**
     * Disable the views of a repository AJAX action, which answers in JSON or not at all.
     *
     * @return int|null the posted repository, null when the request is not an AJAX POST
     */
    private function ajaxRepositoryId(): ?int
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            return null;
        }

        return (int)$request->get('repoId');
    }

    /**
     * Echo $response as JSON: public/js/submit/index.js parses the response text itself.
     *
     * @param array<string, mixed> $response
     */
    private function echoJson(array $response): void
    {
        try {
            echo json_encode($response, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            trigger_error($e->getMessage());
        }
    }
}
