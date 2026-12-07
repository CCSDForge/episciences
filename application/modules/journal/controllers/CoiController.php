<?php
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

        $docId = (int)(!$request->getPost('id') ? $request->getParam('id') : $request->getPost('id'));

        $paper = Episciences_PapersManager::get($docId);

        // check if paper exists
        if (!$paper || $paper->getRvid() !== RVID) {
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $post = $request->getPost();

        $loggedUid = Episciences_Auth::getUid();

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
                    } elseif ($form->isValid($post)) {
                        $this->conflictProcessing($post, $paper);
                        return;
                    } else {
                        $form->setDefaults($post);
                        $this->addErrorFlashMessage("Ce formulaire comporte des erreurs.");
                    }
                }

                $this->view->paper = $paper;
                $this->view->form = $form;
                return;
            }

        } else {
            $controller = self::ADMINISTRATE_PAPER_CONTROLLER;
        }

        $this->_helper->redirector->gotoUrl($this->url(['controller' => $controller, 'action' => 'view', 'id' => $paper->getDocid()]));
        $this->view->metadata = $paper->getDatasetsFromEnrichment();
    }

    /**
     * Save reported conflict
     * @param array $post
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
        $coiReport = $post['coiReport'];
        $message = $post['message'];

        if ((isset($post['message'])) && ($post['message'] !== '')) {

            $message = trim($post['message']);
            $htmlPurifier = new Episciences_HTMLPurifier([
                'HTML.AllowedElements' => ['p', 'b', 'u', 'i', 'a', 'strong', 'em', 'span']
            ]);

            $decodedMessage = html_entity_decode($message);
            $message = $htmlPurifier->purifyHtml($decodedMessage);

        }

        $loggedUid = Episciences_Auth::getUid();
        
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
                    trigger_error($e->getMessage(), E_USER_ERROR);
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

        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'view', 'id' => $docId ]));
    }

    /**
     * delete conflict
     * @return void
     */
    public function deleteAction(): void
    {

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (Episciences_Auth::isSecretary() && $request->isXmlHttpRequest() && $request->isPost()) {
            // A failure is logged by the helper
            if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                $this->_helper->viewRenderer->setNoRender();
                $this->_helper->getHelper('layout')->disableLayout();
                $this->getResponse()
                    ->setHttpResponseCode(403)
                    ->setHeader('Content-Type', 'application/json', true);
                echo Zend_Json::encode(['message' => $this->view->translate(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE)]);
                return;
            }

            $id = (int)$request->getPost('conflictId');
            $docId = (int)$request->getPost('docId');

            $respond = false;

            try {

                // get() is scoped to the current journal (RVID)
                $paper = Episciences_PapersManager::get($docId, false, RVID);

                if ($paper instanceof Episciences_Paper) {
                    $currentConflict = Episciences_Paper_ConflictsManager::findById($id);
                    $respond = Episciences_Paper_ConflictsManager::deleteByIdAndPaperId($id, $paper->getPaperid());
                }

                if ($respond) {

                    $details = ['user' => [
                        'fullname' => Episciences_Auth::getFullName()
                    ],
                        'conflict' => $currentConflict ? $currentConflict->toArray() : [],
                        'docid' => $paper->getDocid()
                    ];

                    $paper->log(Episciences_Paper_Logger::CODE_COI_REVERTED, Episciences_Auth::getUid(), $details);
                }


            } catch (Exception $e) {
                trigger_error($e->getMessage());

            }

            $this->_helper->viewRenderer->setNoRender();
            $this->_helper->getHelper('layout')->disableLayout();
            echo $respond;

        } elseif ($request->isXmlHttpRequest()) {
            $this->_helper->viewRenderer->setNoRender();
            $this->_helper->getHelper('layout')->disableLayout();
            echo false;

        } else {
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');

        }

    }
}
