<?php

declare(strict_types=1);

use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Paper\CoiManagementContext;
use Episciences\Paper\CoiManagementPolicy;
use Episciences\Paper\CoiManagementRefusal;
use Episciences\Security\AccessLog;

require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';


class CoiController extends PaperDefaultController
{
    /** Untranslated message of a conflict of interest declaration rejected for its request token */
    private const EXPIRED_TOKEN_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre déclaration n'a pas été enregistrée. Votre réponse a été conservée, merci de la valider à nouveau.";

    /**
     * @throws JsonException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    public function reportAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $rawId = $request->getPost('id');
        if ($rawId === null || $rawId === '') {
            $rawId = $request->getParam('id');
        }
        $docId = PositiveId::from($rawId);
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, true, RVID);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->getResponse()->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $loggedUid = (int)Episciences_Auth::getUid();
        $declarationRefusal = CoiManagementPolicy::checkDeclaration(
            $paper->isDeleted() || $paper->isRemoved(),
            $paper->isOwnerOrCoAuthor()
        );
        if ($declarationRefusal !== null) {
            $this->redirectDeclarationRefusal($declarationRefusal, $paper);
            return;
        }

        $post = $request->getPost();
        $checkConflictResponse = $paper->checkConflictResponse($loggedUid);
        $controller = self::PUBLIC_PAPER_CONTROLLER;

        if (self::isConflictDetected($paper)) {

            $form = Episciences_Paper_ConflictsManager::getCoiForm();

            if ($checkConflictResponse === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {

                if (array_key_exists('coiReport', $post) && $request->isPost()) {
                    // a failure is logged by the helper; the form is shown again with the answer and a valid token
                    if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                        $form->setDefaults(array_diff_key($post, ['csrf_token' => true]));
                        $this->addErrorFlashMessage(self::EXPIRED_TOKEN_MESSAGE);
                    } elseif (in_array($post['coiReport'], Episciences_Paper_Conflict::AVAILABLE_ANSWER, true) && $form->isValid($post)) {
                        $this->conflictProcessing($post, $paper);
                        return;
                    } else {
                        $form->setDefaults(array_diff_key($post, ['csrf_token' => true]));
                        $this->addErrorFlashMessage("Ce formulaire comporte des erreurs.");
                    }
                }

                // the page has its own main heading; a paper with an invalid record has no XML
                if ($paper->getXml()) {
                    $paper->setXslt($paper->getXml(), 'full_paper', ['titleTag' => 'h2']);
                }
                $this->view->paper = $paper;
                $this->view->form = $form;
                $this->view->metadata = $paper->getDatasetsFromEnrichment();
                return;
            }

        } else {
            $controller = self::ADMINISTRATE_PAPER_CONTROLLER;
        }

        $this->_helper->redirector->gotoUrl($this->url(['controller' => $controller, 'action' => 'view', 'id' => $paper->getDocid()]));
    }

    private function redirectDeclarationRefusal(CoiManagementRefusal $refusal, Episciences_Paper $paper): void
    {
        AccessLog::denied(AccessLog::ACCESS_REDIRECTED, $refusal->value, static::paperLogContext($paper));

        if ($refusal === CoiManagementRefusal::DELETED_OR_REMOVED) {
            $message = $paper->isDeleted()
                ? 'Le document demandé a été supprimé par son auteur.'
                : 'Le document demandé a été supprimé par la revue.';
            $this->addErrorFlashMessage($message);
            $target = Episciences_Auth::isSecretary() ? 'list' : 'assigned';
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => $target]));
            return;
        }

        $this->_helper->redirector->gotoUrl($this->url(['controller' => self::PUBLIC_PAPER_CONTROLLER, 'action' => 'view', 'id' => $paper->getDocid()]));
    }

    /**
     * Save reported conflict
     * @param array<string, mixed> $post
     * @param Episciences_Paper $paper
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    private function conflictProcessing(array $post, Episciences_Paper $paper): void
    {
        $docId = $paper->getDocid();
        $coiReport = is_string($post['coiReport'] ?? null) ? $post['coiReport'] : '';
        if (!in_array($coiReport, Episciences_Paper_Conflict::AVAILABLE_ANSWER, true)) {
            $this->_helper->redirector->gotoUrl($this->url(['controller' => self::PUBLIC_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]));
            return;
        }
        $message = is_string($post['message'] ?? null) ? $post['message'] : '';

        if ($message !== '') {

            $message = trim($message);
            $htmlPurifier = new Episciences_HTMLPurifier([
                'HTML.AllowedElements' => ['p', 'b', 'u', 'i', 'a', 'strong', 'em', 'span']
            ]);

            $decodedMessage = html_entity_decode($message);
            $message = $htmlPurifier->purifyHtml($decodedMessage);

        }

        $loggedUid = Episciences_Auth::getUid();
        $url = $this->url(['controller' => self::PUBLIC_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]);

        if ($coiReport !== Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {

            $conflict = new Episciences_Paper_Conflict([
                'by' => $loggedUid,
                'paper_id' => $paper->getPaperid(),
                'answer' => $coiReport,
                'message' => $message
            ]);

            $latestInsertId = $conflict->save();

            if ($latestInsertId < 1) {
                $message = sprintf("<strong>%s</strong>", $this->view->translate("Votre réponse n'a pas pu être enregistrée."));
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);

            } else {

                $conflict->setCid($latestInsertId);

                try {
                    $conflict->setDate();

                } catch (Exception $e) {
                    AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
                }

                $details = ['user' => ['fullname' => Episciences_Auth::getFullName()], 'conflict' => $conflict->toArray()];
                $paper->log(Episciences_Paper_Logger::CODE_COI_REPORTED, $loggedUid, $details);

                // When an editor / copy editor is assigned, if he/she declares a COI => un-assign him/her.
                $url = $this->publicPaperUrl($docId);

                // This unassignment triggers the a notification email to all editors in chief and secretaries
                $ccRecipients = [];
                Episciences_Review::checkReviewNotifications($ccRecipients);

                Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $ccRecipients);


                if ($coiReport === Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes']) {

                    if ($paper->getEditor($loggedUid)) {
                        $this->unssignUser($paper, [$loggedUid], $url, Episciences_User_Assignment::ROLE_EDITOR, null, $ccRecipients);
                    }

                    if ($paper->getCopyEditor($loggedUid)) {
                        $this->unssignUser($paper, [$loggedUid], $url, Episciences_User_Assignment::ROLE_COPY_EDITOR, null, $ccRecipients);
                    }

                    // Get remaining editors (excluding the declarant) to determine if this was the last editor
                    $remainingEditors = array_filter(
                        $paper->getEditors(true, true),
                        static fn($editor) => (int)$editor->getUid() !== (int)$loggedUid
                    );

                    $isLastEditor = empty($remainingEditors);

                    // Base tags for COI emails
                    $coiTags = [
                        Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle(),
                        Episciences_Mail_Tags::TAG_PAPER_URL => $url,
                        Episciences_Mail_Tags::TAG_COI_EDITOR_FULL_NAME => Episciences_Auth::getFullName(),
                    ];

                    $translator = Zend_Registry::get('Zend_Translate');

                    // Always notify every editor-in-chief (including the declarant if they hold that role)
                    $chiefEditors = Episciences_Review::getChiefEditors();
                    foreach ($chiefEditors as $chiefEditor) {
                        $recipientLangueId = $chiefEditor->getLangueid() ?? 'en';
                        $coiTags[Episciences_Mail_Tags::TAG_COI_LAST_EDITOR_MESSAGE] = $isLastEditor
                            ? $translator->translate('paper_coi_last_editor_warning', $recipientLangueId)
                            : '';

                        Episciences_Mail_Send::sendMailFromReview(
                            $chiefEditor,
                            Episciences_Mail_TemplatesManager::TYPE_PAPER_COI_UNASSIGN_CHIEF_EDITOR_COPY,
                            $coiTags,
                            $paper
                        );
                    }

                    // Notify other assigned editors (if any)
                    foreach ($remainingEditors as $editor) {
                        Episciences_Mail_Send::sendMailFromReview(
                            $editor,
                            Episciences_Mail_TemplatesManager::TYPE_PAPER_COI_UNASSIGN_OTHER_EDITORS_COPY,
                            $coiTags,
                            $paper
                        );
                    }
                }
            }
            if ($coiReport === Episciences_Paper_Conflict::AVAILABLE_ANSWER['no']) {
                $url = $this->url(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'view', 'id' => $docId]);
            }

            $message = sprintf("<strong>%s</strong>", $this->view->translate("Votre réponse à bien été enregistrée."));
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);

        }

        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * delete conflict
     * @return void
     */
    public function deleteAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $this->_helper->viewRenderer->setNoRender();
        $this->_helper->getHelper('layout')->disableLayout();

        if (!$request->isPost()) {
            $this->sendDeleteJsonError(405, 'Méthode non autorisée');
            return;
        }

        if (!Episciences_Auth::isSecretary()) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, CoiManagementRefusal::NOT_SECRETARY->value);
            $this->sendDeleteJsonError(403, "Vous n'avez pas les droits suffisants pour effectuer cette action.");
            return;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->sendDeleteJsonError(403, Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE);
            return;
        }

        $id = PositiveId::from($request->getPost('conflictId'));
        $docId = PositiveId::from($request->getPost('docId'));
        if ($id === null || $docId === null) {
            $this->sendDeleteJsonError(400, 'Une erreur est survenue.');
            return;
        }

        // get() is scoped to the current journal (RVID)
        $paper = Episciences_PapersManager::get($docId, false, RVID);
        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->sendDeleteJsonError(404, 'Le document demandé n’existe pas.');
            return;
        }

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $refusal = CoiManagementPolicy::checkDeletion(new CoiManagementContext(
            true,
            $paper->isDeleted() || $paper->isRemoved(),
            $paper->isOwnerOrCoAuthor(),
            self::isConflictDetected($paper, $review)
        ));
        if ($refusal !== null) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, $refusal->value, static::paperLogContext($paper));
            $this->sendDeleteJsonError(403, self::deleteRefusalMessage($refusal, $paper));
            return;
        }

        $this->executeConflictDelete($id, $paper);
    }

    private function executeConflictDelete(int $id, Episciences_Paper $paper): void
    {
        $docId = (int)$paper->getDocid();
        $currentConflict = Episciences_Paper_ConflictsManager::findById($id);
        if ($currentConflict === null || (int)$currentConflict->getPaperId() !== (int)$paper->getPaperid()) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'conflict_not_in_paper', ['docid' => $docId, 'cid' => $id]);
            $this->sendDeleteJsonError(404, 'La suppression a échoué.');
            return;
        }

        $respond = false;
        try {
            $respond = Episciences_Paper_ConflictsManager::deleteByIdAndPaperId($id, $paper->getPaperid());
            if ($respond) {
                $details = [
                    'user' => ['fullname' => Episciences_Auth::getFullName()],
                    'conflict' => $currentConflict->toArray(),
                    'docid' => $docId,
                ];
                $paper->log(Episciences_Paper_Logger::CODE_COI_REVERTED, Episciences_Auth::getUid(), $details);
            }
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE]);
        }

        echo $respond;
    }

    private function sendDeleteJsonError(int $status, string $message): void
    {
        $this->getResponse()
            ->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode(['message' => $this->view->translate($message)]);
    }

    private static function deleteRefusalMessage(CoiManagementRefusal $refusal, Episciences_Paper $paper): string
    {
        return match ($refusal) {
            CoiManagementRefusal::NOT_SECRETARY => "Vous n'avez pas les droits suffisants pour effectuer cette action.",
            CoiManagementRefusal::DELETED_OR_REMOVED => $paper->isDeleted()
                ? 'Le document demandé a été supprimé par son auteur.'
                : 'Le document demandé a été supprimé par la revue.',
            CoiManagementRefusal::OWN_SUBMISSION => 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.',
            CoiManagementRefusal::CONFLICT_OF_INTEREST => "Vous ne pouvez pas modifier cet article, car vous avez déclaré un conflit d'intérêts avec cette soumission.",
        };
    }
}
