<?php

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Http\PositiveId;
use Episciences\Paper\PaperConflictChecker;
use Episciences\Paper\PaperEditAccessPolicy;
use Episciences\Paper\PaperEditContext;
use Episciences\Paper\PaperEditRefusal;
use Episciences\Paper\RelationshipMapper;
use Episciences\Security\AccessLog;

class AdministratelinkeddataController extends Episciences_Controller_Action
{
    /** Untranslated message of a linked data change refused for the permissions of the user on the paper */
    private const PERMISSIONS_MESSAGE = "Vous n'avez pas les droits suffisants pour modifier cet article";
    /** Untranslated message of a linked data change refused because the paper has been published */
    private const PUBLISHED_PAPER_MESSAGE = "Les données liées d'un article publié ne peuvent plus être modifiées par ses auteurs : merci de contacter la revue.";
    private const PAPER_NOT_FOUND_MESSAGE = 'Le document demandé n’existe pas.';
    private const DATASET_NOT_FOUND_MESSAGE = 'La donnée liée demandée n’existe pas.';

    public function addldAction(){
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $docId = PositiveId::from($request->getPost('docId'));
        $paper = $this->findManageablePaper($docId);
        if ($paper === null) {
            return;
        }

        $rawTypeLd = $this->readPostScalar($request, 'typeld');
        $rawValueLdInput = $this->readPostScalar($request, 'valueld');
        $rawRelationship = $this->readPostScalar($request, 'relationship');
        if ($rawTypeLd === null || $rawValueLdInput === null || $rawRelationship === null) {
            $this->denyLinkedDataChange(400, 'Invalid request');
            return;
        }

        $docId = (int)$paper->getDocid();
        $inputTypeLd = filter_var(trim($rawTypeLd), FILTER_SANITIZE_SPECIAL_CHARS);
        $rawValueLd = str_replace(' ', '', trim($rawValueLdInput));
        $paperId = (string)$paper->getPaperid();
        $relationship = RelationshipMapper::toCrossref($rawRelationship);
        if ($relationship === null) {
            $this->rejectUnknownRelationship();
            return;
        }

        // Validate the format first with raw input, then sanitize for storage
        $typeLd = Episciences_Tools::checkValueType($rawValueLd);
        if ($typeLd === false) {
            echo json_encode([false], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('Format de donnée non reconnu');
            return;
        }
        
        // Now sanitize for safe storage after validation passes
        $valueLd = htmlspecialchars($rawValueLd, ENT_QUOTES, 'UTF-8');
        $idMetaDataLastId = null;
        $arraySoftware = [];
        $versionHal = 0;
        // isolate hal id if url is given here
        if ($typeLd === 'url') {
            $halIdentifier = Episciences_Tools::splitHalIdentifier($rawValueLd);
            if ($halIdentifier !== null) {
                $typeLd = 'hal';
                [, $rawValueLd, $versionHal] = $halIdentifier;
                $valueLd = htmlspecialchars($rawValueLd, ENT_QUOTES, 'UTF-8');
            }
            //isolate swh in url
            $getSwhDirIdentifierInUrl = Episciences_Tools::getSoftwareHeritageDirId($rawValueLd);
            if (!empty($getSwhDirIdentifierInUrl)) {
                $typeLd = 'software';
                $rawValueLd = $getSwhDirIdentifierInUrl[0];
                $valueLd = htmlspecialchars($rawValueLd, ENT_QUOTES, 'UTF-8');
            }
        }
        if ($inputTypeLd === 'software' && $typeLd === 'hal') {
            $valueWithVers = $rawValueLd;
            $halIdentifier = Episciences_Tools::splitHalIdentifier($rawValueLd);
            if ($halIdentifier !== null) {
                [, $rawValueLd, $version] = $halIdentifier;
                // Keep the version already taken from a URL when this value no longer carries it
                if ($version > 0) {
                    $versionHal = $version;
                }
            }
            $citationFull = json_decode(Episciences_SoftwareHeritageTools::getCitationsFullFromHal($rawValueLd,$versionHal));
            if (!empty($citationFull) && !empty($citationFull->response->docs[0])){
                $citationDocType = $citationFull->response->docs[0]->docType_s;
                if ($citationDocType !== "SOFTWARE"){
                    echo json_encode([false], JSON_THROW_ON_ERROR);
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("L'identifiant HAL n'est pas de type logiciel");
                    return;
                }
                $arraySoftware['citationFull'] = $citationFull->response->docs[0]->citationFull_s;
                if (!empty($citationFull->response->docs[0]->swhidId_s)){
                    $arraySoftware['swhidId'] = $citationFull->response->docs[0]->swhidId_s[0];
                }
            }
            $codeMetaFromHal = Episciences_SoftwareHeritageTools::getCodeMetaFromHal($valueWithVers);
            $codeMetaFromHal = json_decode($codeMetaFromHal, true);
            if ($codeMetaFromHal !== ''){
                $arraySoftware['codemeta'] = $codeMetaFromHal;
            }
            $epiDM = new Episciences_Paper_DatasetMetadata();
            $epiDM->setMetatext(json_encode($arraySoftware, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT));
            $idMetaDataLastId = Episciences_Paper_DatasetsMetadataManager::insert([$epiDM]);
        } elseif (($inputTypeLd === 'dataset' || $inputTypeLd === 'publication') && $typeLd === 'hal') {
            // Default to the raw value so it is defined even for a HAL id without a version.
            $rawValueLdWithoutVersion = $rawValueLd;
            $halIdentifier = Episciences_Tools::splitHalIdentifier($rawValueLd);
            if ($halIdentifier !== null) {
                [$rawValueLd, $rawValueLdWithoutVersion, $version] = $halIdentifier;
                // Keep the version already taken from a URL when this value no longer carries it
                if ($version > 0) {
                    $versionHal = $version;
                }
            }
            $citationFull = json_decode(Episciences_SoftwareHeritageTools::getCitationsFullFromHal($rawValueLdWithoutVersion,$versionHal));
            // Guard against an empty/malformed HAL response before dereferencing it.
            if (!empty($citationFull->response->docs[0]->citationFull_s)) {
                $arraySoftware['citationFull'] = $citationFull->response->docs[0]->citationFull_s;
            }
            $epiDM = new Episciences_Paper_DatasetMetadata();
            $epiDM->setMetatext(json_encode($arraySoftware));
            $idMetaDataLastId = Episciences_Paper_DatasetsMetadataManager::insert([$epiDM]);
        }
        $checkArxivUrl = Episciences_Tools::checkIsArxivUrl($rawValueLd);
        if ($checkArxivUrl){
            $typeLd = 'arxiv';
            $rawValueLd = $checkArxivUrl[1];
        }
        if (($typeLd === 'arxiv' && $inputTypeLd === 'software') ||
            ($typeLd === 'doi' && !empty(Episciences_Tools::checkIsDoiFromArxiv($rawValueLd)) && $inputTypeLd === 'software')) {
            echo json_encode([false], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage("L'archive ArXiv ne contient pas de logiciel");
           return;
        }


        if($typeLd === 'doi' || Episciences_Tools::isDoiWithUrl($rawValueLd)) {

            $result = Episciences_DoiTools::getMetadataFromDoi($rawValueLd);

            if(empty($result)) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)->addMessage("Échec de l'ajout de la donnée liée. Veuillez réessayer.");
                return;
            }

            $epiDM = new Episciences_Paper_DatasetMetadata();
            $epiDM->setMetatext(Episciences_DoiTools::getMetadataFromDoi($rawValueLd));
            $idMetaDataLastId = Episciences_Paper_DatasetsMetadataManager::insert([$epiDM]);
        }
        if ($typeLd === 'arxiv' && $inputTypeLd !== 'software') {
            $epiDM = new Episciences_Paper_DatasetMetadata();
            $epiDM->setMetatext(Episciences_DoiTools::getMetadataFromDoi($rawValueLd));
            $idMetaDataLastId = Episciences_Paper_DatasetsMetadataManager::insert([$epiDM]);
        }
        
        if ($inputTypeLd === 'software' && $typeLd !== false && $typeLd !== 'hal') {
            $typeLd = 'software';
        }

        // Final sanitization before database storage
        $valueLd = htmlspecialchars($rawValueLd, ENT_QUOTES, 'UTF-8');

        if (Episciences_Paper_DatasetsManager::addDatasetFromSubmission($docId, $typeLd, $valueLd, $inputTypeLd, $idMetaDataLastId, ['relationship' => $relationship]) > 0) {
            Episciences_PapersManager::updateJsonDocumentData($docId);
            $this->enqueueCrossrefUpdate($paper);
            Episciences_Paper_Logger::log($paperId,$docId,Episciences_Paper_Logger::CODE_LD_ADDED,Episciences_Auth::getUid(), json_encode(['typeLd' => $typeLd,'valueLd' => $valueLd,'relationship' => $relationship,'docId'=>$docId,'paperId' => $paperId,'username' => Episciences_Auth::getFullName()]));
            echo json_encode([true], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Ajout de la donnée liée bien prise en compte');
        } else {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)->addMessage('Donnée liée déjà existante, veuillez changer ses informations via le formulaire');
        }
    }
    public function removeldAction(){
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $idLd = PositiveId::from($request->getPost('id'));
        $resolved = $this->findDatasetWithManageablePaper($idLd);
        if ($resolved === null) {
            return;
        }

        $datasetInDb = $resolved['dataset'];
        $paper = $resolved['paper'];
        $datasetId = (int)$datasetInDb->getId();
        $docId = (int)$paper->getDocid();
        $paperId = (string)$paper->getPaperid();
        $typeLd = htmlspecialchars($datasetInDb->getName(), ENT_QUOTES, 'UTF-8');
        $valueLd = htmlspecialchars($datasetInDb->getValue(), ENT_QUOTES, 'UTF-8');

        $obLevel = ob_get_level();
        ob_start();
        try {
            if (($ds = $datasetInDb->getIdPaperDatasetsMeta()) !== null){
                $isDeleted = Episciences_Paper_DatasetsMetadataManager::deleteMetaDataAndDatasetsByIdMd((int)$ds);
            } else {
                $isDeleted = Episciences_Paper_DatasetsManager::deleteById($datasetId);
            }
            if ($isDeleted) {
                Episciences_PapersManager::updateJsonDocumentData($docId);
                Episciences_Paper_Logger::log($paperId,$docId,Episciences_Paper_Logger::CODE_LD_REMOVED,Episciences_Auth::getUid(), json_encode(['typeLd' => $typeLd,'valueLd' => $valueLd,'docId'=>$docId,'paperId' => $paperId,'username' => Episciences_Auth::getFullName()]));
            }
        } finally {
            while (ob_get_level() > $obLevel) {
                ob_end_clean();
            }
        }

        if ($isDeleted) {
            $this->enqueueCrossrefUpdate($paper);
            echo json_encode([true], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Suppression de la donnée liée bien prise en compte');
        } else {
            echo json_encode([false], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('La suppression de la donnée liée a échoué.');
        }
    }

    /**
     * The linked data are part of the Crossref metadata (relations): queues a Crossref update of a
     * published paper. A no-op unless automatic updates are on and its DOI is registered at Crossref.
     */
    private function enqueueCrossrefUpdate(Episciences_Paper $paper): void
    {
        if ($paper->isPublished()) {
            CrossrefDeposit::enqueueUpdate($paper->getPaperid());
        }
    }

    private function rejectUnknownRelationship(): void
    {
        echo json_encode([false], JSON_THROW_ON_ERROR);
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('Type de relation non reconnu');
    }

    /**
     * Answers a refused linked data change with {result: false, message}: the page shows the message
     * at once, instead of a flash message displayed by a later page.
     * @param string $message untranslated message
     */
    private function denyLinkedDataChange(int $httpCode, string $message): void
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo json_encode(['result' => false, 'message' => $this->view->translate($message)], JSON_THROW_ON_ERROR);
    }

    /**
     * Checks that the request is an AJAX POST of a logged-in user with a valid request token;
     * a refused request is answered here.
     */
    private function acceptsAjaxPost(): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            $this->denyLinkedDataChange(405, 'Invalid request');
            return false;
        }

        // Logged out in another tab, or the session has expired since the page was loaded
        if (!Episciences_Auth::isLogged()) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'not_logged_in');
            $this->denyLinkedDataChange(403, Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE);
            return false;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->denyLinkedDataChange(403, Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE);
            return false;
        }

        return true;
    }

    /**
     * Returns a dataset of the current journal along with its manageable paper,
     * answering a uniform 404 when the dataset id, dataset row, or journal paper is invalid/missing.
     *
     * @return array{dataset: Episciences_Paper_Dataset, paper: Episciences_Paper}|null
     */
    private function findDatasetWithManageablePaper(?int $datasetId): ?array
    {
        $dataset = $datasetId !== null ? Episciences_Paper_DatasetsManager::findById($datasetId) : false;
        $paperDocId = $dataset instanceof Episciences_Paper_Dataset ? (int)$dataset->getDocId() : 0;
        $paper = $paperDocId > 0 ? Episciences_PapersManager::get($paperDocId, false, RVID) : false;

        if (!$dataset instanceof Episciences_Paper_Dataset || !$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(
                AccessLog::NOT_FOUND_MASKED,
                'dataset_not_in_journal',
                ['dataset_id' => $datasetId, 'docid' => $paperDocId]
            );
            $this->denyLinkedDataChange(404, self::DATASET_NOT_FOUND_MESSAGE);
            return null;
        }

        $allowedPaper = $this->checkPaperAccessForLinkedData($paper);
        if ($allowedPaper === null) {
            return null;
        }

        return ['dataset' => $dataset, 'paper' => $allowedPaper];
    }

    /**
     * Returns the paper of the current journal when the user is a secretary, an editor assigned to the
     * paper, or, as long as the paper is not published, its owner or a co-author. A refusal is logged in
     * the access log and answered here.
     */
    private function findManageablePaper(?int $docId): ?Episciences_Paper
    {
        $paper = $docId !== null ? Episciences_PapersManager::get($docId, false, RVID) : false;
        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->denyLinkedDataChange(404, self::PAPER_NOT_FOUND_MESSAGE);
            return null;
        }

        return $this->checkPaperAccessForLinkedData($paper);
    }

    private function checkPaperAccessForLinkedData(Episciences_Paper $paper): ?Episciences_Paper
    {
        $context = $this->buildPaperEditContext($paper);
        $refusal = PaperEditAccessPolicy::checkAuthorMetadataEdit($context);
        if ($refusal === null) {
            return $paper;
        }

        $publishedByItsAuthor = $refusal === PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED
            && $paper->isPublished()
            && $paper->isOwnerOrCoAuthor();

        $reason = match ($refusal) {
            PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED => $publishedByItsAuthor ? 'published_paper' : 'paper_permissions',
            default => $refusal->value,
        };

        AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $reason, ['docid' => $paper->getDocid()]);
        $this->denyLinkedDataChange(403, $publishedByItsAuthor ? self::PUBLISHED_PAPER_MESSAGE : self::PERMISSIONS_MESSAGE);
        return null;
    }

    private function buildPaperEditContext(Episciences_Paper $paper): PaperEditContext
    {
        $isOwner = $paper->isOwner();

        return new PaperEditContext(
            isDeletedOrRemoved: $paper->isDeleted() || $paper->isRemoved(),
            isPublished: $paper->isPublished(),
            isAbandoned: $paper->isAbandoned(),
            isAbandonableStatus: false,
            isOwner: $isOwner,
            isCoAuthor: !$isOwner && $paper->isCoauthor(),
            isSecretary: Episciences_Auth::isSecretary(),
            isEditorialStaffOfPaper: false,
            isAssignedEditor: $paper->isEditor((int)Episciences_Auth::getUid()),
            hasConflict: PaperConflictChecker::isDetected($paper),
            canOwnerAbandon: false,
            canEditorAbandon: false,
        );
    }

    private function readPostScalar(Zend_Controller_Request_Http $request, string $key): ?string
    {
        $value = $request->getPost($key);
        if ($value === null) {
            return '';
        }

        return is_scalar($value) ? (string)$value : null;
    }

    public function ajaxgetldformAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        // The form is rendered below only for allowed AJAX requests: no view otherwise
        $this->_helper->viewRenderer->setNoRender();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        if (!(Episciences_Auth::isAllowedToManagePaper() || Episciences_Auth::isAuthor())) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'linked_data_form_not_allowed');
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $valueLd = '';
        $idLd = '';
        $disabledValue = false;
        $idForm = 'addld';
        $ldOptions = $request->getPost('option');
        if (is_array($ldOptions)) {
            if (($ldOptions['modifyForm'] ?? null) === 'true') {
                $idForm = 'modifyLd';
            }
            if (is_scalar($ldOptions['valueLd'] ?? null)) {
                $valueLd = (string)$ldOptions['valueLd'];
                $disabledValue = true;
            }
            if (is_scalar($ldOptions['idLd'] ?? null)) {
                $idLd = (string)$ldOptions['idLd'];
            }
        }
        $this->view->supportedRelationShips = array_merge(
            \Episciences\Paper\Relationship::getSupportedRelationShips(),
            \Episciences\Paper\Relationship::getDisplayedRelationShipsIntraWorkRelation()
        );
        $this->view->disabledValue = $disabledValue;
        $this->view->valueLd = $valueLd;
        $this->view->formId = $idForm;
        $this->view->idLd = $idLd;
        $typeld = $request->getPost('typeld');
        $placeholder = $request->getPost('placeholder');
        $this->view->typeld = is_string($typeld) ? $typeld : '';
        $this->view->placeholder = is_string($placeholder) ? $placeholder : '';
        $this->renderScript('paper/paper_manage_datasets.phtml');
    }

    public function setnewinfoldAction() {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $ldId = PositiveId::from($request->getPost('ldId'));
        $resolved = $this->findDatasetWithManageablePaper($ldId);
        if ($resolved === null) {
            return;
        }

        $datasetInDb = $resolved['dataset'];
        $paper = $resolved['paper'];
        $datasetId = (int)$datasetInDb->getId();

        $rawRelationship = $this->readPostScalar($request, 'relationship');
        $rawTypeLd = $this->readPostScalar($request, 'typeld');
        $rawValueLd = $this->readPostScalar($request, 'valueLd');
        if ($rawRelationship === null || $rawTypeLd === null || $rawValueLd === null) {
            $this->denyLinkedDataChange(400, 'Invalid request');
            return;
        }

        // Sanitize all input parameters
        $relationship = RelationshipMapper::toCrossref($rawRelationship);
        if ($relationship === null) {
            $this->rejectUnknownRelationship();
            return;
        }
        $typeLd = filter_var(trim($rawTypeLd), FILTER_SANITIZE_SPECIAL_CHARS);
        $valueLd = htmlspecialchars(trim($rawValueLd), ENT_QUOTES, 'UTF-8');
        $docId = (int)$paper->getDocid();
        $paperId = (string)$paper->getPaperid();

        $ld = new Episciences_Paper_Dataset();
        $ld->setId($datasetId);
        $ld->setRelationship($relationship);
        $ld->setCode($typeLd);
        $ld->setSourceId((int)Episciences_Repositories::EPI_USER_ID);
        if (Episciences_Paper_DatasetsManager::updateRelationAndTypeById($ld) > 0){
            $this->enqueueCrossrefUpdate($paper);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage("Modification de la donnée liée bien prise en compte");
            Episciences_Paper_Logger::log($paperId, $docId, Episciences_Paper_Logger::CODE_LD_CHANGED, Episciences_Auth::getUid(),
                json_encode(['typeLd' => $typeLd,
                    'valueLd' => $valueLd,
                    'relationship' => $relationship,
                    'docId' => $docId,
                    'paperId' => $paperId,
                    'username' => Episciences_Auth::getFullName()]));
            echo json_encode([true], JSON_THROW_ON_ERROR);
            return;
        }
        echo json_encode([false], JSON_THROW_ON_ERROR);
    }

}