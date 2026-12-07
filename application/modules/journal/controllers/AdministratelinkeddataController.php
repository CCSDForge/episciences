<?php

use Episciences\Paper\RelationshipMapper;
use Episciences\Security\AccessLog;

class AdministratelinkeddataController extends Episciences_Controller_Action
{
    /** Untranslated message of a linked data change refused for the permissions of the user on the paper */
    private const PERMISSIONS_MESSAGE = "Vous n'avez pas les droits suffisants pour modifier cet article";
    /** Untranslated message of a linked data change refused because the paper has been published */
    private const PUBLISHED_PAPER_MESSAGE = "Les données liées d'un article publié ne peuvent plus être modifiées par ses auteurs : merci de contacter la revue.";

    public function addldAction(){
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $docId = (int)$request->getPost('docId');
        $paper = $this->findManageablePaper($docId);
        if ($paper === null) {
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
        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $idLd = filter_var($request->getPost('id'), FILTER_SANITIZE_NUMBER_INT);
        $datasetInDb = $this->findDataset((int)$idLd);
        if ($datasetInDb === null) {
            return;
        }

        // The paper is derived from the stored dataset, never from the request
        $docId = $datasetInDb->getDocId();
        $paper = $this->findManageablePaper($docId);
        if ($paper === null) {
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
            Episciences_Paper_Logger::log($paperId,$docId,Episciences_Paper_Logger::CODE_LD_REMOVED,Episciences_Auth::getUid(), json_encode(['typeLd' => $typeLd,'valueLd' => $valueLd,'docId'=>$docId,'paperId' => $paperId,'username' => Episciences_Auth::getFullName()]));
            ob_clean();
            echo json_encode([true], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage('Suppression de la donnée liée bien prise en compte');
        } else {
            ob_clean();
            echo json_encode([false], JSON_THROW_ON_ERROR);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage('La suppression de la donnée liée a échoué.');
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
     * Returns the stored linked data, or answers the refusal when it does not exist
     */
    private function findDataset(int $id): ?Episciences_Paper_Dataset
    {
        $dataset = Episciences_Paper_DatasetsManager::findById($id);
        if ($dataset instanceof Episciences_Paper_Dataset) {
            return $dataset;
        }

        $this->denyLinkedDataChange(404, 'La donnée liée demandée n’existe pas.');
        return null;
    }

    /**
     * Returns the paper of the current journal when the user is a secretary, an editor assigned to the
     * paper, or, as long as the paper is not published, its owner or a co-author. A refusal is logged in
     * the security log and answered here.
     */
    private function findManageablePaper(int $docId): ?Episciences_Paper
    {
        $paper = $docId > 0 ? Episciences_PapersManager::get($docId, false, RVID) : null;
        if (!$paper instanceof Episciences_Paper) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->denyLinkedDataChange(404, 'Le document demandé n’existe pas.');
            return null;
        }

        if ($paper->isAllowedToEditAuthorsAndLinkedData()) {
            return $paper;
        }

        $publishedByItsAuthor = $paper->isPublished() && $paper->isOwnerOrCoAuthor();
        AccessLog::denied(
            AccessLog::HTTP_FORBIDDEN,
            $publishedByItsAuthor ? 'published_paper' : 'paper_permissions',
            ['docid' => $paper->getDocid()]
        );
        $this->denyLinkedDataChange(403, $publishedByItsAuthor ? self::PUBLISHED_PAPER_MESSAGE : self::PERMISSIONS_MESSAGE);
        return null;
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
        if (!$this->acceptsAjaxPost()) {
            return;
        }

        $ldId = (int)filter_var($request->getPost('ldId'), FILTER_SANITIZE_NUMBER_INT);
        $datasetInDb = $this->findDataset($ldId);
        if ($datasetInDb === null) {
            return;
        }

        // The paper is derived from the stored dataset, never from the request
        $paper = $this->findManageablePaper($datasetInDb->getDocId());
        if ($paper === null) {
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