<?php

use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Paper\RelationshipMapper;

class AdministratelinkeddataController extends Zend_Controller_Action
{
    public function addldAction(){
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $docId = (int)$request->getPost('docId');
        $paper = $this->getManageablePaper($docId);
        if ($paper === null) {
            $this->denyLinkedDataChange();
            return;
        }
        $inputTypeLd = filter_var(trim($this->getRequest()->getPost('typeld') ?? ''), FILTER_SANITIZE_SPECIAL_CHARS);
        $rawValueLd = str_replace(' ','',trim($this->getRequest()->getPost('valueld')));
        $paperId = (string)$paper->getPaperid();
        $relationship = RelationshipMapper::toCrossref((string)$this->getRequest()->getPost('relationship'));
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
        ob_start();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$this->isAuthenticatedAjaxPost()) {
            $this->denyLinkedDataChange();
            return;
        }

        $idLd = filter_var($request->getPost('id'), FILTER_SANITIZE_NUMBER_INT);
        $datasetInDb = Episciences_Paper_DatasetsManager::findById((int)$idLd);
        if (!$datasetInDb instanceof Episciences_Paper_Dataset) {
            $this->denyLinkedDataChange();
            return;
        }

        // The paper is derived from the stored dataset, never from the request
        $docId = $datasetInDb->getDocId();
        $paper = $this->getManageablePaper($docId);
        if ($paper === null) {
            $this->denyLinkedDataChange();
            return;
        }
        $paperId = (string)$paper->getPaperid();
        $typeLd = htmlspecialchars($datasetInDb->getName() ?? '', ENT_QUOTES, 'UTF-8');
        $valueLd = htmlspecialchars($datasetInDb->getValue(), ENT_QUOTES, 'UTF-8');
        if (($ds = $datasetInDb->getIdPaperDatasetsMeta()) !== null){
            $isDeleted = Episciences_Paper_DatasetsMetadataManager::deleteMetaDataAndDatasetsByIdMd((int)$ds);
        } else {
            $isDeleted = Episciences_Paper_DatasetsManager::deleteById((int)$idLd);
        }
        if ($isDeleted) {
            Episciences_PapersManager::updateJsonDocumentData($docId);
            $this->enqueueCrossrefUpdate($paper);
            Episciences_Paper_Logger::log($paperId,$docId,Episciences_Paper_Logger::CODE_LD_REMOVED,Episciences_Auth::getUid(), json_encode(['typeLd' => $typeLd,'valueLd' => $valueLd,'docId'=>$docId,'paperId' => $paperId,'username' => Episciences_Auth::getFullName()]));
            ob_clean();
            echo json_encode([true], JSON_THROW_ON_ERROR);
        } else {
            ob_clean();
            echo json_encode([false], JSON_THROW_ON_ERROR);
        }
    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Suppression de la donnée liée bien prise en compte');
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

    private function denyLinkedDataChange(): void
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        echo json_encode([false], JSON_THROW_ON_ERROR);
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('Erreur: modification non autorisée');
    }

    private function isAuthenticatedAjaxPost(): bool
    {
        $request = $this->getRequest();

        return $request->isXmlHttpRequest() && $request->isPost() && Episciences_Auth::isLogged();
    }

    /**
     * Returns the paper of the current journal when the request is an AJAX POST
     * and the user is a secretary, an editor assigned to the paper, or, as long as the paper
     * is not published, its owner or a co-author.
     */
    private function getManageablePaper(int $docId): ?Episciences_Paper
    {
        if (!$this->isAuthenticatedAjaxPost()) {
            return null;
        }

        $paper = Episciences_PapersManager::get($docId, false, RVID);
        if (!$paper instanceof Episciences_Paper) {
            return null;
        }

        $isAllowed = Episciences_Auth::isSecretary()
            || $paper->isEditor((int)Episciences_Auth::getUid())
            || (!$paper->isPublished() && $paper->isOwnerOrCoAuthor());

        return $isAllowed ? $paper : null;
    }

    public function ajaxgetldformAction()
    {
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        // The form is rendered below only for allowed AJAX requests: no view otherwise
        $this->_helper->viewRenderer->setNoRender();
        if ($request->isXmlHttpRequest() && $request->isPost()
            && (Episciences_Auth::isAllowedToManagePaper() || Episciences_Auth::isAuthor())) {
            $valueLd = '';
            $idLd = '';
            $disabledValue = false;
            $idForm = "addld";
            if ($request->getPost('option') !== null){
                $ldOptions = $request->getPost('option');
                if ($ldOptions['modifyForm'] === "true"){
                    $idForm = "modifyLd";
                }
                if (isset($ldOptions['valueLd'])) {
                    $valueLd = $ldOptions['valueLd'];
                    $disabledValue = true;
                }
                if (isset($ldOptions['idLd'])) {
                    $idLd = $ldOptions['idLd'];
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
            $this->view->typeld = $request->getPost('typeld');
            $this->view->placeholder = $request->getPost('placeholder');
            $this->renderScript('paper/paper_manage_datasets.phtml');
        }
    }

    public function setnewinfoldAction() {
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $ldId = (int)filter_var($request->getPost('ldId'), FILTER_SANITIZE_NUMBER_INT);
        $datasetInDb = $this->isAuthenticatedAjaxPost() ? Episciences_Paper_DatasetsManager::findById($ldId) : null;
        // The paper is derived from the stored dataset, never from the request
        $paper = $datasetInDb instanceof Episciences_Paper_Dataset ? $this->getManageablePaper($datasetInDb->getDocId()) : null;

        if ($paper === null) {
            $this->denyLinkedDataChange();
            return;
        }

        // Sanitize all input parameters
        $relationship = RelationshipMapper::toCrossref((string)$request->getPost('relationship'));
        if ($relationship === null) {
            $this->rejectUnknownRelationship();
            return;
        }
        $typeLd = filter_var(trim($request->getPost('typeld')), FILTER_SANITIZE_SPECIAL_CHARS);
        $valueLd = htmlspecialchars(trim($request->getPost('valueLd')), ENT_QUOTES, 'UTF-8');
        $docId = $paper->getDocid();
        $paperId = (string)$paper->getPaperid();

        $ld = new Episciences_Paper_Dataset();
        $ld->setId($ldId);
        $ld->setRelationship($relationship);
        $ld->setCode($typeLd);
        $ld->setSourceId(Episciences_Repositories::EPI_USER_ID);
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