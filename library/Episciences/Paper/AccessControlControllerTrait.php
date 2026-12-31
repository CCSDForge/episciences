<?php

declare(strict_types=1);

use Episciences\Http\PositiveId;
use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\Security\AccessLog;
use Episciences\User\SuLogger;

/**
 * Trait for shared "manage this paper" access-control logic.
 * Used by AdministratepaperController and ActivityController so both
 * enforce the exact same editor/copy-editor/secretary permission rules.
 *
 * Requirements for using class:
 * - Must extend PaperDefaultController (provides ADMINISTRATE_PAPER_CONTROLLER)
 * - Must have access to $this->_helper->FlashMessenger
 * - Must have access to $this->_helper->redirector
 * - Must have access to $this->url() (Episciences_Controller_Action override)
 * - Must have access to $this->view
 * - Must have access to $this->getRequest()
 */
trait Episciences_Paper_AccessControlControllerTrait
{
    /**
     * Last refusal of resolvePaper() for a paper of the current journal, with the message explaining it
     * @var array{refusal: ManagementRefusal, message: string}|null
     */
    private ?array $resolvedPaperRefusal = null;

    /**
     * check user permissions according to controller action
     * if access is denied, redirect to another page with an error message
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    protected function checkPermissions(Episciences_Review $review, Episciences_Paper $paper): bool
    {
        $redirection = $this->buildPermissionRedirection($review, $paper);
        $params = array_key_exists('params', $redirection) ? $redirection['params'] : [];

        if (!empty($redirection) && array_key_exists('message', $redirection)) {
            $this->logPaperRedirection('paper_permissions', $paper);
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($redirection['message']);
            // redirect target is always the editor's assigned papers list, regardless of the caller
            $this->_helper->redirector->gotoUrl($this->url(array_merge(['controller' => self::ADMINISTRATE_PAPER_CONTROLLER, 'action' => 'assigned'], $params)));
        }

        return empty($redirection);
    }

    /**
     * Why the logged user may not change a paper, null when they may: paper of the current journal,
     * neither deleted nor removed, not a paper they submitted or co-author, no conflict of interest, editor permissions.
     * The paper management page (viewAction) itself still shows a deleted or removed paper.
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return ManagementRefusal|null
     * @throws Zend_Db_Statement_Exception
     */
    protected function findManagementRefusal(Episciences_Review $review, Episciences_Paper $paper): ?ManagementRefusal
    {
        return match (true) {
            $paper->getRvid() !== RVID => ManagementRefusal::OTHER_JOURNAL,
            $paper->isDeleted() || $paper->isRemoved() => ManagementRefusal::DELETED_OR_REMOVED,
            default => $this->findEditorialRefusal($review, $paper),
        };
    }

    /**
     * Why the logged user may not read nor change a paper of the current journal, whatever its status:
     * a paper they submitted or co-author, a conflict of interest, or editor permissions. Null when they may.
     * @throws Zend_Db_Statement_Exception
     */
    private function findEditorialRefusal(Episciences_Review $review, Episciences_Paper $paper): ?ManagementRefusal
    {
        return match (true) {
            $paper->isOwnerOrCoAuthorOfAnyVersion() || self::isConflictDetected($paper, $review) => ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT,
            $this->buildPermissionRedirection($review, $paper) !== [] => ManagementRefusal::PERMISSIONS,
            default => null,
        };
    }

    /**
     * Paper of the current journal the logged user may read or manage, or why they may not.
     * A refusal is logged in the security log; the caller answers it (see denyPaperAccess()),
     * without redirection nor flash message, as most callers are Ajax requests.
     * @param mixed $rawDocId docid read from the request
     * @throws Zend_Db_Statement_Exception
     */
    private function resolvePaper(mixed $rawDocId, PaperAccess $access, bool $withXsl = true): Episciences_Paper|ManagementRefusal
    {
        $this->resolvedPaperRefusal = null;
        $docId = PositiveId::from($rawDocId);
        $paper = $docId === null ? false : Episciences_PapersManager::get($docId, $withXsl, RVID);

        if (!$paper instanceof Episciences_Paper) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            return ManagementRefusal::OTHER_JOURNAL;
        }

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $refusal = $this->findManagementRefusal($review, $paper);

        if ($refusal === ManagementRefusal::DELETED_OR_REMOVED && !$access->refuses($refusal)) {
            // A deleted or removed paper may still be read, but only by the users who may read it
            $refusal = $this->findEditorialRefusal($review, $paper);
        }

        if ($refusal === null || !$access->refuses($refusal)) {
            return $paper;
        }

        $message = $this->refuseManagement($refusal, $paper, false);
        if ($refusal !== ManagementRefusal::OTHER_JOURNAL) {
            $this->resolvedPaperRefusal = ['refusal' => $refusal, 'message' => $message];
        }

        return $refusal;
    }

    /**
     * Paper assignment of the current journal whose paper the logged user may read or manage, or why they may not.
     * The journal of the assignment is checked before its paper is loaded.
     * @param mixed $rawAid assignment id read from the request
     * @param string|null $roleId role the assignment must have (Episciences_User_Assignment::ROLE_*), null for any role
     * @throws Zend_Db_Statement_Exception
     */
    private function resolveAssignment(mixed $rawAid, PaperAccess $access, ?string $roleId = null): Episciences_User_Assignment|ManagementRefusal
    {
        $resolved = $this->resolveAssignmentWithPaper($rawAid, $access, $roleId);

        return $resolved instanceof ManagementRefusal ? $resolved : $resolved['assignment'];
    }

    /**
     * Same as resolveAssignment(), with the paper of the assignment (loaded without its XSL)
     * @param mixed $rawAid assignment id read from the request
     * @param string|null $roleId role the assignment must have (Episciences_User_Assignment::ROLE_*), null for any role
     * @return array{assignment: Episciences_User_Assignment, paper: Episciences_Paper}|ManagementRefusal
     * @throws Zend_Db_Statement_Exception
     */
    private function resolveAssignmentWithPaper(mixed $rawAid, PaperAccess $access, ?string $roleId = null): array|ManagementRefusal
    {
        $aid = PositiveId::from($rawAid);
        $assignment = $aid === null ? false : Episciences_User_AssignmentsManager::findById($aid);

        if (
            !$assignment instanceof Episciences_User_Assignment ||
            (int)$assignment->getRvid() !== RVID ||
            $assignment->getItem() !== Episciences_User_Assignment::ITEM_PAPER
        ) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'assignment_not_in_journal', ['aid' => $aid]);
            return ManagementRefusal::OTHER_JOURNAL;
        }

        // An assignment of another role is answered as unknown: the endpoint does not handle it
        if ($roleId !== null && $assignment->getRoleid() !== $roleId) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'assignment_role_mismatch', ['aid' => $aid, 'role' => $roleId]);
            return ManagementRefusal::OTHER_JOURNAL;
        }

        $paper = $this->resolvePaper($assignment->getItemid(), $access, false);

        return $paper instanceof ManagementRefusal ? $paper : ['assignment' => $assignment, 'paper' => $paper];
    }

    /**
     * Log of a paper of the current journal the logged user may read, or why they may not
     * @param mixed $rawLogId log id read from the request
     * @throws Zend_Db_Statement_Exception
     */
    private function resolvePaperLog(mixed $rawLogId): Episciences_Paper_Log|ManagementRefusal
    {
        $logId = PositiveId::from($rawLogId);
        $log = new Episciences_Paper_Log();

        if ($logId === null || $log->load($logId) === false || (int)$log->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'log_not_in_journal', ['log_id' => $logId]);
            return ManagementRefusal::OTHER_JOURNAL;
        }

        $paper = $this->resolvePaper($log->getDocid(), PaperAccess::READ, false);

        return $paper instanceof ManagementRefusal ? $paper : $log;
    }

    /**
     * Answer a refused paper access.
     * Script requests get its HTTP status and an empty body: the page script shows the error.
     * A page the browser navigated to (form or link) would otherwise be blank: the user is sent back
     * to their list of papers, with a message.
     */
    private function denyPaperAccess(ManagementRefusal $refusal, PaperAccess $access): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        if ($this->getRequest()->isXmlHttpRequest()) {
            $this->getResponse()->setHttpResponseCode($refusal->httpStatus());
            return;
        }

        $message = $this->paperRefusalMessage($refusal, $access);
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        $this->_helper->redirector->gotoUrl($this->buildPapersListUrl());
    }

    /**
     * Message explaining a refused paper access. A deleted or removed paper, an own submission and a conflict
     * of interest get the message given by resolvePaper() for this refusal; missing permissions get a message
     * naming the refused access. A paper of another journal is answered as an unknown one.
     */
    private function paperRefusalMessage(ManagementRefusal $refusal, PaperAccess $access): string
    {
        if ($refusal === ManagementRefusal::OTHER_JOURNAL) {
            return 'Le document demandé n’existe pas.';
        }

        if (
            $refusal !== ManagementRefusal::PERMISSIONS &&
            $this->resolvedPaperRefusal !== null &&
            $this->resolvedPaperRefusal['refusal'] === $refusal
        ) {
            return $this->resolvedPaperRefusal['message'];
        }

        return $access === PaperAccess::READ
            ? "Vous n'avez pas les droits suffisants pour accéder à cet article"
            : "Vous n'avez pas les droits suffisants pour modifier cet article";
    }

    /**
     * Papers list of the logged user: all the papers for the secretaries, else their assigned papers,
     * the copy-edited ones for a copy editor who is not an editor (same list as checkPermissions())
     */
    private function buildPapersListUrl(): string
    {
        if (Episciences_Auth::isSecretary()) {
            return $this->_helper->url('list', self::ADMINISTRATE_PAPER_CONTROLLER);
        }

        if (Episciences_Auth::isCopyEditor() && !Episciences_Auth::isEditor()) {
            return $this->_helper->url('assigned', self::ADMINISTRATE_PAPER_CONTROLLER, null, ['ce' => 1]);
        }

        return $this->_helper->url('assigned', self::ADMINISTRATE_PAPER_CONTROLLER);
    }

    /**
     * Redirection for a user lacking the permissions for a paper, empty when access is granted
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private function buildPermissionRedirection(Episciences_Review $review, Episciences_Paper $paper): array
    {
        // chief editors, administrator and secretary (git #235) can do whatever they want
        if (Episciences_Auth::isSecretary()) {
            return [];
        }

        // check if editors have sufficient permission for accessing paper or changing its status
        return $this->buildRedirectionMessage($review, $paper);
    }

    /**
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private function buildRedirectionMessage(Episciences_Review $review, Episciences_Paper $paper): array
    {
        $redirection = $this->buildRoleRedirection($review, $paper);

        if (isset($redirection['isFinal'])) { // guest editors are fully blocked: skip the per-action settings
            unset($redirection['isFinal']);
            return $redirection;
        }

        $actionMessage = $this->buildActionDeniedMessage($review, $paper);

        if ($actionMessage !== null) {
            $redirection['message'] = $actionMessage;
        }

        return $redirection;
    }

    /**
     * Role-based restrictions (editors / copy editors encapsulation, guest editors).
     * The 'isFinal' key marks a redirection that must not be overridden by the per-action checks.
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private function buildRoleRedirection(Episciences_Review $review, Episciences_Paper $paper): array
    {
        $redirection = [];
        $message = "Vous n'avez pas les droits suffisants pour accéder à cet article";

        if ($paper->isAssignedEditorOrCopyEditor((int)Episciences_Auth::getUid())) {
            return $redirection;
        }

        // if editors encapsulation is on, editors who are not assigned to this paper do not have any permission for it: redirect them
        if (Episciences_Auth::isEditor() && $review->getSetting('encapsulateEditors')) {
            $redirection['message'] = $message;
        } elseif (Episciences_Auth::isCopyEditor() && $review->getSetting('encapsulateCopyEditors')) {
            // same rule for copy editors encapsulation
            $redirection['message'] = $message;
            $redirection['params'] = ['ce' => 1];
        } elseif (Episciences_Auth::isGuestEditor() && !(Episciences_Auth::isEditor() || Episciences_Auth::isCopyEditor())) {
            $redirection['message'] = $message;
            $redirection['isFinal'] = true;
        }

        return $redirection;
    }

    /**
     * Check if journal settings allow editors to take the decision matching the current action.
     * @param Episciences_Review $review
     * @param Episciences_Paper $paper
     * @return string|null a denial message, or null when the action is allowed
     * @throws Zend_Db_Statement_Exception
     */
    private function buildActionDeniedMessage(Episciences_Review $review, Episciences_Paper $paper): ?string
    {
        $settingAndMessageByAction = [
            'accept' => [
                Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS,
                "Vous n'avez pas les droits suffisants pour accepter cet article",
            ],
            'refuse' => [
                Episciences_Review::SETTING_EDITORS_CAN_REJECT_PAPERS,
                "Vous n'avez pas les droits suffisants pour refuser cet article",
            ],
            'revision' => [
                Episciences_Review::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
                "Vous n'avez pas les droits suffisants pour demander des modifications sur cet article",
            ],
        ];

        $action = $this->getRequest()->getActionName();

        if ($action === 'publish') {
            // a copy editor assigned to a paper approved by its author may publish it even when
            // the journal settings do not allow editors to publish
            $isAllowed = $review->getSetting(Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS) ||
                ($paper->isApprovedByAuthor() && $paper->getCopyEditor(Episciences_Auth::getUid()));

            return $isAllowed ? null : "Vous n'avez pas les droits suffisants pour publier cet article";
        }

        if (isset($settingAndMessageByAction[$action]) && !$review->getSetting($settingAndMessageByAction[$action][0])) {
            return $settingAndMessageByAction[$action][1];
        }

        return null;
    }

    /**
     * @param Episciences_Paper $paper
     * @param Episciences_Review $review
     * @return void
     */
    private function redirectWithFlashMessageIfConflictDetected(Episciences_Paper $paper, Episciences_Review $review): void
    {
        $docId = $paper->getDocid();

        if ($paper->isOwner()) {
            $this->logPaperRedirection('own_submission', $paper);
            $message = $this->buildOwnSubmissionRedirectMessage('Vous avez été redirigé, car vous ne pouvez pas gérer un article que vous avez vous-même déposé');
            $url = $this->url(['controller' => 'paper', 'action' => 'view', 'id' => $docId]);
        } elseif ($paper->isCoAuthorOfAnyVersion()) {
            $this->logPaperRedirection('co_author', $paper);
            $message = $this->buildOwnSubmissionRedirectMessage('Vous avez été redirigé, car vous ne pouvez pas gérer un article dont vous êtes co-auteur');
            $url = $this->url(['controller' => 'paper', 'action' => 'view', 'id' => $docId]);
        } elseif (self::isConflictDetected($paper, $review)) {
            // logged before a possible switch back to the original identity
            $this->logPaperRedirection('conflict_of_interest', $paper);
            $message = $this->buildConflictRedirectMessage($paper->checkConflictResponse(Episciences_Auth::getUid()));
            $this->switchBackIfConflictConfirmationExpected();
            $url = $this->url(['controller' => 'coi', 'action' => 'report', 'id' => $docId]);
        } else { // user has required permissions
            return;
        }

        $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
        $this->_helper->redirector->gotoUrl($url);
    }

    /**
     * Log a refused change of a paper in the security log, with the reason of the refusal,
     * and return the untranslated message explaining it to the user.
     * @param bool $redirected true when the refusal is answered by a redirection, false for an Ajax error answer
     */
    protected function refuseManagement(ManagementRefusal $refusal, Episciences_Paper $paper, bool $redirected): string
    {
        $isOwner = $paper->isOwner();
        $isCoAuthor = $refusal === ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT && !$isOwner && $paper->isCoAuthorOfAnyVersion();
        $event = match (true) {
            $redirected => AccessLog::ACCESS_REDIRECTED,
            $refusal === ManagementRefusal::OTHER_JOURNAL => AccessLog::NOT_FOUND_MASKED,
            default => AccessLog::HTTP_FORBIDDEN,
        };
        $reason = match ($refusal) {
            ManagementRefusal::OTHER_JOURNAL => 'other_journal',
            ManagementRefusal::DELETED_OR_REMOVED => 'deleted_or_removed',
            ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT => match (true) {
                $isOwner => 'own_submission',
                $isCoAuthor => 'co_author',
                default => 'conflict_of_interest',
            },
            ManagementRefusal::PERMISSIONS => 'paper_permissions',
        };
        AccessLog::denied($event, $reason, static::paperLogContext($paper));

        return match ($refusal) {
            ManagementRefusal::OTHER_JOURNAL => 'Le document demandé n’existe pas.',
            ManagementRefusal::DELETED_OR_REMOVED => $paper->isDeleted()
                ? 'Le document demandé a été supprimé par son auteur.'
                : 'Le document demandé a été supprimé par la revue.',
            ManagementRefusal::OWN_SUBMISSION_OR_CONFLICT => match (true) {
                $isOwner => 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.',
                $isCoAuthor => 'Vous ne pouvez pas modifier un article dont vous êtes co-auteur.',
                default => "Vous ne pouvez pas modifier cet article, car vous avez déclaré un conflit d'intérêts avec cette soumission.",
            },
            ManagementRefusal::PERMISSIONS => "Vous n'avez pas les droits suffisants pour modifier cet article",
        };
    }

    private function logPaperRedirection(string $reason, Episciences_Paper $paper): void
    {
        AccessLog::denied(AccessLog::ACCESS_REDIRECTED, $reason, static::paperLogContext($paper));
    }

    /**
     * Provided by DefaultController
     *
     * @return array<string, mixed>
     */
    abstract protected static function paperLogContext(Episciences_Paper $paper): array;

    /**
     * Message shown when a user tries to manage a paper they submitted or co-author,
     * prefixed with the original identity when the user is switched (su).
     * @param string $reason untranslated reason of the redirection
     * @return string
     */
    private function buildOwnSubmissionRedirectMessage(string $reason): string
    {
        $message = '';
        $suUser = Episciences_Auth::getOriginalIdentity();

        if ($suUser && ($suUser->getUid() !== Episciences_Auth::getUid())) {
            $message .= $this->view->escape($suUser->getScreenName());
            $message .= ', ';
            $message .= '<br>';
            $message .= $this->view->translate("Vous êtes connecté en tant que : ");
            $message .= $this->view->escape(Episciences_Auth::getScreenName());
            $message .= '<br>';
        }

        $message .= $this->view->translate($reason);

        return $message;
    }

    /**
     * Message shown when a conflict of interest prevents the user from managing the paper.
     * @param string $checkConflictResponse the logged user's answer to the conflict check
     * @return string
     */
    private function buildConflictRedirectMessage(string $checkConflictResponse): string
    {
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $suUser = Episciences_Auth::getOriginalIdentity();
        $suAnswers = [Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'], Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']];

        if (
            $suUser &&
            isset($session->checkConflictResponseForSu) &&
            in_array($session->checkConflictResponseForSu, $suAnswers, true)
        ) {
            return $this->buildSwitchedUserConflictMessage($suUser, $session->checkConflictResponseForSu, $checkConflictResponse);
        }

        if ($checkConflictResponse === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {
            return $this->translateConflictConfirmationRequiredMessage();
        }

        return $this->view->translate("Vous avez été redirigé, car vous avez déclaré un conflit d'intérêts avec cette soumission.");
    }

    /**
     * A switched (su) session that answered "later" to the conflict check is switched back to the
     * original account, from which the conflict confirmation is expected.
     * The identity change is handled like an explicit unsu: new session id and audit event.
     */
    private function switchBackIfConflictConfirmationExpected(): void
    {
        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);

        if (
            !Episciences_Auth::isImpersonating() ||
            ($session->checkConflictResponseForSu ?? null) !== Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']
        ) {
            return;
        }

        $impersonatedUid = (int)Episciences_Auth::getUid();
        // Session id of the impersonation, as logged by the GRANTED event
        $sessionId = session_id() ?: null;

        $originalUser = Episciences_Auth::endImpersonation();

        if ($originalUser === null) {
            return;
        }

        Zend_Session::regenerateId();

        $audit = SuLogger::requestContext($this->getRequest());
        SuLogger::log(
            fromUid: (int)$originalUser->getUid(),
            toUid: $impersonatedUid,
            action: SuLogger::ACTION_UNSU,
            rvid: (int)RVID,
            reason: SuLogger::REASON_CONFLICT_CONFIRMATION,
            ipAddress: $audit['ipAddress'],
            userAgent: $audit['userAgent'],
            sessionId: $sessionId,
            details: $audit['details']
        );
    }

    /**
     * Conflict message for a switched (su) session, based on the answer given while switched.
     * @param Episciences_User $suUser the original identity
     * @param string $suResponse the answer given while switched
     * @param string $checkConflictResponse the logged user's answer to the conflict check
     * @return string
     */
    private function buildSwitchedUserConflictMessage(Episciences_User $suUser, string $suResponse, string $checkConflictResponse): string
    {
        $message = $this->view->escape($suUser->getScreenName());
        $message .= ', ';
        $message .= '<br>';

        if ($suResponse === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {
            // the switch back itself is done by switchBackIfConflictConfirmationExpected()
            $message .= $this->view->translate("Vous êtes maintenant connecté à votre compte :");
            $message .= '<br>';
            $message .= $this->translateConflictConfirmationRequiredMessage();

            return $message;
        }

        $message .= $this->view->translate("Vous avez vous-même signalé un conflit d'intérêts avec cette soumission.");
        $message .= '<br>';
        $message .= $this->view->translate("Vous êtes connecté en tant que : ");
        $message .= $this->view->escape(Episciences_Auth::getScreenName());
        $message .= '<br>';

        if ($checkConflictResponse === Episciences_Paper_Conflict::AVAILABLE_ANSWER['later']) {
            $message .= $this->translateConflictConfirmationRequiredMessage();
        }

        return $message;
    }

    /**
     * @return string
     */
    private function translateConflictConfirmationRequiredMessage(): string
    {
        return $this->view->translate("Vous avez été redirigé, car vous devez confirmer l'absence de conflit d'intérêt pour accéder à cette soumission");
    }
}
