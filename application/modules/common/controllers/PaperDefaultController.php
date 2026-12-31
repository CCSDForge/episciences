<?php

use Episciences\AppRegistry;
use Episciences\Mail\HtmlBody;
use Episciences\Mail\RecipientAccessPolicy;
use Episciences\Mail\RecipientListValidator;
use Episciences\Mail\RecipientSearchService;
use Episciences\Mail\SenderRoles;
use Episciences\QueueMessage;
use Episciences\QueueMessageManager;
use Episciences\Security\AccessLog;
use Episciences\Trait\Tools;

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';

class PaperDefaultController extends DefaultController
{
    use Tools;
    public const MSG_PAPER_DOES_NOT_EXIST = "Le document demandé n’existe pas.";
    public const MSG_REVIEWER_DOES_NOT_EXIST = "Le relecteur pour lequel vous souhaitez relire n'existe pas.";
    public const MSG_REPORT_COMPLETED = "Votre rapport a été déjà renseigné.";
    public const ERROR = 'danger';
    public const WARNING = 'warning';
    public const SUCCESS = 'success';
    public const AND_PC_ID_STR = '&pcid=';
    public const CONTROLLER = 'controller';
    public const ACTION = 'action';
    public const NEW_VERSION_TYPE = 'new_version';
    public const TMP_VERSION_TYPE = 'tmp_version';
    public const ADMINISTRATE_PAPER_CONTROLLER = 'administratepaper';
    public const PUBLIC_PAPER_CONTROLLER = 'paper';
    public const TEMPLATE_EXTENSION = '.phtml';
    public const ENCODING_TYPE = 'UTF-8';
    public const COMMENTS_STR = '/comments/';
    public const RATINGS_ACTION = 'ratings';
    public const RATING_ACTION = 'rating';
    public const PAPER_URL_STR = 'paper/view?id=';
    public const ADMINPAPER_URL_STR = 'administratepaper/view?id=';
    public const STATUS = 'status';
    public const DOC_ID_STR = 'docid';
    public const VERSION_STR = 'version';
    public const COMMENT_STR = 'comment';
    public const TYPES_STR = 'types';
    public const DEADLINE_STR = 'deadline';
    public const ORDER_STR = 'order';
    public const SECTIONS_STR = 'sections';
    public const VOLUMES_STR = 'volumes';
    public const SEARCH_DOC_STR = 'search_doc';
    public const CLASS_EPI_USER_NAME = 'Episciences_User';
    public const CONTROLLER_NAME = 'paper';
    // Copy editing
    public const CE_REQUEST_REPLY_ARRAY = [
        Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_FORMATTING_REQUEST => Episciences_CommentsManager::TYPE_AUTHOR_FORMATTING_ANSWER,
        Episciences_CommentsManager::TYPE_WAITING_FOR_AUTHOR_SOURCES_REQUEST => Episciences_CommentsManager::TYPE_AUTHOR_SOURCES_DEPOSED_ANSWER
    ];

    /**
     * retourne tous les rédacteurs d'un article, excepté l'auteur de l'article
     * @param Episciences_Paper $paper
     * @param bool $strict
     * @param bool $withCasData
     * @return array
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    protected function getAllEditors(Episciences_Paper $paper, bool $strict = false, bool $withCasData = true): array
    {

        // Rédacteurs assignés
        /** @var Episciences_Editor $assignedEditors */
        $editors = Episciences_PapersManager::getEditors($paper->getDocid(), true, $withCasData);
        $editors = !$editors ? [] : $editors;

        if ($strict) { // add chief editors
            $editors += Episciences_Review::getChiefEditors();
        }

        // Auteur de l'article
        if (array_key_exists($paper->getUid(), $editors)) {
            unset($editors[$paper->getUid()]);
        }

        return $editors;
    }

    /**
     * CC/BCC from modal POST: prefer hidden_cc / hidden_bcc JSON (tags UI), else semicolon-separated text fields.
     * Also reads Zend subform keys askEditors[cc] / askEditors[bcc] (ask other editors modal).
     */
    protected function extractModalRecipientEmails(array $data, string $field): array
    {
        $hiddenKey = 'hidden_' . $field;
        $hiddenRaw = $data[$hiddenKey] ?? null;
        $textRaw = $data[$field] ?? null;
        if (isset($data['askEditors']) && is_array($data['askEditors'])) {
            $sub = $data['askEditors'];
            if (($hiddenRaw === null || $hiddenRaw === '') && array_key_exists($hiddenKey, $sub)) {
                $hiddenRaw = $sub[$hiddenKey];
            }
            if (($textRaw === null || $textRaw === '') && array_key_exists($field, $sub)) {
                $textRaw = $sub[$field];
            }
        }

        if (!empty($hiddenRaw) && is_string($hiddenRaw)) {
            try {
                $decoded = Zend_Json::decode($hiddenRaw);
            } catch (Exception $e) {
                $decoded = null;
            }
            if (is_array($decoded) && $decoded !== []) {
                $emails = [];
                foreach ($decoded as $row) {
                    if (empty($row['value'])) {
                        continue;
                    }
                    $emails[] = Episciences_Tools::postMailValidation((string) $row['value'])['email'];
                }
                $emails = array_values(array_filter($emails));
                if ($emails !== []) {
                    return $emails;
                }
            }
        }

        if (!empty($textRaw)) {
            return array_values(array_filter(array_map('trim', explode(';', (string) $textRaw))));
        }

        return [];
    }

    /**
     * @param Episciences_User $submitter
     * @param Episciences_Paper $paper
     * @param string $subject
     * @param string $message
     * @param array $data
     * @param array $tags
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Mail_Exception
     * @throws Exception
     */
    protected function sendMailFromModal(Episciences_User $submitter, Episciences_Paper $paper, string $subject, string $message, array $data, array $tags = []): void
    {

        $mail = new Episciences_Mail('UTF-8');
        $mail->setDocid($paper->getDocid());

        foreach ($tags as $tag => $value) {
            if (!array_key_exists($tag, $mail->getTags())) {
                $mail->addTag($tag, $value);
            }
        }

        $mail->setTo($submitter);
        $mail->setSubject($subject);
        $mail->setRawBody(HtmlBody::fromEditor($message));
        if (isset($data[Episciences_Mail_Send::ATTACHMENTS])) {
            $path = Episciences_Tools::getAttachmentsPath();
            $attachments = Episciences_Tools::arrayFilterEmptyValues($data[Episciences_Mail_Send::ATTACHMENTS]);
            foreach ($attachments as $attachment) {
                $filepath = Episciences_Tools::resolveAttachmentPath($path, $attachment);
                if ($filepath !== null) {
                    $mail->addAttachedFile($filepath);
                }
            }
        }

        // Other recipients (plain cc/bcc fields and/or JSON hiddens from tag UI in paper status modals)
        $cc = $this->extractModalRecipientEmails($data, 'cc');
        $bcc = $this->extractModalRecipientEmails($data, 'bcc');

        $otherRecipientsErrors = $this->otherRecipientsErrors($submitter, $paper, $cc, $bcc);

        if ($otherRecipientsErrors !== []) {
            // The status is already changed: the main recipient is still notified, alone, and the sender is told
            $cc = [];
            $bcc = [];
            $this->warnOtherRecipientsDropped($otherRecipientsErrors);
        }

        $this->addOtherRecipients($mail, $cc, $bcc);

        if (!$mail->writeMail()) {
            // Do not record a CODE_MAIL_SENT entry in the paper history for a mail that was never queued
            AppRegistry::getMonoLogger()?->warning(sprintf(
                'SEND_MAIL_FROM_MODAL_FAILED_DOCID_%s_UID_%s',
                $paper->getDocid(),
                $submitter->getUid()
            ));
            return;
        }

        // log mail sending
        $paper->log(
            Episciences_Paper_Logger::CODE_MAIL_SENT,
            Episciences_Auth::getUid(),
            ['id' => $mail->getId(), 'mail' => $mail->toArray()]);
    }

    /**
     * Same checks as the mailing form (see RecipientListValidator): number of recipients, and no reviewer of the
     * paper visible together with one of its authors. Invalid addresses are not checked here: they are skipped.
     *
     * @param list<string> $cc
     * @param list<string> $bcc
     * @return list<array{message: string, argument: string|int|null}> errors of RecipientListValidator, [] when accepted
     */
    protected function otherRecipientsErrors(Episciences_User $to, Episciences_Paper $paper, array $cc, array $bcc): array
    {
        if ($cc === [] && $bcc === []) {
            return [];
        }

        $toJson = static fn(array $emails): string => json_encode(array_map(
            static fn(string $email, int $index): array => ['key' => (string)$index, 'value' => $email, 'uid' => null],
            $emails,
            array_keys($emails)
        ), JSON_THROW_ON_ERROR);
        $validator = new Zend_Validate_EmailAddress();
        $valid = static fn(array $emails): array => array_values(array_filter(
            array_map(static fn(string $email): string => RecipientListValidator::emailOf($email), $emails),
            static fn(string $email): bool => $validator->isValid($email)
        ));

        $mayKnowReviewers = $this->senderMayKnowReviewers($paper);
        $result = (new RecipientListValidator(new RecipientSearchService(Zend_Db_Table_Abstract::getDefaultAdapter()), (int)$paper->getRvid()))
            ->validate([
                'hidden_to' => $toJson($valid([(string)$to->getEmail()])),
                'hidden_cc' => $toJson($valid($cc)),
                'hidden_bcc' => $toJson($valid($bcc)),
            ], false, (int)$paper->getPaperid(), $mayKnowReviewers);

        if (RecipientListValidator::isAnonymityRefused($result['errors'])) {
            // The sender (uid, roles) is added by the security log; the addresses are not logged
            AccessLog::denied(AccessLog::MAIL_RECIPIENTS_REFUSED, AccessLog::REASON_REVIEWER_ANONYMITY, [
                'docid' => (int)$paper->getDocid(),
                'paperid' => (int)$paper->getPaperid(),
                'reviewers_named' => $mayKnowReviewers,
            ]);
        }

        if ($result['isDetectedErrors']) {
            AppRegistry::getMonoLogger()?->warning(sprintf(
                'SEND_MAIL_FROM_MODAL_RECIPIENTS_REFUSED_DOCID_%s: %s',
                $paper->getDocid(),
                implode(' ', array_column($result['errors'], 'message'))
            ));
        }

        return $result['errors'];
    }

    /**
     * The refusal of a mail may name the reviewers of the paper only to a sender allowed to know them
     */
    protected function senderMayKnowReviewers(Episciences_Paper $paper): bool
    {
        return RecipientAccessPolicy::mayKnowReviewers(SenderRoles::current((int)$paper->getRvid()));
    }

    /**
     * Tells the sender that the copies (Cc, Bcc) of the mail were not sent, and why (shown after the redirection)
     * @param list<array{message: string, argument: string|int|null}> $errors
     */
    private function warnOtherRecipientsDropped(array $errors): void
    {
        $message = '<p><strong>' . $this->view->escape($this->view->translate(
            "Le message a été envoyé au destinataire principal seulement : les copies (Cc, Cci) n'ont pas été envoyées."
        )) . '</strong></p>';

        foreach ($errors as $error) {
            $text = $this->view->translate($error['message']);
            $text = $error['argument'] === null ? $text : sprintf($text, $error['argument']);
            $message .= '<div>' . $this->view->escape($text) . '</div>';
        }

        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_WARNING)->addMessage($message);
    }

    /**
     * @param Episciences_Mail $mail
     * @param array $cc
     * @param array $bcc
     * @return Episciences_Mail
     */

    protected function addOtherRecipients(Episciences_Mail $mail, array $cc, array $bcc): \Episciences_Mail
    {
        $validator = new Zend_Validate_EmailAddress();
        if (!empty($cc)) {
            foreach ($cc as $recipient) {
                $recipient = trim($recipient);
                $recipient = Episciences_Tools::postMailValidation($recipient)['email'];
                if ($validator->isValid($recipient)) {
                    $mail->addCc($recipient);
                } else {
                    trigger_error(RVCODE . 'FROM_MODAL_BAD_CC_MAIL: ' . $recipient);
                }
            }
        }

        if (!empty($bcc)) {
            foreach ($bcc as $recipient) {
                $recipient = trim($recipient);
                $recipient = Episciences_Tools::postMailValidation($recipient)['email'];
                if ($validator->isValid($recipient)) {
                    $mail->addBcc($recipient);
                } else {
                    trigger_error(RVCODE . 'FROM_MODAL__BAD_BCC_MAIL: ' . $recipient);
                }
            }
        }
        return $mail;
    }

    /**
     * @param array $paperManagers
     * @param Episciences_Paper $newPaper
     * @param string $roleId
     * @return array
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Exception
     */
    protected function reassignPaperManagers(array $paperManagers, Episciences_Paper $newPaper, string $roleId = Episciences_User_Assignment::ROLE_EDITOR): array
    {
        //default action  => roleId = 'editor'
        $action = Episciences_Paper_Logger::CODE_EDITOR_ASSIGNMENT;

        if ($roleId === Episciences_User_Assignment::ROLE_COPY_EDITOR) {
            $action = Episciences_Paper_Logger::CODE_COPY_EDITOR_ASSIGNMENT;
        }

        // loop through each user
        /** @var Episciences_User $manager */
        foreach ($paperManagers as $manager) {

            // assign user to new version
            $aid = $newPaper->assign($manager->getUid(), $roleId, Episciences_User_Assignment::STATUS_ACTIVE);
            // log assignment
            $newPaper->log($action, null, ["aid" => $aid, "user" => $manager->toArray()]);

        }
        return $paperManagers;
    }

    /**
     * @param Episciences_User $manager
     * @param Episciences_Paper $newPaper
     * @param Episciences_Comment $requestComment
     * @param Episciences_Comment $answerComment
     * @param bool $makeCopy
     * @param array $tags
     * @param array $CC
     * @return bool
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */

    protected function answerRevisionNotifyManager(
        Episciences_User $manager,
        Episciences_Paper $newPaper,
        Episciences_Comment $requestComment,
        Episciences_Comment $answerComment,
        bool $makeCopy = false,
        array $tags = [],
        array $CC = []
    ): bool
    {
        $commentType = $answerComment->getType();
        $templateKey = '';

        if ($commentType === Episciences_CommentsManager::TYPE_REVISION_ANSWER_TMP_VERSION) {
            $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_TMP_VERSION_SUBMITTED;
        } elseif ($commentType === Episciences_CommentsManager::TYPE_REVISION_ANSWER_NEW_VERSION) {
            $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_NEW_VERSION_SUBMITTED;
        } elseif ($commentType === Episciences_CommentsManager::TYPE_CE_AUTHOR_FINAL_VERSION_SUBMITTED) {
            $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_CE_AUTHOR_VERSION_FINALE_DEPOSED_EDITOR_AND_COPYEDITOR_COPY;
        } elseif ($commentType === Episciences_CommentsManager::TYPE_REVISION_ANSWER_COMMENT
                || $commentType === Episciences_CommentsManager::TYPE_REVISION_CONTACT_COMMENT) {
            $templateKey = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVISION_ANSWER;
        }

        if ($templateKey === ''){

            Episciences_View_Helper_Log::log(
                    'Failed to send notification: No valid template found'
            );

            return false;

        }

        $requestCommentSender = new Episciences_User();
        $requestCommentSender->find($requestComment->getUid());

        $attachmentsFiles = [];
        $locale = $manager->getLangueid();

        $commonTags = [
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $newPaper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $newPaper->getPaperid(),
                Episciences_Mail_Tags::TAG_SENDER_EMAIL => Episciences_Auth::getEmail(),
                Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
                Episciences_Mail_Tags::TAG_REQUEST_MESSAGE => $requestComment->getMessage(),
                Episciences_Mail_Tags::TAG_REQUEST_ANSWER => $answerComment->getMessage(),
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $newPaper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $newPaper->formatAuthorsMetadata($locale),
                Episciences_Mail_Tags::TAG_PAPER_SUBMISSION_DATE => $this->view->Date($newPaper->getSubmission_date(), $locale),
                Episciences_Mail_Tags::TAG_REQUEST_DATE => $this->view->Date($requestComment->getWhen(), $locale),
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $manager->getUsername(),
                Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $manager->getScreenName(),
                Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $manager->getFullName(),
        ];


        if (!empty($tags)) {
            foreach ($commonTags as $key => $value) {
                if (!array_key_exists($key, $tags)) {
                    $tags[$key] = $value;
                }
            }
        } else {
            $tags = $commonTags;
        }

        $answerCommentFile = $answerComment->getFile();

        if ($answerCommentFile) {
            $jFiles = Episciences_Tools::isJson($answerCommentFile) ? json_decode($answerCommentFile) : (array)$answerCommentFile;
            foreach ($jFiles as $file) {
                $attachmentsFiles[$file] = $answerComment->getFilePath();
            }
        }

        return Episciences_Mail_Send::sendMailFromReview($manager, $templateKey, $tags, $newPaper, null, $attachmentsFiles, $makeCopy, $CC);

    }

    /**
     * @param Episciences_Paper $paper
     * @param string $templateType
     * @param array $tags
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     * @throws Zend_Session_Exception
     */
    protected function paperStatusChangedNotifyReviewer(Episciences_Paper $paper, string $templateType, array $tags = []): void
    {

        $docId = $paper->getDocid();

        $paperUrl = $this->view->url([
            'controller' => 'paper',
            'action' => 'view',
            'id' => $docId]);

        // SECURITY FIX: Use trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME'] to prevent Host Header Injection
        $paperUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($paperUrl, '/');

        $tags += [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl
        ];

        /** @var  Episciences_Reviewer $reviewer [] */
        $reviewers = $paper->getReviewers(null, true);

        foreach ($reviewers as $reviewer) {
            $report = $reviewer->getReport($paper->getDocid());

            if ($report && $report->getStatus() === Episciences_Rating_Report::STATUS_COMPLETED) {
                continue;
            }

            $tags[Episciences_Mail_Tags::TAG_ARTICLE_TITLE] = $paper->getTitle($reviewer->getLangueid(), true);
            $tags[Episciences_Mail_Tags::TAG_AUTHORS_NAMES] = $paper->formatAuthorsMetadata();
            $tags[Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME] = $reviewer->getScreenName();
            $tags[Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME] = $reviewer->getUsername();

            Episciences_Mail_Send::sendMailFromReview($reviewer, $templateType, $tags, $paper);
        }
    }

    /**
     * Notifie tous les rédacteurs de l'article, excepté le commentateur lui-même
     * Aussi, selon la configuration de la revue : le rédacteur en chef, l'administrateur et le secrétaire de rédaction
     * @param Episciences_Paper $paper
     * @param Episciences_Comment $oComment : request comment
     * @param array $tags : additional tags
     * @param array $additionalAttachments
     * @param array $options : others options
     * @return bool
     *
     */
    protected function newCommentNotifyManager(Episciences_Paper $paper, Episciences_Comment $oComment, array $tags = [], array $additionalAttachments = [], array $options = []): bool
    {
        $logger = AppRegistry::getMonoLogger();
        $editors = [];

        // Use comment UID, fallback to current user (handles edge case when comment UID not yet set)
        $commentatorUid = $oComment->getUid() ?: Episciences_Auth::getUid();
        $commentator = new Episciences_User();

        try {
            $commentator->findWithCAS($commentatorUid);
        } catch (Exception $e) {
            $logger?->critical('NEW_COMMENT_NOTIFY_MANAGERS_FAILED_TO_FETCH_CAS_DATA_UID_' . $commentatorUid . ' : ' . $e->getMessage());
            return false;
        }

        $attachmentsFiles = [];
        $docId = $paper->getDocid();
        $recipients = [];
        $CC = [];

        // For author-editor communication, only notify assigned editors
        $isAuthorEditorCommunication = in_array($oComment->getType(), [
            Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR,
            Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR
        ], true);

        try {
            $recipients = $this->getAllEditors($paper);
            // ne pas notifier le commentateur
            unset($recipients[$commentatorUid]);
            $editors = $recipients;
        } catch (JsonException|Zend_Db_Statement_Exception$e) {
            $logger?->warning($e);
        }
        try {
            // For author-editor communication, skip checkReviewNotifications to avoid notifying all managers
            if (!$isAuthorEditorCommunication) {
                // Calculate $strict only if needed (not for author-editor communication)
                // false : si aucun rédacteur n'est affecté à l'article ou si le commentaire est une suggestion
                $strict = !empty($recipients) &&
                    (!in_array($oComment->getType(), [
                        Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION,
                        Episciences_CommentsManager::TYPE_SUGGESTION_NEW_VERSION,
                        Episciences_CommentsManager::TYPE_SUGGESTION_REFUS,
                        Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR,
                        Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR
                    ], true)
                    );
                Episciences_Review::checkReviewNotifications($recipients, $strict);
            }
            // remove users if COI is enabled
            Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);
            $journal = Episciences_ReviewsManager::find(RVCODE);
            $isEditorToBeNotifiedWithCoiEnabled = $journal->getSetting(Episciences_Review::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED);
            if ($isEditorToBeNotifiedWithCoiEnabled) {
                // Put editors back in the loop anyway
                // Why? because if COI is enabled, we will unassign an editor who declares a COI
                // The goal is to make sure editors receive comments even before checking the COI
                $recipients = $recipients + $editors;
            }
            $CC = $paper->extractCCRecipients($recipients);
        } catch (Zend_Db_Statement_Exception $e) {
            $logger?->critical($e);
        }


        if (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        $makeCopy = true; // en fonction du type de commentaire, pour éviter de recopier le même fichier : si une copie existe dèjà.

        $recipientTags = [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_COMMENT => (isset($options['replayedTo']) && $options['replayedTo'] instanceof Episciences_Comment) ? $options['replayedTo']->getMessage() : $oComment->getMessage(),
            Episciences_Mail_Tags::TAG_PAPER_URL => $this->buildAdminPaperUrl($docId),
            Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME => Episciences_Auth::getScreenName(),
            Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
            Episciences_Mail_Tags::TAG_SENDER_EMAIL => Episciences_Auth::getEmail(),
        ];

        if ($oComment->isEditorComment() || $oComment->isSuggestion() || $oComment->getType() === Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR) {
            $recipientTags[Episciences_Mail_Tags::TAG_EDITOR_SCREEN_NAME] = $commentator->getScreenName();
            $recipientTags[Episciences_Mail_Tags::TAG_EDITOR_FULL_NAME] = $commentator->getFullName();
        } elseif ($oComment->getType() === Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR) {
            // For author-to-editor messages, the commentator is the author
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_SCREEN_NAME] = $commentator->getScreenName();
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME] = $commentator->getFullName();
        } elseif($paper->isOwner()){
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_SCREEN_NAME] = Episciences_Auth::getScreenName();
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME] = Episciences_Auth::getFullName();

        } else {
            $owner = $paper->getOwner();
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_SCREEN_NAME] = $owner?->getScreenName();
            $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME] = $owner?->getFullName();
        }

        if ($oComment->getFile()) { //  attachment file
            $attachmentsFiles[$oComment->getFile()] = $oComment->getFilePath();
        }

        $attachmentsFiles = !empty($additionalAttachments) ? array_merge($attachmentsFiles, $additionalAttachments) : $attachmentsFiles;

        switch ($oComment->getType()) {
            case Episciences_CommentsManager::TYPE_INFO_REQUEST:
                $makeCopy = false; // see "save_contributor_answer" function: makeCopy = true
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_FROM_REVIEWER_TO_CONTRIBUTOR_EDITOR_COPY;
                break;
            case  Episciences_CommentsManager::TYPE_SUGGESTION_ACCEPTATION:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUGGEST_ACCEPTATION;
                break;
            case  Episciences_CommentsManager::TYPE_SUGGESTION_NEW_VERSION:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUGGEST_NEW_VERSION;
                break;
            case  Episciences_CommentsManager::TYPE_SUGGESTION_REFUS:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_SUGGEST_REFUSAL;
                break;
            case Episciences_CommentsManager::TYPE_INFO_ANSWER:
                $makeCopy = false; // see "save_reviewer_comment" function: makeCopy = true
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_ANSWER_EDITOR_COPY;
                break;
            case Episciences_CommentsManager::TYPE_AUTHOR_COMMENT:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_AUTHOR_COMMENT_EDITOR_COPY;
                break;
            case Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_FROM_AUTHOR_TO_EDITOR_EDITOR_COPY;
                break;
            case Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR:
                // Use generic template for editors (no specific template exists for this case)
                // The author receives TYPE_PAPER_COMMENT_FROM_EDITOR_TO_AUTHOR_AUTHOR_COPY (handled separately below)
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_BY_EDITOR_EDITOR_COPY;
                break;
            default:
                $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_BY_EDITOR_EDITOR_COPY;
        }

        if (!empty($tags)) {
            $recipientTags += $tags;
        }

        $nbNotifications = 0; // si = count($recipients) : tous les mails sont envoyés

        foreach ($recipients as $uid => $recipient) {

            $locale = $recipient->getLangueid();

            // Add article relationship and action tags for author-to-editor messages (for editors)
            if ($isAuthorEditorCommunication && $oComment->getType() === Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR) {
                $recipientTags[Episciences_Mail_Tags::TAG_ARTICLE_RELATIONSHIP] = Zend_Registry::get('Zend_Translate')->translate("un article dont vous êtes responsable", $locale);
                // Determine if this is a reply or a new message
                $recipientTags[Episciences_Mail_Tags::TAG_AUTHOR_ACTION] = $oComment->getParentid()
                    ? Zend_Registry::get('Zend_Translate')->translate('a répondu à votre message concernant', $locale)
                    : Zend_Registry::get('Zend_Translate')->translate('vous a envoyé un message concernant', $locale);
            }

            try {
                $recipientTags[Episciences_Mail_Tags::TAG_SUBMISSION_DATE] = $this->view->Date($paper->getSubmission_date(), $locale);
                $recipientTags[Episciences_Mail_Tags::TAG_ARTICLE_TITLE] = $paper->getTitle($locale, true);
                $recipientTags[Episciences_Mail_Tags::TAG_AUTHORS_NAMES] = $paper->formatAuthorsMetadata($locale);
                if (Episciences_Mail_Send::sendMailFromReview($recipient, $templateType, $recipientTags, $paper, Episciences_Auth::getUid(), $attachmentsFiles, $makeCopy, $CC)) {
                    ++$nbNotifications;
                } else {
                    $logger?->warning('FAILED_TO_WRITE_NEW_COMMENT_NOTIFICATION_TO_RECIPIENT_' . $uid);
                }
                $makeCopy = false;
            } catch (Exception $e) {
                // Catch-all: a failure on one editor must not prevent notifying the others nor the author
                $logger?->warning('FAILED_TO_SEND_NEW_COMMENT_NOTIFICATION_TO_RECIPIENT_' . $uid . ' : ' . $e);
                continue;
            }

            // reset $CC
            $CC = [];
        }

        // For author-to-editor messages, also notify co-authors
        $coAuthorsNotifiedCount = 0;
        $totalCoAuthorsToNotify = 0;
        if ($oComment->getType() === Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR) {
            try {
                // Get co-authors to notify them
                // Use pre-fetched co-authors from options if available to avoid duplicate DB query
                $coAuthors = $options['coAuthors'] ?? [];
                if (empty($coAuthors)) {
                    try {
                        $coAuthors = $paper->getCoAuthors();
                    } catch (Zend_Db_Statement_Exception $e) {
                        trigger_error('Error fetching co-authors for notification: ' . $e->getMessage());
                        $coAuthors = [];
                    }
                }

                // Remove the author who sent the message from co-authors list to avoid duplicate email
                unset($coAuthors[$commentatorUid]);
                $totalCoAuthorsToNotify = count($coAuthors);

                // Send notification to each co-author
                if (!empty($coAuthors)) {
                    $paperUrl = $this->buildPublicPaperUrl($docId);

                    foreach ($coAuthors as $coAuthorUid => $coAuthor) {
                        try {
                            // Verify co-author is still valid before sending (race condition protection)
                            if (!$paper->isCoAuthorByUid($coAuthorUid)) {
                                // A former co-author is not a recipient: do not expect a notification
                                --$totalCoAuthorsToNotify;
                                $logger?->info('Skipping notification to former co-author UID ' . $coAuthorUid);
                                continue;
                            }

                            $coAuthorLocale = $coAuthor->getLangueid();

                            // Prepare email tags for co-author with personalized article relationship
                            $coAuthorTags = [
                                Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
                                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($coAuthorLocale, true),
                                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($coAuthorLocale),
                                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $coAuthorLocale),
                                Episciences_Mail_Tags::TAG_COMMENT => $oComment->getMessage(),
                                Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl,
                                Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME => $commentator->getScreenName(),
                                Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => $commentator->getFullName(),
                                Episciences_Mail_Tags::TAG_SENDER_EMAIL => $commentator->getEmail(),
                                Episciences_Mail_Tags::TAG_AUTHOR_SCREEN_NAME => $commentator->getScreenName(),
                                Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME => $commentator->getFullName(),
                                // Personalized message for co-authors
                                Episciences_Mail_Tags::TAG_ARTICLE_RELATIONSHIP => Zend_Registry::get('Zend_Translate')->translate("un article que vous avez co-signé", $coAuthorLocale),
                                // Action description for co-authors (third person)
                                Episciences_Mail_Tags::TAG_AUTHOR_ACTION => $oComment->getParentid()
                                    ? Zend_Registry::get('Zend_Translate')->translate('a répondu aux rédacteurs concernant', $coAuthorLocale)
                                    : Zend_Registry::get('Zend_Translate')->translate('a envoyé un message aux rédacteurs concernant', $coAuthorLocale)
                            ];

                            // Merge with additional tags if provided
                            if (!empty($tags)) {
                                $coAuthorTags = array_merge($tags, $coAuthorTags);
                            }

                            // Send email to co-author using the dedicated co-author template
                            $coAuthorNotificationSent = Episciences_Mail_Send::sendMailFromReview(
                                $coAuthor,
                                Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_FROM_AUTHOR_TO_EDITOR_COAUTHOR_COPY,
                                $coAuthorTags,
                                $paper,
                                $commentatorUid,
                                $attachmentsFiles,
                                true,
                                []
                            );

                            if (!$coAuthorNotificationSent) {
                                $logger?->warning('FAILED_TO_WRITE_AUTHOR_MESSAGE_NOTIFICATION_TO_COAUTHOR_UID_' . $coAuthorUid);
                                continue;
                            }

                            ++$nbNotifications;
                            ++$coAuthorsNotifiedCount;
                        } catch (Exception $e) {
                            $logger?->warning('FAILED_TO_SEND_AUTHOR_MESSAGE_NOTIFICATION_TO_COAUTHOR_' . $coAuthorUid . ': ' . $e->getMessage());
                            continue;
                        }
                    }
                }
            } catch (Exception $e) {
                $logger?->warning('FAILED_TO_SEND_AUTHOR_MESSAGE_NOTIFICATION_TO_COAUTHORS: ' . $e->getMessage());
            }
        }

        // For editor messages to authors, notify the author (main author + co-authors in CC)
        $authorNotificationSent = false;
        if ($oComment->getType() === Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR) {
            try {
                $parentCommentId = $oComment->getParentid();
                $parentComment = null;
                $author = null;

                if ($parentCommentId) {
                    // This is a reply to an author's message - notify the author of the parent comment
                    $parentComment = $options['parentComment'] ?? null;
                    if (!$parentComment) {
                        $parentComment = new Episciences_Comment();
                        if (!$parentComment->find($parentCommentId)) {
                            $parentComment = null;
                        }
                    }
                    if ($parentComment) {
                        $author = new Episciences_User();
                        $author->findWithCAS($parentComment->getUid());
                    }
                } else {
                    // This is a new message from editor - notify the paper owner (main author)
                    $author = $paper->getOwner();
                }

                if (!$author) {
                    $logger?->warning('EDITOR_TO_AUTHOR_NOTIFICATION_RECIPIENT_NOT_FOUND_DOCID_' . $docId . '_PCID_' . $oComment->getPcid());
                } else {
                    $authorLocale = $author->getLangueid();

                    // Build paper URL for author (public URL, not admin URL)
                    $paperUrl = $this->buildPublicPaperUrl($docId);

                    // Check if editor names should be disclosed to authors
                    $review = Episciences_ReviewsManager::find($paper->getRvid());
                    $discloseEditorNames = $review instanceof Episciences_Review
                        ? $review->getSetting(Episciences_Review::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS)
                        : false;
                    $discloseEditorNames = filter_var($discloseEditorNames, FILTER_VALIDATE_BOOLEAN);

                    // Use anonymous name if option is disabled
                    $senderFullName = $discloseEditorNames
                        ? Episciences_Auth::getFullName()
                        : Zend_Registry::get('Zend_Translate')->translate('Un rédacteur', $authorLocale);

                    // Prepare email tags for author
                    $authorTags = [
                        Episciences_Mail_Tags::TAG_SENDER_EMAIL => Episciences_Auth::getEmail(),
                        Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => $senderFullName,
                        Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME => Episciences_Auth::getScreenName(),
                        Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
                        Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($authorLocale, true),
                        Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($authorLocale),
                        Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $authorLocale),
                        Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl,
                        Episciences_Mail_Tags::TAG_ANSWER => $oComment->getMessage()
                    ];

                    // Add parent comment info and action description for replies vs new messages
                    if ($parentComment) {
                        $authorTags[Episciences_Mail_Tags::TAG_COMMENT] = $parentComment->getMessage();
                        $authorTags[Episciences_Mail_Tags::TAG_COMMENT_DATE] = $this->view->Date($parentComment->getWhen(), $authorLocale);
                        $authorTags[Episciences_Mail_Tags::TAG_EDITOR_ACTION] = Zend_Registry::get('Zend_Translate')->translate('a répondu à votre message concernant', $authorLocale);
                    } else {
                        // For new messages, use the editor's message as the comment
                        $authorTags[Episciences_Mail_Tags::TAG_COMMENT] = $oComment->getMessage();
                        $authorTags[Episciences_Mail_Tags::TAG_EDITOR_ACTION] = Zend_Registry::get('Zend_Translate')->translate('vous a envoyé un message concernant', $authorLocale);
                    }

                    // Merge with additional tags if provided
                    if (!empty($tags)) {
                        $authorTags = array_merge($tags, $authorTags);
                    }

                    // Get co-authors to CC them on the email
                    // Use pre-fetched co-authors from options if available to avoid duplicate DB query
                    $coAuthors = $options['coAuthors'] ?? [];
                    if (empty($coAuthors)) {
                        try {
                            $coAuthors = $paper->getCoAuthors();
                        } catch (Zend_Db_Statement_Exception $e) {
                            trigger_error('Error fetching co-authors for CC: ' . $e->getMessage());
                            $coAuthors = [];
                        }
                    }
                    // Remove the main recipient from CC to avoid duplicate email
                    unset($coAuthors[$author->getUid()]);

                    // Filter out co-authors who are no longer valid (race condition protection)
                    $coAuthors = array_filter($coAuthors, function ($coAuthor, $uid) use ($paper) {
                        return $paper->isCoAuthorByUid($uid);
                    }, ARRAY_FILTER_USE_BOTH);

                    // Send email to author with co-authors in CC
                    $authorNotificationSent = Episciences_Mail_Send::sendMailFromReview(
                        $author,
                        Episciences_Mail_TemplatesManager::TYPE_PAPER_COMMENT_FROM_EDITOR_TO_AUTHOR_AUTHOR_COPY,
                        $authorTags,
                        $paper,
                        Episciences_Auth::getUid(),
                        $attachmentsFiles,
                        true,
                        $coAuthors
                    );

                    if ($authorNotificationSent) {
                        ++$nbNotifications;
                    } else {
                        $logger?->warning('FAILED_TO_WRITE_EDITOR_RESPONSE_NOTIFICATION_TO_AUTHOR_UID_' . $author->getUid());
                    }
                }
            } catch (Exception $e) {
                $logger?->warning('FAILED_TO_SEND_EDITOR_RESPONSE_NOTIFICATION_TO_AUTHOR: ' . $e->getMessage());
            }
        }

        // For TYPE_AUTHOR_TO_EDITOR, success if:
        // - All editors in $recipients were notified (if any), AND
        // - All co-authors were notified (if any)
        if ($oComment->getType() === Episciences_CommentsManager::TYPE_AUTHOR_TO_EDITOR) {
            // Expected notifications: editors (if any) + total co-authors to notify
            // (not $coAuthorsNotifiedCount which only tracks successes, making the comparison always true)
            $expectedNotifications = count($recipients) + $totalCoAuthorsToNotify;
            return $nbNotifications === $expectedNotifications;
        }

        // For TYPE_EDITOR_TO_AUTHOR, success if:
        // - All editors in $recipients were notified (if any), AND
        // - The author was notified
        // This handles the case where $recipients is empty (editor responding is the only assigned editor)
        if ($oComment->getType() === Episciences_CommentsManager::TYPE_EDITOR_TO_AUTHOR) {
            // Expected notifications: editors (if any) + the author, always expected:
            // an unresolved author or an exception before the send is a failure, not a success
            $expectedNotifications = count($recipients) + 1;
            return $nbNotifications === $expectedNotifications;
        }

        return count($recipients) === $nbNotifications;
    }

    /**
     * retourne tous les préparateurs de copie d'un article, excepté l'auteur de l'article
     * @param Episciences_Paper $paper
     * @param bool $withCasData
     * @return Episciences_CopyEditor[] || []
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    protected function getAllCopyEditors(Episciences_Paper $paper, bool $withCasData = true): array
    {
        // Préparateurs de copie
        $assignedCopyEditors = Episciences_PapersManager::getCopyEditors($paper->getDocid(), true, $withCasData);

        // Auteur de l'article
        if (array_key_exists($paper->getUid(), $assignedCopyEditors)) {
            unset($assignedCopyEditors[$paper->getUid()]);
        }
        return $assignedCopyEditors;
    }

    /**
     * @param int $docId
     * @return string
     */
    public function buildAdminPaperUrl(int $docId): string
    {
        $adminPaperUrl = $this->view->url(
            [
                self::CONTROLLER => self::ADMINISTRATE_PAPER_CONTROLLER,
                self::ACTION => 'view',
                'id' => $docId
            ],
            null,
            true // without the parameters of the current request
        );

        // SECURITY FIX: Use trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME']
        return APPLICATION_URL . $adminPaperUrl;
    }

    /**
     * @param int $docId
     * @return string
     */
    public function buildPublicPaperUrl(int $docId): string
    {
        $paperUrl = $this->view->url(
            [
                self::CONTROLLER => self::PUBLIC_PAPER_CONTROLLER,
                self::ACTION => 'view',
                'id' => $docId
            ],
            null,
            true // without the parameters of the current request
        );

        // SECURITY FIX: Use trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME']
        return APPLICATION_URL . $paperUrl;
    }

    /**
     * @param Episciences_Paper $paper
     * @param string $templateType
     * @param Episciences_User|null $principalRecipient : action initiator
     * @param array $tags
     * @param array $attachments
     * @param boolean $strict = true : prendre en compte le module de notifications
     * @param array $ignoredRecipients
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    public function notifyManagers(Episciences_Paper $paper, string $templateType, Episciences_User $principalRecipient = null, array $tags = [], array $attachments = [], bool $strict = true, array $ignoredRecipients = []): void
    {
        $docId = (int)$paper->getDocid();

        $tags = array_merge(
            [Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_PAPER_URL => $this->buildAdminPaperUrl($docId)
            ],
            $tags
        );

        $recipients = $this->getAllEditors($paper) + $this->getAllCopyEditors($paper);

        Episciences_Review::checkReviewNotifications($recipients, $strict);

        foreach ($ignoredRecipients as $uid => $recep) {
            unset($recipients[$uid]);
        }

        $principalRecipientUid = (null !== $principalRecipient) ? $principalRecipient->getUid() : null;

        Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);


        $CC = $paper->extractCCRecipients($recipients, $principalRecipientUid);

        if ($principalRecipientUid) {
            $recipients = [$principalRecipientUid => $principalRecipient];

        } elseif (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        foreach ($recipients as $recipient) {
            $locale = $recipient->getLangueid();
            $tags[Episciences_Mail_Tags::TAG_ARTICLE_TITLE] = $paper->getTitle($locale, true);
            $tags[Episciences_Mail_Tags::TAG_AUTHORS_NAMES] = $paper->formatAuthorsMetadata($locale);
            $tags[Episciences_Mail_Tags::TAG_SUBMISSION_DATE] = Episciences_View_Helper_Date::Date($paper->getSubmission_date(), $locale);
            Episciences_Mail_Send::sendMailFromReview($recipient, $templateType, $tags, $paper, null, $attachments, false, $CC);
            //reset $CC
            $CC = [];
        }
    }

    /**
     * @param Episciences_User|null $principalRecipient : action initiator
     * @param boolean $strict = true : prendre en compte le module de notifications
     * @throws JsonException
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    protected function paperStatusChangedNotifyManagers(Episciences_Paper $paper, string $templateType, Episciences_User $principalRecipient = null, array $tags = [], array $attachments = [], bool $strict = true, array $ignoredRecipients = []): void
    {
        $this->notifyManagers($paper, $templateType, $principalRecipient, $tags, $attachments, $strict, $ignoredRecipients);
    }

    /**
     * @param string $message : message initial
     * @param string $alert
     * @return string
     * @throws Zend_Exception
     */
    protected function buildAlertMessage(string $message = '', string $alert = ''): string
    {
        $translator = Zend_Registry::get('Zend_Translate');
        $alert = $translator->translate($alert);
        $message .= '<div class="panel panel-danger">';
        $message .= '<div class="panel-heading"><strong>' . $translator->translate("Êtes-vous sûr ?") . '</strong></div>';
        $message .= '<div class="panel-body">';
        $message .= '<span class="fas fa-exclamation-triangle fa-lg" style="margin-right: 5px;"></span>';
        $message .= $alert;
        $message .= '</div>';
        $message .= '</div>';
        return $message;
    }

    /**
     * Show an error message on the next page displayed; the message is translated when it is displayed
     */
    protected function addErrorFlashMessage(string $message): void
    {
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
    }

    /**
     * @param Episciences_Paper $paper
     * @return array
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    protected function getEditors(Episciences_Paper $paper): array
    {

        $journalSettings = Zend_Registry::get('reviewSettings');

        // fetch all editors (chief editors included)
        $editors = Episciences_Review::getEditors(false);

        if (isset($journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED]) && $journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED]) {
            foreach ($this->usersWithReportedCoiProcessing($paper, 'editor') as $uid => $user) {
                unset($editors[$uid]);
            }
        }

        return $editors;

    }

    /**
     * @param Episciences_Paper $paper
     * @return array
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    protected function getCopyEditors(Episciences_Paper $paper): array
    {

        // fetch all copy editors
        $copyEditors = Episciences_Review::getCopyEditors();

        $journalSettings = Zend_Registry::get('reviewSettings');

        if (isset($journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED]) && $journalSettings[Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED]) {
            foreach ($this->usersWithReportedCoiProcessing($paper, 'copy_editor') as $uid => $user) {
                unset($copyEditors[$uid]);
            }
        }

        return $copyEditors;
    }

    /**
     * [COI] When assigning an editors/copy editors ; propose only editors/copy Editors that have not reported a COI
     * @param Episciences_Paper $paper
     * @param string $role
     * @param string $answer
     * @return array
     * @throws JsonException
     * @throws Zend_Db_Statement_Exception
     */
    protected function usersWithReportedCoiProcessing(Episciences_Paper $paper, string $role = 'user', string $answer = Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'] ): array
    {
        $result = [];

        if ($role === 'editor') {
            $user = new Episciences_Editor();

        } elseif ($role === 'copy_editor') {
            $user = new Episciences_CopyEditor();

        } else {
            $user = new Episciences_User();

        }

        $uidS = Episciences_Paper_ConflictsManager::fetchSelectedCol('by', ['answer' => $answer, 'paper_id' => $paper->getPaperid()]);

        foreach ($uidS as $uid) {

            $user->find($uid);
            $result[$uid] = $user;
        }

        return $result;

    }


    /**
     * @param Episciences_Paper $paper
     * @param array $removed
     * @param string $paper_url
     * @param string $userAssignment
     * @param int|null $unassignedBy default: null [automatically: by system]
     * @param array $cc
     * @return array
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    protected function unssignUser(
        Episciences_Paper $paper,
        array             $removed,
        string            $paper_url = '',
        string            $userAssignment = Episciences_User_Assignment::ROLE_EDITOR,
        int               $unassignedBy = null,
        array             $cc = []
    ): array
    {
        $loggerType = Episciences_Paper_Logger::CODE_EDITOR_UNASSIGNMENT;
        $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_EDITOR_UNASSIGN;

        if ($userAssignment === Episciences_Acl::ROLE_COPY_EDITOR) {
            $loggerType = Episciences_Paper_Logger::CODE_COPY_EDITOR_UNASSIGNMENT;
            $templateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_COPY_EDITOR_UNASSIGN;
        }

        $communTags = [
            Episciences_Mail_Tags::TAG_SENDER_EMAIL => Episciences_Auth::getEmail(),
            Episciences_Mail_Tags::TAG_SENDER_FULL_NAME => Episciences_Auth::getFullName(),
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_PAPER_URL => $paper_url
        ];

        foreach ($removed as $uid) {

            // fetch user details
            $assignedUser = new Episciences_User;
            $assignedUser->findWithCAS($uid);
            $locale = $assignedUser->getLangueid();

            // save unassignment
            try {
                $aid = $paper->unassign($uid, $userAssignment);

            } catch (Exception $e) {
                trigger_error($e . ' : UNASSIGN_USER_UID : ' . $assignedUser->getUid() . ' Paper ID : ' . $paper->getDocid());
                continue;
            }

            // log unassignment
            if (
                !$paper->log($loggerType, $unassignedBy, ["aid" => $aid, "user" => $assignedUser->toArray()])
            ) {
                trigger_error('Error: failed to log ' . $loggerType . ' AID : ' . $aid . ' UID : ' . $assignedUser->getUid());
            }


            $tags = array_merge($communTags, [
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata($locale),
                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),

            ]);

            if (!empty($cc)) {
                unset($cc[$uid]);
            }

            Episciences_Mail_Send::sendMailFromReview($assignedUser, $templateType, $tags, $paper, null, [], false, $cc);


        }

        return $removed;
    }

    /**
     * Create rating report
     * @param Episciences_Paper $paper
     * @param int $reviewerUid
     * @return Episciences_Rating_Report|null
     */
    protected function createRatingReport(Episciences_Paper $paper, int $reviewerUid = 0): ?Episciences_Rating_Report
    {
        $report = null;

        if ($reviewerUid <= 0) {
            return null;
        }

        $docId = $paper->getDocid();

        $grid = $paper->getGridPath();

        if ($grid) {

            $report = new Episciences_Rating_Report();
            $report->setDocid($docId);
            $report->setUid($reviewerUid);
            $report->loadXML($grid);

            if (!$report->save()) {
                trigger_error(sprintf('Saving Report for paperId %s and UID %s', $docId, $reviewerUid), E_USER_ERROR);
            }

        } else {
            trigger_error('GRID_NOT_EXISTS_FAILED_TO_CREATE_RATING_REPORT_REVIEWER_UID_' . $reviewerUid . '_DOCID_' . $docId, E_USER_ERROR);
        }

        return $report;
    }

    /**
     * Applies all the side effects of a reviewer accepting an invitation:
     * invitation answer, invitation status, active assignment, alias, rating
     * report, log entry, paper-status refresh and the acceptance e-mails.
     *
     * This is shared between the reviewer self-acceptance flow
     * (ReviewerController) and the editor "accept on behalf" flow
     * (AdministratepaperController). The user account must already be resolved by
     * the caller; this method never touches the session identity.
     *
     * @param Episciences_User_Invitation $oInvitation
     * @param Episciences_User_Assignment $assignment Original (pending/expired) assignment.
     * @param Episciences_Paper $paper
     * @param Episciences_Reviewer $user Resolved reviewer account.
     * @param int|null $acceptedByUid UID of the editor acting on behalf, null for a self-acceptance.
     * @return Episciences_User_Assignment The newly created active assignment.
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    protected function performReviewerInvitationAcceptance(
        Episciences_User_Invitation $oInvitation,
        Episciences_User_Assignment $assignment,
        Episciences_Paper           $paper,
        Episciences_Reviewer        $user,
        ?int                        $acceptedByUid = null
    ): Episciences_User_Assignment
    {
        // save invitation answer
        $oInvitationAnswer = new Episciences_User_InvitationAnswer();
        $oInvitationAnswer->setId($oInvitation->getId());
        $oInvitationAnswer->setAnswer(Episciences_User_InvitationAnswer::ANSWER_YES);
        $oInvitationAnswer->save();

        // update invitation status
        $oInvitation->setStatus($oInvitation::STATUS_ACCEPTED);
        $oInvitation->save();

        // paper assignment
        /** @var Episciences_User_Assignment $newAssignment */
        $newAssignment = $user->assign($assignment->getItemid(), ['deadline' => $assignment->getDeadline()])[0];
        $newAssignment->setInvitation_id($oInvitation->getId());
        $newAssignment->save();
        $itemId = $assignment->getItemid();

        // if needed, create an alias
        if ($paper->getPaperid() !== $itemId) { // new version
            if ($user->hasAlias($itemId, false)) { // already has an alias for at least one version
                $user->createAlias($itemId, $user->getAlias($itemId, false));
            } else {
                $user->createAlias($itemId);
            }
        } elseif (!$user->hasAlias($itemId)) { // first version
            $user->createAlias($itemId);
        }

        $uid = $user->getUid();

        // create rating report
        $this->createRatingReport($paper, $uid);

        // log reviewer assignment to paper
        $logDetail = [
            'invitation_answer_id' => $oInvitationAnswer->getId(),
            'invitation_id' => $oInvitation->getId(),
            'assignment_id' => $newAssignment->getId(),
            'user' => array_merge($user->toArray(), ['alias' => $user->getAlias($assignment->getItemid())]),
        ];

        if ($acceptedByUid !== null) {
            // acceptance performed by an editor on behalf of the reviewer:
            // record who did it so it appears in the paper history.
            $logDetail['accepted_by'] = [
                'uid' => $acceptedByUid,
                'fullname' => Episciences_Auth::getFullName(),
                'screen_name' => Episciences_Auth::getScreenName(),
            ];
        }

        $paper->log(Episciences_Paper_Logger::CODE_REVIEWER_INVITATION_ACCEPTED, $uid, $logDetail);

        // update paper status
        $paper->ratingRefreshPaperStatus();

        $this->emailSendingProcessing($user, $paper, $newAssignment);

        return $newAssignment;
    }

    /**
     * Send e-mails for reviewer and editorial committee following an invitation answer.
     *
     * @param Episciences_User $user
     * @param Episciences_paper $paper
     * @param Episciences_User_Assignment $assignment
     * @param string $reviewerAnswer
     * @param array $data
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    protected function emailSendingProcessing(Episciences_User $user, Episciences_paper $paper, Episciences_User_Assignment $assignment, string $reviewerAnswer = Episciences_User_InvitationAnswer::ANSWER_YES, array $data = []): void
    {
        $locale = $user->getLangueid(true);

        $docId = $paper->getDocid();
        $reviewerUid = $user->getUid();

        $ratingUrl = $this->view->url(['controller' => 'paper', 'action' => 'rating', 'id' => $docId]);
        // SECURITY FIX: Use trusted APPLICATION_URL instead of $_SERVER['SERVER_NAME'] to prevent Host Header Injection
        $ratingUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($ratingUrl, '/');

        $adminPaperUrl = $this->view->url(['controller' => 'administratepaper', 'action' => 'view', 'id' => $docId]);
        $adminPaperUrl = rtrim(APPLICATION_URL, '/') . '/' . ltrim($adminPaperUrl, '/');

        $reviewerTemplateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_ACCEPTATION_REVIEWER_COPY;
        $editorialCommitteeTemplateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_ACCEPTATION_EDITOR_COPY;

        $commonTags = [
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            Episciences_Mail_Tags::TAG_AUTHORS_NAMES => $paper->formatAuthorsMetadata()
        ];

        $editorialCommitteeTags = [
            Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $user->getScreenName(),
            Episciences_Mail_Tags::TAG_REVIEWER_SCREEN_NAME => $user->getScreenName(),
            Episciences_Mail_Tags::TAG_PAPER_URL => $adminPaperUrl
        ];

        $reviewerTags = [Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true)];

        if ($reviewerAnswer === Episciences_User_InvitationAnswer::ANSWER_NO) { // declined

            $reviewerTemplateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_REFUSAL_REVIEWER_COPY;
            $editorialCommitteeTemplateType = Episciences_Mail_TemplatesManager::TYPE_PAPER_REVIEWER_REFUSAL_EDITOR_COPY;

            if (isset($data['suggestreviewer'])) {
                $commonTags[Episciences_Mail_Tags::TAG_REVIEWER_SUGGESTION] = $data['suggestreviewer'];
            }

            if (isset($data['comment'])) {
                $commonTags[Episciences_Mail_Tags::TAG_REFUSAL_REASON] = $data['comment'];

            }

        } else {

            $reviewerTags = array_merge(
                $reviewerTags, [
                Episciences_Mail_Tags::TAG_PAPER_URL => $ratingUrl,
                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale),
                Episciences_Mail_Tags::TAG_RATING_DEADLINE => $this->view->Date($assignment->getDeadline(), $locale)
            ]);

        }

        $reviewerTags = array_merge($commonTags, $reviewerTags);

        $editorialCommitteeTags = array_merge($commonTags, $editorialCommitteeTags);

        Episciences_Mail_Send::sendMailFromReview($user, $reviewerTemplateType, $reviewerTags, $paper);

        //  > editors + admins + secretaries + chief editors notifications
        $recipients = $paper->getEditors(true, true);
        Episciences_Review::checkReviewNotifications($recipients);

        Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $recipients);

        $CC = $paper->extractCCRecipients($recipients);

        if (empty($recipients)) {
            $recipients = $CC;
            $CC = [];
        }

        /** @var Episciences_User $recipient */
        foreach ($recipients as $recipient) {

            if ($reviewerUid === $recipient->getUid()) { // has already been notified as a reviewer
                continue;
            }

            $locale = $recipient->getLangueid(true);

            if ($reviewerAnswer === Episciences_User_InvitationAnswer::ANSWER_YES) {
                $editorialCommitteeTags [Episciences_Mail_Tags::TAG_RATING_DEADLINE] = $this->view->Date($assignment->getDeadline(), $locale);
            }

            $editorialCommitteeTags += [
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($locale, true),
                Episciences_Mail_Tags::TAG_SUBMISSION_DATE => $this->view->Date($paper->getSubmission_date(), $locale)
            ];

            Episciences_Mail_Send::sendMailFromReview($recipient, $editorialCommitteeTemplateType, $editorialCommitteeTags,
                $paper, null, [], false, $CC, null
            );
            //reset $CC
            $CC = [];

        }

    }


    /**
     * @param Episciences_Paper $paper
     * @return string
     */

    protected function getPlainPaperPassword(Episciences_Paper $paper): string
    {

        $sKey = '';
        $plainText = '';
        $cipherText = $paper->getPassword();

        if(empty($cipherText)){
            return '';
        }

        $path = Episciences_Review::getCryptoFile();

        if (!empty($path)) {

            $cryptoFile = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            if(array_key_exists('key', $cryptoFile)){
                $sKey = $cryptoFile['key'];
            }

            try {
                $plainText = Episciences_Tools::decryptWithKey($cipherText, Defuse\Crypto\Key::loadFromAsciiSafeString($sKey) );
            } catch (\Defuse\Crypto\Exception\EnvironmentIsBrokenException|\Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException | \Defuse\Crypto\Exception\BadFormatException $e) {
                $eMsg = 'paper-' . $paper->getDocid() . '_decryptWithPassword: ';
                $eMsg .= $e->getMessage();
                error_log($eMsg);
            }

        } else {
            error_log('Fatal error: missing file: ' . $path);
        }


        return $plainText;


    }

    /**
     * @param Episciences_Paper $paper
     * @return void
     */
    protected function deleteUnansweredInvitations(Episciences_Paper $paper): void
    {

        try {
            $unansweredInvitations = $paper->getInvitations([Episciences_User_Assignment::STATUS_PENDING], true)[Episciences_User_Assignment::STATUS_PENDING];

            foreach ($unansweredInvitations as $uInvitation) {

                $oAssignment = Episciences_User_AssignmentsManager::findById($uInvitation['ASSIGNMENT_ID']);


                if ($oAssignment->isTmp_user()) {
                    $reviewer = Episciences_TmpUsersManager::findById($oAssignment->getUid());
                    if ($reviewer) {
                        $reviewer->generateScreen_name();
                    }
                } else {
                    $reviewer = new Episciences_Reviewer;
                    $reviewer->findWithCAS($oAssignment->getUid());
                }

                $oInvitation = Episciences_User_InvitationsManager::findById($oAssignment->getInvitation_id());

                // cancel the invitation, as when a reviewer is removed: save() inserts a cancelled row (same AID),
                // which the cancelled assignment refers to
                $oInvitation->setStatus($oInvitation::STATUS_CANCELLED);
                $oInvitation->save();

                $params = [
                    'itemid' => $oAssignment->getItemid(),
                    'item' => Episciences_User_Assignment::ITEM_PAPER,
                    'roleid' => Episciences_User_Assignment::ROLE_REVIEWER,
                    'status' => Episciences_User_Assignment::STATUS_CANCELLED,
                    'tmp_user' => $oAssignment->isTmp_user()
                ];

                /** @var Episciences_User_Assignment $newAssignment */
                $newAssignment = Episciences_UsersManager::unassign($oAssignment->getUid(), $params)[0];
                $newAssignment->setInvitation_id($oInvitation->getId());

                $newAssignment->save();

                $logOptions = [
                    'aid' => $oAssignment->getId(),
                    'invitation_id' => $oInvitation->getId(),
                    'tmp_user' => $oAssignment->isTmp_user(),
                    'uid' => $oAssignment->getUid(),
                    'user' => $reviewer->toArray(),
                    'reason' =>  'accepted paper'
                ];


                $paper->log(Episciences_Paper_Logger::CODE_REVIEWER_UNASSIGNMENT, Episciences_Auth::getUid(), $logOptions);


                $tags[Episciences_Mail_Tags::TAG_ARTICLE_TITLE] = $paper->getTitle($reviewer->getLangueid(), true);
                $tags[Episciences_Mail_Tags::TAG_AUTHORS_NAMES] = $paper->formatAuthorsMetadata();
                $tags[Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME] = $reviewer->getScreenName();
                $tags[Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME] = $reviewer->getUsername();

                Episciences_Mail_Send::sendMailFromReview($reviewer, Episciences_Mail_TemplatesManager::TYPE_REVIEWER_PAPER_ACCEPTED_STOP_PENDING_REVIEWING, $tags, $paper);


            }


        } catch (Zend_Exception $e) {
            error_log($e->getMessage());
        }
    }

    protected function indexAndCOARNotify(Episciences_Paper $paper, Episciences_Review | bool $journal = false): void
    {
        $this->index($paper);
        $this->COARNotify($paper, $journal);
    }
}
