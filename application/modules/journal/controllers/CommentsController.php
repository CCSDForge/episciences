<?php

use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Security\AccessLog;
use Episciences\Upload\SafeFileName;

include_once APPLICATION_PATH . '/modules/journal/controllers/PaperController.php';

/**
 * Class CommentsController
 */
class CommentsController extends PaperController
{
    /** Untranslated message of a cover letter form rejected for its request token */
    private const COVER_LETTER_EXPIRED_TOKEN_MESSAGE = "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre lettre d'accompagnement n'a pas été enregistrée. Le texte saisi a été conservé, merci de sélectionner à nouveau votre fichier, le cas échéant, puis de valider le formulaire.";
    /**
     * Remove a file comment
     * Security: Requires POST method with CSRF token
     */
    public function removefilecommentAction(): void
    {

        $this->_helper->getHelper('layout')->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        // SECURITY FIX: Require POST method with CSRF token
        if (!$this->getRequest()->isPost()) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Invalid request method."));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'action' => 'index']));
            return;
        }

        // Verify CSRF token using Zend_Form_Element_Hash via helper
        $csrfTokenName = $this->getRequest()->getPost('csrf_token_name');
        if (empty($csrfTokenName)) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Invalid or expired security token. Please try again."));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'action' => 'index']));
            return;
        }

        // Get the sanitized element name (same logic as in Helper)
        $elementName = preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $csrfTokenName);
        $csrfTokenValue = $this->getRequest()->getPost($elementName);

        if (!Episciences_Csrf_Helper::validateToken($csrfTokenName, $csrfTokenValue)) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Invalid or expired security token. Please try again."));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'action' => 'index']));
            return;
        }

        $docid = (int)$this->getRequest()->getParam('docid');
        $pcid = (int)$this->getRequest()->getParam('pcid');
        $file = $this->getRequest()->getParam('file');

        // SECURITY FIX: Validate filename format (alphanumeric, dots, dashes, underscores only)
        if (!is_string($file) || $file === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Invalid filename."));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index', 'action' => 'index']));
            return;
        }

        try {
            $paper = Episciences_PapersManager::get($docid, false, RVID);
        } catch (Zend_Db_Statement_Exception $e) {
            trigger_error($e->getMessage());
            $paper = null;
        }

        if (!$paper) {
            return;
        }

        $controllerName = 'paper';

        if (
            Episciences_Auth::isAllowedToManagePaper() &&
            $paper->getUid() !== Episciences_Auth::getUid()
        ) {
            $controllerName = 'administratepaper';
        }

        $url = $this->url(['controller' => $controllerName, 'action' => 'view', 'id' => $paper->getLatestVersionId() ]);
        $comment = new Episciences_Comment();

        try {
            if (null === $comment->find($pcid)) {
                $message = $this->view->translate("Le commentaire demandé n’existe pas.");
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                $this->_helper->redirector->gotoUrl($url);
                return;
            }
        } catch (Zend_Json_Exception $e) {
            trigger_error($e->getMessage());
            return;
        }


        // The files live in the directory of the paper the comment belongs to, not in the one named by the request
        if ($comment->getDocid() !== $docid) {
            $message = $this->view->translate("Le commentaire demandé n’existe pas.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        if ($comment->getUid() !== Episciences_Auth::getUid()) {
            $message = $this->view->translate("Vous n'avez pas les autorisations nécessaires pour supprimer ce fichier.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($url);
            return;
        }


        if ($comment->getType() === Episciences_CommentsManager::TYPE_REVISION_ANSWER_TMP_VERSION) {
            $message = $this->view->translate("Ce fichier est attaché à la version temporaire, vous ne pouvez donc pas le supprimer.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        // Special handling for author-editor communication (both directions)
        $isAuthorEditorCommunication = in_array($comment->getType(), [
            Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR,
            Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR
        ], true);

        if ($isAuthorEditorCommunication) {
            // If a specific file is provided, delete only that file (not the entire comment)
            if ($file !== '0') {
                $isJson = Episciences_Tools::isJson($comment->getFile());

                try {
                    $jFiles = $isJson ? json_decode($comment->getFile(), true, 512, JSON_THROW_ON_ERROR) : (array)$comment->getFile();
                    $jFiles = array_filter($jFiles); // Remove empty values
                } catch (JsonException $e) {
                    trigger_error($e->getMessage());
                    $jFiles = [];
                }

                $dir = $docid . '/comments/';
                $comment_path = REVIEW_FILES_PATH . $dir . $file;

                if (!$this->validateFileDeletePermission($file, $jFiles, $comment_path, $url)) {
                    return;
                }

                $is_file = is_file($comment_path);

                if ($is_file) {
                    $key = array_search($file, $jFiles, true);
                    if ($key !== false) {
                        unset($jFiles[$key]);
                    }
                    $jFiles === [] ? $comment->setFile(null) : $comment->setFile(json_encode($jFiles));
                    unlink($comment_path);

                    // Save the comment (this updates the file field)
                    // Both types are excluded in Comment._excludedCommentsTypes to avoid double-log on message creation
                    //  create the log manually for file removal
                    $comment->save(true);

                    if ($comment->getType() === Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR) {
                        // Get editors and co-authors for the log (same style as normal message)
                        $editorsNotified = [];
                        $coAuthorsNotified = [];
                        try {
                            $editors = $paper->getEditors(true, true);
                            foreach ($editors as $editor) {
                                $editorsNotified[] = [
                                    'uid' => $editor->getUid(),
                                    'email' => $editor->getEmail(),
                                    'fullname' => $editor->getFullName()
                                ];
                            }
                            $coAuthors = $paper->getCoAuthors();
                            foreach ($coAuthors as $coAuthor) {
                                $coAuthorsNotified[] = [
                                    'uid' => $coAuthor->getUid(),
                                    'email' => $coAuthor->getEmail(),
                                    'fullname' => $coAuthor->getFullName()
                                ];
                            }
                        } catch (Zend_Db_Statement_Exception $e) {
                            trigger_error('Error fetching recipients for log: ' . $e->getMessage());
                        }

                        $paper->log(
                            Episciences_Paper_Logger::CODE_PAPER_COMMENT_FROM_AUTHOR_TO_EDITOR,
                            Episciences_Auth::getUid(),
                            [
                                'user' => Episciences_Auth::getUser()->toArray(),
                                'comment' => $comment->toArray(),
                                'file_removed' => $file,
                                'editors_notified' => $editorsNotified,
                                'co_authors_notified' => $coAuthorsNotified
                            ]
                        );
                    } elseif ($comment->getType() === Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR) {
                        // Get author, co-authors and other editors for the log (same style as normal message)
                        $author = new Episciences_User();
                        $author->findWithCAS($paper->getUid());
                        $recipient = [
                            'uid' => $author->getUid(),
                            'email' => $author->getEmail(),
                            'fullname' => $author->getFullName()
                        ];

                        $coAuthorsNotified = [];
                        $editorsNotified = [];
                        try {
                            $coAuthors = $paper->getCoAuthors();
                            foreach ($coAuthors as $coAuthor) {
                                $coAuthorsNotified[] = [
                                    'uid' => $coAuthor->getUid(),
                                    'email' => $coAuthor->getEmail(),
                                    'fullname' => $coAuthor->getFullName()
                                ];
                            }
                            $editors = $paper->getEditors(true, true);
                            unset($editors[Episciences_Auth::getUid()]);
                            foreach ($editors as $editor) {
                                $editorsNotified[] = [
                                    'uid' => $editor->getUid(),
                                    'email' => $editor->getEmail(),
                                    'fullname' => $editor->getFullName()
                                ];
                            }
                        } catch (Zend_Db_Statement_Exception $e) {
                            trigger_error('Error fetching recipients for log: ' . $e->getMessage());
                        }

                        $paper->log(
                            Episciences_Paper_Logger::CODE_PAPER_COMMENT_FROM_EDITOR_TO_AUTHOR,
                            Episciences_Auth::getUid(),
                            [
                                'user' => Episciences_Auth::getUser()->toArray(),
                                'comment' => $comment->toArray(),
                                'file_removed' => $file,
                                'recipient' => $recipient,
                                'co_authors_notified' => $coAuthorsNotified,
                                'editors_notified' => $editorsNotified
                            ]
                        );
                    }

                    $message = $this->view->translate("Le fichier attaché a bien été supprimé.");
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage($message);
                } else {
                    $message = $this->view->translate("Impossible de supprimer le fichier : élément introuvable.");
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }

                $this->_helper->redirector->gotoUrl($url);
                return;
            }

            // No file specified - nothing to delete, redirect back
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        // Default behavior: delete only the specified file (for other comment types)
        $isJson = Episciences_Tools::isJson($comment->getFile());

        try {
            $jFiles = $isJson ? json_decode($comment->getFile(), true, 512, JSON_THROW_ON_ERROR) : (array)$comment->getFile();
        } catch (JsonException $e) {
            trigger_error($e->getMessage());
            $jFiles = [];
        }

        if ($comment->isCopyEditingComment()) {
            $dir = $comment->getDocid();
            $dir .= DIRECTORY_SEPARATOR;
            $dir .= Episciences_CommentsManager::COPY_EDITING_SOURCES;
            $dir .= DIRECTORY_SEPARATOR;
            $dir .= $comment->getPcid();
            $dir .= DIRECTORY_SEPARATOR;
        } else {
            $dir = $docid . '/comments/';
        }

        $comment_path = REVIEW_FILES_PATH . $dir . $file;

        if (!$this->validateFileDeletePermission($file, $jFiles, $comment_path, $url)) {
            return;
        }

        $is_file = is_file($comment_path);
        if ($file && $is_file) {//note that is_file() returns false if the parent directory doesn't have +x set for you

            $key = array_search($file, $jFiles, true);
            if ($key !== false) {
                unset($jFiles[$key]);
            }
            empty($jFiles) ? $comment->setFile(null) : $comment->setFile(json_encode($jFiles));
            unlink($comment_path);
            $comment->save(true);
            $message = $this->view->translate("Le fichier attaché a bien été supprimé.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage($message);

        } else {
            $message = $this->view->translate("Impossible de supprimer le fichier : élément introuvable.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        }

        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * Edition of the cover letter of a paper
     */
    public function editcommentAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $coverLetter = $this->findCoverLetter($request->getParam('pcid'));

        if ($coverLetter === null || !$this->checkAccess($coverLetter['paper'])) {
            return;
        }

        ['comment' => $oldComment, 'paper' => $paper] = $coverLetter;
        $url = $this->buildCoverLetterReturnUrl($paper);

        if (in_array($paper->getStatus(), $paper::$_noEditableStatus, true)) {
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        // Defined before the try so it is still set if the form build throws below.
        $form = null;
        try {
            $form = Episciences_CommentsManager::getEditAuthorCommentForm($oldComment);
            if ($request->isPost()) {
                if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                    $this->rejectCoverLetterRequestToken($form, $request->getPost());
                } elseif ($form->isValid($request->getPost())) {
                    $this->updateCoverLetter($paper, $oldComment, $form->getValues(), $url);
                    return;
                }
            }
        } catch (Zend_Form_Exception|Zend_Exception  $e) {
            AppRegistry::getMonoLogger()?->critical($e->getMessage());
        }


        $this->view->edit_comment_form = $form;
    }

    /**
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_File_Transfer_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Json_Exception
     */
    public function addcommentAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $paper = $this->findCoverLetterPaper($request->getParam('docid'));

        if ($paper === null || !$this->checkAccess($paper)) {
            return;
        }

        $url = $this->buildCoverLetterReturnUrl($paper);

        if (in_array($paper->getStatus(), $paper::$_noEditableStatus, true)) {
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        $author_comments = Episciences_CommentsManager::getList(
            $paper->getDocid(),
            [
                'type' => Episciences_CommentsManager::TYPE_AUTHOR_COMMENT
            ]);

        if ($author_comments) {
            return;
        }

        $form = Episciences_CommentsManager::getEditAuthorCommentForm();

        if ($request->isPost()) {
            if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
                $this->rejectCoverLetterRequestToken($form, $request->getPost());
            } elseif ($form->isValid($request->getPost())) {

                $formValues = $form->getValues();

                $coverLetter = [
                    "message" => $formValues[Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? '',
                    "attachedFile" => $formValues[Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME] ?? null
                ];

                $this->answerCoverLetterSave($paper, Episciences_CommentsManager::saveCoverLetter($paper, $coverLetter), $url);
                return;
            }
        }

        $this->view->form = $form;
    }

    /**
     * The cover letter is edited by the author of the paper, and by the secretaries
     * (administrator, editor-in-chief, secretary) without conflict of interest with the paper.
     * Otherwise the user is redirected and false is returned.
     */
    private function checkAccess(Episciences_Paper $paper): bool
    {
        if ($paper->isOwner() || (Episciences_Auth::isSecretary() && !self::isConflictDetected($paper))) {
            return true;
        }

        AccessLog::denied(AccessLog::ACCESS_REDIRECTED, 'not_comment_author', self::paperLogContext($paper));
        $message = "Vous avez été redirigé, car vous n'êtes pas l'auteur de ce commentaire.";
        $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'paper', 'action' => 'submitted']));

        return false;
    }

    /**
     * Cover letter of a paper of the current journal, with its paper.
     * Null when the request was answered (redirected).
     * @param mixed $rawPcid comment id read from the request
     * @return array{comment: array<string, mixed>, paper: Episciences_Paper}|null
     */
    private function findCoverLetter(mixed $rawPcid): ?array
    {
        $pcid = PositiveId::from($rawPcid);
        $comment = $pcid === null ? false : Episciences_CommentsManager::getComment($pcid);
        // Only the cover letter is editable from this page
        $isCoverLetter = is_array($comment) && (int)$comment['TYPE'] === Episciences_CommentsManager::TYPE_AUTHOR_COMMENT;
        $paper = $isCoverLetter ? $this->findJournalPaper((int)$comment['DOCID']) : null;

        if (!$isCoverLetter || $paper === null) {
            // Unknown comment, other comment type, or comment of a paper of another journal: same answer
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'comment_not_in_journal', ['pcid' => $pcid]);
            $this->addErrorFlashMessage($this->view->translate("Le commentaire demandé n’existe pas."));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index']));
            return null;
        }

        return ['comment' => $comment, 'paper' => $paper];
    }

    /**
     * Paper of the current journal whose cover letter is added; null when the request was answered (redirected)
     * @param mixed $rawDocId docid read from the request
     */
    private function findCoverLetterPaper(mixed $rawDocId): ?Episciences_Paper
    {
        $docId = PositiveId::from($rawDocId);
        $paper = $docId === null ? null : $this->findJournalPaper($docId);

        if ($paper === null) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->addErrorFlashMessage($this->view->translate('Le document demandé n’existe pas.'));
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'index']));
        }

        return $paper;
    }

    private function findJournalPaper(int $docId): ?Episciences_Paper
    {
        try {
            $paper = Episciences_PapersManager::get($docId, false, RVID);
        } catch (Zend_Db_Statement_Exception $e) {
            AppRegistry::getMonoLogger()?->critical($e->getMessage());
            return null;
        }

        return $paper instanceof Episciences_Paper ? $paper : null;
    }

    /**
     * Page the user goes back to: the paper page for its author, the paper management page for a secretary
     */
    private function buildCoverLetterReturnUrl(Episciences_Paper $paper): string
    {
        if ($paper->isOwner()) {
            return $this->publicPaperUrl($paper->getDocid());
        }

        return Episciences_Auth::isSecretary() ? $this->adminPaperUrl($paper->getDocid()) : $this->url(['controller' => 'index']);
    }

    /**
     * @param array<string, mixed> $oldComment
     * @param array<string, mixed> $formValues
     * @throws Zend_Exception
     */
    private function updateCoverLetter(Episciences_Paper $paper, array $oldComment, array $formValues, string $url): void
    {
        $newComment = new Episciences_Comment($oldComment);
        $newComment->setMessage($formValues['author_comment'] ?? null);

        if (isset($formValues[Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME])) { // A new file is uploaded
            $newComment->setFile($formValues[Episciences_Submit::COVER_LETTER_FILE_ELEMENT_NAME]);
        }

        if ($newComment->getFile() === $oldComment['FILE'] && $newComment->getMessage() === $oldComment['MESSAGE']) {
            $this->_helper->redirector->gotoUrl($url);
            return;
        }

        $this->answerCoverLetterSave($paper, Episciences_CommentsManager::saveCoverLetter($paper, $newComment), $url);
    }

    /**
     * Notifies the managers of a saved cover letter, then redirects to $url with the result
     */
    private function answerCoverLetterSave(Episciences_Paper $paper, Episciences_Comment|bool $savedComment, string $url): void
    {
        if ($savedComment instanceof Episciences_Comment) {
            $this->newCommentNotifyManager($paper, $savedComment);
            $message = $this->view->translate("Vos changements ont été enregistrés.");
            $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
        } else {
            $message = $this->view->translate("Une erreur est survenue lors de l'enregistrement de votre commentaire.");
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        }

        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * Validate file deletion permission
     * SECURITY FIX: Verify file belongs to comment and path is within allowed directory
     *
     * @param string $file The filename to delete
     * @param array $jFiles The list of files attached to the comment
     * @param string $commentPath The full path to the file
     * @param string $redirectUrl The URL to redirect to on failure
     * @return bool True if validation passes, false otherwise
     */
    private function validateFileDeletePermission(string $file, array $jFiles, string $commentPath, string $redirectUrl): bool
    {
        // SECURITY FIX: Verify file belongs to this comment
        if (!in_array($file, $jFiles, true)) {
            if (SafeFileName::isUnsafe($file)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'unsafe_file_name', ['file' => $file]);
            }
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("File not found in comment."));
            $this->_helper->redirector->gotoUrl($redirectUrl);
            return false;
        }

        // SECURITY FIX: Verify the resolved path is within allowed directory
        $realPath = realpath($commentPath);
        $allowedBasePath = realpath(REVIEW_FILES_PATH);

        if ($realPath === false || $allowedBasePath === false ||
            !str_starts_with($realPath, $allowedBasePath . DIRECTORY_SEPARATOR)) {
            if ($realPath !== false && $allowedBasePath !== false) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'outside_base_directory', ['file' => $file]);
            }
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)
                ->addMessage($this->view->translate("Access denied."));
            $this->_helper->redirector->gotoUrl($redirectUrl);
            return false;
        }

        return true;
    }

    /**
     * Cover letter form rejected for its request token (logged by the helper): the form is shown again
     * with the typed text and a valid token; a selected file cannot be kept.
     * @param array<string, mixed> $post
     */
    private function rejectCoverLetterRequestToken(Zend_Form $form, array $post): void
    {
        $comment = $post[Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME] ?? null;
        if (is_string($comment)) {
            $form->setDefaults([Episciences_Submit::COVER_LETTER_COMMENT_ELEMENT_NAME => $comment]);
        }
        $this->addErrorFlashMessage(self::COVER_LETTER_EXPIRED_TOKEN_MESSAGE);
    }
}
