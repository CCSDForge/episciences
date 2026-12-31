<?php

use Episciences\AppRegistry;
use Episciences\Crossref\Enqueue\CrossrefDeposit;
use Episciences\Files\UploadedFileToken;
use Episciences\Files\Uploader;
use Episciences\Http\MutationRequestGuard;
use Episciences\Http\PositiveId;
use Episciences\Paper\Files\DocumentFilePolicy;
use Episciences\Paper\GraphicalAbstract\GraphicalAbstractRepository;
use Episciences\Paper\NewVersionPolicy;
use Episciences\Paper\PaperEditAccessPolicy;
use Episciences\Paper\PaperEditContext;
use Episciences\Paper\PaperEditRefusal;
use Episciences\Paper\PaperLookupAccessPolicy;
use Episciences\Paper\PaperLookupContext;
use Episciences\Paper\PaperLookupOrigin;
use Episciences\Paper\PaperViewContext;
use Episciences\Paper\PaperViewMode;
use Episciences\Paper\PaperViewPolicy;
use Episciences\Paper\Review\RatingAccessContext;
use Episciences\Paper\Review\RatingAccessPolicy;
use Episciences\Paper\Review\RatingAccessRefusal;
use Episciences\Paper\RevisionAnswerContext;
use Episciences\Paper\RevisionRequests;
use Episciences\Paper\TemporaryVersion\ManuscriptDesignation;
use Episciences\Reviewer\InvitationToken;
use Episciences\Reviewer\ReviewingProgress;
use Episciences\Reviewer\StatsQuery;
use Episciences\Security\AccessLog;
use Episciences\Submit\SubmittedRecord;
use Episciences\User\EditorialScope;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Cache\InvalidArgumentException as InvalidArgumentExceptionAlias;

require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

/**
 * Class PaperController
 */
class PaperController extends PaperDefaultController
{
    use Episciences\Notify\Headers;
    use Episciences\Signposting\Headers;
    use Episciences_Paper_AuthorEditorCommunicationControllerTrait;
    use Episciences_Paper_AccessControlControllerTrait;

    /**
     * Untranslated messages of a form rejected by Episciences_Csrf_Helper::validateRequestToken():
     * each one says what was not saved and what to do next.
     */
    public const AUTHORS_CHANGED_MESSAGE = "La liste des auteurs a changé entre-temps : merci de recharger la page puis de recommencer.";
    public const EXPIRED_TOKEN_ANSWER_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre réponse n'a pas été enregistrée et aucun courriel n'a été envoyé. Merci de saisir à nouveau votre réponse.";
    public const TMP_VERSION_FILE_REQUIRED_MESSAGE = "Joignez au moins un fichier : une version temporaire ne peut pas être envoyée sans fichier.";
    public const EXPIRED_TOKEN_NEW_VERSION_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre nouvelle version n'a pas été enregistrée. Merci de recharger cette page puis de soumettre à nouveau votre nouvelle version.";
    public const EXPIRED_TOKEN_PASSWORD_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, le mot de passe n'a pas été enregistré. Merci de le saisir à nouveau.";
    public const EXPIRED_TOKEN_COMMENT_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre commentaire n'a pas été envoyé. Merci de saisir à nouveau votre commentaire.";
    public const EXPIRED_TOKEN_RATING_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre relecture n'a pas été enregistrée. Vos réponses sont toujours affichées : merci de valider à nouveau le formulaire.";
    public const EXPIRED_TOKEN_METADATA_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, les métadonnées n'ont pas été mises à jour. Merci de recharger cette page puis de recommencer.";

    /**
     *  display paper pdf
     * @throws GuzzleException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function pdfAction(): void
    {
        $docId = $this->getRequest()->getParam('id');
        $paper = Episciences_PapersManager::get($docId);

        // check if paper exists
        if (!$paper || $paper->getRvid() !== RVID || $paper->getRepoid() === 0) {
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $this->requestingAnUnpublishedFile($paper);
        $this->redirectWithFlashMessageIfPaperIsRemovedOrDeleted($paper);
        $url = $paper->getMainPaperUrl();

        if (!$url) {
            Episciences_Tools::header('HTTP/1.1 404 Not Found');
            $this->view->message = 'no PDF files found';
            $this->renderScript('error/http_error.phtml');
            return;
        }

        $pdf_name = $paper->getIdentifier() . '.pdf';

        $mainDocumentContent = $this->getMainDocumentContent($paper, $url);

        $this->updatePaperStats($paper, Episciences_Paper_Visits::CONSULT_TYPE_FILE);

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        header("Content-Disposition: inline; filename=$pdf_name");
        header("Content-type: application/pdf");
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        echo $mainDocumentContent;
    }

    /**
     * display paper public page
     * @throws JsonException
     * @throws Zend_Controller_Exception
     * @throws Zend_Controller_Response_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    public function viewAction(): void
    {
        if ($this->getFrontController()->getRequest()->getHeader('Accept') === Episciences_Settings::MIME_LD_JSON) {
            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();
            echo $this->addInboxAutodiscoveryLDN();
            exit;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $this->view->doctype(Zend_View_Helper_Doctype::XHTML1_RDFA);

        $docId = PositiveId::from($request->getParam('id'));

        $papersManager = new Episciences_PapersManager();

        $paper = $docId === null ? false : $papersManager::get($docId, true, RVID);

        // check if paper exists
        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $paperDocId = (int)$paper->getDocid();
        $loggedUid = (int)Episciences_Auth::getUid();
        $isSecretary = Episciences_Auth::isSecretary();

        $this->redirectFromUnpublishedVersion($paper, '/%d', $this->url(['controller' => 'user', 'action' => 'login', 'forward-controller' => 'paper', 'forward-action' => 'view', 'id' => $paperDocId]));

        $this->redirectWithFlashMessageIfPaperIsRemovedOrDeleted($paper);
        $this->updatePaperStats($paper);
        $paperUrl = $this->publicPaperUrl($paperDocId);

        $this->view->metadata = $paper->getDatasetsFromEnrichment();
        $this->view->classifications = $paper->getClassifications();

        // review settings & COI before privileged view sections (DD upload, cover letter, replies)
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $this->view->review = $review;
        $isConflictDetected = self::isConflictDetected($paper, $review);
        $this->view->isConflictDetected = $isConflictDetected;

        if ($isConflictDetected && !$paper->isPublished() && $this->showConflictViewIfRequired($paper, $review, $loggedUid)) {
            return;
        }

        if ($paper->isDataSetOrSoftware()) {
            $this->handleDataDescriptorUpload($request, $paper, $isConflictDetected);
        }


        // INBOX autodiscovery @see https://www.w3.org/TR/ldn/#discovery
        $headerLinks[] = $this->getInboxHeaderString();

        $paperHasDoi = $paper->hasDoi();
        $paperDoi = $paper->getDoi();

        if ($request->getMethod() === 'HEAD') {
            $allHeaderLinks = self::getPaperHeaderLinks($paperHasDoi, $paperUrl, $paperDoi, $headerLinks);
            $this->getResponse()->setHeader('Link', implode(', ', $allHeaderLinks));
        }


        // if paper is obsolete, display a warning
        if ($paper->isObsolete()) {
            $latestDocId = $paper->getLatestVersionId();
            $this->view->latestDocId = $latestDocId;
            $this->view->linkToLatestDocId = $this->publicPaperUrl($latestDocId);
        }

        // paper *************************************************************
        $paperMetrics = Episciences_Paper_Visits::getPaperMetricsByPaperId($paper->getPaperid());
        $this->view->paper = $paper;
        $this->view->page_count = $paperMetrics[Episciences_Paper_Visits::PAGE_COUNT_METRICS_NAME];
        $this->view->file_count = $paperMetrics[Episciences_Paper_Visits::FILE_COUNT_METRICS_NAME];

        // other versions block
        $versions = [];

        foreach ($paper->getVersionsIds() as $version => $versionDocId) {
            $versions[$version] = Episciences_PapersManager::get($versionDocId, false, RVID);
        }

        $this->view->versions = array_reverse($versions, true);

        // Computed once: for a non-owner, each call queries the co-authors (not for an anonymous visitor)
        $isOwnerOrCoAuthor = Episciences_Auth::isLogged() && $paper->isOwnerOrCoAuthor();
        // Of any version: only withdraws what the editorial staff sees
        $isCoAuthor = Episciences_Auth::isLogged() && !$paper->isOwner() && $paper->isCoAuthorOfAnyVersion();

        // ratings **************************************************
        //[#169]: https://github.com/CCSDForge/episciences/issues/169
        // A co-author never sees the reports as editorial staff, whatever their roles
        $isVisibleRatings = (!$isCoAuthor && (Episciences_Auth::isSecretary() || $paper->isAssignedEditorOrCopyEditor($loggedUid))) ||
            $paper->isReportsVisibleToAuthor() ||
            ($review->getSetting(Episciences_Review::SETTING_SHOW_RATINGS) && $paper->isPublished());

        if ($isVisibleRatings) {
            $paper->loadRatings();
            $this->view->reports = $paper->getRatings(null, Episciences_Rating_Report::STATUS_COMPLETED, Episciences_Auth::getUser());
            $this->view->isAllowedToSeeReportDetails = !$paper->isOwner() && !$isCoAuthor && (Episciences_Auth::isSecretary() || $paper->isAssignedEditor((int)$loggedUid));

        }

        try {

            $commonTest = self::isEditorialStaff($paper, $review->getSettings());

        } catch (Zend_Db_Statement_Exception $e) {
            $commonTest = false;
            trigger_error($e->getMessage());
        }


        $isAllowedToSeeNoPublicDetails = Episciences_Auth::isLogged() &&
            (
                $paper->isOwner() ||
                (
                    !$isConflictDetected &&
                    (
                        $commonTest ||
                        $paper->getReviewer($loggedUid)
                    )
                )
            );


        $this->view->isAllowedToSeeNoPublicDetails = $isAllowedToSeeNoPublicDetails;

        $isAllowedToAnswerNewVersion =
            Episciences_Auth::isLogged() &&
            (
                $paper->isOwner() ||
                (!$isConflictDetected && $commonTest)
            );

        // Same rule as the temporary version form and its save (see isAllowedToWriteTemporaryVersion())
        $this->view->isAllowedToWriteTemporaryVersion = Episciences_Auth::isLogged() &&
            DocumentFilePolicy::isTemporaryVersionFileWritable($paper->isOwner(), $isConflictDetected, $commonTest);


        // paper password bloc

        $displayPaperPasswordBloc = (
            Episciences_Auth::isLogged() &&
            $review->acceptsRepository(Episciences_Repositories::ARXIV_REPO_ID) &&
            $review->getSetting($review::SETTING_ARXIV_PAPER_PASSWORD) &&
            $paper->getRepoid() === (int)Episciences_Repositories::ARXIV_REPO_ID &&
            !in_array($paper->getStatus(), $paper::$_noEditableStatus, true) &&

            (
                $paper->isOwner() ||
                (
                    !$isConflictDetected &&
                    (
                        $isSecretary ||
                        $paper->getEditor($loggedUid) ||
                        $paper->getCopyEditor($loggedUid)

                    )
                )
            )
        );

        if ($displayPaperPasswordBloc) {
            $plainPaperPassword = $this->getPlainPaperPassword($paper);
            $this->view->paperPassword = $plainPaperPassword;
        }


        $this->view->displayPaperPasswordBloc = $displayPaperPasswordBloc;

        $this->savePaperPassword($request, $paper, $displayPaperPasswordBloc);

        $this->view->isAllowedToAnswerNewVersion = $isAllowedToAnswerNewVersion;

        $this->view->isAllowedToAnswerRevisionRequest = static::isAllowedToAnswerRevisionRequest($paper, $isConflictDetected);

        // reviewers comments **************************************************
        $comments = Episciences_CommentsManager::fetchReviewerAuthorCommentsByDocId($paper->getDocid());
        $this->anonymiseIfNecessaryAndFormatScreeName($comments, $isCoAuthor || $paper->isOwner());
        $this->view->comments = $comments;


        $canSeeAuthorComments = $paper->isOwner() || (!$paper->isPublished() && !$isConflictDetected);
        $author_comments = $canSeeAuthorComments
            ? Episciences_CommentsManager::getList(
                $paper->getDocid(),
                ['type' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT]
            )
            : [];

        $this->view->author_comments = $author_comments;

        // reviewer comments answer forms (owner, or assigned reviewer without conflict)
        $canReplyToReviewerComments = Episciences_Auth::isLogged()
            && !$paper->isAccepted()
            && !$paper->isPublished()
            && !$paper->isRefused()
            && !$paper->isReviewed()
            && ($paper->isOwner() || ((bool)$paper->getReviewer($loggedUid) && !$isConflictDetected));

        if ($canReplyToReviewerComments) {
            $replyForms = Episciences_CommentsManager::getReplyForms($comments);
            $this->view->replyForms = $replyForms;
        }

        // process comment answer
        if ($request->isPost() && !empty($replyForms)) {

            /** @var Ccsd_Form $replyForm */
            foreach ($replyForms as $id => $replyForm) {

                if ($request->getPost('postReply_' . $id) !== null) {

                    if ($replyForm->isValid($request->getPost())) {

                        if ($this->saveReply((int)$id, $paper)) {
                            // success message
                            $message = $this->view->translate("Votre réponse a bien été enregistrée.");
                            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);

                        } else {
                            // error message
                            $message = $this->view->translate("Votre réponse n'a pas pu être enregistrée.");
                            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                        }

                        // redirect
                        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]));
                        return;

                    }

                    $this->view->jQuery()->addJavascript('$(function() {$("#replyForm_' . $id . '").show();});');

                }
            }
        }

        // revision requests ******************************************************
        $revision_requests = Episciences_CommentsManager::getRevisionRequests($paper->getDocid(), RevisionRequests::commentSettings());

        // if revision requests were made on previous versions, fetch them too
        $previousVersions = $paper->getPreviousVersions();
        if ($previousVersions) {
            $this->view->previousVersions = $previousVersions;
            $this->view->previousVersionsDemands = RevisionRequests::ofPreviousVersions($previousVersions);
        }

        // latest revision request, and its deadline while the author has not answered it
        $currentDemand = array_shift($revision_requests);
        $paper->_revisionDeadline = $currentDemand === null ? null : RevisionRequests::pendingDeadline($currentDemand);

        $doNotDisplayContactChoice = in_array(
            $paper->getStatus(), Episciences_Paper::All_STATUS_WAITING_FOR_FINAL_VERSION, true
        );

        $this->view->revision_requests = $revision_requests;
        $this->view->currentDemand = $currentDemand;
        $this->view->doNotDisplayContactChoice = $doNotDisplayContactChoice;

        // préparation de copie

        $copyEditingSettings = ['types' => [
            Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST,
            Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER,
            Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_FORMATTING_REQUEST,
            Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER,
            Episciences_CommentsManager::TYPE_REVIEW_FORMATTING_DEPOSED_REQUEST,
            Episciences_CommentsManager::TYPE_CE_AUTHOR_FINAL_VERSION_SUBMITTED,
            Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_VALIDATED_REQUEST,
            Episciences_CommentsManager::TYPE_ACCEPTED_ASK_AUTHOR_VALIDATION
        ]];

        // Copy-editing is between the author and the editorial staff: reviewers do not see it (see DocumentFilePolicy)
        $isAllowedToSeeCopyEditing = Episciences_Auth::isLogged() &&
            ($isOwnerOrCoAuthor || (!$isConflictDetected && $commonTest));

        $copyEditingDemands = $isAllowedToSeeCopyEditing ?
            Episciences_CommentsManager::getList($paper->getDocid(), $copyEditingSettings) :
            [];

        $this->view->copyEditingDemands = $copyEditingDemands;

        // reply copy editing answer form
        if ($isAllowedToAnswerNewVersion) {
            $copyEditingReplyForms = Episciences_CommentsManager::getCopyEditingReplyForms($copyEditingDemands, $paper);
            $this->view->copyEditingReplyForms = $copyEditingReplyForms;
        }

        // author copy editing process replay

        if (isset($copyEditingReplyForms) && !empty($copyEditingReplyForms)) {
            /** @var Ccsd_Form $ceForm */
            foreach ($copyEditingReplyForms as $id => $ceForm) {
                if ($request->isPost() && !empty($request->getPost('ce_reply_' . $id))) {
                    if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                        $this->rejectInvalidRequestToken($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]), self::EXPIRED_TOKEN_ANSWER_MESSAGE);
                        return;
                    }
                    if ($ceForm->isValid($request->getPost())) {
                        // le type de de la demande
                        $commentRequestType = (int)$request->getPost('request_comment_type' . $id);

                        if (
                            $this->saveAuthorFormattingAnswer($paper, self::CE_REQUEST_REPLY_ARRAY[$commentRequestType], (int)$id) &&
                            !in_array($paper->getStatus(), Episciences_Paper::$_noEditableStatus, true)
                        ) {        // success message
                            $message = $this->view->translate("Votre réponse a bien été enregistrée.");
                            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
                        } else {
                            // error message, unless the answer was refused with its own (see saveAuthorFormattingAnswer())
                            $errorMessenger = $this->_helper->FlashMessenger->setNamespace(self::ERROR);

                            if (!$errorMessenger->hasCurrentMessages()) {
                                $errorMessenger->addMessage($this->view->translate("Votre réponse n'a pas pu être enregistrée."));
                            }
                        }

                        // redirect
                        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]));
                        return;

                    }
                    $this->view->jQuery()->addJavascript(
                        '$(function() {$("#replyForm_' . $id . '").show(); $("#replyFormBtn_' . $id . '").hide(); });'
                    );

                }
            }
        }

        // A temporary paper carries no repository of its own (repoId = 0): the
        // repository to reason about is the one of its first version.
        $repositoryPaper = $paper->isTmp()
            ? (Episciences_PapersManager::get($paper->getPaperid(), false) ?: $paper)
            : $paper;

        // Read by submit/functions.js, which the new version form pulls in with
        // $.getScript() from paper/new_version_show_result.phtml.
        $this->view->isRequiredVersion = Episciences_Repositories::isVersionRequired($repositoryPaper->getRepoid());

        $this->view->isAllowedToBackToAdminPage = Episciences_Auth::isLogged() && $commonTest;

        $getterCiting = Episciences_Paper_CitationsManager::formatCitationsForViewPaper($paper->getDocid());
        $this->view->citations = $getterCiting['template'];
        $this->view->counterCitations = $getterCiting['counterCitations'];

        /**
         * Bibliographical References
         */
        $enabledBib = false;
        $enabledManageFromPublicPage = false;
        if (EPISCIENCES_BIBLIOREF['ENABLE']) {
            $this->view->urlcallapibib = APPLICATION_URL . '/' . $paperDocId . '/pdf';
            $this->view->apiEpiBibCitation = EPISCIENCES_BIBLIOREF['URL'];
            $enabledBib = true;
            if (
                $paper->getStatus() === Episciences_Paper::STATUS_PUBLISHED &&
                Episciences_Auth::isLogged() &&
                (
                    $paper->isOwner() ||
                    Episciences_Auth::isSecretary() ||
                    $paper->isEditor(Episciences_Auth::getUid()) ||
                    $paper->getCopyEditor(Episciences_Auth::getUid())
                )
            ) {
                $enabledManageFromPublicPage = true;
            }
        }
        $this->view->enabledBib = $enabledBib;
        $this->view->enabledManageFromPublicPage = $enabledManageFromPublicPage;
        $this->view->showAllBib = $isAllowedToSeeNoPublicDetails || $paper->isCoauthor();

        // Author to editor communication - extracted to helper method
        $this->handleAuthorToEditorCommunication($paper, $review);
    }

    /**
     * For an unpublished version on which a conflict of interest applies to the logged user: the editorial staff
     * answers the declaration first, then sees what the declaration page shows (see coi/report.phtml).
     * A co-author of another version only has nothing to declare: the management pages send them here.
     *
     * @return bool true when the request is answered (declaration form or summary page)
     * @throws Zend_Db_Statement_Exception
     */
    private function showConflictViewIfRequired(Episciences_Paper $paper, Episciences_Review $review, int $loggedUid): bool
    {
        $isDeclarationPending = $paper->checkConflictResponse($loggedUid) === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']
            || self::isOriginalAccountDeclarationPending();

        $mode = PaperViewPolicy::decide(new PaperViewContext(
            $paper->isOwnerOrCoAuthor() || array_key_exists($loggedUid, $paper->getReviewers()),
            self::isEditorialStaff($paper, $review->getSettings()),
            $isDeclarationPending && !$paper->isCoAuthorOfAnyVersion()
        ));

        return match ($mode) {
            PaperViewMode::FULL => false,
            PaperViewMode::CONFLICT_DECLARATION => $this->redirectToConflictDeclaration($paper, $review),
            PaperViewMode::CONFLICT_SUMMARY => $this->renderConflictSummary($paper),
        };
    }

    /**
     * In a switched (su) session, the original account has not answered the declaration yet
     * (answer stored in session by isConflictDetected())
     */
    private static function isOriginalAccountDeclarationPending(): bool
    {
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);

        return Episciences_Auth::isImpersonating()
            && ($session->checkConflictResponseForSu ?? null) === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later'];
    }

    /**
     * Same answer as the management pages: back to the original account when it is the one expected to answer
     */
    private function redirectToConflictDeclaration(Episciences_Paper $paper, Episciences_Review $review): bool
    {
        $this->redirectWithFlashMessageIfConflictDetected($paper, $review);

        return true;
    }

    private function renderConflictSummary(Episciences_Paper $paper): bool
    {
        $this->view->paper = $paper;
        $this->renderScript('paper/view_conflict.phtml');

        return true;
    }

    private function handleDataDescriptorUpload(
        Zend_Controller_Request_Http $request,
        Episciences_Paper $paper,
        bool $isConflictDetected,
    ): void {
        $isAllowedToAddDataDescriptor = Episciences_Auth::isLogged()
            && ($paper->isOwner() || (Episciences_Auth::isSecretary() && !$isConflictDetected))
            && !in_array($paper->getStatus(), Episciences_Paper::$_noEditableStatus, true);
        $url = $this->view->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]);
        $ddForm = Episciences_Submit::getDDNewVersionForm();
        $this->view->ddNewVersionForm = $ddForm;
        $this->view->isAllowedToAddNewVersion = $isAllowedToAddDataDescriptor;

        if (
            !$isAllowedToAddDataDescriptor
            || !isset($_FILES[Episciences_Submit::DD_FILE_ELEMENT_NAME]['size'])
            || !$request->isPost()
            || !$request->getPost('postDdNewVersion')
            || !$ddForm->isValid($request->getPost())
        ) {
            return;
        }

        $uploader = new Uploader(sprintf('%s/dd/', REVIEW_FILES_PATH . $paper->getDocid()));
        try {
            $allMd5 = \Episciences\Files\FileManager::findByMd5($paper->getDocid());
            /** @var \Episciences\Files\File $dFile */
            $dFile = $uploader->upload(true)->getInfo()[$uploader::UPLOADED_FILES_KEY][Episciences_Submit::DD_FILE_ELEMENT_NAME];
            if (in_array($dFile->getMd5(), $allMd5, true)) {
                $message = $this->view->translate("La version que vous essayez d'envoyer existe déjà.");
                $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                $this->_helper->redirector->gotoUrl($url);
                return;
            }
            $uploadsInfo = $uploader->upload()->getInfo();
        } catch (Zend_File_Transfer_Exception $e) {
            trigger_error($e->getMessage());
            $uploadsInfo = [];
        }

        if (Episciences_Submit::saveDataDescriptor($uploadsInfo, $paper)) {
            $message = $this->view->translate("La nouvelle version a bien été enregistrée.");
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
        }

        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * @param Zend_Controller_Request_Http $request
     * @param Episciences_Paper $paper
     * @param bool $displayPaperPasswordBloc
     * @return void
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    private function savePaperPassword(Zend_Controller_Request_Http $request, Episciences_Paper $paper, bool $displayPaperPasswordBloc = false): void
    {


        if ($request->isPost() && $displayPaperPasswordBloc && $paper->isOwner()) {

            $params = $request->getPost();

            if (!empty($params['savePaperPassword'])) {
                if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                    $this->rejectInvalidRequestToken('/' . self::CONTROLLER_NAME . '/view?id=' . $paper->getDocid(), self::EXPIRED_TOKEN_PASSWORD_MESSAGE);
                    return;
                }

                $isErrors = true;
                $message = $this->view->translate("Le mot de passe n'a pas été enregistré");

                $postedPwd = trim($params['paperPassword']);
                $detectedSize = mb_strlen($postedPwd);
                if (empty($postedPwd)) {
                    $message .= $this->view->translate(': ');
                    $message .= $this->view->translate('le champ est vide.');

                } elseif ($detectedSize > MAX_PWD_INPUT_SIZE) {
                    $message .= ', ';
                    $message .= $this->view->translate('car');
                    $message .= ' ';
                    $message .= sprintf($this->view->translate("le nombre maximum de caractères autorisé est de <code>%u</code>"), MAX_PWD_INPUT_SIZE);
                    $message .= ' ';
                    $message .= sprintf($this->view->translate('mais </code>%u</code> a été détecté.'), $detectedSize);
                } elseif ($this->getPlainPaperPassword($paper) === $postedPwd) {
                    $message .= ', ';
                    $message .= $this->view->translate('car il est identique à celui déjà enregistré.');
                } else {
                    $previousPassword = $paper->getPassword();
                    $paper->setPassword($postedPwd, true);

                    // the password is left unchanged when encryption fails
                    if ($paper->getPassword() !== $previousPassword && $paper->save()) {
                        $message = $this->view->translate("Votre mot de passe a bien été enregistré.");
                        $isErrors = false;
                    }
                }

                $isErrors ? $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message) : $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
                $this->_helper->redirector->gotoUrl($this->url(['controller' => self::CONTROLLER_NAME, 'action' => 'view', 'id' => $paper->getDocid()]));


            }
        }

    }

    /**
     * Reviewer and author comments that show a reply form on the paper page
     * @var list<int>
     */
    private const array REPLYABLE_REVIEWER_COMMENT_TYPES = [
        Episciences_CommentsManager::TYPE_INFO_REQUEST,
        Episciences_CommentsManager::TYPE_CONTRIBUTOR_TO_REVIEWER,
    ];

    /**
     * save reply
     * @param int $id : request comment
     * @param Episciences_Paper $paper
     * @return bool
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     */
    protected function saveReply(int $id, Episciences_Paper $paper): bool
    {
        $oComment = new Episciences_Comment;
        $oComment->find($id);
        if (
            $id <= 0
            || (int)$oComment->getDocid() !== (int)$paper->getDocid()
            || !in_array((int)$oComment->getType(), self::REPLYABLE_REVIEWER_COMMENT_TYPES, true)
            || (int)$oComment->getUid() === (int)Episciences_Auth::getUid()
        ) {
            AccessLog::denied(
                AccessLog::ACCESS_REDIRECTED,
                'comment_reply_not_allowed',
                static::paperLogContext($paper) + ['pcid' => $id]
            );
            return false;
        }

        $commentType = $paper->isOwner() ? Episciences_CommentsManager::TYPE_INFO_ANSWER : Episciences_CommentsManager::TYPE_INFO_REQUEST;
        // save comment to database ****************************************
        $oAnswer = $this->saveEpisciencesUserComment($paper, $commentType, $id); // response comment

        if (!$oAnswer) {
            return false;
        }

        // paper status update  *******************************************
        $settings = ['unanswered' => true, 'type' => Episciences_CommentsManager::TYPE_INFO_REQUEST];
        $noReplies = Episciences_CommentsManager::getList($paper->getDocid(), $settings);
        if (!$noReplies) {
            // if there is a reply to each comment, update paper status
            $paper->updateStatus($paper::STATUS_BEING_REVIEWED);
            $paper->save();
        }

        // fetch the reviewer who sent the comment
        $reviewer = new Episciences_Reviewer();
        if ($reviewer->findWithCAS($oComment->getUid())) {

            // paper rating page url
            $paper_url = $this->view->url([self::CONTROLLER => self::CONTROLLER_NAME, self::ACTION => self::RATING_ACTION, 'id' => $paper->getDocid()]);
            $paper_url = self::buildBaseUrl() . $paper_url;

            $locale = $reviewer->getLangueid();

            $reviewerTags = [
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $reviewer->getUsername(),
                Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $reviewer->getScreenName(),
                Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $reviewer->getFullName(),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata(),
                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
                Episciences_Mail_Tags::TAG_COMMENT => $oComment->getMessage(),
                Episciences_Mail_Tags::TAG_COMMENT_DATE => $this->view->Date($oComment->getWhen(), $locale),
                Episciences_Mail_Tags::TAG_ANSWER => $oAnswer->getMessage(),
                Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url

            ];

            // Prendre en compte des fichiers attachés aux commentaires dans le mail envoyé

            $attachmentsFiles = [];

            if ($oComment->getFile()) {
                $attachmentsFiles[$oComment->getFile()] = $oComment->getFilePath();
            }

            if ($oAnswer->getFile()) {
                $attachmentsFiles[$oAnswer->getFile()] = $oAnswer->getFilePath();
            }


            return
                Episciences_Mail_Send::sendMailFromReview(
                    $reviewer, Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_ANSWER_REVIEWER_COPY, $reviewerTags,
                    $paper, Episciences_Auth::getUid(), $attachmentsFiles, true
                ) &&
                $this->newCommentNotifyManager($paper, $oAnswer, $reviewerTags, [$oComment->getFile() => $oComment->getFilePath()], ['replayedTo' => $oComment]);
        }

        return true;
    }

    /**
     * Sauvegarde la réponse à un commentaire(demande)
     * @param Episciences_Paper $paper
     * @param int $commentType
     * @param int $parentCommentId
     * @return Episciences_Comment|null
     */
    private function saveEpisciencesUserComment(Episciences_Paper $paper, int $commentType = Episciences_CommentsManager::TYPE_INFO_REQUEST, int $parentCommentId = 0): ?Episciences_Comment
    {

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();
        $docId = $paper->getDocid();
        $path = REVIEW_FILES_PATH . $paper->getDocid() . self::COMMENTS_STR;

        $comment = new Episciences_Comment();
        $comment->setType($commentType);
        $comment->setDocid($docId);
        $comment->setFilePath($path);

        if ($parentCommentId > 0) { // réponse à ce commentaire
            $comment->setParentid($parentCommentId);
            $comment->setMessage($post['comment_' . $parentCommentId]);

        } else {
            $comment->setMessage($post[self::COMMENT_STR]);
        }

        $comment->isCopyEditingComment();

        // save comment to database
        $result = $comment->save();

        if ($comment->isCopyEditingComment()) {
            $cePath = Episciences_PapersManager::buildDocumentPath($docId);
            $cePath .= DIRECTORY_SEPARATOR;
            $cePath .= Episciences_CommentsManager::COPY_EDITING_SOURCES;
            $cePath .= DIRECTORY_SEPARATOR;
            $cePath .= $comment->getPcid();
            $cePath .= DIRECTORY_SEPARATOR;

            $comment->setFilePath($cePath);
        }

        return !$result ? null : $comment;
    }

    /**
     * @param Episciences_Paper $paper
     * @param int $commentType
     * @param int $parentCommentId
     * @param bool $sendMail
     * @return bool
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    private function saveAuthorFormattingAnswer(Episciences_Paper $paper, int $commentType, int $parentCommentId, bool $sendMail = true): bool
    {
        // prevent "Add sources files" and "Add the formatted version" buttons JS reactivation
        $isExit = (
                $commentType === Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER &&
                !in_array($paper->getStatus(), [Episciences_Paper::STATUS_CE_WAITING_AUTHOR_FINAL_VERSION, Episciences_Paper::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED], true)
            ) ||
            (

                $commentType === Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER &&
                !in_array($paper->getStatus(), [Episciences_Paper::STATUS_CE_WAITING_FOR_AUTHOR_SOURCES, Episciences_Paper::STATUS_CE_AUTHOR_SOURCES_DEPOSED], true)

            );

        if ($isExit) {
            return false;
        }

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $attachments = $request->getPost(Episciences_Mail_Send::ATTACHMENTS); // see js/library/es.fileupload.js
        $attachments = is_array($attachments) ? $attachments : [];

        $templateAuthorType = '';
        $templateEditorType = '';

        // path des sources: directory of the request, where the answer's files are uploaded (see FileController::buildStorageFolder())
        $parentPath = REVIEW_FILES_PATH . $paper->getDocid();
        $parentPath .= DIRECTORY_SEPARATOR;
        $parentPath .= Episciences_CommentsManager::COPY_EDITING_SOURCES;
        $parentPath .= DIRECTORY_SEPARATOR;
        $parentPath .= $parentCommentId;
        $parentPath .= DIRECTORY_SEPARATOR;

        // The directory of the request also holds the request's own files: only the files uploaded by the user for
        // this answer are attached to it, then moved (see FileController::uploadAction()). Any other attached file
        // refuses the answer, so that it is never sent without the files the author meant to send.
        $checkedAttachments = $this->checkedAttachments($parentPath, $attachments);

        if (!empty($checkedAttachments['rejected'])) {
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($this->attachmentsUploadFailureMessage(
                $this->view->translate("Votre réponse n'a pas été enregistrée : le téléversement d'au moins un fichier joint a échoué."),
                $checkedAttachments['rejected']
            ));
            return false;
        }

        $attachments = $checkedAttachments['accepted'];

        // Demande de sources$templateA
        $ceComment = new Episciences_Comment;
        $ceComment->find($parentCommentId);

        // La réponse à la demande de sources
        $cAnswer = $this->saveEpisciencesUserComment($paper, $commentType, $parentCommentId);

        if (!$cAnswer) {
            return false;
        }

        if (!empty($attachments)) {
            $cAnswer->setFile(json_encode($attachments));
        }

        // update comment
        $cAnswer->save(true);

        // log comment
        $cAnswer->logComment();

        $this->moveCopyEditingAnswerFiles(
            $parentPath,
            $cAnswer->getFilePath(),
            $attachments,
            $sendMail ? Episciences_Tools::getAttachmentsPath((string)$paper->getPaperid()) : null
        );

        $settings = ['unanswered' => true, 'type' => $commentType];
        $noReplies = Episciences_CommentsManager::getList($paper->getDocid(), $settings, false);
        // Initialisation avec le dernier statut connu
        $newStatus = $paper->getStatus();

        if (!$noReplies && $paper->getStatus() !== $paper::STATUS_CE_READY_TO_PUBLISH) {
            if ($commentType === Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER) {
                $newStatus = $paper::STATUS_CE_AUTHOR_SOURCES_DEPOSED;
                $templateAuthorType = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_AUTHOR_SOURCES_DEPOSED_RESPONSE_AUTHOR_COPY;
                $templateEditorType = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_AUTHOR_SOURCES_DEPOSED_RESPONSE_COPYEDITORS_AND_EDITORS_COPY;
            } elseif ($commentType === Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER) {
                $newStatus = $paper::STATUS_CE_AUTHOR_FINAL_VERSION_DEPOSED;
                $templateAuthorType = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_AUTHOR_VERSION_FINALE_DEPOSED_AUTHOR_COPY;
                $templateEditorType = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_AUTHOR_VERSION_FINALE_DEPOSED_EDITOR_AND_COPYEDITOR_COPY;
            }
            //Changement état : sources auteurs déposées
            $paper->setStatus($newStatus);
            $paper->save();
            //lOG NEW STATUS
            $paper->log(Episciences_Paper_Logger::CODE_STATUS, null, [self::STATUS => $paper->getStatus()]);
        }

        if ($sendMail) {
            $this->notifyAuthorAndManagersPaper($paper, $ceComment, $cAnswer, $templateAuthorType, $templateEditorType);
        }

        return true;
    }

    /**
     * @param Episciences_Paper $paper
     * @param Episciences_Comment $commentRequest
     * @param Episciences_Comment $commentAnswer
     * @param string $templateAuthorType
     * @param $templateEditorType
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception|JsonException
     */
    private function notifyAuthorAndManagersPaper(Episciences_Paper $paper, Episciences_Comment $commentRequest, Episciences_Comment $commentAnswer, string $templateAuthorType, $templateEditorType): void
    {
        $requester = new Episciences_User();
        $requester->find($commentRequest->getUid());
        $commentFiles = Episciences_Tools::isJson($commentAnswer->getFile()) ? json_decode($commentAnswer->getFile(), true) : (array)$commentAnswer->getFile();

        $attachmentsMail = [];

        foreach ($commentFiles as $file) {
            $attachmentsMail[$file] = $commentAnswer->getFilePath();
        }

        // Notifier l'auteur
        $this->informContributor($paper, $templateAuthorType, $attachmentsMail);

        // Notifier les rédacteurs et les préparateurs de copie
        // + autres: selon les paramètres de la revue, notifier aussi les rédacteurs en chefs, administrateurs et secrétaires de rédaction

        $adminPaperUrl = $this->adminPaperUrl($paper->getDocid());

        // Tous les rédacteurs
        $allEditors = $this->getAllEditors($paper);

        // tous les corrceteurs
        $assignedCopyEditors = $this->getAllCopyEditors($paper);

        // autres
        $recipients = $allEditors + $assignedCopyEditors;

        Episciences_Review::checkReviewNotifications($recipients);

        Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);


        $CC = $paper->extractCCRecipients($recipients, $requester->getUid());

        if ($requester->getUid()) {
            $recipients = [$requester->getUid() => $requester];

        } elseif (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        foreach ($recipients as $recipient) {
            $locale = $recipient->getLangueid();
            $adminTags = [
                Episciences_Mail_Tags::TAG_REQUESTER_SCREEN_NAME => $requester->getScreenName(),
                Episciences_Mail_Tags::TAG_REQUEST_DATE => $this->view->Date($commentRequest->getWhen(), $locale),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
                Episciences_Mail_Tags::TAG_REQUEST_MESSAGE => $commentRequest->getMessage(),
                Episciences_Mail_Tags::TAG_COMMENT_DATE => $this->view->Date($commentRequest->getWhen(), $locale),
                Episciences_Mail_Tags::TAG_PAPER_URL => $adminPaperUrl
            ];

            Episciences_Mail_Send::sendMailFromReview($recipient, $templateEditorType, $adminTags, $paper, null, $attachmentsMail, false, $CC);
            //reset $CC
            $CC = [];
        }
    }

    /**
     * send mail to author
     * @param Episciences_Paper $paper
     * @param string $templateType
     * @param array $attachments
     * @param array $additionalTags
     * @param int|null $senderUid
     * @return bool
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    private function informContributor(Episciences_Paper $paper, string $templateType, array $attachments = [], array $additionalTags = [], int $senderUid = null): bool
    {
        // Récup. des infos sur l'auteur
        $contributor = $paper->getSubmitter();
        $locale = $contributor->getLangueid();
        $docId = $paper->getDocid();

        $tags = [
            Episciences_Mail_Tags::TAG_PAPER_URL => $this->publicPaperUrl($docId),
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
            Episciences_Mail_Tags::TAG_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paper->getSubmission_date(), $locale),
            Episciences_Mail_Tags::TAG_ACTION_DATE => Episciences_View_Helper_Date::Date(Zend_Date::now()->toString('dd-MM-yyy'), $locale),
            Episciences_Mail_Tags::TAG_ACTION_TIME => Zend_Date::now()->get(Zend_Date::TIME_MEDIUM),
        ];

        if (!empty($additionalTags)) {
            $tags = array_merge($additionalTags, $tags);
        }

        return Episciences_Mail_Send::sendMailFromReview($contributor, $templateType, $tags, $paper, $senderUid, $attachments);
    }

    public function postorcidauthorAction(): void
    {

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()
                ->setHttpResponseCode(403)
                ->setHeader('Content-Type', 'application/json', true);
            $this->jsonEncodedResult(['message' => $this->view->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE)]);
            return;
        }

        $body = $request->getRawBody();
        $data = is_string($body) && $body !== '' ? json_decode($body, true, 512) : null;
        $docId = is_array($data) ? PositiveId::from($data['docid'] ?? null) : null;

        if (!is_array($data) || $docId === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        try {
            $rawPaper = Episciences_PapersManager::get($docId, false, RVID);

            if (!$rawPaper instanceof Episciences_Paper || $rawPaper->getRvid() !== RVID) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
                $this->getResponse()->setHttpResponseCode(404);
                return;
            }

            // The authors are shared by the versions: checked on the latest one
            $paper = $this->findPaperForAuthorChanges((int)$rawPaper->getPaperid());

            if ($paper === null) {
                AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'author_metadata_edit_not_allowed', ['docid' => $docId]);
                // XHR: the refusal is shown by the caller from the JSON answer, no flash message
                $this->getResponse()
                    ->setHttpResponseCode(403)
                    ->setHeader('Content-Type', 'application/json', true);
                $this->jsonEncodedResult(['message' => $this->view->translate("Vous ne disposez pas des droits nécessaires pour mettre à jours les ORCID")]);
                return;
            }

        } catch (Zend_Db_Statement_Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
            $this->getResponse()->setHttpResponseCode(500);
            return;
        }


        // Use the paper id of the authorised document (not a free request value).
        $paperId = $paper->getPaperid();

        $readAuthorsJson = (string)(Episciences_Paper_Authors_Repository::getRowForVersion($paperId)['authors'] ?? '');
        $arrayAuthorDb = $readAuthorsJson === '' ? [] : json_decode($readAuthorsJson, true, 512, JSON_THROW_ON_ERROR);

        // [full name, ORCID] of each author, in the order of the stored list
        $arrayAuthorForm = $data['authors'] ?? null;

        // The form lists the authors of the version displayed, as they were when the page was loaded:
        // a former version whose authors differ (kept apart), or a list changed since then by a new
        // version, cannot change the ORCID of other authors
        if (!self::isSameAuthorList($arrayAuthorForm, $arrayAuthorDb)) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage(self::AUTHORS_CHANGED_MESSAGE);
            return;
        }
        foreach ($arrayAuthorDb as $key => $value) {
            if ($arrayAuthorForm[$key][1] !== '') {
                if (isset($value['orcid'])) {
                    if ($value['orcid'] !== $arrayAuthorForm[$key][1]) {
                        $arrayAuthorDb[$key]['orcid'] = $arrayAuthorForm[$key][1];
                    }
                } else {
                    $arrayAuthorDb[$key]['orcid'] = $arrayAuthorForm[$key][1];
                }
            }
            // remove orcid from db if orcid is removed in the form
            if (isset($arrayAuthorDb[$key]['orcid']) && $arrayAuthorDb[$key]['orcid'] !== '' && $arrayAuthorForm[$key][1] === '') {
                unset($arrayAuthorDb[$key]['orcid']);
            }
        }
        try {
            // Written only if the authors did not change since they were read above
            $updateAuthor = Episciences_Paper_Authors_Repository::updateReferenceIfUnchangedOrFail(
                $paperId,
                $readAuthorsJson,
                json_encode($arrayAuthorDb, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR)
            );

            if ($updateAuthor === null) {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage(self::AUTHORS_CHANGED_MESSAGE);
                return;
            }

            if ($updateAuthor > 0 && $paper->isPublished()) {
                // The ORCID are part of the Crossref metadata. A no-op unless automatic updates
                // are on and the DOI of the paper is registered at Crossref.
                CrossrefDeposit::enqueueUpdate($paperId);
            }

            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_SUCCESS)->addMessage(
                $updateAuthor > 0 ? 'Vos modifications ont bien été prises en compte' : 'Informations déjà prises en compte'
            );
        } catch (Zend_Db_Exception $e) {
            // Not "already taken into account": the change is not saved
            trigger_error(sprintf('ORCID update failed for paperid %s: %s', $paperId, $e->getMessage()), E_USER_WARNING);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage("Les modifications n'ont pas pu être enregistrées.");
        }
    }

    /**
     * @return void
     * @throws JsonException
     * @throws Zend_Form_Exception
     */

    public function getaffiliationsbyauthorAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        $body = $request->getRawBody();
        $data = is_string($body) && $body !== '' ? json_decode($body, true, 512) : null;
        $paperId = is_array($data) ? PositiveId::from($data['paperId'] ?? null) : null;
        $rawAuthorIndex = is_array($data) ? ($data['idAuthor'] ?? null) : null;
        $authorIndex = ($rawAuthorIndex === 0 || $rawAuthorIndex === '0') ? 0 : PositiveId::from($rawAuthorIndex);

        if ($paperId === null || $authorIndex === null) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $paper = $this->findPaperForAuthorChanges($paperId);
        if ($paper === null) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $paperId = $paper->getPaperid();
        $affi = Episciences_Paper_AuthorsManager::findAffiliationsOneAuthorByPaperId($paperId, $authorIndex);
        $arrayFormOption = [
            'paperid' => $paperId,
            'idAuthor' => $authorIndex,
            // checked again when the form is saved: the author list may change in the meantime
            'authorFullname' => (string)(Episciences_Paper_Authors_Repository::getDecodedAuthors($paperId)[$authorIndex]['fullname'] ?? ''),
            'authorOrcid' => (string)(Episciences_Paper_Authors_Repository::getDecodedAuthors($paperId)[$authorIndex]['orcid'] ?? ''),
        ];
        if ($affi !== "") {
            $formattedAffiliationForInput = Episciences_Paper_AuthorsManager::formatAffiliationForInputRor($affi);
            $arrayFormOption['affiliations'] = $formattedAffiliationForInput;
            //avoid future duplicate
            $acronymAlreadyExisting = Episciences_Paper_AuthorsManager::getAcronymExisting($affi);
            if ($acronymAlreadyExisting !== '') {
                $arrayFormOption['acronymList'] = $acronymAlreadyExisting;
            }
        }
        $affiForm = Episciences_PapersManager::getAffiliationsForm($arrayFormOption);

        echo $affiForm;
    }

    public function addaffiliationsauthorAction(): void
    {

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paperId = $request->isPost() ? PositiveId::from($request->getPost('paperidauthors')) : null;
        $paper = $paperId !== null ? $this->findPaperForAuthorChanges($paperId) : null;

        if ($paper === null) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $affiliations = $request->getPost('affiliations');

        // A malformed entry (e.g. a nested array) refuses the whole request: filtering it out
        // would save an emptied list over the author's affiliations
        if (
            !is_array($affiliations)
            || array_filter($affiliations, static fn($value): bool => !is_string($value)) !== []
            || !Episciences_Csrf_Helper::validateRequestToken($request)
        ) {
            $this->refuseAffiliationsChange($paper);
            return;
        }

        // Use the paper id of the authorised paper (not a free request value)
        $paperId = $paper->getPaperid();
        $affiliations = array_unique($affiliations);
        // the authors in the html selection and the database are sorted in the same way, so we just need to get the index of the chosen author.

        $authorKeyJson = $request->getPost('ideditedaffiauthor');
        $readAuthorsJson = (string)(Episciences_Paper_Authors_Repository::getRowForVersion($paperId)['authors'] ?? '');
        $jsonAuthorDecoded = $readAuthorsJson === '' ? [] : json_decode($readAuthorsJson, true, 512, JSON_THROW_ON_ERROR);

        if (!is_scalar($authorKeyJson) || !array_key_exists((string)$authorKeyJson, $jsonAuthorDecoded)) {
            $this->refuseAffiliationsChange($paper);
            return;
        }

        // The author chosen when the form was loaded is still at this position
        if (!self::isAuthorOfTheForm($request, $jsonAuthorDecoded[$authorKeyJson])) {
            $this->refuseAffiliationsChange($paper, self::AUTHORS_CHANGED_MESSAGE);
            return;
        }
        $acronyms = $request->getPost("affiliationAcronym");
        $arrayAffi = self::buildAffiliations($affiliations, explode('||', is_string($acronyms) ? $acronyms : ''));
        $jsonAuthorDecoded[$authorKeyJson]["affiliation"] = $arrayAffi;
        try {
            // Written only if the authors did not change since they were read above
            $affectedRows = Episciences_Paper_Authors_Repository::updateReferenceIfUnchangedOrFail(
                $paperId,
                $readAuthorsJson,
                json_encode($jsonAuthorDecoded, JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            );

            if ($affectedRows === null) {
                $this->refuseAffiliationsChange($paper, self::AUTHORS_CHANGED_MESSAGE);
                return;
            }

            if ($affectedRows > 0 && $paper->isPublished()) {
                // The affiliations are part of the Crossref metadata. A no-op unless automatic updates
                // are on and the DOI of the paper is registered at Crossref.
                CrossrefDeposit::enqueueUpdate($paperId);
            }
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage('Modifications des affiliations bien prise en compte');
        } catch (Zend_Db_Exception $e) {
            trigger_error(sprintf('Affiliations update failed for paperid %s: %s', $paperId, $e->getMessage()), E_USER_WARNING);
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage("Les modifications n'ont pas pu être enregistrées.");
        }


        // $paper is the latest version of the paper
        $this->_helper->redirector->gotoUrl($this->url([self::CONTROLLER => self::ADMINISTRATE_PAPER_CONTROLLER, self::ACTION => 'view', 'id' => $paper->getDocid()]));
    }

    /**
     * The authors of the ORCID form ([full name, ORCID]) are the stored authors, in the same order
     *
     * @param mixed $formAuthors
     * @param array<int|string, array<string, mixed>> $storedAuthors
     */
    private static function isSameAuthorList(mixed $formAuthors, array $storedAuthors): bool
    {
        if (!is_array($formAuthors) || count($formAuthors) !== count($storedAuthors)) {
            return false;
        }

        $formAuthors = array_values($formAuthors);

        foreach (array_values($storedAuthors) as $position => $storedAuthor) {
            $formAuthor = $formAuthors[$position];

            if (!is_array($formAuthor) || !is_string($formAuthor[0] ?? null) || !is_string($formAuthor[1] ?? null)
                || self::authorNameKey($formAuthor[0]) !== self::authorNameKey((string)($storedAuthor['fullname'] ?? ''))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The affiliations form names the stored author: same full name and same ORCID (two namesakes are told apart)
     *
     * @param array<string, mixed> $storedAuthor
     */
    private static function isAuthorOfTheForm(Zend_Controller_Request_Http $request, array $storedAuthor): bool
    {
        $formFullname = $request->getPost('authorfullname');
        $formOrcid = $request->getPost('authororcid', '');

        return is_string($formFullname) && is_string($formOrcid)
            && self::authorNameKey($formFullname) === self::authorNameKey((string)($storedAuthor['fullname'] ?? ''))
            && trim($formOrcid) === trim((string)($storedAuthor['orcid'] ?? ''));
    }

    /**
     * Author name as displayed on the page and sent back by a form (spaces collapsed)
     */
    private static function authorNameKey(string $fullname): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $fullname));
    }

    /**
     * Affiliations as stored with the authors, from the submitted values ("name" or "name#ROR URL"),
     * without consecutive duplicates of the same ROR.
     *
     * @param array<array-key, string> $affiliations
     * @param list<string> $acronyms
     * @return array<int, array<string, mixed>>
     */
    private static function buildAffiliations(array $affiliations, array $acronyms): array
    {
        $rorDomain = 'https://ror.org/';
        $arrayAffi = [];
        foreach ($affiliations as $key => $affiliation) {
            if ($affiliation !== "") {
                $affiliation = explode('#', $affiliation);
                //check if we have ROR url
                $nameRor = ["name" => rtrim($affiliation[0])];
                $idArray = [];
                if ((isset($affiliation[1]) && $affiliation[1] !== "") && str_contains(rtrim($affiliation[1]), $rorDomain)) {
                    $rawstrAcronym = Episciences_Paper_AuthorsManager::setOrUpdateRorAcronym($acronyms, $affiliation[0]);
                    $strAcronym = Episciences_Paper_AuthorsManager::cleanAcronym($rawstrAcronym);
                    $idArray["id"] = [
                        ['id' => rtrim($affiliation[1]), 'id-type' => "ROR"]
                    ];
                    if ($strAcronym !== '') {
                        $idArray["id"][0]['acronym'] = trim($strAcronym);
                        $nameRor['name'] = Episciences_Paper_AuthorsManager::eraseAcronymInName($nameRor['name'], $rawstrAcronym);
                    }
                    $arrayAffi[] = array_merge($nameRor, $idArray);
                } else {
                    $arrayAffi[] = $nameRor;
                }

            }
        }
        // avoid space in url to avoid duplicate affiliations
        $currentUrlchecked = '';
        foreach ($arrayAffi as $keyAffi => $affi) {
            if (isset($affi['id'])) {
                if ($currentUrlchecked !== '' && $currentUrlchecked === $affi['id'][0]['id']) {
                    unset($arrayAffi[$keyAffi]);
                }
                $currentUrlchecked = $affi['id'][0]['id'];
            }
        }

        return $arrayAffi;
    }

    /**
     * Latest version of the paper whose authors (ORCID, affiliations) the current user may change:
     * a paper of the current journal, with the permissions of its linked data
     * (Episciences_Paper::isAllowedToEditAuthorsAndLinkedData()).
     */
    private function findPaperForAuthorChanges(int $paperId): ?Episciences_Paper
    {
        if ($paperId <= 0) {
            return null;
        }

        try {
            $paper = Episciences_PapersManager::getLastPaper($paperId, true, RVID);
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
            return null;
        }

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            return null;
        }

        $refusal = PaperEditAccessPolicy::checkAuthorMetadataEdit($this->buildPaperEditContext($paper));
        if ($refusal !== null) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusal->value, static::paperLogContext($paper));
            return null;
        }

        return $paper;
    }

    /**
     * Back to the paper page, nothing saved (expired form, unknown author).
     */
    private function refuseAffiliationsChange(Episciences_Paper $paper, string $message = "Les modifications n'ont pas pu être enregistrées."): void
    {
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_ERROR)->addMessage($message);
        $this->_helper->redirector->gotoUrl($this->url([self::CONTROLLER => self::ADMINISTRATE_PAPER_CONTROLLER, self::ACTION => 'view', 'id' => $paper->getDocid()]));
    }

    /**
     * revision request answer form: answer without any modifications
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function answerrequestAction(): void
    {
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $id = $request->getParam('id');

        $oComment = new Episciences_Comment;
        $oComment->find($id);

        $papersManager = new Episciences_PapersManager();

        $paper = $papersManager::get($oComment->getDocid(), false);

        if ($this->refuseUnlessAllowedToAnswer($paper)) {
            return;
        }

        $form = Episciences_CommentsManager::answerRevisionForm();

        if ($paper->isContributorCanShareArXivPaperPwd()) {
            $form = Episciences_Submit::addPaperArxivPwdElement($form, $paper->isRequiredPaperPwd());
        }


        $form->setAction($this->url(['controller' => 'paper', 'action' => 'saveanswer', 'docid' => $oComment->getDocid(), 'pcid' => $oComment->getPcid()]));
        $this->view->form = $form;
        $this->view->comment = $oComment->toArray();
    }

    /**
     * save author's answer to a revision request (comment only)
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     */
    public function saveanswerAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();
        $docId = PositiveId::from($request->getQuery(self::DOC_ID_STR));

        $message = "Votre réponse n'a pas pu être enregistrée : merci de bien vouloir compléter les champs marqués d'un astérisque (*).";
        $nameSpace = 'error';

        // get paper object
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if ($this->refuseUnlessAllowedToAnswer($paper)) {
            return;
        }

        /** @var Episciences_Paper $paper */
        $paperDocId = (int)$paper->getDocid();
        $url = $this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]);

        $parentId = PositiveId::from($request->getQuery('pcid'));

        // get revision request: it must be one of the paper's
        $oComment = new Episciences_Comment;
        if ($parentId !== null) {
            $oComment->find($parentId);
        }

        if (!self::isRequestOfPaper($oComment, $paper, Episciences_CommentsManager::TYPE_REVISION_REQUEST)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->rejectInvalidRequestToken($url, self::EXPIRED_TOKEN_ANSWER_MESSAGE);
            return;
        }

        $type = !Ccsd_Tools::ifsetor($post['type'], null) ?
            Episciences_CommentsManager::TYPE_REVISION_ANSWER_COMMENT :
            Episciences_CommentsManager::TYPE_REVISION_CONTACT_COMMENT;

        if (
            !empty($post['comment']) &&
            $request->isPost() &&
            (
                $type === Episciences_CommentsManager::TYPE_REVISION_CONTACT_COMMENT ||
                (
                    !$paper->isContributorCanShareArXivPaperPwd() ||
                    (
                        $paper->isOptionalPaperPwd() ||
                        (
                            $paper->isRequiredPaperPwd() &&
                            !empty($post['paperPassword'])
                        )
                    )
                )
            )
        ) {
            // save author's answer to revision request
            $oAnswer = new Episciences_Comment();
            $oAnswer->setFilePath(Episciences_PapersManager::buildDocumentPath($paperDocId) . '/comments/');

            $oAnswer->setParentid((int)$oComment->getPcid());

            $oAnswer->setType($type);
            $oAnswer->setDocid($paperDocId);
            $oAnswer->setMessage($post[self::COMMENT_STR]);
            $oAnswer->save(false, $paper->getUid()); // admin can save answer

            /**
             * This change is intentional:
             * The old "saveanswerAction" sent N individual emails to N editors (each with its own TAG_RECIPIENT_* tags).
             * The new workflow sends one email to the primary recipient, with the others in CC.
             *
             */

            $recipients = [];
            $this->handleManagerNotifications($oAnswer, $oComment, $paper, $recipients, true );

            if ($type !== Episciences_CommentsManager::TYPE_REVISION_CONTACT_COMMENT) {

                $journalSettings = Zend_Registry::get('reviewSettings');

                if (
                        isset($journalSettings[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION]) &&
                        $journalSettings[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION] &&
                        $paper->getStatus() === Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_FINAL_VERSION
                ) {
                    $newStatus = Episciences_Paper::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING;
                } else {
                    $newStatus = Episciences_Paper::STATUS_NO_REVISION;
                }

                // update paper status & paper password

                if ($this->dataProcessing($post)['isValid']) {
                    $paper->setPassword($post['paperPassword'], true);
                }

                if ($paper->getStatus() !== $newStatus) {
                    $paper->setStatus($newStatus);
                    $paper->save();
                    // log status change
                    $paper->log(Episciences_Paper_Logger::CODE_STATUS, null, [self::STATUS => $paper->getStatus()]);
                }
            }

            $nameSpace = self::SUCCESS;
            $message = "Votre réponse a bien été enregistrée.";

            $url = self::buildPublicPaperUrl($docId);

            if (!$paper->isOwner()) {
                $url = self::buildAdminPaperUrl($docId);
            }

        }

        // redirection and success message
        $this->_helper->FlashMessenger->setNamespace($nameSpace)->addMessage($this->view->translate($message));
        $this->_helper->redirector->gotoUrl($url);

    }

    /**
     * @param array $post
     * @return array
     */

    private function dataProcessing(array &$post): array
    {

        $paperPwdDetails = [
            'isValid' => false,
            'isValidStrlen' => false,
            'isEmpty' => true
        ];

        if (isset($post['paperPassword'])) {
            $paperPwdDetails['isValidStrlen'] = mb_strlen($post['paperPassword']) <= MAX_PWD_INPUT_SIZE;
            $paperPwdDetails['isEmpty'] = empty(trim($post['paperPassword']));
            $paperPwdDetails['isValid'] = $paperPwdDetails['isValidStrlen'] && !$paperPwdDetails['isEmpty'];

        }

        return $paperPwdDetails;
    }

    /**
     * temporary version form (revision request answer)
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function tmpversionAction(): void
    {
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $id = $request->getParam('id');

        $oComment = new Episciences_Comment;
        $oComment->find($id);

        $paper = Episciences_PapersManager::get($oComment->getDocid(), false);

        if ($this->refuseUnlessAllowedToAnswer($paper, true)) {
            return;
        }

        $form = Episciences_Submit::getTmpVersionForm($oComment);
        $form->setAction($this->url(['controller' => 'paper', 'action' => 'savetmpversion', 'docid' => $oComment->getDocid(), 'pcid' => $oComment->getPcid()]));
        $form->setAttrib('method', 'post');
        $this->view->form = $form;
        $this->view->comment = $oComment->toArray();
    }

    /**
     * save a temporary version (contributor answer to a revision request)
     * unassign reviewers from previous version
     * unassign editors from previous version
     * update previous version status
     * reassign editors to new version
     * optional: reassign reviewers to new version
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Json_Exception
     * @throws Zend_Mail_Exception
     */
    public function savetmpversionAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();

        $attachments = $post[Episciences_Mail_Send::ATTACHMENTS] ?? []; // see js/library/es.fileupload.js

        if (!is_array($attachments)) {
            $attachments = [];
        }

        // previous version detail
        $docId = PositiveId::from($request->getQuery(self::DOC_ID_STR));
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if ($this->refuseUnlessAllowedToAnswer($paper, true)) {
            return;
        }

        /** @var Episciences_Paper $paper */
        $paperDocId = (int)$paper->getDocid();

        // revision request detail: it must be one of the paper's
        $requestId = PositiveId::from($request->getQuery('pcid'));
        $requestComment = new Episciences_Comment;
        if ($requestId !== null) {
            $requestComment->find($requestId);
        }

        if (!self::isRequestOfPaper($requestComment, $paper, Episciences_CommentsManager::TYPE_REVISION_REQUEST)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->rejectInvalidRequestToken($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]), self::EXPIRED_TOKEN_NEW_VERSION_MESSAGE);
            return;
        }

        $paper->loadOtherVolumes();
        $paperId = ($paper->getPaperid()) ?: $paperDocId;

        // Every file the author attached must have been uploaded: otherwise, nothing is recorded and the author can try again.
        // An empty name is sent back by es.fileupload.js when the upload failed. The directory is shared by the
        // answers of the paper: a file not uploaded by the user for this answer is refused too.
        $checkedAttachments = $this->checkedAttachments(REVIEW_FILES_PATH . $paperId . '/tmp/', $attachments);

        if (!empty($checkedAttachments['rejected'])) {
            $this->redirectOnTmpVersionUploadFailure($paperDocId, $checkedAttachments['rejected']);
            return;
        }

        // A temporary version is made of its files: without any, nothing is recorded and the previous version stays current
        if (empty($checkedAttachments['accepted'])) {
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($this->view->translate(self::TMP_VERSION_FILE_REQUIRED_MESSAGE));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]));
            return;
        }

        $reviewers = $paper->getReviewers(null, true);
        $editors = $paper->getEditors(true, true);
        $coAuthors = $paper->getCoAuthors();

        $isAlreadyAccepted = $requestComment->getOption('isAlreadyAccepted');
        $reassignReviewers = $requestComment->getOption('reassign_reviewers');

        // admin can submit tmp version
        $answerCommentUid = (Episciences_Auth::isSecretary() && ($paper->getUid() !== Episciences_Auth::getUid())) ? $paper->getUid() : Episciences_Auth::getUid();

        // save answer (comment)
        $answerComment = new Episciences_Comment;
        $answerComment->setParentid((int)$requestComment->getPcid());
        $answerComment->setType(Episciences_CommentsManager::TYPE_REVISION_ANSWER_TMP_VERSION);
        $answerComment->setDocid($paperDocId);
        $answerComment->setUid($answerCommentUid);
        $answerComment->setMessage(array_key_exists(self::COMMENT_STR, $post) ? $post[self::COMMENT_STR] : '');
        $answerComment->setFilePath(REVIEW_FILES_PATH . $paperId . '/tmp/');

        if (!empty($attachments)) {
            $answerComment->setFile(json_encode(array_values($attachments)));
        }

        $isSaved = $answerComment->save(false, $answerCommentUid);

        if (!$isSaved) {
            $message = 'TMP_VERSION : ';
            $message .= $this->view->translate("Une erreur s'est produite pendant l'enregistrement de votre commentaire.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]));
            return;
        }

        // unassign reviewers from previous version
        if ($reviewers) {
            foreach ($reviewers as $reviewer) {
                if (!$reviewer->getInvitation($paperDocId)) {
                    continue;
                }
                $aid = $paper->unassign($reviewer->getUid(), Episciences_User_Assignment::ROLE_REVIEWER);
                // log reviewer unassignment
                $paper->log(Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT, null, ['aid' => $aid, 'user' => $reviewer->toArray()]);
            }
        }

        // unassign editors from previous version
        if ($editors) {
            foreach ($editors as $editor) {
                $aid = $paper->unassign($editor->getUid(), Episciences_User_Assignment::ROLE_EDITOR);
                // log editor unassignment
                $paper->log(Episciences_Paper_Logger::CODE_EDITOR_UNASSIGNMENT, null, ["aid" => $aid, "user" => $editor->toArray()]);
            }
        }

        // update previous version status
        $paper->setStatus($paper::STATUS_OBSOLETE);
        $paper->save();
        // log status change
        $paper->log(Episciences_Paper_Logger::CODE_STATUS, null, [self::STATUS => $paper->getStatus()]);


        $isAssignedReviewers = $reassignReviewers && $reviewers;

        if ($isAlreadyAccepted && !$isAssignedReviewers) {
            $status = Episciences_Paper::STATUS_TMP_VERSION_ACCEPTED_AFTER_AUTHOR_MODIFICATION;
        } else {
            $status = $isAssignedReviewers ? Episciences_Paper::STATUS_OK_FOR_REVIEWING : Episciences_Paper::STATUS_SUBMITTED;
        }

        $tmpPaper = $this->initializeTmpPaper($paper, $status, (string)$answerComment->getFile());

        // save tmp version
        if ($this->saveTmpPaper($tmpPaper, $paperDocId)) {

            $tmpPaperStatusDetails = [self::STATUS => $status];

            if ($isAlreadyAccepted) {
                $tmpPaperStatusDetails['isAlreadyAccepted'] = $isAlreadyAccepted;
            }

            // log tmp version submission
            $tmpPaper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), $tmpPaperStatusDetails);
        } else {
            $message = $this->view->translate("Une erreur s'est produite pendant l'enregistrement de votre article.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paperDocId]));
            return;
        }


        // success message
        // set before send mails, for avoiding template translations conflict
        // TODO : à résoudre
        $message = $this->view->translate("Votre version temporaire a bien été enregistrée.");
        $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);


        // reassign reviewers to tmp version
        if ($reviewers && $requestComment->getOption('reassign_reviewers')) {
            $sender = new Episciences_Editor();
            if (!$sender->findWithCAS($requestComment->getUid())) {
                $sender = null;
            }
            $this->reinviteReviewers($reviewers, $paper, $tmpPaper, $sender, self::TMP_VERSION_TYPE);
        }

        $recipients = [];

        // reassign editors to new version
        if ($editors) {
            $recipients += $this->reassignPaperManagers($editors, $tmpPaper);
        }

        // reassign co authors
        if (!empty($coAuthors)) {
            Episciences_User_AssignmentsManager::reassignPaperCoAuthors($coAuthors, $tmpPaper);
        }

        $this->handleManagerNotifications($answerComment, $requestComment, $tmpPaper, $recipients );

        // link to public article page
        $publicUrl = $this->view->url([
            self::CONTROLLER => self::PUBLIC_PAPER_CONTROLLER,
            self::ACTION => 'view',
            'id' => $tmpPaper->getDocid()
        ]);
        // empty coauthors if user don't want copy mail for co authors
        if (isset($post['copycoauthor']) && $post['coAuthors'] === 0) {
            $coAuthors = "";
        }
        $submitter = $tmpPaper->getSubmitter();
        Episciences_Mail_Send::sendMailFromReview(
            $submitter,
            Episciences_Mail_TemplatesManager::TYPE_PAPER_NEW_VERSION_TEMPORARY_SUBMISSION_AUTHOR,
            [
                Episciences_Mail_Tags::TAG_PAPER_URL => $publicUrl,
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $tmpPaper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $tmpPaper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $tmpPaper->getTitle(),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $tmpPaper->formatAuthorsMetadata($submitter->getLangueid(true)),
                Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME => $submitter->getFullName()
            ], $tmpPaper, null, [], false, $coAuthors
        );

        if (!$paper->isOwner()) {
            $url = $this->view->url(
                [
                    self::CONTROLLER => self::ADMINISTRATE_PAPER_CONTROLLER,
                    self::ACTION => 'view',
                    'id' => $tmpPaper->getDocid()
                ]);
        } else {

            $url = $this->url(['controller' => 'paper', 'action' => 'view', 'id' => $tmpPaper->getDocid()]);

        }

        // Redirection
        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * The files attached to a copy-editing answer are uploaded in the directory of the request (the id of the answer
     * is not known yet): moved to the directory of the answer, and copied to the mail attachments directory when the
     * answer is notified. The other files of the request directory, the request's own files among them, are kept.
     *
     * @param string $parentPath directory of the request
     * @param string $path directory of the answer
     * @param string[] $attachments names of the files uploaded for the answer (see uploadedAttachments())
     * @param string|null $mailPath mail attachments directory, null when the answer is not notified
     */
    protected function moveCopyEditingAnswerFiles(string $parentPath, string $path, array $attachments, ?string $mailPath): void
    {
        $delete = [];

        $parentPathContent = scandir($parentPath);

        if ($parentPathContent === false) {
            $parentPathContent = [];
        }

        foreach ($parentPathContent as $file) {
            if (!in_array($file, ['.', '..'])
                && in_array($file, $attachments, true) &&
                Episciences_Tools::cpFiles((array)$file, $parentPath, $path)) {
                $delete[] = $file;
            }
        }

        // Suppression des fichiers précédemment déplacés du répertoire parent
        foreach ($delete as $file) {

            if ($mailPath !== null) {
                // Same name: the mail attaches the files of the answer by their names (see
                // Episciences_Mail_Send::sendMailFromReview()), any older copy is replaced
                Episciences_Tools::cpFiles((array)$file, $parentPath, $mailPath, true);
            }

            if (is_file($parentPath . $file)) {
                unlink($parentPath . $file);
            }
        }
    }

    /**
     * The attachment names sent with the form whose upload token is valid for the directory (see UploadedFileToken):
     * the files the user uploaded there, not the other files of the directory. Empty names (failed uploads, see
     * es.fileupload.js) are dropped silently, the others are logged.
     *
     * @param array<mixed> $attachments names submitted by the client
     * @return array<int|string, string> accepted names, with their keys in $attachments
     */
    protected function uploadedAttachments(string $folder, array $attachments): array
    {
        $tokens = $this->getRequest()->getPost(UploadedFileToken::POST_KEY);
        $uploaded = $this->uploadedFileToken()->acceptedNames($folder, $attachments, $tokens);
        $refused = array_filter(array_diff_key($attachments, $uploaded), static fn($name) => $name !== '');

        if (!empty($refused)) {
            AccessLog::denied(AccessLog::TOKEN_INVALID, 'uploaded_file_token', ['count' => count($refused)]);
        }

        return $uploaded;
    }

    /**
     * Every file the user attached must have been uploaded by them in the directory of the form: otherwise, nothing
     * is recorded and the user is asked to attach the files again. Rejected: a failed upload (empty name, see
     * es.fileupload.js), a name without a valid upload token (see uploadedAttachments()) or a file no longer stored.
     *
     * @param array<mixed> $attachments names submitted by the client
     * @return array{accepted: array<string>, rejected: array<mixed>}
     */
    protected function checkedAttachments(string $folder, array $attachments): array
    {
        $uploaded = $this->uploadedAttachments($folder, $attachments);

        return [
            'accepted' => Episciences_Tools::filterAttachmentNames($folder, $uploaded),
            'rejected' => array_merge(
                array_values(array_diff_key($attachments, $uploaded)),
                Episciences_Tools::rejectedAttachmentNames($folder, $uploaded)
            ),
        ];
    }

    /**
     * Checks the tokens of the uploaded files (see UploadedFileToken)
     */
    protected function uploadedFileToken(): UploadedFileToken
    {
        return new UploadedFileToken((int)Episciences_Auth::getUid());
    }

    /**
     * Warn the author that the tmp version has not been recorded because some attached files were not uploaded
     * @param int|string $docId
     * @param array<mixed> $rejectedAttachments
     */
    private function redirectOnTmpVersionUploadFailure(int|string $docId, array $rejectedAttachments): void
    {
        $message = $this->attachmentsUploadFailureMessage(
            $this->view->translate("Votre version temporaire n'a pas été enregistrée : le téléversement d'au moins un fichier joint a échoué."),
            $rejectedAttachments
        );

        $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $docId]));
    }

    /**
     * @param string $intro translated sentence telling what has not been recorded
     * @param array<mixed> $rejectedAttachments see checkedAttachments()
     */
    private function attachmentsUploadFailureMessage(string $intro, array $rejectedAttachments): string
    {
        $message = $intro;

        $names = array_filter($rejectedAttachments, static fn($name) => is_string($name) && $name !== '');

        if (!empty($names)) {
            $message .= ' (' . htmlspecialchars(implode(', ', $names), ENT_QUOTES, 'UTF-8') . ')';
        }

        return $message . ' ' . $this->view->translate('Veuillez joindre à nouveau vos fichiers et recommencer.');
    }

    /**
     * Save a temporary version with the data of the version it was copied from, then rebuild its JSON document
     * (nothing else does: a temporary version has no repository processing, see Episciences_Submit::processSavedPaper())
     * @throws Zend_Db_Adapter_Exception
     */
    private function saveTmpPaper(Episciences_Paper $tmpPaper, int $previousDocId): bool
    {
        if (!$tmpPaper->save()) {
            return false;
        }

        GraphicalAbstractRepository::copyToVersion($previousDocId, (int)$tmpPaper->getDocid());

        if ($tmpPaper->getOtherVolumes()) {
            $tmpPaper->saveOtherVolumes();
        }

        Episciences_Submit::refreshJsonDocument($tmpPaper);

        return true;
    }

    /**
     * Mail tags describing the article in the reinvitation of a reviewer.
     * The submission date is the one of the article, common to all its versions, as in the other mails.
     * @return array<string, mixed>
     */
    private function reinvitationArticleTags(Episciences_Paper $previousVersion, Episciences_Paper $newVersion, ?string $locale): array
    {
        return [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $newVersion->getDocid(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $newVersion->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $previousVersion->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $previousVersion->formatAuthorsMetadata(),
            Episciences_Mail_Tags::TAG_PAPER_SUBMISSION_DATE => $this->view->Date($previousVersion->getSubmission_date(), $locale),
        ];
    }

    /**
     * reinvite reviewers from a paper to another
     * @param $reviewers array of Episciences_Reviewer
     * @param Episciences_Paper $paper1
     * @param Episciences_Paper $paper2
     * @param Episciences_User|null $sender : user who reassigned the reviewers
     * @param string $submissionType
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    private function reinviteReviewers(array $reviewers, Episciences_Paper $paper1, Episciences_Paper $paper2, Episciences_User $sender = null, string $submissionType = self::NEW_VERSION_TYPE): bool
    {

        if ($submissionType === self::NEW_VERSION_TYPE) {
            $template_key = Episciences_Mail_TemplatesManager::TYPE_PAPER_NEW_VERSION_REVIEWER_REINVITATION;
        } elseif ($submissionType === self::TMP_VERSION_TYPE) {
            $template_key = Episciences_Mail_TemplatesManager::TYPE_PAPER_TMP_VERSION_REVIEWER_REASSIGN;
        } else {
            return false;
        }

        // mail template init
        $template = new Episciences_Mail_Template();

        $template->findByKey($template_key);
        $template->loadTranslations();

        // link to previous version page
        $paper1_url = $this->buildPublicPaperUrl($paper1->getDocid());

        // settings for new invitation / assignment
        $oReview = Episciences_ReviewsManager::find(RVID);
        $oReview->loadSettings();
        // new deadline is today + default deadline interval (journal setting)
        $deadline = Episciences_Tools::addDateInterval(date('Y-m-d'), $oReview->getSetting(Episciences_Review::SETTING_RATING_DEADLINE));
        $sender_uid = ($sender && is_a($sender, self::CLASS_EPI_USER_NAME)) ? $sender->getUid() : 666;

        // loop through each reviewer
        /** @var Episciences_Reviewer $reviewer */
        foreach ($reviewers as $reviewer) {

            // assign reviewer to tmp version (replicate invitation process)
            // reviewer invitation ******************************
            // save assignment (pending status)
            /** @var Episciences_User_Assignment $oAssignment */
            $oAssignment = $reviewer->assign($paper2->getDocid(), [self::DEADLINE_STR => $deadline, self::STATUS => Episciences_User_Assignment::STATUS_PENDING])[0];
            $rating_deadline = $oAssignment->getDeadline();

            // save invitation (pending status)
            $oInvitation = new Episciences_User_Invitation(['aid' => $oAssignment->getId(), 'sender_uid' => $sender_uid]);

            if ($oInvitation->save()) { // recharger l'objet
                $oInvitation = Episciences_User_InvitationsManager::findById($oInvitation->getId());
            }

            $invitation_deadline = $oInvitation->getExpiration_date();

            // link to rating invitation page
            $invitationUrlParams = [
                self::CONTROLLER => 'reviewer',
                self::ACTION => 'invitation',
                'id' => $oInvitation->getId()];
            $linkToken = (new InvitationToken())->forInvitation($oInvitation);
            if ($linkToken !== null) {
                $invitationUrlParams[InvitationToken::URL_PARAM] = $linkToken;
            }
            // self::buildBaseUrl() (no path prefix) is used rather than APPLICATION_URL because
            // APPLICATION_URL already embeds PREFIX_URL (the review code) on manager deployments,
            // and $this->view->url() also prefixes its output with PREFIX_URL - concatenating both
            // would duplicate the review code in the URL.
            $invitation_url = self::buildBaseUrl() . $this->view->url($invitationUrlParams);

            // update assignment with invitation_id
            $oAssignment->setInvitation_id($oInvitation->getId());
            $oAssignment->save();

            // mail init
            $locale = $reviewer->getLangueid();
            $template->setLocale($locale);

            $mail = new Episciences_Mail(self::ENCODING_TYPE);
            $mail->setDocid($paper2->getDocid());
            foreach ($this->reinvitationArticleTags($paper1, $paper2, $locale) as $tag => $value) {
                $mail->addTag($tag, $value);
            }
            $mail->addTag(Episciences_Mail_Tags::TAG_PAPER_URL, $paper1_url);
            $mail->addTag(Episciences_Mail_Tags::TAG_INVITATION_URL, $invitation_url);
            $mail->addTag(Episciences_Mail_Tags::TAG_INVITATION_DEADLINE, $this->view->Date($invitation_deadline, $locale));
            $mail->addTag(Episciences_Mail_Tags::TAG_RATING_DEADLINE, $this->view->Date($rating_deadline, $locale));

            if ($submissionType === self::TMP_VERSION_TYPE) {

                // link to tmp version page
                $tmpUrl = $this->buildPublicPaperUrl($paper2->getDocid());

                $mail->addTag(Episciences_Mail_Tags::TAG_TMP_PAPER_URL, $tmpUrl);
            }

            if (is_a($sender, self::CLASS_EPI_USER_NAME)) {
                $mail->setFromWithTags($sender);
            } else {
                $mail->setFrom(RVCODE . '@' . DOMAIN);
            }
            $mail->setTo($reviewer);
            $mail->setSubject($template->getSubject());
            $mail->setTemplate($template->getPath(), $template->getKey() . self::TEMPLATE_EXTENSION);
            $mail->writeMail();


            // log mail
            $paper2->log(Episciences_Paper_Logger::CODE_MAIL_SENT, null, ['id' => $mail->getId(), 'mail' => $mail->toArray()]);

        }

        return true;
    }

    /**
     * new version form (revision request answer)
     * @throws Zend_Exception
     */
    public function newversionAction(): void
    {
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $id = $request->getParam('id');

        // fetch revision request
        $oComment = new Episciences_Comment();
        $oComment->find($id);

        // fetch paper
        $paper = Episciences_PapersManager::get($oComment->getDocid());

        if ($this->refuseUnlessAllowedToAnswer($paper)) {
            return;
        }

        $this->view->comment = $oComment->toArray();

        $options = ['newVersionOf' => $paper->getDocid()];

        if ($paper->isDataSetOrSoftware()) {
            $options['dataType'] = $paper->getType()[Episciences_Paper::TITLE_TYPE];
        }

        // load form
        $form = Episciences_Submit::getNewVersionForm($paper, $options);
        $form->setAction($this->url(['controller' => 'paper', 'action' => 'savenewversion', 'docid' => $oComment->getDocid(), 'pcid' => $oComment->getPcid()]));

        $this->view->form = $form;
    }

    /**
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     * @throws JsonException
     */
    public function savenewversionAction(): void
    {
        $this->disableView();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            return;
        }
        $post = $request->getPost();

        $paper = $this->loadPaper($request);

        if (!$paper) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $requestComment = $this->loadRequestComment($request);

        // The rule depends on the type of the request: it must be one of the paper's
        if (!self::isRequestOfPaper($requestComment, $paper)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        // The copy-editing requests for the final version are answered with this save too: they are not part of the
        // "Answer this request" menu and keep the rule of the contributor endpoints. A revision request is answered
        // under the rule of the button. Any other comment is not answered with a new version.
        $refusal = null;
        $isAllowed = match (true) {
            in_array($requestComment->getType(), Episciences_CommentsManager::$_copyEditingFinalVersionRequest, true)
                => ($refusal = $this->paperContributorOrEditorialRefusal($paper)) === null,
            $requestComment->getType() === Episciences_CommentsManager::TYPE_REVISION_REQUEST
                => static::isAllowedToAnswerRevisionRequest($paper),
            default => false,
        };

        if (!$isAllowed) {
            if ($refusal !== null) {
                AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusal->value, static::paperLogContext($paper));
            }
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->redirectWithError(self::EXPIRED_TOKEN_NEW_VERSION_MESSAGE, $paper);
            return;
        }

        $form = $this->buildNewVersionForm($paper);

        // Validate cover letter requirement before form validation
        if (!$this->handleCoverLetterValidation($form, $post, $paper)) {
            return;
        }

        if (!$form?->isValid($post)) {
            $this->handleInvalidForm($form, $paper);
            return;
        }

        Episciences_Submit::normalizeSubmissionParameters($post);

        // Never trust the document posted by the form (record, concept identifier, version): use the searched one
        $document = SubmittedRecord::resolveDocument(
            (string)($post[self::SEARCH_DOC_STR]['h_repoId'] ?? ''),
            (string)($post[self::SEARCH_DOC_STR]['h_docId'] ?? ''),
            $this->resolveCurrentVersion($post, $paper),
            (int)$paper->getDocid() ?: null
        );

        if ($document === null) {
            $this->redirectWithError(
                "Une erreur s'est produite pendant l'enregistrement de votre article.",
                $paper
            );
            return;
        }

        $post = Episciences_Submit::applySubmittedDocument($post, $document);
        $currentVersion = $this->resolveCurrentVersion($post, $paper);

        if ($currentVersion < $paper->getVersion()) {
            $this->redirectWithError(
                "la version de l'article à mettre à jour doit être supérieure à la version précédente.",
                $paper
            );
            return;
        }

        if ($this->resolveConceptIdentifier($post) !== $paper->getConcept_identifier()) {
            $message = $this->view->translate(
                "Vos modifications n'ont pas été prises en compte : la version du document n'est pas liée à la précédente."
            );
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]));
            return;
        }

        if (!$this->isPaperPasswordValid($post, $paper)) {
            $this->redirectWithError(
                "Votre soumission n'a pas été enregistrée : le mot de passe du papier n'a pas été rempli, veuillez réessayer.",
                $paper
            );
            return;
        }

        $reassignReviewers = $requestComment->getOption('reassign_reviewers');
        $isAlreadyAccepted = $requestComment->getOption('isAlreadyAccepted');
        $reviewers = $paper->getReviewers(null, true);
        $editors = $paper->getEditors(true, true);
        $copyEditors = $paper->getCopyEditors(true, true);
        $coAuthors = $paper->getCoAuthors();

        $newPaper = $this->initializeNewPaper($paper, $post, $currentVersion, $reassignReviewers, $isAlreadyAccepted, $document['record']);

        if ($newPaper->alreadyExists()) {
            $this->redirectWithError(
                "L'article que vous tentez d'envoyer existe déjà.",
                $paper
            );
            return;
        }

        $this->applyPasswordIfSet($newPaper, $post);

        if (!$newPaper->save()) {
            $this->redirectWithError(
                "Une erreur s'est produite pendant l'enregistrement de votre article.",
                $paper
            );
            return;
        }

        GraphicalAbstractRepository::copyToVersion((int)$paper->getDocid(), (int)$newPaper->getDocid());

        $this->postSaveProcessing(
            $paper,
            $newPaper,
            $post,
            $requestComment,
            $reviewers,
            $editors,
            $copyEditors,
            $coAuthors
        );
    }

    private function disableView(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
    }

    /**
     * @param Zend_Controller_Request_Http $request
     * @return Episciences_Paper|null null when the paper is not found
     * @throws Zend_Db_Statement_Exception
     */

    private function loadPaper(Zend_Controller_Request_Http $request): ?Episciences_Paper
    {
        $docId = PositiveId::from($request->getQuery(self::DOC_ID_STR));

        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            return null;
        }

        $paper->loadOtherVolumes();
        $paper->loadDataDescriptors();

        return $paper;
    }

    /**
     * The answer to a revision request ("Answer this request" button and the endpoints of its menu) is reserved to
     * the paper's owner and to the secretaries (Episciences_Auth::isSecretary(): with the administrators, chief
     * editors and root), for a paper of the current journal. A secretary in conflict of interest on the paper (see
     * isConflictDetected()) does not answer, as the button is hidden from them. The editors, guest editors, copy
     * editors and co-authors do not answer.
     *
     * @param bool|null $isConflictDetected the conflict of interest already computed by the caller (see
     *                                      isConflictDetected()), null to compute it
     */
    protected static function isAllowedToAnswerRevisionRequest(Episciences_Paper $paper, ?bool $isConflictDetected = null): bool
    {
        if (!Episciences_Auth::isLogged() || $paper->getRvid() !== RVID) {
            return false;
        }

        $isOwner = $paper->isOwner();
        $isSecretary = !$isOwner && Episciences_Auth::isSecretary();

        return NewVersionPolicy::mayAnswerRevisionRequest(new RevisionAnswerContext(
            isLogged: true,
            isOwner: $isOwner,
            isSecretary: $isSecretary,
            // Read by the rule for a secretary only
            hasConflict: $isSecretary && ($isConflictDetected ?? static::isConflictDetected($paper)),
        ));
    }

    /**
     * Guard of the endpoints of the "Answer this request" menu (forms and saves): they apply the rule of the button
     * (see isAllowedToAnswerRevisionRequest()), hiding the button is not enough. Everyone else gets a 403, e.g. an
     * editor, a guest editor, a copy editor, a co-author or a secretary in conflict of interest who opens the URL
     * directly.
     *
     * @param Episciences_Paper|false|null $paper the paper, false or null when it is not found
     * @param bool $withTemporaryVersionFiles the answer uploads the files of a temporary version: the user must also
     *                                        be allowed to (see isAllowedToWriteTemporaryVersion())
     * @return bool true when refused: the 403 is set and nothing is rendered
     */
    private function refuseUnlessAllowedToAnswer(Episciences_Paper|false|null $paper, bool $withTemporaryVersionFiles = false): bool
    {
        if (
            $paper &&
            static::isAllowedToAnswerRevisionRequest($paper) &&
            (!$withTemporaryVersionFiles || $this->isAllowedToWriteTemporaryVersion($paper))
        ) {
            return false;
        }

        $this->getResponse()->setHttpResponseCode(403);
        $this->_helper->viewRenderer->setNoRender();

        return true;
    }

    /**
     * The request answered (query parameter "pcid") must be one of the paper's and, when $types is given, of one of
     * these types: the answer is attached to it and the save reads its options. The "Answer this request" menu
     * always sends the revision request itself (the answers are its replies). A request not found keeps the DOCID 0.
     */
    private static function isRequestOfPaper(Episciences_Comment $request, Episciences_Paper $paper, int ...$types): bool
    {
        return $request->getDocid() === (int)$paper->getDocid() &&
            ($types === [] || in_array($request->getType(), $types, true));
    }

    /**
     * The contributor endpoints operate on a paper chosen by request parameter:
     * restrict them to the paper's contributor (owner or co-author) and to the
     * users allowed to manage the paper, within the current journal.
     */
    private function paperContributorOrEditorialRefusal(Episciences_Paper $paper): ?PaperEditRefusal
    {
        if ($paper->getRvid() !== RVID) {
            return PaperEditRefusal::ROLE_OR_ASSIGNMENT_REQUIRED;
        }

        return PaperEditAccessPolicy::checkContributorOrEditorialAccess($this->buildPaperEditContext($paper));
    }

    private function buildPaperEditContext(Episciences_Paper $paper): PaperEditContext
    {
        $review = Episciences_ReviewsManager::find(RVID);
        $settings = [];
        if ($review instanceof Episciences_Review) {
            $review->loadSettings();
            $settings = $review->getSettings();
        }

        $isDeletedOrRemoved = $paper->isDeleted() || $paper->isRemoved();
        $isPublished = $paper->isPublished();
        $isAbandoned = $paper->isAbandoned();
        $isAbandonableStatus = !$isDeletedOrRemoved
            && !$paper->isObsolete()
            && !$paper->isRefused()
            && !$isPublished
            && !$isAbandoned;

        try {
            $isEditorialStaff = self::isEditorialStaff($paper, $settings);
        } catch (Zend_Db_Statement_Exception) {
            $isEditorialStaff = false;
        }

        return new PaperEditContext(
            isDeletedOrRemoved: $isDeletedOrRemoved,
            isPublished: $isPublished,
            isAbandoned: $isAbandoned,
            isAbandonableStatus: $isAbandonableStatus,
            isOwner: $paper->isOwner(),
            isCoAuthor: $paper->isCoauthor(),
            isSecretary: Episciences_Auth::isSecretary(),
            isEditorialStaffOfPaper: $isEditorialStaff,
            isAssignedEditor: $paper->isEditor((int)Episciences_Auth::getUid()),
            hasConflict: $review instanceof Episciences_Review && self::isConflictDetected($paper, $review),
            canOwnerAbandon: $review instanceof Episciences_Review
                && (bool)$review->getSetting(Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS),
            canEditorAbandon: $review instanceof Episciences_Review
                && (bool)$review->getSetting(Episciences_Review::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS),
        );
    }

    /**
     * A temporary version answers a revision request with files, uploaded under the rule of the temporary version
     * files (see DocumentFilePolicy::isTemporaryVersionFileWritable() and FileController::uploadAction()): the
     * paper's owner, and the editorial staff of the paper unless they are in conflict of interest. Without this, a
     * user allowed to record the version could not upload its files. The co-authors do not record it: they are
     * informed of the paper and read it, without acting on it.
     */
    protected function isAllowedToWriteTemporaryVersion(Episciences_Paper $paper): bool
    {
        if ($paper->isOwner()) {
            return true;
        }

        try {
            $journal = $this->findJournal();

            if (!$journal) {
                return false;
            }

            return DocumentFilePolicy::isTemporaryVersionFileWritable(
                false,
                static::isConflictDetected($paper, $journal),
                static::isEditorialStaff($paper, $journal->getSettings())
            );
        } catch (Exception $e) {
            // Refused: the version would be recorded without its files
            trigger_error($e->getMessage());
            return false;
        }
    }

    /**
     * @throws Zend_Exception
     * @throws Zend_Db_Statement_Exception
     */
    private function buildNewVersionForm(Episciences_Paper $paper): ?Ccsd_Form
    {
        $options = [];
        if ($paper->isDataSetOrSoftware()) {
            $options['newVersionOf'] = $paper->getDocid();
            $options['dataType'] = $paper->isSoftware()
                ? Episciences_Paper::SOFTWARE_TYPE_TITLE
                : Episciences_Paper::DATASET_TYPE_TITLE;
        }

        return Episciences_Submit::getNewVersionForm($paper, $options);
    }

    /**
     * @param $form
     * @param Episciences_Paper $paper
     * @return void
     */

    private function handleInvalidForm($form, Episciences_Paper $paper): void
    {
        $this->renderFormErrors($form);
        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]));
    }

    /**
     * Validate cover letter requirement.
     * When required, at least one of comment or file must be provided.
     *
     * @throws Zend_Db_Statement_Exception
     */
    private function handleCoverLetterValidation(?Zend_Form $form, array $post, Episciences_Paper $paper): bool
    {
        if (!$form) {
            return true;
        }

        $validation = Episciences_Submit::validateCoverLetterRequirement($post);

        if ($validation !== true) {
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($validation);
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]));
            return false;
        }

        return true;
    }

    /**
     * @param string $message
     * @param Episciences_Paper $paper
     * @return void
     */

    private function redirectWithError(string $message, Episciences_Paper $paper): void
    {
        $this->_helper->FlashMessenger
            ->setNamespace(self::ERROR)
            ->addMessage($this->view->translate($message));

        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $paper->getDocid()]));
    }

    /**
     * @param string $message
     * @param string $url
     * @return void
     */

    private function redirectWithSuccess(string $message, string $url): void
    {
        $this->_helper->FlashMessenger
            ->setNamespace(self::SUCCESS)
            ->addMessage($this->view->translate($message));

        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * @param Zend_Controller_Request_Http $request
     * @return Episciences_Comment
     * @throws Zend_Json_Exception
     */

    private function loadRequestComment(Zend_Controller_Request_Http $request): Episciences_Comment
    {
        $requestId = PositiveId::from($request->getQuery('pcid'));
        $requestComment = new Episciences_Comment();
        if ($requestId !== null) {
            $requestComment->find($requestId);
        }
        return $requestComment;
    }


    private function resolveCurrentVersion(array $post, Episciences_Paper $paper) : float
    {
        return isset($post['h_version']) ? (float)$post['h_version'] : ($paper->getVersion() + 1);
    }

    /**
     * @param array<string, mixed> $post posted values, once the searched document has been applied (Episciences_Submit::applySubmittedDocument())
     */
    private function resolveConceptIdentifier(array $post): ?string
    {
        return $post['concept_identifier'] ?? null;
    }

    /**
     * @throws Zend_Exception
     */
    private function isPaperPasswordValid(array $post, Episciences_Paper $paper): bool
    {
        $searchDoc = $post[self::SEARCH_DOC_STR] ?? [];
        $result = $this->dataProcessing($searchDoc);

        return ($result['isValid'] || !$paper->isRequiredPaperPwd());
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $post
     * @param float $currentVersion
     * @param bool|null $reassignReviewers
     * @param bool|null $isAlreadyAccepted
     * @param string $record Record of the searched document, never the one posted by the form
     * @return Episciences_Paper
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function initializeNewPaper(
        Episciences_Paper $paper,
        array             $post,
        float             $currentVersion,
        ?bool             $reassignReviewers,
        ?bool             $isAlreadyAccepted,
        string            $record
    ): Episciences_Paper
    {
        $paperId = $paper->getPaperid() ?: $paper->getDocid();

        $newPaper = clone $paper;
        $newPaper->setDocid(null);
        $newPaper->setPaperid($paperId);
        // A new version is always submitted through the application, even if the previous one was imported
        $newPaper->setFlag('submitted');

        $status = $this->determineNewPaperStatus($newPaper, $post, $reassignReviewers, $isAlreadyAccepted);
        $newPaper->setStatus($status);

        $identifier = $post[self::SEARCH_DOC_STR]['h_docId'];
        Episciences_Submit::processBasicIdentifier($identifier, $post);
        $newPaper->setIdentifier($identifier);
        $newPaper->setVersion($currentVersion);
        $newPaper->setRepoid($post[self::SEARCH_DOC_STR]['h_repoId']);

        try {
            $newPaper->setRecord($record);
        } catch (DOMException|Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
        }

        return $newPaper;
    }

    /**
     * Temporary version answering a revision request: a copy of the previous version whose files
     * are the ones attached to the answer.
     */
    private function initializeTmpPaper(Episciences_Paper $paper, int $status, string $answerFiles): Episciences_Paper
    {
        $paperId = $paper->getPaperid() ?: $paper->getDocid();

        $tmpPaper = clone $paper;
        $tmpPaper->setDocid(null);
        $tmpPaper->setPaperid($paperId);
        // A tmp version is always submitted through the application, even if the previous one was imported
        $tmpPaper->setFlag('submitted');
        $tmpPaper->setStatus($status);
        $tmpPaper->setIdentifier($paperId . '/' . $answerFiles);
        $tmpPaper->setVersion((float)$paper->getVersion() + 0.01);
        $tmpPaper->setRepoid(0);

        try {
            $tmpPaper->setRecord($paper->getRecord());
        } catch (DOMException|Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
        }

        $tmpPaper->setConcept_identifier($paper->getConcept_identifier());

        return $tmpPaper;
    }

    /**
     * @param Episciences_Paper $newPaper
     * @param array $post
     * @param bool $reassignReviewers
     * @param bool $isAlreadyAccepted
     * @return int
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function determineNewPaperStatus(
        Episciences_Paper $newPaper,
        array             $post,
        ?bool              $reassignReviewers,
        ?bool              $isAlreadyAccepted
    ): int
    {
        $isAssignedReviewers = $reassignReviewers && $newPaper->getReviewers(null, true);

        if (isset($post['copyEditingNewVersion'])) {
            return ($newPaper->getStatus() === Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION)
                ? Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION
                : Episciences_Paper::STATUS_CE_READY_TO_PUBLISH;
        }

        if ($isAlreadyAccepted && !$isAssignedReviewers) {
            $journalSettings = Zend_Registry::get('reviewSettings');

            $allowRevision = isset($journalSettings[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION])
                && (int)$journalSettings[Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION] === 1;

            return $allowRevision
                ? Episciences_Paper::STATUS_ACCEPTED_FINAL_VERSION_SUBMITTED_WAITING_FOR_COPY_EDITORS_FORMATTING
                : Episciences_Paper::STATUS_ACCEPTED;
        }

        return $isAssignedReviewers
            ? Episciences_Paper::STATUS_OK_FOR_REVIEWING
            : Episciences_Paper::STATUS_SUBMITTED;
    }

    private function applyPasswordIfSet(Episciences_Paper $newPaper, array $post): void
    {
        if (!empty($post[self::SEARCH_DOC_STR]['paperPassword'])) {
            $newPaper->setPassword($post[self::SEARCH_DOC_STR]['paperPassword'], true);
        }
    }

    /**
     * @param Episciences_Paper $paper
     * @param Episciences_Paper $newPaper
     * @param array $post
     * @param Episciences_Comment $requestComment
     * @param array $reviewers
     * @param array $editors
     * @param array $copyEditors
     * @param array $coAuthors
     * @return void
     * @throws InvalidArgumentExceptionAlias
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws JsonException
     */
    private function postSaveProcessing(
        Episciences_Paper   $paper,
        Episciences_Paper   $newPaper,
        array               $post,
        Episciences_Comment $requestComment,
        array               $reviewers,
        array               $editors,
        array               $copyEditors,
        array               $coAuthors
    ): void
    {
        if ($newPaper->getOtherVolumes()) {
            $newPaper->saveOtherVolumes();
        }

        $repositoryProcessed = $this->processEnrichmentAndFiles($newPaper, $post);
        $answerComment = $this->createAnswerComment($paper, $newPaper, $post, $requestComment);
        $this->handleCopyEditingFiles($answerComment, $paper);

        $this->unassignPreviousVersionParticipants($paper, $post, $reviewers, $editors, $copyEditors);
        $this->updatePreviousVersionStatus($paper);

        $this->reassignParticipantsToNewVersion(
            $paper,
            $newPaper,
            $reviewers,
            $editors,
            $copyEditors,
            $coAuthors,
            $requestComment
        );

        $this->notifyManagersAndAuthor($newPaper, $requestComment, $answerComment, $coAuthors);

        $statusDetails = [self::STATUS => $newPaper->getStatus()];
        if ($requestComment->getOption('isAlreadyAccepted')) {
            $statusDetails['isAlreadyAccepted'] = true;
        }
        $newPaper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), $statusDetails);

        $redirectUrl = $paper->isOwner()
            ? $this->url(['controller' => 'paper', 'action' => 'submitted'])
            : self::buildAdminPaperUrl($newPaper->getDocid());

        if ($repositoryProcessed) {
            $this->redirectWithSuccess(
                "La nouvelle version de votre article a bien été enregistrée.",
                $redirectUrl
            );
            return;
        }

        // The warning alone: it also says that the new version is saved.
        // "Contact the journal" is for the author: the journal staff are told to update the metadata instead
        $this->_helper->FlashMessenger
            ->setNamespace(Ccsd_View_Helper_DisplayFlashMessages::MSG_WARNING)
            ->addMessage($this->view->translate(
                $paper->isOwner() ? Episciences_Submit::POST_SAVE_FAILURE_MESSAGE : Episciences_Submit::POST_SAVE_FAILURE_MESSAGE_STAFF
            ));
        $this->_helper->redirector->gotoUrl($redirectUrl);
    }

    //Post-save sub-helpers

    /**
     * @param array<string, mixed> $post
     * @return bool false when a step of the processing of the new version failed (files, linked data, authors, enrichment)
     */
    private function processEnrichmentAndFiles(Episciences_Paper $newPaper, array $post): bool
    {
        // Same decoding and processing as an initial submission
        $repositoryProcessed = Episciences_Submit::processSavedPaper($newPaper, Episciences_Submit::parseEnrichment($post));
        $this->processCoverLetterAndDD($newPaper, $post);

        return $repositoryProcessed;
    }

    /**
     * @throws Zend_File_Transfer_Exception
     */
    private function processCoverLetterAndDD(Episciences_Paper $newPaper, array $post): void
    {
        $data = [
            Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME => $post[Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? null,
            Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME => $_FILES[Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME]['name'] ?? null,
            Episciences_Submit::DD_FILE_ELEMENT_NAME => $_FILES[Episciences_Submit::DD_FILE_ELEMENT_NAME]['name'] ?? null,
            Episciences_Submit::DD_PREVIOUS_VERSION_STR => $newPaper->getLatestDataDescriptor()?->getVersion(),
        ];

        (new Episciences_Submit())->processCoverLetterAndDataDescriptor($newPaper, $data);
    }

    /**
     * @param Episciences_Paper $paper
     * @param Episciences_Paper $newPaper
     * @param array $post
     * @param Episciences_Comment $requestComment
     * @return Episciences_Comment
     */
    private function createAnswerComment(
        Episciences_Paper   $paper,
        Episciences_Paper   $newPaper,
        array               $post,
        Episciences_Comment $requestComment
    ): Episciences_Comment
    {

        $answerCommentType = !in_array(
            $requestComment->getType(),
            Episciences_CommentsManager::$_copyEditingFinalVersionRequest,
            true
        )
            ? Episciences_CommentsManager::TYPE_REVISION_ANSWER_NEW_VERSION
            : Episciences_CommentsManager::TYPE_CE_AUTHOR_FINAL_VERSION_SUBMITTED;

        $commentUid = (Episciences_Auth::isSecretary() && ($paper->getUid() !== Episciences_Auth::getUid()))
            ? $paper->getUid()
            : Episciences_Auth::getUid();

        $answerComment = new Episciences_Comment();
        $answerComment->setFilePath(REVIEW_FILES_PATH . $newPaper->getDocid() . self::COMMENTS_STR);
        $answerComment->setUid($commentUid);
        $answerComment->setMessage($post[Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? '');
        $answerComment->setParentid($requestComment->getPcid());
        $answerComment->setType($answerCommentType);
        $answerComment->setDocid($paper->getDocid());
        $answerComment->save(false, $answerComment->getUid());

        return $answerComment;
    }

    private function handleCopyEditingFiles(Episciences_Comment $answerComment, Episciences_Paper $paper): void
    {
        if (!$answerComment->isCopyEditingComment()) {
            return;
        }

        $file = $answerComment->getFile();
        if (!$file) {
            $answerComment->logComment();
            return;
        }

        $path = Episciences_PapersManager::buildDocumentPath($paper->getDocid());
        $path .= DIRECTORY_SEPARATOR
            . Episciences_CommentsManager::COPY_EDITING_SOURCES
            . DIRECTORY_SEPARATOR
            . $answerComment->getPcid()
            . DIRECTORY_SEPARATOR;

        Episciences_Tools::cpFiles((array)$file, $answerComment->getFilePath(), $path);
        $answerComment->logComment();
    }

    /**
     * @throws Zend_Exception
     * @throws Zend_Db_Adapter_Exception
     */
    private function unassignPreviousVersionParticipants(
        Episciences_Paper $paper,
        array             $post,
        array             $reviewers,
        array             $editors,
        array             $copyEditors
    ): void
    {
        if (!isset($post['copyEditingNewVersion']) && $reviewers) {
            foreach ($reviewers as $reviewer) {
                if (!$reviewer->getInvitation($paper->getDocid())) {
                    continue;
                }
                $aid = $paper->unassign($reviewer->getUid(), Episciences_User_Assignment::ROLE_REVIEWER);
                try {
                    $paper->log(
                        Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT,
                        null,
                        ['aid' => $aid, 'user' => $reviewer->toArray()]
                    );
                } catch (Zend_Db_Adapter_Exception $e) {
                    trigger_error($e->getMessage());
                }
            }
        }

        foreach ($editors as $editor) {
            $aid = $paper->unassign($editor->getUid(), Episciences_User_Assignment::ROLE_EDITOR);
            $paper->log(
                Episciences_Paper_Logger::CODE_EDITOR_UNASSIGNMENT,
                null,
                ['aid' => $aid, 'user' => $editor->toArray()]
            );
        }

        foreach ($copyEditors as $copyEditor) {
            $aid = $paper->unassign($copyEditor->getUid(), Episciences_User_Assignment::ROLE_COPY_EDITOR);
            $paper->log(
                Episciences_Paper_Logger::CODE_COPY_EDITOR_UNASSIGNMENT,
                null,
                ['aid' => $aid, 'user' => $copyEditor->toArray()]
            );
        }
    }

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws InvalidArgumentExceptionAlias
     */
    private function updatePreviousVersionStatus(Episciences_Paper $paper): void
    {
        $paper->setStatus(Episciences_Paper::STATUS_OBSOLETE);
        $paper->setVid();
        $paper->setOtherVolumes();
        $paper->setPassword();
        $paper->save();

        $paper->log(
            Episciences_Paper_Logger::CODE_STATUS,
            null,
            [self::STATUS => $paper->getStatus()]
        );
    }

    /**
     * @throws Zend_Mail_Exception
     * @throws Zend_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Db_Adapter_Exception
     */
    private function reassignParticipantsToNewVersion(
        Episciences_Paper   $paper,
        Episciences_Paper   $newPaper,
        array               $reviewers,
        array               $editors,
        array               $copyEditors,
        array               $coAuthors,
        Episciences_Comment $requestComment
    ): void
    {
        $reassignReviewers = $requestComment->getOption('reassign_reviewers');

        if ($reviewers && $reassignReviewers) {
            $sender = new Episciences_Editor();
            if (!$sender->findWithCAS($requestComment->getUid())) {
                $sender = null;
            }
            $this->reinviteReviewers($reviewers, $paper, $newPaper, $sender);
        }

        if ($editors) {
            $this->reassignPaperManagers($editors, $newPaper);
        }

        if ($copyEditors) {
            $this->reassignPaperManagers($copyEditors, $newPaper, Episciences_User_Assignment::ROLE_COPY_EDITOR);
        }

        if (!empty($coAuthors)) {
            Episciences_User_AssignmentsManager::reassignPaperCoAuthors($coAuthors, $newPaper);
        }
    }

    /**
     * @param Episciences_Paper $newPaper
     * @param Episciences_Comment $requestComment
     * @param Episciences_Comment $answerComment
     * @param array $coAuthors
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    private function notifyManagersAndAuthor(
        Episciences_Paper   $newPaper,
        Episciences_Comment $requestComment,
        Episciences_Comment $answerComment,
        array               $coAuthors
    ): void
    {
        $editors = $newPaper->getEditors(true, true);
        $copyEditors = $newPaper->getCopyEditors(true, true);

        $recipients = $editors + $copyEditors;

        Episciences_Review::checkReviewNotifications($recipients);
        unset($recipients[$newPaper->getUid()]);

        Episciences_PapersManager::keepOnlyUsersWithoutConflict($newPaper->getPaperid(), $recipients);

        if ($newPaper->isEditor($requestComment->getUid())) {
            $principalRecipient = new Episciences_User();
            $principalRecipient->find($requestComment->getUid());
        } else {
            $principalRecipient = !empty($recipients)
                ? $recipients[array_key_first($recipients)]
                : null;
        }

        $CC = $newPaper->extractCCRecipients($recipients, $principalRecipient?->getUid());

        if ($principalRecipient) {
            $paperUrl = $this->adminPaperUrl($newPaper->getDocid());
            $this->answerRevisionNotifyManager(
                    $principalRecipient,
                    $newPaper,
                    $requestComment,
                    $answerComment,
                    true,
                    [Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl],
                    $CC
            );
        } else {

            Episciences_View_Helper_Log::log(
                    'Failed to send revision notification: No valid recipients found'
            );

        }

        $this->notifyAuthorNewVersion($newPaper, $coAuthors);
    }


    /**
     * @throws Zend_Mail_Exception
     * @throws Zend_Exception
     * @throws Zend_Db_Adapter_Exception
     */
    private function notifyAuthorNewVersion(Episciences_Paper $newPaper, array $coAuthors): void
    {
        $submitter = $newPaper->getSubmitter();

        Episciences_Mail_Send::sendMailFromReview(
            $submitter,
            Episciences_Mail_TemplatesManager::TYPE_PAPER_NEW_VERSION_SUBMISSION_AUTHOR,
            [
                Episciences_Mail_Tags::TAG_PAPER_URL => $this->publicPaperUrl($newPaper->getDocid()),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $newPaper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $newPaper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $newPaper->getTitle(),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $newPaper->formatAuthorsMetadata($submitter->getLangueid(true)),
                Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME => $submitter->getFullName(),
            ],
            $newPaper,
            null,
            [],
            false,
            $coAuthors
        );
    }

    /**
     * list papers submitted by user
     * @throws Zend_Exception
     */
    public function submittedAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isXmlHttpRequest()) {

            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $dataTableColumns = [
                '0' => 'paperid',
                '1' => self::DOC_ID_STR,
                '2' => self::STATUS,
                '3' => '', // désactiver dans js/paper/submitted.js, sinon prévoir une jointure si nécessaire
                '4' => 'vid',
                '5' => 'sid',
                '6' => 'when'
            ];

            $post = $request->getParams();
            $limit = Ccsd_Tools::ifsetor($post['length'], '10');
            $offset = Ccsd_Tools::ifsetor($post['start'], '0');
            $list_search = $post['search']['value'] ?? '';
            // L'ordre est un tableau de tableaux, chaque tableau intérieur étant composé de deux éléments:
            // index de la colonne et la direction
            $requestOrder = Ccsd_Tools::ifsetor($post[self::ORDER_STR], []);

            $review = Episciences_ReviewsManager::find(RVID);
            $volumes = $review->getVolumes();
            $sections = $review->getSections();
            $settings = [
                'is' => ['uid' => Episciences_Auth::getUid()] + Episciences_PapersManager::getFiltersParams(),
                'isNot' => [self::STATUS => Episciences_Paper::NOT_LISTED_STATUS],
                'limit' => $limit,
                'offset' => $offset
            ];

            if (!empty($requestOrder)) {
                $settings[self::ORDER_STR] = Episciences_Tools::dataTableOrder($requestOrder, $dataTableColumns);
            }

            // Pour limiter le nombre de requêtes SQL

            if (!empty($volumes)) {
                $settings[self::VOLUMES_STR] = $volumes;
            }

            if (!empty($sections)) {
                $settings[self::SECTIONS_STR] = $sections;
            }

            $list_search = is_string($list_search) ? trim($list_search) : '';

            if ($list_search !== '') {
                $settings['list_search'] = $list_search;
            }

            // Le nombre total d'enregistrements, avant filtrage
            $papersCount = $review->getPapersCount($settings);
            // Le nombre total d'eregistrements, après filtrage
            $papersFiltredCount = $review->getPapersCount($settings, true);
            // La liste des articles, après filtrage
            $papers = $review->getPapers($settings, true);

            $tbody = ($papersFiltredCount > 0) ?
                $this->view->partial('partials/datatable_author_papers_list.phtml', [
                    'papers' => $papers,
                    self::VOLUMES_STR => $volumes,
                    self::SECTIONS_STR => $sections
                ]) :
                '';

            echo Episciences_Tools::getDataTableData($tbody, Episciences_Tools::dataTableDraw($post['draw'] ?? null), $papersCount, $papersFiltredCount);
        }
    }

    /**
     * reviewer ratings reports and pending invitations
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception|JsonException
     */
    public function ratingsAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $this->view->ratingStatuses = ReviewingProgress::statusesFromRequest($request->getParam('ratingStatus'));

        if ($request->isXmlHttpRequest()) {

            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $post = $request->getParams();
            $limit = Ccsd_Tools::ifsetor($post['length'], '10');
            $offset = Ccsd_Tools::ifsetor($post['start'], '0');
            $list_search = $post['search']['value'] ?? '';
            $ratingStatus = Ccsd_Tools::ifsetor($post['ratingStatus'], []);

            $settings = [
                'is' => ['rvid' => RVID] + Episciences_PapersManager::getFiltersParams(),
                'limit' => $limit,
                'offset' => $offset
            ];

            $journal = Episciences_ReviewsManager::find(RVID);
            $volumes = $journal->getVolumes();
            $sections = $journal->getSections();

            $journal->loadSettings();
            $uid = Episciences_Auth::getUid();
            $reviewer = new Episciences_Reviewer;
            $reviewer->find($uid);

            // Pour limiter le nombre de requêtes SQL
            if (!empty($volumes)) {
                $settings['volumes'] = $volumes;
            }

            if (!empty($sections)) {
                $settings['sections'] = $sections;
            }

            if (!empty($ratingStatus)) {
                $settings['ratingStatus'] = $ratingStatus;
            }

            $list_search = is_string($list_search) ? trim($list_search) : '';

            if ($list_search !== '') {
                $settings['list_search'] = $list_search;
            }

            // Total des articles assignés
            $allPapersCount = count($reviewer->getAssignedPapers($settings, true, false, false));
            // Total des articles assignés après filtrage
            $allPapersFiltredCount = count($reviewer->getAssignedPapers($settings, true, true, false));

            // Liste des articles à afficher
            $papers = $reviewer->getAssignedPapers($settings, true, true);

            /** @var Episciences_Paper $paper */
            foreach ($papers as $paper) {
                $reviewer->getReviewing($paper->getDocid());
            }

            foreach ($papers as &$paper) {
                $paper->getPreviousVersions();
            }
            unset($paper);

            $tbody = (count($papers) > 0) ?
                $this->view->partial('partials/datatable_ratings.phtml', [
                    'reviewer' => $reviewer,
                    'papers' => $papers,
                    self::VOLUMES_STR => $volumes,
                    self::SECTIONS_STR => $sections,
                    'review_deadline' => $journal->getSetting('rating_deadline'),
                    'publishedDocIds' => (new StatsQuery())->getPublishedDocIds(
                        (int)RVID,
                        array_values(array_map(static fn(Episciences_Paper $paper): int => (int)$paper->getPaperid(), $papers))
                    )
                ]) :
                '';

            echo Episciences_Tools::getDataTableData($tbody, Episciences_Tools::dataTableDraw($post['draw'] ?? null), $allPapersCount, $allPapersFiltredCount);
        }
    }

    /**
     * reviewer rating report
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function ratingAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        // From the paper management page, an editorial member may rate the paper themselves (reviewer_uid: their uid)
        // or write the rating of one of its reviewers (reviewer_uid: the reviewer)
        $paper = $this->findRatingPaper($request->getParam('id'));

        if ($paper === null) {
            return;
        }

        $rawReviewerUid = $request->getParam('reviewer_uid');
        $reviewerUid = PositiveId::from($rawReviewerUid);

        if ($reviewerUid === null && $rawReviewerUid !== null && $rawReviewerUid !== '') {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'reviewer_not_found', static::paperLogContext($paper));
            $message = $this->view->translate(self::MSG_REVIEWER_DOES_NOT_EXIST);
            $this->_helper->FlashMessenger->setNamespace(self::WARNING)->addMessage($message);
            $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $journal = Episciences_ReviewsManager::find(RVID);
        $journal->loadSettings();

        if (!$this->checkAccessToRating($journal, $paper, $reviewerUid)) {
            return;
        }

        // Check paper status
        $paperStatus = $this->checkPaperStatus($paper, ['fromAction' => 'rating']);

        if (!empty($paperStatus) && !array_key_exists('displayNotice', $paperStatus)) {
            $this->_helper->FlashMessenger->setNamespace(self::WARNING)->addMessage($paperStatus['message']);
            $this->_helper->redirector->gotoUrl($paperStatus['url']);
            return;
        }

        $this->view->paper = $paper;

        // Cover letter & comments
        $this->view->author_comments = Episciences_CommentsManager::getList(
            $paper->getDocid(),
            [
                'type' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT
            ]);

        if (
            !array_key_exists('displayNotice', $paperStatus) &&
            $journal->getSetting(Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES) &&
            $this->processRatingComments($request, $paper, $reviewerUid)
        ) {
            return;
        }

        // rating block ***********************************************************************************

        $report = $this->checkRatingProcess($paper, $reviewerUid);

        if ($this->getResponse()->isRedirect()) {
            return;
        }

        if (!$report) {
            $report = new Episciences_Rating_Report();
        }

        // The rating written for another reviewer is recorded with the uid of the user who wrote it
        $onBehalf = $report->getUid() !== Episciences_Auth::getUid();
        $report->setOnbehalf_uid($onBehalf ? Episciences_Auth::getUid() : null);

        $this->view->report = $report;
        $this->view->onbehalf = $onBehalf; // paper/rating.phtml

        $this->ratingProcessing($request, $paper, $report);

        if ($this->getResponse()->isRedirect()) {
            return;
        }

        $previousRatings = Episciences_Rating_Manager::getPreviousRatings($paper, Episciences_Auth::getUid(), Episciences_Rating_Report::STATUS_COMPLETED);
        $this->view->previousRatings = $previousRatings;
        $this->view->metadata = $paper->getDatasetsFromEnrichment();
    }

    /**
     * Paper of the current journal to rate; an unknown paper and a paper of another journal get the same answer
     * @param mixed $rawDocId docid read from the request
     * @throws Zend_Db_Statement_Exception
     */
    private function findRatingPaper(mixed $rawDocId): ?Episciences_Paper
    {
        $docId = PositiveId::from($rawDocId);
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, true, RVID);

        if ($paper instanceof Episciences_Paper) {
            return $paper;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
        $message = $this->view->translate(self::MSG_PAPER_DOES_NOT_EXIST);
        $this->_helper->FlashMessenger->setNamespace(self::WARNING)->addMessage($message);
        $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);

        return null;
    }

    /**
     * Reviewer comment sent from the rating page
     * @return bool true when the request was answered (the comment was posted)
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function processRatingComments(Zend_Controller_Request_Http $request, Episciences_Paper $paper, ?int $reviewerUid): bool
    {
        // fetch reviewers comments
        $comments = Episciences_CommentsManager::fetchReviewerAuthorCommentsByDocId($paper->getDocid());
        $this->anonymiseIfNecessaryAndFormatScreeName($comments, $paper->isOwnerOrCoAuthorOfAnyVersion());

        $this->view->comments = $comments;

        $comment_form = Episciences_CommentsManager::getForm();
        Episciences_Csrf_Helper::addSessionTokenElement($comment_form);
        $this->view->comment_form = $comment_form;

        if (!$request->isPost() || $request->getPost('postComment') === null) {
            return false;
        }

        $ratingUrl = $this->buildRatingPageUrl($paper, $reviewerUid);

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->rejectInvalidRequestToken($ratingUrl, self::EXPIRED_TOKEN_COMMENT_MESSAGE);
            return true;
        }

        if ($comment_form->isValid($request->getPost()) && $this->save_reviewer_comment($paper)) {
            $message = $this->view->translate("Votre commentaire a bien été envoyé.");
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
        } else {
            $message = $this->view->translate("Votre commentaire n'a pas pu être envoyé.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
        }

        $this->_helper->redirector->gotoUrl($ratingUrl);
        return true;
    }

    /**
     * Rating page of the paper, for the same reviewer as the current request
     */
    private function buildRatingPageUrl(Episciences_Paper $paper, ?int $reviewerUid): string
    {
        $params = ['controller' => self::CONTROLLER_NAME, 'action' => 'rating', 'id' => $paper->getDocid()];
        if ($reviewerUid !== null) {
            $params['reviewer_uid'] = $reviewerUid;
        }

        return $this->url($params);
    }

    /**
     * Check paper status and set response message and URL accordingly
     * @param Episciences_Paper $paper
     * @param array $option
     * @return array
     * @throws Zend_Exception
     */

    private function checkPaperStatus(Episciences_Paper $paper, array $option = []): array
    {

        $translator = Zend_Registry::get('Zend_Translate');
        $result = [];
        $url = $this->publicPaperUrl($paper->getDocid());
        $fromRating = isset($option['fromAction']) && $option['fromAction'] === 'rating';

        if ($fromRating) {

            $report = Episciences_Rating_Report::find($paper->getDocid(), Episciences_Auth::getUid());

            if ($report && $report->isCompleted()) {
                return $result;
            }
        }

        switch (true) {
            case $paper->isDeleted() || $paper->isRemoved():
                $authorDeleted = $paper->isDeleted();
                $msgKey = $authorDeleted
                    ? "Le document demandé a été supprimé par son auteur."
                    : "Le document demandé a été supprimé par la revue.";
                $result['message'] = $translator->translate($msgKey);
                $result['url'] = $this->url( ['controller' => 'index']);
                break;

            case $paper->isAccepted() || $paper->isCopyEditingProcessStarted() || $paper->isReadyToPublish():
                $result['message'] = $translator->translate("Cet article a déjà été accepté, il n'est plus nécessaire de le relire.");
                $result['url'] = $url;
                break;

            case $paper->isPublished():
                $result['message'] = $translator->translate("Cet article a déjà été publié, il n'est plus nécessaire de le relire.");
                $result['url'] = $url;
                break;

            case $paper->isRefused():
                $result['message'] = $translator->translate("Cet article a été refusé, il n'est plus nécessaire de le relire.");
                $result['url'] = $url;
                break;

            case $paper->isObsolete():
                $latestDocId = $paper->getLatestVersionId();
                $this->view->linkToLatestDocId = $this->publicPaperUrl($latestDocId);
                $result['displayNotice'] = true;
                break;
        }

        return $result;

    }

    /**
     * Whether the logged user may rate the paper, for themselves or for the reviewer given;
     * when they may not, the refusal is logged and the user is redirected
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function checkAccessToRating(Episciences_Review $journal, Episciences_Paper $paper, ?int $reviewerUid): bool
    {
        $refusal = RatingAccessPolicy::check($this->buildRatingAccessContext($journal, $paper, $reviewerUid));

        if ($refusal === null) {
            return true;
        }

        AccessLog::denied(AccessLog::ACCESS_REDIRECTED, $refusal->value, static::paperLogContext($paper) + ['reviewer_uid' => $reviewerUid]);

        $isAuthorRefusal = in_array($refusal, [RatingAccessRefusal::AUTHOR_OR_CO_AUTHOR, RatingAccessRefusal::TARGET_IS_AUTHOR_OR_CO_AUTHOR], true);
        [$message, $url] = match (true) {
            $isAuthorRefusal => [
                'Cet article ne peut pas être relu par son auteur',
                $this->isRatingEditorialMember($paper)
                    ? $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'list'])
                    : $this->url(['controller' => self::CONTROLLER_NAME, 'action' => self::RATINGS_ACTION]),
            ],
            $refusal === RatingAccessRefusal::PENDING_INVITATION => [
                'Vous avez été redirigé, car une invitation vous a été envoyé.',
                $this->findPendingRatingInvitationUrl($paper) ?? $this->url(['controller' => 'index']),
            ],
            default => ["Vous avez été redirigé, car vous n'êtes pas relecteur pour cet article.", $this->url(['controller' => 'index'])],
        };

        $this->_helper->FlashMessenger
            ->setNamespace($isAuthorRefusal ? self::ERROR : self::WARNING)
            ->addMessage($this->view->translate($message));
        $this->_helper->redirector->gotoUrl($url);

        return false;
    }

    /**
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function buildRatingAccessContext(Episciences_Review $journal, Episciences_Paper $paper, ?int $reviewerUid): RatingAccessContext
    {
        $uid = (int)Episciences_Auth::getUid();
        $reviewers = $paper->getReviewers([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_INACTIVE]);
        // The editorial checks only apply to a rating written from the paper management page
        $isEditorialMember = $reviewerUid !== null && $this->isRatingEditorialMember($paper);
        $targetUid = $reviewerUid !== $uid ? $reviewerUid : null;

        return new RatingAccessContext(
            loggedUid: $uid,
            requestedReviewerUid: $reviewerUid,
            isAssignedReviewer: array_key_exists($uid, $reviewers),
            isAuthorOrCoAuthor: $paper->isOwnerOrCoAuthor(),
            isEditorialMember: $isEditorialMember,
            hasEditorialPermission: $isEditorialMember && $this->buildPermissionRedirection($journal, $paper) === [],
            hasConflictOfInterest: $isEditorialMember && self::isConflictDetected($paper, $journal),
            hasPendingInvitation: $isEditorialMember && $targetUid === null && $this->findPendingRatingInvitationUrl($paper) !== null,
            isTargetAssignedReviewer: $targetUid !== null && array_key_exists($targetUid, $reviewers),
            isTargetAuthorOrCoAuthor: $targetUid !== null && ($targetUid === $paper->getUid() || $paper->isCoAuthorByUid($targetUid)),
        );
    }

    /**
     * Secretaries (with the chief editors and administrators), editors, and the editors of the paper
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    private function isRatingEditorialMember(Episciences_Paper $paper): bool
    {
        return Episciences_Auth::isAllowedToUploadPaperReport() || $paper->getEditor(Episciences_Auth::getUid());
    }

    /**
     * Invitation of the logged user to review this version of the paper, still waiting for an answer
     * @return string|null the invitation page, null when there is none
     */
    private function findPendingRatingInvitationUrl(Episciences_Paper $paper): ?string
    {
        $uid = Episciences_Auth::getUid();
        $invitations = $this->findRatingInvitations($paper);

        if (empty($invitations[$uid])) {
            return null;
        }

        $lastArrayInvitation = end($invitations[$uid]);
        $oLastInvitation = Episciences_User_InvitationsManager::find(['ID' => $lastArrayInvitation['INVITATION_ID']]);

        if (
            !$oLastInvitation instanceof Episciences_User_Invitation ||
            (int)$lastArrayInvitation['DOCID'] !== (int)$paper->getDocid() ||
            $oLastInvitation->hasExpired() ||
            $oLastInvitation->getStatus() !== Episciences_User_Invitation::STATUS_PENDING
        ) {
            return null;
        }

        return $this->url(['controller' => 'reviewer', 'action' => 'invitation', 'id' => $oLastInvitation->getId()]);
    }

    /**
     * save reviewer comment (from reviewer to contributor)
     * @param Episciences_Paper $paper
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function save_reviewer_comment(Episciences_Paper $paper): bool
    {

        // save comment to database ******************************************
        $oComment = $this->saveEpisciencesUserComment($paper);

        if (!$oComment) {
            return false;
        }

        // fetch contributor info ********************************************
        $contributor = new Episciences_User;
        $contributor->findWithCAS($paper->getUid());
        $locale = $contributor->getLangueid();
        $docId = $paper->getDocid();

        // send mail to contributor
        // paper page url
        $paper_url = $this->buildPublicPaperUrl($docId);

        $contributorTags = [
            Episciences_Mail_Tags::TAG_SENDER_EMAIL => null,
            Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => null,
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
            Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
            Episciences_Mail_Tags::TAG_COMMENT => $oComment->getMessage(),
            Episciences_Mail_Tags::TAG_COMMENT_DATE => $this->view->Date($oComment->getWhen(), $locale),
            Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url

        ];

        $attachmentFiles = [];
        if ($oComment->getFile()) {
            $attachmentFiles[$oComment->getFile()] = $oComment->getFilePath();
        }

        return
            (
                Episciences_Mail_Send::sendMailFromReview(
                    $contributor, Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_FROM_REVIEWER_TO_CONTRIBUTOR_AUTHOR_COPY,
                    $contributorTags,
                    $paper, Episciences_Auth::getUid(), $attachmentFiles, true
                ) &&
                $this->newCommentNotifyManager($paper, $oComment, $contributorTags)
            );
    }

    /**
     * Rating report shown on the page: the one of the logged user, or the one of the reviewer given
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function checkRatingProcess(Episciences_Paper $paper, ?int $reviewerUid): ?Episciences_Rating_Report
    {
        if ($reviewerUid === null) { // reviewer of the paper
            return $this->findRatingReport((int)$paper->getDocid(), (int)Episciences_Auth::getUid());
        }

        // rating by an editorial member, for themselves or for a reviewer
        return $this->reviewFromEditor($paper, $reviewerUid);
    }

    /**
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function reviewFromEditor(Episciences_Paper $paper, int $reviewerUid): ?Episciences_Rating_Report
    {
        $user = new Episciences_User();
        if (!$user->find($reviewerUid)) {
            $this->goToUrlAdministratePaper($paper, self::MSG_REVIEWER_DOES_NOT_EXIST, self::WARNING);
            return null;
        }

        if ($reviewerUid !== Episciences_Auth::getUid()) {
            $this->view->url_reviewer = $user->toArray();// paper/rating.phtml // Pour la relecture à la place
        }

        return $this->applyRating($paper, $reviewerUid);

    }

    /**
     * @param Episciences_Paper $paper
     * @param string $message
     * @param string $type
     * @param bool $report_status
     * @throws Zend_Exception
     */
    private function goToUrlAdministratePaper(Episciences_Paper $paper, string $message = '', string $type = self::ERROR, bool $report_status = false): void
    {

        $translator = Zend_Registry::get('Zend_Translate');

        $message = trim($message);

        if ('' !== $message) {
            $message = $translator->translate($message);
        }

        $this->_helper->FlashMessenger->setNamespace($type)->addMessage($message);
        $this->_helper->redirector('view', self::ADMINISTRATE_PAPER_CONTROLLER, null, [
            PREFIX_ROUTE => RVCODE,
            'id' => $paper->getDocid(),
            'is_completed' => json_encode($report_status)
        ]);
    }

    /**
     * Rating report of the reviewer; a grid not saved yet is built in memory: nothing is recorded before
     * its first save (see save_rating())
     * @throws Zend_Exception
     */
    private function applyRating(Episciences_Paper $paper, int $reviewerUid): ?Episciences_Rating_Report
    {
        $report = $this->findRatingReport((int)$paper->getDocid(), $reviewerUid);

        if ($report === null) {
            return $this->newRatingReport($paper, $reviewerUid);
        }

        if ($report->isCompleted()) {
            $this->goToUrlAdministratePaper($paper, self::MSG_REPORT_COMPLETED, self::ERROR, true);
            return null;
        }

        return $report;
    }

    /**
     * Rating report of the reviewer, built from the grid of the paper, not saved
     */
    protected function newRatingReport(Episciences_Paper $paper, int $reviewerUid): ?Episciences_Rating_Report
    {
        $grid = $paper->getGridPath();

        if (!$grid) {
            return null;
        }

        $report = new Episciences_Rating_Report();
        $report->setDocid($paper->getDocid());
        $report->setUid($reviewerUid);
        $report->loadXML($grid);

        return $report;
    }

    /**
     * Saved rating report of the reviewer, null when there is none
     */
    protected function findRatingReport(int $docId, int $reviewerUid): ?Episciences_Rating_Report
    {
        return Episciences_Rating_Report::find($docId, $reviewerUid) ?: null;
    }

    /**
     * Invitations to review the paper, by reviewer
     * @return array<int|string, list<array<string, mixed>>>
     */
    protected function findRatingInvitations(Episciences_Paper $paper): array
    {
        return $paper->getInvitations();
    }

    /**
     * Save the first rating of a reviewer: the reviewer is added to the paper (alias, assignment, status) with it,
     * once, whatever the number of saves sent at the same time. A report saved meanwhile is updated instead,
     * unless it was completed: nothing is saved then.
     * @return Episciences_Rating_Report|null the report saved, null when nothing was saved
     * @throws Throwable
     */
    private function saveFirstRating(Episciences_Rating_Report $report, Episciences_Paper $paper): ?Episciences_Rating_Report
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $db->beginTransaction();

        try {
            $status = $this->lockRatingPaper($db, $paper);
            // Read under the lock: a save sent at the same time is either finished or not started
            $stored = $this->findRatingReport((int)$paper->getDocid(), (int)$report->getUid());
            $saved = $stored !== null && $stored->isCompleted()
                ? null
                : $this->saveLockedRating($stored, $report, $paper, $status);
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        if ($saved !== null) {
            $db->commit();
            return $saved;
        }

        $db->rollBack();

        if ($stored !== null && $stored->isCompleted()) {
            $this->goToUrlAdministratePaper($paper, self::MSG_REPORT_COMPLETED, self::ERROR, true);
        }

        return null;
    }

    /**
     * Status of the paper, read on its row locked until the end of the transaction: a concurrent save
     * waits, then reads what this one added
     * @throws Zend_Db_Statement_Exception
     */
    private function lockRatingPaper(Zend_Db_Adapter_Abstract $db, Episciences_Paper $paper): int
    {
        $lockedPaper = $db->fetchRow(
            $db->select()->from(T_PAPERS, ['STATUS'])->where('DOCID = ?', (int)$paper->getDocid())->forUpdate()
        );

        return is_array($lockedPaper) && isset($lockedPaper['STATUS']) ? (int)$lockedPaper['STATUS'] : (int)$paper->getStatus();
    }

    /**
     * @param Episciences_Rating_Report|null $stored report saved meanwhile, not completed
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     */
    private function saveLockedRating(?Episciences_Rating_Report $stored, Episciences_Rating_Report $report, Episciences_Paper $paper, int $status): ?Episciences_Rating_Report
    {
        if ($stored === null) {
            $this->addRatingReviewer($paper, (int)$report->getUid(), $status);
            $target = $report;
        } else {
            $stored->setOnbehalf_uid($report->getOnbehalf_uid());
            $target = $stored;
        }

        return $this->writeRatingReport($target) ? $target : null;
    }

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function addRatingReviewer(Episciences_Paper $paper, int $reviewerUid, int $status): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $docId = (int)$paper->getDocid();

        $user = new Episciences_User();
        $user->find($reviewerUid);

        if ((int)$paper->getPaperid() !== $docId) { // new version
            if (!$user->hasAlias($docId)) {
                $previousAlias = $user->getAlias($docId, false);
                $user->createAlias($docId, $previousAlias === null ? null : (int)$previousAlias);
            }
        } elseif (!$user->hasAlias($docId)) { // first version
            $user->createAlias($docId);
        }

        if ($this->isActiveRatingReviewer($db, $docId, $reviewerUid)) {
            return;
        }

        Episciences_UsersManager::assign($reviewerUid, [
            'rvid' => RVID,
            'itemid' => $docId,
            'tmp_user' => 0,
            'item' => Episciences_User_Assignment::ITEM_PAPER,
            'roleid' => Episciences_User_Assignment::ROLE_REVIEWER,
        ]);

        $newStatus = match ($status) {
            Episciences_Paper::STATUS_SUBMITTED => Episciences_Paper::STATUS_OK_FOR_REVIEWING,
            Episciences_Paper::STATUS_REVIEWED => Episciences_Paper::STATUS_BEING_REVIEWED,
            default => null,
        };

        if ($newStatus !== null) {
            $paper->setStatus($newStatus);
            $paper->save();
            $paper->log(Episciences_Paper_Logger::CODE_STATUS, null, ['status' => $newStatus]);
        }
    }

    /**
     * Whether the latest reviewer assignment of the user to the paper is active, read in the current transaction
     */
    private function isActiveRatingReviewer(Zend_Db_Adapter_Abstract $db, int $docId, int $reviewerUid): bool
    {
        $select = $db->select()
            ->from(T_ASSIGNMENTS, ['STATUS'])
            ->where('ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('ITEMID = ?', $docId)
            ->where('ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            ->where('TMP_USER = ?', 0)
            ->where('UID = ?', $reviewerUid)
            ->order('ID DESC')
            ->limit(1);

        $assignment = $db->fetchRow($select);

        return is_array($assignment) && ($assignment['STATUS'] ?? null) === Episciences_User_Assignment::STATUS_ACTIVE;
    }

    /**
     * Upload the attached files, then save the rating report with the posted answers
     * @throws Zend_File_Transfer_Exception
     */
    private function writeRatingReport(Episciences_Rating_Report $report): bool
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        // upload attached files
        $uploads = Episciences_Tools::uploadFiles($report->getPath(), [
            $report->getAttachments(),
            'file_unique_id' => uniqid('Report_', false),
        ]);

        // process rating form and update rating grid
        $report->populate(array_merge($request->getPost(), $uploads));

        return $report->save();
    }

    /**
     * @param Zend_Controller_Request_Http $request
     * @param Episciences_Paper $paper
     * @param Episciences_Rating_Report $report
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Mail_Exception
     */
    private function ratingProcessing(Zend_Controller_Request_Http $request, Episciences_Paper $paper, Episciences_Rating_Report $report): void
    {
        if ($paper->isEditable() && !$report->isCompleted()) {

            if ($paper->isRevisionRequested()) {
                $message = $this->view->translate("Cet article est en cours de révision, il n'est plus nécessaire de le relire.");
                $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);
                return;
            }

            $rating_form = Episciences_Rating_Manager::getRatingForm($report);
            if ($rating_form) {
                $this->view->rating_form = $rating_form;
                if ($request->isPost() && ($request->getPost('submitRatingForm') !== null || $request->getPost('validateRating') !== null)) {
                    if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                        $this->keepRejectedFormInput($rating_form, $request->getPost());
                        $this->_helper->FlashMessenger
                            ->setNamespace(self::ERROR)
                            ->addMessage($this->view->translate(self::EXPIRED_TOKEN_RATING_MESSAGE));
                        return;
                    }
                    if ($rating_form->isValid($request->getPost())) {
                        $this->save_rating($report, $paper);
                    } else {
                        $message = $this->view->translate("Ce formulaire comporte des erreurs.");
                        $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                        $this->view->rating_form = $rating_form; // remove this ?
                    }
                }
            }
        }
    }

    /**
     * save reviewer rating report
     * @param Episciences_Rating_Report $report
     * @param Episciences_Paper $paper
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function save_rating(Episciences_Rating_Report $report, Episciences_Paper $paper): void
    {
        // A report never saved has no creation date: it was built from the grid when the page was opened
        if (empty($report->getCreation_date())) {
            $saved = $this->saveFirstRating($report, $paper);
        } else {
            $saved = $this->writeRatingReport($report) ? $report : null;
        }

        if ($this->getResponse()->isRedirect()) { // completed meanwhile
            return;
        }

        if ($saved !== null) {
            $message = $this->view->translate("Votre évaluation a bien été enregistrée.");
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
            $this->completedRatingSendNotification($saved, $paper);
        } else {
            AppRegistry::getMonoLogger()?->warning('Rating report not saved', ['docid' => $report->getDocid(), 'uid' => $report->getUid()]);
            $message = $this->view->translate("Votre évaluation n'a pas pu être enregistrée.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
        }

        if (Episciences_Auth::isAllowedToUploadPaperReport() || $paper->getEditor(Episciences_Auth::getUid())) {
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'administratepaper', 'action' => 'view', 'id' => $paper->getDocid()]));
        } else {
            // show the usual reviewer all his reviews
            $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);
        }

    }

    /**
     * @param Episciences_Rating_Report $report
     * @param Episciences_Paper $paper
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    private function completedRatingSendNotification(Episciences_Rating_Report $report, Episciences_Paper $paper): void
    {
        if (null !== $report->getOnbehalf_uid() && $report->getUid() !== Episciences_Auth::getUid()) { // Si la relecture est faite à la place d'un reviewer
            $user = new Episciences_User();
            $user->findWithCAS($report->getUid());

        } else { // reveiwer ou isAllowedToUploadPaperReport
            $user = Episciences_Auth::getInstance()->getIdentity();
        }

        // log report

        $this->logReport($user, $paper, $report);

        // update paper status
        $paper->ratingRefreshPaperStatus();

        // if report is completed, send mails to reviewer and editors
        if ($report->isCompleted()) {
            $locale = $user->getLangueid();

            $commonTags = [
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid()
            ];

            // send mail to reviewer *********************
            // url to rating page
            $paper_url = $this->view->url([self::CONTROLLER => self::CONTROLLER_NAME, self::ACTION => self::RATING_ACTION, 'id' => $report->getDocid()]);
            $paper_url = self::buildBaseUrl() . $paper_url;

            $reviewerTags = $commonTags + [
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $user->getUsername(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $user->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $user->getFullName(),
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                    Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
                    Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
                    Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url
                ];

            Episciences_Mail_Send::sendMailFromReview($user, Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWED_REVIEWER_COPY, $reviewerTags, $paper, Episciences_Auth::getUid(), [], false, [], null);

            // send mail to editors + notify chief editors, administrators and secretaries *********************
            $recipients = $paper->getEditors(true, true);
            Episciences_Review::checkReviewNotifications($recipients);

            // [RT#82641]
            Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);

            // url to paper administration page
            $paper_url = $this->adminPaperUrl((int)$report->getDocid());
            #git 295 : FYI
            $CC = $paper->extractCCRecipients($recipients);

            if (empty($recipients)) {
                $recipients = $CC;
                $CC = [];
            }

            /** @var Episciences_User $recipient */
            foreach ($recipients as $recipient) {

                if ($report->getUid() === $recipient->getUid()) {
                    continue;
                }

                $locale = $recipient->getLangueid();

                // rating display
                $partial = new Zend_View();
                $partial->locale = $locale;
                $partial->report = $report;
                $partial->setScriptPath(APPLICATION_PATH . '/modules/journal/views/scripts');
                $ratingDisplay = $partial->render('partials/paper_report_mail_version.phtml');
                $ratingDisplay = str_replace(chr(13) . chr(10), '', $ratingDisplay);
                //$ratingDisplay = Ccsd_Tools::clear_nl(Ccsd_Tools::br2space($ratingDisplay)); test #462

                $editorTags = $commonTags + [
                        Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $user->getScreenName(),
                        Episciences_Mail_Tags::TAG_PAPER_RATING => $ratingDisplay,
                        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $recipient->getUsername(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $recipient->getScreenName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $recipient->getFullName(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                        Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
                        Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
                        Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url
                    ];

                $attachments = [];

                // add attachments to mail
                /** @var Episciences_Rating_Criterion $criterion */
                foreach ($report->getAttachments() as $fileName) {
                    $path = $report->getPath();
                    $attachments[$fileName] = $path;
                }

                Episciences_Mail_Send::sendMailFromReview($recipient, Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWED_EDITOR_COPY, $editorTags, $paper, Episciences_Auth::getUid(), $attachments, true, $CC, null);
                // reset CC
                $CC = [];
            }
        }

    }

    /**
     * @param Episciences_User $user
     * @param Episciences_Paper $paper
     * @param Episciences_Rating_Report $report
     * @throws Zend_Db_Adapter_Exception
     */
    private function logReport(Episciences_User $user, Episciences_Paper $paper, Episciences_Rating_Report $report): void
    {
        $paper->log(
            ($report->isCompleted()) ? Episciences_Paper_Logger::CODE_REVIEWING_COMPLETED : Episciences_Paper_Logger::CODE_REVIEWING_IN_PROGRESS,
            Episciences_Auth::getUid(),
            ['user' => $user->toArray(),
                self::RATING_ACTION => $report->toArray()]);

    }

    /**
     * Supprimer le fichier joint à un rapport de relecture
     * @throws Zend_Db_Statement_Exception
     */
    public function deleteattachmentreportAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $refusal = MutationRequestGuard::checkPostWithToken($request);
        if ($refusal !== null) {
            $this->getResponse()->setHttpResponseCode($refusal->httpStatusCode());
            return;
        }

        $docid = PositiveId::from($request->getParam(self::DOC_ID_STR));
        $itemId = $request->getParam('cid');
        $uid = PositiveId::from($request->getParam('uid')); // Reviewer UID
        $file = $request->getParam('file');

        // Only a plain file name is expected: reject directory components.
        if (
            $docid === null
            || $uid === null
            || !is_string($itemId)
            || !is_string($file)
            || $file === ''
            || $file === '.'
            || $file === '..'
            || preg_match('/^[a-zA-Z0-9._-]+$/', $file) !== 1
        ) {
            $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        $paper = Episciences_PapersManager::get($docid, false, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docid]);
            $this->_helper->redirector(self::RATINGS_ACTION, self::CONTROLLER_NAME, null, [PREFIX_ROUTE => RVCODE]);
            return;
        }

        if ($paper->isDeleted() || $paper->isRemoved()) {
            AccessLog::denied(
                AccessLog::ACCESS_REDIRECTED,
                'paper_deleted_or_removed',
                static::paperLogContext($paper) + ['reviewer_uid' => $uid]
            );
            $msg = $paper->isDeleted()
                ? 'Le document demandé a été supprimé par son auteur.'
                : 'Le document demandé a été supprimé par la revue.';
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($this->view->translate($msg));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index']));
            return;
        }

        $loggedUid = (int)Episciences_Auth::getUid();
        $requestedReviewerUid = $this->attachmentRatingReviewerUid($paper, $uid, $loggedUid);
        $refusalReason = $this->attachmentDeletionRefusalReason($paper, $requestedReviewerUid);
        if ($refusalReason !== null) {
            AccessLog::denied(
                AccessLog::ACCESS_REDIRECTED,
                $refusalReason,
                static::paperLogContext($paper) + ['reviewer_uid' => $uid]
            );
            $message = $this->view->translate("Vous n'avez pas les autorisations nécessaires pour supprimer ce fichier.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            // Back to the rating page of the logged user when deletion is refused
            $this->redirect($this->buildRatingPageUrl($paper, null));
            return;
        }

        $this->removeReportAttachment($docid, $uid, $itemId, $file);

        // Back to the rating page of the same reviewer
        $this->redirect($this->buildRatingPageUrl($paper, $requestedReviewerUid));
    }

    /**
     * Reviewer uid to check the deletion with, as on the rating page:
     * their own uid when an editorial member who is not a reviewer of the paper rated it themselves,
     * null for the other own attachments (reviewer path: the user must be an assigned reviewer),
     * the reviewer uid when they manage the rating of another reviewer.
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    private function attachmentRatingReviewerUid(Episciences_Paper $paper, int $reviewerUid, int $loggedUid): ?int
    {
        if ($reviewerUid !== $loggedUid) {
            return $reviewerUid;
        }

        $reviewers = $paper->getReviewers([Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_INACTIVE]);

        return !array_key_exists($loggedUid, $reviewers) && $this->isRatingEditorialMember($paper) ? $loggedUid : null;
    }

    private function attachmentDeletionRefusalReason(Episciences_Paper $paper, ?int $requestedReviewerUid): ?string
    {
        $journal = Episciences_ReviewsManager::find(RVID);
        if (!$journal instanceof Episciences_Review) {
            return 'journal_not_found';
        }
        $journal->loadSettings();

        $policyRefusal = RatingAccessPolicy::check($this->buildRatingAccessContext($journal, $paper, $requestedReviewerUid));
        if ($policyRefusal !== null) {
            return $policyRefusal->value;
        }

        if ($requestedReviewerUid === null && self::isConflictDetected($paper, $journal)) {
            return RatingAccessRefusal::CONFLICT_OF_INTEREST->value;
        }

        return null;
    }

    private function removeReportAttachment(int $docid, int $uid, string $itemId, string $file): void
    {
        $report = $this->findRatingReport($docid, $uid);
        if ($report === null) {
            $message = $this->view->translate("Erreur lors de la suppression du fichier.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            return;
        }

        $report_path = $report->getPath() . $file;
        $id = preg_replace('/^.*?(\d+)$/', '$1', $itemId);
        /** @var Episciences_Rating_Criterion|null $criterion */
        $criterion = ($id !== null && $id !== '') ? $report->getCriterion($id) : null;

        if (
            is_file($report_path)
            && !$report->isCompleted()
            && $criterion !== null
            && $criterion->getAttachment() === $file
        ) {
            unlink($report_path);
            $criterion->setAttachment('');
            $report->save();
            $message = $this->view->translate("Le fichier a bien été supprimé.");
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);
            return;
        }

        $message = $this->view->translate("Erreur lors de la suppression du fichier.");
        $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
    }

    /**
     * remove contributor paper (done by the contributor himself)
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    public function removeAction(): void
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $docId = (int)$request->getParam('id');

        // The removal changes data: only accept the form of the paper page, with the session request token
        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $message = $this->view->translate("Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, la soumission n'a pas été supprimée. Merci de recharger cette page puis de recommencer.");
            $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl('/' . $docId);
            return;
        }

        // check paper status before removal
        $authorizedStatus = [Episciences_Paper::STATUS_SUBMITTED];

        $paper = Episciences_PapersManager::get($docId, false, RVID);

        if ($paper) {

            if (!in_array($paper->getStatus(), $authorizedStatus, true)) {
                $message = $this->view->translate("L'article ne peut pas être supprimé en raison de son statut.");
                $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'id' => $docId]));
                return;
            }

            // check that user really is paper contributor
            if (!$paper->isOwner()) {
                $message = $this->view->translate("L'article ne peut être supprimé que par son déposant.");
                $this->_helper->FlashMessenger->setNamespace(self::ERROR)->addMessage($message);
                $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'id' =>  $docId]));
                return;
            }

            // remove paper (update its status)
            $paper->setStatus(Episciences_Paper::STATUS_DELETED);
            $paper->setPassword();
            $paper->save();

            // delete all paper datasets
            Episciences_Paper_DatasetsManager::deleteByDocIdAndRepoId($paper->getDocid(), $paper->getRepoid());
            // delete all paper files
            Episciences_Paper_FilesManager::deleteByDocId($paper->getDocid());
            // delete licences
            Episciences_Paper_LicenceManager::deleteLicenceByDocId($paper->getDocid());
            //delete authors
            Episciences_Paper_AuthorsManager::deleteAuthorsByPaperId($paper->getPaperid());


            // if reviewers were assigned, remove them
            $reviewers = $paper->getReviewers(null, true);
            foreach (array_keys($reviewers) as $uid) {
                $paper->unassign($uid, Episciences_User_Assignment::ROLE_REVIEWER);
            }

            // if there were editors, remove them
            $editors = $paper->getEditors(null, true);
            foreach (array_keys($editors) as $uid) {
                $paper->unassign($uid, Episciences_User_Assignment::ROLE_EDITOR);
            }

            // success message ***************************************************************
            $message = $this->view->translate("L'article a bien été supprimé.");
            $this->_helper->FlashMessenger->setNamespace(self::SUCCESS)->addMessage($message);

            // Contributor info
            /** @var  $contributor Episciences_User */
            $contributor = Episciences_Auth::getUser();
            $aLocale = $contributor->getLangueid();

            $commonTags = [
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocId(),
                Episciences_Mail_Tags::TAG_CONTRIBUTOR_FULL_NAME => $contributor->getFullName()
            ];

            $authorTags = $commonTags + [
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($aLocale, true),
                    Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($aLocale),
                    Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $aLocale)
                ];

            // send mail to contributor - successful removal ***********************************

            Episciences_Mail_Send::sendMailFromReview($contributor, Episciences_Mail_TemplatesManager::TYPE_PAPER_DELETED_AUTHOR_COPY, $authorTags, $paper);

            // send mail to editors - warn paper editors that the paper was removed *************************
            // En fonction des paramètres de la revue, notifier les administrateurs, rédacteurs en chef et les secrétaires de rédaction
            $this->paperStatusChangedNotifyManagers($paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_DELETED_EDITOR_COPY, null, $commonTags);

            // send mail to reviewers (if any) **********************************************
            foreach ($reviewers as $reviewer) {
                $rLocale = $reviewer->getLangueid();
                $rTags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($rLocale, true),
                    Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($rLocale),
                    Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $rLocale)
                ];

                Episciences_Mail_Send::sendMailFromReview($reviewer, Episciences_Mail_TemplatesManager::TYPE_PAPER_DELETED_REVIEWER_COPY, $commonTags + $rTags, $paper);
            }

        }

        // redirect *******************************
        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'submitted']));
    }

    /**
     * Retourne l'ID de l'article dans sa dernière version
     * @throws Zend_Exception
     */
    public function ajaxgetlastpaperidAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Translate $translator */
        $translator = Zend_Registry::get('Zend_Translate');
        $defaultController = Episciences_Auth::isAllowedToManagePaper()
            ? self::ADMINISTRATE_PAPER_CONTROLLER
            : self::CONTROLLER_NAME;

        if (!$request->isPost()) {
            $this->sendPaperLookupJson(405, [
                self::DOC_ID_STR => 0,
                self::CONTROLLER => $defaultController,
                'error' => $translator->translate('Méthode non autorisée'),
            ]);
            return;
        }

        $docId = PositiveId::from($request->getPost('id'));
        $rawFrom = $request->getPost('from');
        $origin = ($rawFrom === null || is_string($rawFrom))
            ? PaperLookupOrigin::tryFrom($rawFrom ?? '')
            : null;

        if ($docId === null || $origin === null) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->sendPaperLookupJson(404, [
                self::DOC_ID_STR => 0,
                self::CONTROLLER => $defaultController,
                'error' => $translator->translate(self::MSG_PAPER_DOES_NOT_EXIST),
            ]);
            return;
        }

        $this->resolveLastPaperForOrigin($docId, $origin, $defaultController, $translator);
    }

    private function resolveLastPaperForOrigin(
        int $docId,
        PaperLookupOrigin $origin,
        string $defaultController,
        Zend_Translate $translator,
    ): void {
        try {
            $paper = Episciences_PapersManager::get($docId, false, RVID);
            $lastPaper = ($paper instanceof Episciences_Paper && $paper->getRvid() === RVID)
                ? Episciences_PapersManager::getLastPaper((int)$paper->getPaperid(), true, RVID)
                : null;

            if (
                !$paper instanceof Episciences_Paper
                || !$lastPaper instanceof Episciences_Paper
                || $lastPaper->getRvid() !== RVID
            ) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
                $this->sendPaperLookupJson(404, [
                    self::DOC_ID_STR => 0,
                    self::CONTROLLER => $defaultController,
                    'error' => $translator->translate(self::MSG_PAPER_DOES_NOT_EXIST),
                ]);
                return;
            }

            if (!PaperLookupAccessPolicy::isAllowed($this->buildPaperLookupContext($origin, $paper, $lastPaper))) {
                AccessLog::denied(
                    AccessLog::NOT_FOUND_MASKED,
                    'paper_lookup_not_allowed',
                    static::paperLogContext($paper)
                );
                $this->sendPaperLookupJson(404, [
                    self::DOC_ID_STR => 0,
                    self::CONTROLLER => $defaultController,
                    'error' => $translator->translate(self::MSG_PAPER_DOES_NOT_EXIST),
                ]);
                return;
            }

            $controller = $origin === PaperLookupOrigin::MY_SUBMISSIONS
                ? self::CONTROLLER_NAME
                : ((Episciences_Auth::isAllowedToManagePaper() || Episciences_Auth::isCopyEditor())
                    ? self::ADMINISTRATE_PAPER_CONTROLLER
                    : self::CONTROLLER_NAME);

            $this->sendPaperLookupJson(200, [
                self::DOC_ID_STR => (int)$lastPaper->getDocid(),
                self::CONTROLLER => $controller,
            ]);
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
            $this->sendPaperLookupJson(500, [
                self::DOC_ID_STR => 0,
                self::CONTROLLER => $defaultController,
                'error' => $translator->translate("Une erreur interne s'est produite, veuillez recommencer."),
            ]);
        }
    }

    private function buildPaperLookupContext(
        PaperLookupOrigin $origin,
        Episciences_Paper $paper,
        Episciences_Paper $lastPaper,
    ): PaperLookupContext {
        $review = Episciences_ReviewsManager::find(RVID);
        if ($review instanceof Episciences_Review) {
            $review->loadSettings();
        }

        $uid = (int)Episciences_Auth::getUid();
        $isAssignedToPaper = (bool)$paper->getEditor($uid)
            || (bool)$paper->getCopyEditor($uid)
            || (bool)$lastPaper->getEditor($uid)
            || (bool)$lastPaper->getCopyEditor($uid);

        return new PaperLookupContext(
            origin: $origin,
            isOwnerOrCoAuthor: $paper->isOwnerOrCoAuthor() || $lastPaper->isOwnerOrCoAuthor(),
            canManageEveryPaper: EditorialScope::managesEveryPaper($review instanceof Episciences_Review ? $review : null),
            isAssignedToPaper: $isAssignedToPaper,
            hasDeclaredConflict: $review instanceof Episciences_Review && self::hasDeclaredPaperConflict($paper, $review),
        );
    }

    private static function hasDeclaredPaperConflict(Episciences_Paper $paper, Episciences_Review $review): bool
    {
        if (!(bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED)) {
            return false;
        }

        if (Episciences_Auth::isRoot()) {
            return false;
        }

        $declared = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'];
        if ($paper->checkConflictResponse((int)Episciences_Auth::getUid()) === $declared) {
            return true;
        }

        $originalIdentity = Episciences_Auth::getOriginalIdentity();
        if (
            $originalIdentity !== null
            && !$originalIdentity->isRoot()
            && !$originalIdentity->hasOnlyAdministratorRole()
            && $paper->checkConflictResponse((int)$originalIdentity->getUid()) === $declared
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, int|string> $payload
     */
    private function sendPaperLookupJson(int $status, array $payload): void
    {
        $this->getResponse()
            ->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'application/json', true);
        try {
            echo json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
        }
    }

    /**
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function continuepublicationprocessAction(): void
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $this->_helper->layout->disableLayout();

        $errors = [];
        $message = '';
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $doAction = (bool)$request->getPost('doaction'); // 1 ==> true
        // L'id du document
        $docId = PositiveId::from($request->get('docid'));

        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->getResponse()->setHttpResponseCode(404);
            $this->_helper->viewRenderer->setNoRender();
            return;
        }

        // Restoring an abandoned publication process is a secretary action
        // on an abandoned paper of another author in the current journal.
        $refusal = PaperEditAccessPolicy::checkContinuePublicationProcess($this->buildPaperEditContext($paper));
        if ($refusal !== null) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusal->value, static::paperLogContext($paper));
            $this->getResponse()->setHttpResponseCode(403);
            $this->_helper->viewRenderer->setNoRender();
            return;
        }

        if ($request->isPost() && $request->getPost('docid') && $doAction) {// confirmation de l'action
            if ($this->rejectInvalidPublicationProcessToken($request, $translator)) {
                return;
            }

            $this->getResponse()->setHeader('Content-Type', 'application/json', true);
            $this->_helper->viewRenderer->setNoRender();

            // Initialisation
            $lastStatus = $paper->getStatus();

            try {

                $lastStatus = $paper->loadLastAbandonActionDetail();

                /* Pour des raisons de cohérence,
                 *l’abandon du processus de publication entraînera la suppression de toutes
                 *les invitations en cours et les relectures inachevées.
                 * Pour cela, un artcile dans l'un des états ci-dessous est rénitialisé à l'état SOUMIS
                */
                $ignoreStatus = [Episciences_Paper::STATUS_OK_FOR_REVIEWING, Episciences_Paper::STATUS_BEING_REVIEWED];

                $lastStatus = !in_array($lastStatus, $ignoreStatus, true) ? $lastStatus : Episciences_Paper::STATUS_SUBMITTED;

                // Logger l'action
                $logAction = $paper->log(
                    Episciences_Paper_Logger::CODE_CONTINUE_PUBLICATION_PROCESS,
                    Episciences_Auth::getUid(),
                    [
                        'lastStatus' => $lastStatus
                    ]
                );

            } catch (Zend_Exception $e) {
                $logAction = false;
                AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE, 'context' => 'publication-process']);
            }

            if (!$logAction) {

                $error = mb_strtoupper(Episciences_Paper_Logger::CODE_CONTINUE_PUBLICATION_PROCESS);
                $error .= '_ERROR';
                $error .= '<br>';
                $error .= $translator->translate("Une erreur s'est produite pendant l'enregistrement de vos modifications.");

                echo json_encode(['error' => $error]);

            } else {
                $this->continuePublication($paper, $lastStatus);
                echo json_encode(true);
            }

            return;
        }

        $messagePanel = "Vous êtes sur le point de reprendre le processus de publication de cet article.<br><span class='alert-info'>L'auteur a bien été informé qu'il ne pourra plus reprendre le processus de publication de son article et que cette décision est définitive.</span>";

        $this->view->message = $this->buildAlertMessage($message, $messagePanel);
        $this->view->errors = $errors;
        $this->view->docid = $paper->getDocid();

        $this->render('abandonpublicationprocess');
    }

    /**
     * @param Episciences_Paper $paper
     * @param int $lastStatus
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function continuePublication(Episciences_Paper $paper, int $lastStatus): void
    {
        $recipients = [];
        // Changer le status de l'article
        $paper
            ->setStatus($lastStatus)
            ->save();
        $paper->log(Episciences_Paper_Logger::CODE_RESTORATION_OF_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()]);

        // Mail à l'auteur
        $author = new Episciences_User;
        $author->findWithCAS($paper->getUid());

        $this->informRecipient($author, $paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_CONTINUE_PUBLICATION_AUTHOR_COPY);

        $recipients = $this->getAllEditors($paper);
        Episciences_Review::checkReviewNotifications($recipients);
        Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);

        $CC = $paper->extractCCRecipients($recipients);

        if (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        /** @var Episciences_User $editor */
        foreach ($recipients as $recipient) {
            $this->informRecipient($recipient, $paper, Episciences_Mail_TemplatesManager::TYPE_PAPER_CONTINUE_PUBLICATION_EDITOR_COPY, $lastStatus, $CC);
            //reset $CC
            $CC = [];
        }
    }

    /**
     * @param Episciences_User $recipient
     * @param Episciences_Paper $paper
     * @param string $templateType
     * @param int $lastStatus
     * @param array $CC
     * @return bool
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function informRecipient(Episciences_User $recipient, Episciences_Paper $paper, string $templateType, int $lastStatus = 0, array $CC = []): bool
    {

        if ($recipient->getUid() === $paper->getUid()) { // send mail to author
            return $this->informContributor($paper, $templateType);
        }

        $translator = Zend_Registry::get('Zend_Translate');
        $locale = $recipient->getLangueid();
        $docId = $paper->getDocid();

        $tags = [
            Episciences_Mail_Tags::TAG_PAPER_URL => $this->adminPaperUrl($docId),
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
            Episciences_Mail_Tags::TAG_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paper->getSubmission_date(), $locale),
            Episciences_Mail_Tags::TAG_ACTION_DATE => Episciences_View_Helper_Date::Date(Zend_Date::now()->toString('dd-MM-yyy'), $locale),
            Episciences_Mail_Tags::TAG_ACTION_TIME => Zend_Date::now()->get(Zend_Date::TIME_MEDIUM),
        ];

        $lastStatusLabel =
            in_array($lastStatus, Episciences_Paper::STATUS_CODES) ?
                $translator->translate(Episciences_Paper::$_statusLabel[$lastStatus]) :
                $translator->translate('undefined_status');

        $tags[Episciences_Mail_Tags::TAG_LAST_STATUS] = $lastStatusLabel;

        return Episciences_Mail_Send::sendMailFromReview($recipient, $templateType, $tags, $paper, null, [], false, $CC);
    }

    /**
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function abandonpublicationprocessAction(): void
    {

        $translator = Zend_Registry::get('Zend_Translate');

        $this->_helper->layout->disableLayout();

        $errors = [];
        $message = '';
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $doAction = (bool)$request->getPost('doaction'); // 1 ==> true
        // L'id du document
        $rawDocId = (!$doAction) ? $request->get('docid') : $request->getPost('docid');
        $docId = PositiveId::from($rawDocId);

        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->getResponse()->setHttpResponseCode(404);
            $this->_helper->viewRenderer->setNoRender();
            return;
        }

        // Same conditions as the abandon button display, within the current journal.
        $refusal = PaperEditAccessPolicy::checkAbandonPublicationProcess($this->buildPaperEditContext($paper));
        if ($refusal !== null) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusal->value, static::paperLogContext($paper));
            $this->getResponse()->setHttpResponseCode(403);
            $this->_helper->viewRenderer->setNoRender();
            return;
        }

        if ($request->isPost() && $request->getPost('docid') && $doAction) {// confirmation de l'action
            if ($this->rejectInvalidPublicationProcessToken($request, $translator)) {
                return;
            }

            $this->getResponse()->setHeader('Content-Type', 'application/json', true);
            $this->_helper->viewRenderer->setNoRender();

            $lastStatus = (int)$paper->getStatus();

            // Logger l'action
            $logAction = $paper->log(
                Episciences_Paper_Logger::CODE_ABANDON_PUBLICATION_PROCESS,
                Episciences_Auth::getUid(),
                [
                    'lastStatus' => $lastStatus
                ]
            );

            if (!$logAction) {

                $error = mb_strtoupper(Episciences_Paper_Logger::CODE_ABANDON_PUBLICATION_PROCESS);
                $error .= '_ERROR';
                $error .= '<br>';
                $error .= $translator->translate("Une erreur s'est produite pendant l'enregistrement de vos modifications.");

                echo json_encode(['error' => $error]);

            } else {

                $this->applyAbandon($paper, $lastStatus);
                echo json_encode(true);
            }

            return;

        }

        // Message de confirmation
        if ($paper->getUid() === Episciences_Auth::getUid()) {
            $messagePanel = $translator->translate("Attention, si vous décidez de poursuivre l'abandon, il ne vous sera plus possible de soumettre cet article dans cette revue. L'abandon est définitif.");
        } else {
            $messagePanel = $translator->translate("Vous êtes sur le point d’abandonner le processus de publication de cet article.");
        }

        $this->view->message = $this->buildAlertMessage($message, $messagePanel);
        $this->view->errors = $errors;
        $this->view->docid = $paper->getDocid();
    }

    private function rejectInvalidPublicationProcessToken(
        Zend_Controller_Request_Http $request,
        Zend_Translate $translator
    ): bool {
        if (Episciences_Csrf_Helper::validateRequestToken($request)) {
            return false;
        }

        // the failure is logged by the helper
        $this->getResponse()
            ->setHttpResponseCode(403)
            ->setHeader('Content-Type', 'application/json', true);
        $this->_helper->viewRenderer->setNoRender();
        echo Zend_Json::encode(['error' => $translator->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE)]);

        return true;
    }

    /**
     * @param Episciences_Paper $paper
     * @param int $lastStatus
     * @throws InvalidArgumentExceptionAlias
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function applyAbandon(Episciences_Paper $paper, int $lastStatus): void
    {
        // with cas data
        $recipients = $this->getAllEditors($paper) + $this->getAllCopyEditors($paper);

        $editorsTemplateKey = !empty($recipients) ?
            Episciences_Mail_TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_EDITOR_COPY :
            Episciences_Mail_TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_NO_ASSIGNED_EDITORS;

        $authorTemplateKey = ($paper->getUid() === Episciences_Auth::getUid()) ?
            Episciences_Mail_TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_BY_AUTHOR_AUTHOR_COPY :
            Episciences_Mail_TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_AUTHOR_COPY;

        $invitationsStatus = [Episciences_User_Assignment::STATUS_PENDING, Episciences_User_Assignment::STATUS_ACTIVE];

        $this->removeInvitations($paper, $invitationsStatus);

        // Changer le status de l'article
        $paper
            ->setStatus(Episciences_Paper::STATUS_ABANDONED)
            ->save();
        $paper->log(Episciences_Paper_Logger::CODE_STATUS, Episciences_Auth::getUid(), ['status' => $paper->getStatus()]);

        // Mail à l'auteur
        $author = new Episciences_User;
        $author->findWithCAS($paper->getUid());

        $this->informRecipient($author, $paper, $authorTemplateKey);

        Episciences_Review::checkReviewNotifications($recipients);
        Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);

        $CC = $paper->extractCCRecipients($recipients);

        if (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        /** @var Episciences_User $recipient */
        foreach ($recipients as $recipient) {
            $this->informRecipient($recipient, $paper, $editorsTemplateKey, $lastStatus, $CC);
            //reset $CC
            $CC = [];
        }
    }

    /**
     * Annule les invitations
     * @param Episciences_Paper $paper
     * @param array $invitationsStatus
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function removeInvitations(Episciences_Paper $paper, array $invitationsStatus): void
    {
        /** @var $invitationsByStatus [] */
        $invitationsByStatus = $paper->getInvitations($invitationsStatus, true);

        /** @var  $invitations [] */
        foreach ($invitationsByStatus as $invitations) {
            foreach ($invitations as $invitation) {
                /** @var Episciences_User_Assignment $assignment */
                $assignment = Episciences_User_AssignmentsManager::findById($invitation['ASSIGNMENT_ID']);
                /** @var Episciences_User $user */
                $user = $assignment->getAssignedUser();

                if (!$user) {
                    trigger_error('Erreur: Impossible de trouver le relecteur ( UID = ' . $assignment->getUid() . ' )', E_USER_ERROR);
                } else if ($this->applyRemoving($paper, $assignment, $user)) {

                    $locale = $user->getLangueid();

                    $tags = [
                        Episciences_Mail_Tags::TAG_PAPER_URL => self::buildPublicPaperUrl($paper->getDocid()), // La page de l'article
                        Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocId(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                        Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
                        Episciences_Mail_Tags::TAG_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paper->getSubmission_date(), $locale),
                        Episciences_Mail_Tags::TAG_ACTION_DATE => Episciences_View_Helper_Date::Date(Zend_Date::now()->toString('dd-MM-yyy'), $locale),
                        Episciences_Mail_Tags::TAG_ACTION_TIME => Zend_Date::now()->get(Zend_Date::TIME_MEDIUM)
                    ];

                    // Envoi de mail au relecteur
                    Episciences_Mail_Send::sendMailFromReview($user, Episciences_Mail_TemplatesManager::TYPE_PAPER_ABANDON_PUBLICATION_REVIEWER_REMOVAL, $tags, $paper);
                }
            }
        }
    }

    /**
     * @param Episciences_Paper $paper
     * @param Episciences_User_Assignment $assignment
     * @param Episciences_User $reviewer
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     */
    private function applyRemoving(Episciences_Paper $paper, Episciences_User_Assignment $assignment, Episciences_User $reviewer): bool
    {
        $isRemoved = false;

        // Pour les comptes temporaires aussi
        $reviewingStatus = 0;

        if ($reviewer->isReviewer()) {
            /** @var Episciences_Reviewer $reviewer */
            /** @var Episciences_Reviewer_Reviewing $reviewing */
            $reviewing = $reviewer->getReviewing($paper->getDocid());
            $reviewingStatus = $reviewing->getStatus();
        }

        // get invitation
        // findById() returns false when the invitation does not exist
        /** @var Episciences_User_Invitation|null $invitation */
        $invitation = Episciences_User_InvitationsManager::findById($assignment->getInvitation_id()) ?: null;

        if ($reviewingStatus !== Episciences_Reviewer_Reviewing::STATUS_COMPLETE) { // On garde les relectures déjà terminées

            // cancel the invitation and the assignment
            $nAssignment = Episciences_User_AssignmentsManager::cancelReviewerAssignment($assignment, $invitation);

            // logger la suppression de relecteur

            $log = $paper->log(
                Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT,
                null,
                ['aid' => $nAssignment->getId(),
                    'invitation_id' => $invitation?->getId(),
                    'tmp_user' => $nAssignment->isTmp_user(),
                    'uid' => $nAssignment->getUid(),
                    'user' => $reviewer->toArray()
                ]
            );


            if (!$log) {
                $msg = 'Le log de la suppression du relecteur ( UID = ';
                $msg .= $nAssignment->getUid();
                $msg .= ')';
                $msg .= ' n\'a pas pu être enregistré pour l\'article( DOCID = ';
                $msg .= $paper->getDocid();
                $msg .= ' )';
                trigger_error($msg, E_USER_WARNING);
            }

            $isRemoved = true;
        }

        return $isRemoved;
    }

    /**
     * Met à jour les métadonnées d'un article
     */
    public function updaterecorddataAction(): void
    {

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if ($request) {
            if (!$request instanceof Zend_Controller_Request_Http || !$request->isPost()) {
                $this->getResponse()->setHttpResponseCode(405);
                return;
            }

            if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                // the failure is logged by the helper; updateMetaData.js displays the message of an error answer
                $this->getResponse()
                    ->setHttpResponseCode(403)
                    ->setHeader('Content-Type', 'application/json', true)
                    ->setBody(Zend_Json::encode([
                        'error' => true,
                        'message' => $this->view->translate(self::EXPIRED_TOKEN_METADATA_MESSAGE),
                    ]));
                return;
            }

            $docId = PositiveId::from($request->getPost('docid'));
            $result = 0;
            $jsonResult = [];

            try {
                $paper = $docId === null ? false : Episciences_PapersManager::get($docId, false, RVID);

                if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
                    AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
                    $this->getResponse()->setHttpResponseCode(404);
                    return;
                }

                // Refreshing the record metadata is reserved to the contributor and editorial staff without conflict.
                $editRefusal = $this->paperContributorOrEditorialRefusal($paper);
                if ($editRefusal !== null) {
                    AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $editRefusal->value, static::paperLogContext($paper));
                    $this->getResponse()->setHttpResponseCode(403);
                    return;
                }

                // asked for by the user: the HAL TEI is read again, not taken from the cache
                $result = Episciences_PapersManager::updateRecordData($paper, $failedSteps, true, recordSource: $recordSource);

                if ($failedSteps !== []) {
                    // The record is updated, but not all of its data: told, to try again
                    $message = Episciences_PapersManager::RECORD_UPDATE_FAILURE_MESSAGE;
                    $jsonResult['warning'] = true;
                } elseif ($recordSource !== null) {
                    // The repository is unavailable: told that the record comes from its fallback source
                    $message = Episciences_PapersManager::RECORD_FROM_FALLBACK_MESSAGE;
                    $jsonResult['warning'] = true;
                } elseif ($result !== 0) {
                    $message = "Les métadonnées de cet article ont bien été mises à jour.";
                } else {
                    $message = 'Les métadonnées de cet article sont à jour.';
                }

                // update index and notify even if nothing changed &
                $this->indexAndCOARNotify($paper);

            } catch (Exception $e) {
                // The repository and its fallback source do not answer: nothing changed, to try again later
                $message = match (true) {
                    $e instanceof Ccsd_Error && $e->getMessage() === Ccsd_Error::RECORD_WITHDRAWN_CODE => Episciences_PapersManager::RECORD_WITHDRAWN_MESSAGE,
                    $e instanceof Ccsd_Error && Ccsd_Oai_Client::isTransientFailure($e) => Episciences_PapersManager::REPOSITORY_UNAVAILABLE_MESSAGE,
                    default => "Une erreur interne s'est produite, veuillez recommencer.",
                };
                $jsonResult['error'] = true;
                AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
            }

            $message = $this->view->translate($message);

            $jsonResult['affectedRows'] = $result;
            $jsonResult['message'] = $message;

            echo json_encode($jsonResult);

        }

    }

    /**
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     */
    public function contactrequestAction(): void
    {
        $this->_helper->layout->disableLayout();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $id = $request->getParam('id');
        $oComment = new Episciences_Comment;
        $oComment->find($id);

        $paper = Episciences_PapersManager::get($oComment->getDocid(), false);

        if ($this->refuseUnlessAllowedToAnswer($paper)) {
            return;
        }

        $form = Episciences_CommentsManager::answerRevisionForm('contactRequest');
        $form->setAction($this->url(['controller' => 'paper', 'action' => 'saveanswer', 'docid' => $oComment->getDocid(), 'pcid' => $oComment->getPcid()]));
        $form->addElement('hidden', 'type', [
            'id' => 'hidden-id-' . $id,
            'value' => Episciences_CommentsManager::TYPE_REVISION_CONTACT_COMMENT
        ]);
        $this->view->form = $form;
        $this->view->comment = $oComment->toArray();
        $this->render('answerrequest');
    }


    /**
     * Handle author to editor communication for paper view
     * Uses AuthorEditorCommunicationService for business logic
     */
    private function handleAuthorToEditorCommunication(Episciences_Paper $paper, Episciences_Review $review): void
    {
        $service = new Episciences_Paper_AuthorEditorCommunicationService($paper, $review);

        $authorToEditorForm = null;
        $authorToEditorComments = [];
        $assignedEditors = [];
        $authorReplyForms = [];

        if (Episciences_Auth::isLogged() && $paper->isOwnerOrCoAuthor()) {
            $assignedEditors = $service->getAssignedEditors();

            if ($service->canAuthorContactEditors()) {
                $authCallback = fn() => Episciences_Auth::isLogged() && $paper->isOwnerOrCoAuthor();

                //Handle form submissions (main message or reply) via trait
                $this->handleCommunicationSubmission($paper, $service, $authCallback, 'paper');

                // Load comments
                $authorToEditorComments = $service->loadComments();

                // Generate main form if not a POST submission
                $postData = $this->getRequest()->getPost();
                if (!isset($postData['postComment'])) {
                    $authorToEditorForm = $service->createMainForm();
                }

                // Create reply forms for rendering
                if (!empty($authorToEditorComments)) {
                    $authorReplyForms = $service->createAuthorReplyForms($authorToEditorComments);
                }
            }
        }

        // Pass to view
        $this->view->authorToEditorForm = $authorToEditorForm;
        $this->view->authorToEditorComments = $authorToEditorComments;
        $this->view->authorReplyForms = $authorReplyForms;
        $this->view->editors = $assignedEditors;
        $this->view->isAuthor = $paper->isOwner();
    }

    /**
     * CSL-JSON export of a paper of the journal, restricted to the users allowed to see it
     * (same rule as the paper page); answers 404 with an empty list otherwise.
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function cslAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $docId = $this->getRequest()->getParam('id');
        $paper = is_numeric($docId) ? $this->findPaper((int)$docId) : null;
        $response = $this->getResponse();
        $response->setHeader('Content-Type', 'application/json; charset=UTF-8', true);

        if (!$paper || $paper->isDeleted() || $paper->isRemoved() || $this->isRestrictedAccess($paper)) {
            $response->setHttpResponseCode(404);
            $response->setBody('[]');
            return;
        }

        $response->setBody($this->getCsl($paper));
    }

    /**
     * Answer a form rejected by Episciences_Csrf_Helper::validateRequestToken(), which has logged the failure.
     * @param string $message untranslated message saying what was not saved
     */
    private function rejectInvalidRequestToken(string $redirectUrl, string $message): void
    {
        $this->_helper->FlashMessenger
            ->setNamespace(self::ERROR)
            ->addMessage($this->view->translate($message));
        $this->_helper->redirector->gotoUrl($redirectUrl);
    }

    /**
     * Display again what was typed in a form rejected for its request token, with a valid token:
     * the posted one would be rejected again.
     * @param array<string, mixed> $post
     */
    private function keepRejectedFormInput(Zend_Form $form, array $post): void
    {
        $form->populate($post);
        $form->getElement('csrf_token')?->setValue(Episciences_Csrf_Helper::getSessionToken());
    }

    /**
     * Paper of the current journal
     * @throws Zend_Db_Statement_Exception
     */
    protected function findPaper(int $docId): ?Episciences_Paper
    {
        return Episciences_PapersManager::get($docId, false, RVID) ?: null;
    }

    /**
     * Current journal, with its settings
     */
    protected function findJournal(): ?Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find(RVID);

        if (!$journal) {
            return null;
        }

        $journal->loadSettings();
        return $journal;
    }

    protected function getCsl(Episciences_Paper $paper): string
    {
        return \Episciences\Paper\Export::getCsl($paper->getDocid());
    }

    private function anonymiseIfNecessaryAndFormatScreeName(array &$comments, $isOwner): void
    {
        $formName = $this->view->translate('comité éditorial');
        foreach ($comments as &$comment) {
            $type = (int)$comment['TYPE'];

            if ($type === Episciences_CommentsManager::TYPE_INFO_REQUEST ||
                $type === Episciences_CommentsManager::TYPE_INFO_ANSWER
            ) {
                $formName = $this->view->translate('relecteur') . ' ' . $comment['ALIAS'];
            }

            if ((int)$comment['UID'] === Episciences_Auth::getUid()) {
                $formName .= ' : ' . $this->view->translate('vous');
            } elseif (Episciences_Auth::isSecretary() || Episciences_Auth::isEditor()) {

                if (!$isOwner) { // Never show Screen Name to the paper's submitter and co-authors
                    $formName .= ' : ' . $this->view->escape($comment['SCREEN_NAME']);
                }
            }

            $comment['SCREEN_NAME'] = $formName;
        }
    }

    /**
     * mail to all editors assigned to the article and, depending on the journal's settings, editors, administrators and editorial secretaries
     *
     * @param Episciences_Comment $answer
     * @param Episciences_Comment $request
     * @param Episciences_Paper $currentPaper
     * @param array $recipients
     * @param bool $forceLoading
     * @return void
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */

    private function handleManagerNotifications(Episciences_Comment $answer,
                                                Episciences_Comment $request,
                                                Episciences_Paper   $currentPaper,
                                                array               $recipients = [],
                                                bool                $forceLoading = false): void
    {


        if ($forceLoading) {
            $recipients = $currentPaper->getEditors(true, true);
        }

        Episciences_Review::checkReviewNotifications($recipients);
        unset($recipients[$currentPaper->getUid()]);
        Episciences_PapersManager::keepOnlyUsersWithoutConflict($currentPaper->getPaperid(), $recipients);

        $principalRecipient = $this->determinePrincipalRecipient($currentPaper, $request, $recipients);

        $ccRecipients = $currentPaper->extractCCRecipients(
                $recipients,
                $principalRecipient?->getUid()
        );

        if (null === $principalRecipient) {
            Episciences_View_Helper_Log::log('Failed to send revision notification: No valid recipients found'
            );

            return;
        }

        $paperUrl = self::buildAdminPaperUrl($currentPaper->getDocid());
        $this->answerRevisionNotifyManager(
                $principalRecipient,
                $currentPaper,
                $request,
                $answer,
                true,
                [Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl],
                $ccRecipients
        );

    }

    /**
     *
     * @param Episciences_Paper $currentPaper
     * @param Episciences_Comment $request
     * @param array $recipients
     * @return Episciences_User|null
     * @throws Zend_Db_Statement_Exception
     */

    private function determinePrincipalRecipient(Episciences_Paper $currentPaper, Episciences_Comment $request, array $recipients): ?Episciences_User
    {
        // initiator of the request
        if ($currentPaper->isEditor($request->getUid())) {
            $revisionInitiator = new Episciences_User();
            $revisionInitiator->find($request->getUid());
            return $revisionInitiator;
        }

        // take the first valid recipient from the list
        if (!empty($recipients)) {
            // reset() is often more efficient and easier to read than "array_key_first()" + array access.
            return reset($recipients);
        }

        return null;
    }


    public function savemasterfileAction(): void
    {
        // Disable layout & view rendering
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $this->getResponse()->setHeader('Content-Type', 'application/json; charset=utf-8', true);

        $result = ['success' => false];

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            $this->jsonEncodedResult($result);
            return;
        }

        if (!$request->isPost()) {
            $this->getResponse()->setHttpResponseCode(405);
            $this->jsonEncodedResult($result);
            return;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            $result['message'] = $this->view->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE);
            $this->jsonEncodedResult($result);
            return;
        }

        $rawDocId = $request->getPost('docid');
        if ($rawDocId === null || $rawDocId === '') {
            $rawDocId = $request->getParam('docid');
        }
        $docId = PositiveId::from($rawDocId);

        if ($docId === null) {
            $this->getResponse()->setHttpResponseCode(400);
            $this->jsonEncodedResult($result);
            return;
        }

        try {
            $paper = Episciences_PapersManager::get($docId, false, RVID);
        } catch (Zend_Db_Statement_Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
            $this->getResponse()->setHttpResponseCode(500);
            $this->jsonEncodedResult($result);
            return;
        }

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->getResponse()->setHttpResponseCode(404);
            $this->jsonEncodedResult($result);
            return;
        }

        $refusal = PaperEditAccessPolicy::checkMasterFileEdit($this->buildPaperEditContext($paper));
        if ($refusal !== null || !$paper->isEligibleForMasterFileChoice()) {
            AccessLog::denied(
                AccessLog::HTTP_FORBIDDEN,
                $refusal !== null ? $refusal->value : 'master_file_not_eligible',
                static::paperLogContext($paper)
            );
            $this->getResponse()->setHttpResponseCode(403);
            $this->jsonEncodedResult($result);
            return;
        }

        if ($paper->isTmp()) {
            $this->jsonEncodedResult($this->saveTemporaryVersionManuscript($paper, $request->getPost('master-file')));
            return;
        }

        // Retrieve the requested new master file ID
        $currentMasterFileId = PositiveId::from($request->getPost('master-file'));

        if ($currentMasterFileId === null) {
            $this->getResponse()->setHttpResponseCode(400);
            $this->jsonEncodedResult($result);
            return;
        }

        $targetFile  = Episciences_Paper_FilesManager::findById($currentMasterFileId);

        if (!$targetFile || (int)$targetFile->getDocId() !== (int)$paper->getDocid()) {
            AccessLog::denied(
                AccessLog::NOT_FOUND_MASKED,
                'file_not_in_paper',
                static::paperLogContext($paper) + ['file_id' => $currentMasterFileId]
            );
            $this->getResponse()->setHttpResponseCode(404);
            $this->jsonEncodedResult($result);
            return;
        }

        // Check if the master file is already the active one
        $previousMasterFile = Episciences_Paper_FilesManager::getMainFile($paper->getDocid(), true);

        if ($previousMasterFile && $previousMasterFile->getId() === $targetFile->getId()) {
            // Page opened before the choice was made: nothing to change, the request is satisfied
            $result['success'] = true;
            $result['targetId'] = $targetFile->getId();
            $this->jsonEncodedResult($result);
            return;
        }

        if ($previousMasterFile){
            $previousMasterFile->setIsMain();
            $previousMasterFile->save();
        }

        $targetFile->setIsMain(true);
        $result['success'] = $targetFile->save() > 0;
        $result['targetId'] = $targetFile->getId();
        $result['isJsonDocumentUpdated'] = false;

        try {
            $isUpdated = $paper->updateNestedJsonDocument('$.database.current.mainPdfUrl', $paper->getMainPaperUrl());
            $result['isJsonDocumentUpdated'] = $isUpdated;
        } catch (Exception $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
        }

        $this->jsonEncodedResult($result);
    }

    /**
     * The main PDF URL of the JSON document is left alone: a temporary version has none (see getMainPaperUrl())
     *
     * @param mixed $fileName posted name of the file
     * @return array{success: bool, targetId?: string}
     */
    private function saveTemporaryVersionManuscript(Episciences_Paper $paper, mixed $fileName): array
    {
        if (!is_string($fileName) || $fileName === '') {
            $this->getResponse()->setHttpResponseCode(400);
            return ['success' => false];
        }

        $directory = Episciences_PapersManager::buildDocumentPath((int)$paper->getPaperid()) . '/tmp';

        try {
            $isDesignated = (new ManuscriptDesignation())->designate($paper, $fileName, $directory);
        } catch (RuntimeException $e) {
            AppRegistry::getMonoLogger()?->error($e->getMessage(), ['docid' => $paper->getDocid(), 'exception' => $e]);
            $this->getResponse()->setHttpResponseCode(500);
            return ['success' => false];
        }

        if (!$isDesignated) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'file_not_in_paper', static::paperLogContext($paper));
            $this->getResponse()->setHttpResponseCode(404);
            return ['success' => false];
        }

        return ['success' => true, 'targetId' => $fileName];
    }

    private function jsonEncodedResult(array $result): void
    {

        try {
            echo json_encode($result, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            trigger_error($e->getMessage(), E_USER_WARNING);
            echo Zend_Json::encode($result);
        }
    }
}
