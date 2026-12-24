<?php

use Episciences\AppRegistry;
use Episciences\Http\PositiveId;
use Episciences\Mail\AuthPaperAccessProvider;
use Episciences\Mail\HistoryScope;
use Episciences\Mail\HtmlBody;
use Episciences\Mail\RecipientAccessDenied;
use Episciences\Mail\RecipientAccessPolicy;
use Episciences\Mail\RecipientListValidator;
use Episciences\Mail\RecipientScope;
use Episciences\Mail\RecipientSearchAudit;
use Episciences\Mail\RecipientSearchService;
use Episciences\Mail\RecipientSuggestions;
use Episciences\Mail\RefusalType;
use Episciences\Mail\SenderRoles;
use Episciences\Mail\Template\TemplateListBuilder;
use Episciences\Mail\TemplateVariantManager;
use Episciences\Security\AccessLog;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';

class AdministratemailController extends Episciences_Controller_Action
{
    private const string INCOMPLETE_VARIANT = 'Le type de refus, le nom, le sujet et le message sont obligatoires dans toutes les langues de la revue.';
    private const string INCOMPLETE_TEMPLATE = 'Le nom, le sujet et le message sont obligatoires dans toutes les langues de la revue.';

    /**
     * @var boolean
     */
    private $_allowedToEdit;

    public function init(): void
    {
        $isAllowed = Episciences_Auth::isSecretary() || Episciences_Auth::isWebmaster();

        if (!$isAllowed) {

            try {
                $journalSettings = Zend_Registry::get('reviewSettings');
                $isAllowed = isset($journalSettings[Episciences_Review::SETTING_EDITORS_CAN_EDIT_TEMPLATES]) &&
                    !empty($journalSettings[Episciences_Review::SETTING_EDITORS_CAN_EDIT_TEMPLATES]);

            } catch (Exception $e) {
                trigger_error($e->getMessage());
            }

        }

        $this->setAllowedToEdit($isAllowed);

    }

    public function indexAction()
    {
        $this->renderScript('index/submenu.phtml');
    }

    /**
     * list all mail templates
     */
    public function templatesAction(): void
    {
        $this->assignTemplateList();
        $this->view->csrfToken = Episciences_Csrf_Helper::getSessionToken();
    }

    /**
     * @return bool
     */
    public function isAllowedToEdit(): bool
    {
        return $this->_allowedToEdit;
    }

    /**
     * @param bool $allowedToEdit
     */
    public function setAllowedToEdit($allowedToEdit)
    {
        $this->_allowedToEdit = (bool)$allowedToEdit;
    }

    /**
     * template edit form (shown in modal)
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function edittemplateAction(): void
    {
        $request = $this->templateFormRequest();

        if ($request === null) {
            return;
        }

        $rawId = $request->getPost('id');
        $id = PositiveId::from($rawId);
        $oTemplate = new Episciences_Mail_Template();

        // only a default template or a custom template of the current journal can be edited
        if ($id === null || !$oTemplate->findForJournal($id, (int)RVID)) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal', ['template_id' => self::loggableId($rawId)]);
            $this->answerWithoutContent(404);
            return;
        }

        $langs = Episciences_Tools::getLanguages();
        $form = Episciences_Mail_TemplatesManager::getTemplateForm($oTemplate, $langs);

        $this->view->langs = $langs;
        $this->view->form = $form;
    }

    /**
     * form to add a variant to a default template (shown in modal), filled in with the texts the journal uses today
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function addvariantAction(): void
    {
        $request = $this->templateFormRequest();

        if ($request === null) {
            return;
        }

        $parent = $this->variantParent($request->getPost('id'));

        if ($parent === null) {
            $this->answerWithoutContent(404);
            return;
        }

        $baseKey = (string)$parent->getKey();
        $variant = new Episciences_Mail_Template();
        $variant->setRvcode(RVCODE);
        $variant->findByKey($baseKey); // the customised version of the journal, if there is one
        // The type is not filled in: chosen by default, it could be saved without having been read
        $variant->setIsVariant(true)->setRefusalType(null);

        $langs = Episciences_Tools::getLanguages();
        $form = Episciences_Mail_TemplatesManager::getTemplateForm($variant, $langs, $this->url(['controller' => 'administratemail', 'action' => 'savevariant', 'id' => (int)$parent->getId()]));

        // Neither is the name: two templates with the same name could not be told apart when refusing an article
        foreach ($form->getSubForms() as $subForm) {
            $subForm->getElement('name')?->setValue('');
        }

        $this->view->langs = $langs;
        $this->view->form = $form;
        $this->view->isLimitReached = count($this->variantManager()->findForJournal($baseKey, (int)RVID)) >= TemplateVariantManager::MAX_VARIANTS;
        $this->_helper->viewRenderer->setScriptAction('edittemplate');
    }

    /**
     * save custom template
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function savetemplateAction()
    {
        $request = $this->templateWriteRequest("Les modifications n'ont pas abouti !");

        if ($request === null) {
            return;
        }

        $id = PositiveId::from($request->getQuery('id'));
        [$options, $refusalType] = self::postedTemplate($request);
        $template = new Episciences_Mail_Template();

        // only a default template or a custom template of the current journal can be saved
        if (
            $id === null
            || $options === null
            || !$template->findForJournal($id, RVID)
            || !self::applyRefusalType($template, $refusalType)
        ) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, "Les modifications n'ont pas abouti !");
            return;
        }

        if (!self::hasEveryText($options, Episciences_Tools::getLanguages())) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, $template->isVariant() ? self::INCOMPLETE_VARIANT : self::INCOMPLETE_TEMPLATE);
            return;
        }

        $options['rvid'] = RVID;

        $template->setOptions($options);

        if ($template->save()) {
            $this->endTemplateWrite('success', 'Vos modifications ont bien été prises en compte');
        } else {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, "Les modifications n'ont pas abouti !");
        }
    }

    /**
     * add a variant to a default template, for the current journal
     * @throws Zend_Exception
     */
    public function savevariantAction(): void
    {
        $request = $this->templateWriteRequest("Les modifications n'ont pas abouti !");

        if ($request === null) {
            return;
        }

        [$options, $rawRefusalType] = self::postedTemplate($request);
        $parent = $options === null ? null : $this->variantParent($request->getQuery('id'));

        if ($options === null || $parent === null) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, "Les modifications n'ont pas abouti !");
            return;
        }

        $refusalType = is_string($rawRefusalType) ? RefusalType::tryFrom($rawRefusalType) : null;

        if ($refusalType === null || !self::hasEveryText($options, Episciences_Tools::getLanguages())) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, self::INCOMPLETE_VARIANT);
            return;
        }

        try {
            $this->variantManager()->create($parent, (int)RVID, (string)RVCODE, $refusalType, [
                'name' => $options['name'],
                'subject' => $options['subject'],
                'body' => $options['body'],
            ]);
            $this->endTemplateWrite('success', 'La variante a été ajoutée');
        } catch (OverflowException) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, 'Le nombre maximal de variantes est atteint : supprimez une variante pour en ajouter une autre.');
        } catch (RuntimeException $e) {
            AppRegistry::getMonoLogger()?->error('Mail template variant not created', ['rvid' => RVID, 'error' => $e->getMessage()]);
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, "Les modifications n'ont pas abouti !");
        }
    }

    /**
     * delete a custom template: the default template is restored, or the variant is removed
     */
    public function deletetemplateAction()
    {
        $request = $this->templateWriteRequest('Votre session a expiré, veuillez réessayer.');

        if ($request === null) {
            return;
        }

        $rawId = $request->getPost('id');
        $id = PositiveId::from($rawId);
        $template = new Episciences_Mail_Template();

        // only a custom template of the current journal can be deleted
        if ($id === null || !$template->findCustom($id, RVID)) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal', ['template_id' => self::loggableId($rawId)]);
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, 'La suppression du template personnalisé a échoué');
            return;
        }

        if ($template->delete()) {
            $this->endTemplateWrite('success', $template->isVariant() ? 'La variante a été supprimée' : 'Le template par défaut a été restauré');
        } else {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, 'La suppression du template personnalisé a échoué');
        }
    }

    /**
     * Request for a template form shown in a modal: a POST sent by a script, by a user allowed to edit the templates.
     * Null when it is refused: it is then already answered.
     */
    private function templateFormRequest(): ?Zend_Controller_Request_Http
    {
        $this->_helper->layout->disableLayout();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        $refusal = match (true) {
            !$this->isAllowedToEdit() => 'role_check',
            !$request->isXmlHttpRequest() => 'not_xhr',
            !$request->isPost() => 'not_post',
            default => null,
        };

        if ($refusal === null) {
            return $request;
        }

        AccessLog::denied(AccessLog::ACL_DENIED, $refusal);
        $this->answerWithoutContent(403);

        return null;
    }

    /**
     * Request that changes the templates: a POST carrying the session token, by a user allowed to edit them.
     * Null when it is refused: the user is then already redirected.
     *
     * @param string $tokenMessage message shown when the token is missing or expired
     */
    private function templateWriteRequest(string $tokenMessage): ?Zend_Controller_Request_Http
    {
        $this->_helper->layout->disableLayout();

        if (!$this->isAllowedToEdit()) {
            AccessLog::denied(AccessLog::ACL_DENIED, 'role_check');
            $this->_helper->redirector->gotoUrl($this->url(['controller' => 'error', 'action' => 'deny']));
            return null;
        }

        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if (!$request->isPost() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->endTemplateWrite(Ccsd_View_Helper_Message::MSG_ERROR, $tokenMessage);
            return null;
        }

        return $request;
    }

    /**
     * Back to the page the form was opened from, with a message
     */
    private function endTemplateWrite(string $namespace, string $message): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $page = $request->getQuery('page') === 'tagslist' ? 'tagslist' : 'templates';

        $this->_helper->FlashMessenger->setNamespace($namespace)->addMessage($message);
        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'administratemail', 'action' => $page]));
    }

    private function variantManager(): TemplateVariantManager
    {
        return new TemplateVariantManager(Zend_Db_Table_Abstract::getDefaultAdapter());
    }

    /**
     * Default template a variant is added to. Null, with the same answer, for an unknown template, a template of
     * another journal and a template that cannot have variants.
     */
    private function variantParent(mixed $rawId): ?Episciences_Mail_Template
    {
        $id = PositiveId::from($rawId);
        $parent = new Episciences_Mail_Template();

        if ($id !== null && $parent->findForJournal($id, (int)RVID) && TemplateVariantManager::acceptsVariants($parent)) {
            return $parent;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'template_not_in_journal', ['template_id' => self::loggableId($rawId)]);

        return null;
    }

    /**
     * Texts (see templateFormOptions()) and type of refusal of the posted template form
     *
     * @return array{array<string, array<string, string>>|null, mixed} the texts are null when the form is not the expected one
     */
    private static function postedTemplate(Zend_Controller_Request_Http $request): array
    {
        $post = $request->getPost();
        $refusalType = $post['refusal_type'] ?? null;
        unset($post['csrf_token'], $post['refusal_type']);
        $options = self::templateFormOptions($post, Episciences_Tools::getLanguages());

        if ($options === null) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'template_form_mismatch');
        }

        return [$options, $refusalType];
    }

    /**
     * Give the posted type of refusal to a template. An empty one is "unspecified", which a variant cannot be; without
     * any, the template keeps its own.
     *
     * @return bool false when the type is unknown, missing on a variant, or posted for a template that has none
     */
    private static function applyRefusalType(Episciences_Mail_Template $template, mixed $posted): bool
    {
        if ($posted === null) {
            return true;
        }

        $refusalType = is_string($posted) ? RefusalType::tryFrom($posted) : null;

        if (!$template->hasRefusalType() || ($refusalType === null && ($posted !== '' || $template->isVariant()))) {
            return false;
        }

        $template->setRefusalType($refusalType);

        return true;
    }

    /**
     * Whether the name, subject and body are filled in, in each language of the journal
     *
     * @param array<string, array<string, string>> $options field => language => text
     * @param array<string, string> $journalLanguages language names, keyed by language code
     */
    private static function hasEveryText(array $options, array $journalLanguages): bool
    {
        foreach (array_keys($journalLanguages) as $lang) {
            foreach (['name', 'subject', 'body'] as $field) {
                // An emptied editor still sends tags or non-breaking spaces
                $text = html_entity_decode(strip_tags($options[$field][$lang] ?? '', ['img']), ENT_QUOTES | ENT_HTML5);
                if (preg_match('/[^\s\x{00A0}]/u', $text) !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Template options (field => language => text) of the posted form: one entry per journal
     * language, holding the name, subject and body fields as text. Null for any other post.
     *
     * @param array<mixed> $post
     * @param array<string, string> $journalLanguages language names, keyed by language code
     * @return array<string, array<string, string>>|null
     */
    private static function templateFormOptions(array $post, array $journalLanguages): ?array
    {
        $options = [];

        foreach ($post as $lang => $data) {
            if (!is_string($lang) || !array_key_exists($lang, $journalLanguages) || !is_array($data)) {
                return null;
            }

            foreach ($data as $field => $value) {
                if (!in_array($field, ['name', 'subject', 'body'], true) || !is_string($value)) {
                    return null;
                }
                $options[$field][$lang] = $value;
            }
        }

        return $options === [] ? null : $options;
    }

    /**
     * mail history
     * @throws Zend_Exception
     * @throws Zend_Mail_Exception
     */
    public function historyAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isXmlHttpRequest()) {

            $this->_helper->layout()->disableLayout();
            $this->_helper->viewRenderer->setNoRender();

            $dataTableColumns = [
                '0' => 'subject',
                '1' => ['to', 'cc', 'bcc'],
                '2' => 'files',
                '3' => 'when'
            ];

            $post = $request->getParams();
            $limit = Ccsd_Tools::ifsetor($post['length'], '10');
            $offset = Ccsd_Tools::ifsetor($post['start'], '0');
            $search = Ccsd_Tools::ifsetor($post['search']['value'], '');
            // L'ordre est un tableau de tableaux, chaque tableau intérieur étant composé de deux éléments:
            // index de la colonne et la direction
            $requestOrder = Ccsd_Tools::ifsetor($post['order'], []);

            $options = [
                'limit' => $limit,
                'offset' => $offset
            ];

            $options['search'] = trim($search);

            if (!empty($requestOrder)) {
                $options['order'] = Episciences_Tools::dataTableOrder($requestOrder, $dataTableColumns);
            }

            $review = Episciences_ReviewsManager::find(RVID);
            $review->loadSettings();
            $scope = HistoryScope::forLoggedUser($review);
            $docIds = $scope->docIds;
            $options = $scope->historyOptions($options);
            $mails = new Episciences_Mail();
            // Le nombre total d'enregistrements, avant filtrage
            $historyCount = $mails->getCountHistory($docIds, $options);
            // Le nombre total d'eregistrements, après filtrage
            $historyFiltredCount = $mails->getCountHistory($docIds, $options, true);
            // La liste des mails
            $history = $mails->getHistory($docIds, $options, true);

            $tbody = ($historyCount > 0) ?
                $this->view->partial('administratemail/datatable_history.phtml', [
                    'history' => $history
                ]) :
                '';

            echo Episciences_Tools::getDataTableData($tbody, Episciences_Tools::dataTableDraw($post['draw'] ?? null), $historyCount, $historyFiltredCount);

        }
    }

    /**
     * mail detail (shown in modal)
     * @return void
     * @throws Zend_Mail_Exception
     */
    public function viewAction()
    {

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isXmlHttpRequest()) {
            $this->_helper->layout->disableLayout();
            $rawId = $request->getParam('id');
            $id = PositiveId::from($rawId);
            $oMail = new Episciences_Mail('UTF-8');
            $oMail->setRvid((int)RVID);

            // same scope as the history list (journal, allowed documents, conflicts of interest)
            $review = Episciences_ReviewsManager::find(RVID);
            $review->loadSettings();
            $scope = HistoryScope::forLoggedUser($review);
            $docIds = $scope->docIds;
            $options = $scope->historyOptions();

            if ($id === null || !$oMail->isInHistory($id, $docIds, $options) || !$oMail->find($id)) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'mail_not_in_journal', ['mail_id' => self::loggableId($rawId)]);
                $this->getResponse()->setHttpResponseCode(404);
                $this->view->mail = [];
                return;
            }

            $this->view->mail = $oMail->toArray(true);

        } else {
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
        }

    }

    /**
     * mailing module
     * @throws Exception
     */
    public function sendAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $post = $request->getPost();

        $ajax = (bool)$request->getParam('ajax');

        $this->checkEmailAttachmentsPath($ajax || isset($post['in_modal'])); //on submission of the form: $ajax === false

        // Git #61
        $docId = (int)$request->get('paper');

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $scope = $docId > 0 ? $this->recipientScope($db, $docId) : null;

        if ($docId > 0 && $scope === null) {
            // The form lists the participants of its paper: it is only about a paper the user may access
            $docId = 0;
        }

        if ($ajax) {

            $this->_helper->layout->disableLayout();
            $to_enabled = false;
            $button_enabled = false;
        } else {

            $to_enabled = true;
            $button_enabled = true;
        }

        $form = Episciences_Mail_Send::getForm(null, $button_enabled, $to_enabled, $docId);

        $isSendRequest = $post
            && !array_key_exists('ajax', $post)
            && (isset($post['submit']) || isset($post['docid'])); // Le changement de langue du site Web entraînera la resoumission du formulaire.

        $isTokenRefused = $isSendRequest && !Episciences_Csrf_Helper::validateRequestToken($request);

        // Read once: the paper loaded for the mail is the one checked here. Null: no paper; false: malformed
        $postedDocId = self::postedDocId($post);
        $sendScope = $isSendRequest && !$isTokenRefused && is_int($postedDocId) ? $this->recipientScope($db, $postedDocId) : null;
        // A mail about a paper is written into its history: only for a paper the user may access
        $isPaperRefused = $isSendRequest && !$isTokenRefused && $postedDocId !== null && $sendScope === null;

        if ($isTokenRefused || $isPaperRefused) {
            $reason = $isTokenRefused ? 'Votre session a expiré, veuillez réessayer.' : "Vous n'avez pas accès à cet article.";
            $message = '<p><strong>' . $this->view->translate("Votre message n'a pas pu être envoyé :") . '</strong></p>'
                . '<div>' . $this->view->translate($reason) . '</div>';

            if (isset($post['in_modal'])) {
                // Not a success status: the modal keeps the text typed by the user
                $this->_helper->layout->disableLayout();
                $this->_helper->viewRenderer->setNoRender();
                $this->getResponse()->setHttpResponseCode(403);
                echo $message;
                return;
            }

            // Nothing is sent, and the form is not filled with the refused request:
            // its values may come from another site, or be about a paper the user may not access
            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
        } elseif ($isSendRequest) {

            $checkedRecipients = $this->checkRecipients($db, $post, $sendScope);

            if ($checkedRecipients['isDetectedErrors']) {
                $form->setDefaults($post);
            }

            // Not refused: the posted paper, if any, is accessible ($sendScope is not null)
            $result = $this->sendMail($post, $checkedRecipients, is_int($postedDocId) ? $postedDocId : null);

            if ($result) {
                $this->_helper->layout->disableLayout();
                $this->_helper->viewRenderer->setNoRender();
                echo $result;
                return;
            }

        } else {

            $recipientId = $request->getParam('recipient');
            $js_recipient = is_numeric($recipientId) && (int)$recipientId > 0
                ? $this->prefilledRecipient($db, $scope ?? $this->recipientScope($db, null), (int)$recipientId, (bool)$request->getParam('tmp'), $docId)
                : null;

            if ($js_recipient !== null) {
                $this->view->js_recipient = RecipientSuggestions::toScriptJson($js_recipient);

                if ($ajax) {
                    $form->setDefaults(['to' => $js_recipient['fullname'] . ' <' . $js_recipient['mail'] . '>']);
                }
            }

        }

        $this->view->js_sender = RecipientSuggestions::senderJson();

        $this->view->form = $form;
        $this->view->ajax = $ajax;

    }

    /**
     * send a mail (process mailing form)
     * TODO: move this outside of the controller ?
     * @param array $post
     * @param ?int $docId paper of the mail, already checked as accessible to the sender
     * @return string|void
     * @throws Exception
     */
    private function sendMail(array $post, array $checkedRecipients, ?int $docId)
    {
        $paper = null;

        $isInModal = isset($post['in_modal']) && $post['in_modal']; // true: sent from the paper administration page

        /** @var Zend_View $selfView */
        $selfView = $this->view;

        // Contrôle des erreurs
        $errors = $checkedRecipients['errors'];
        $isEmptyMail = empty($post['subject']) && empty($post['content']) && empty($post[Episciences_Mail_Send::ATTACHMENTS]);

        if (!empty($errors) || $isEmptyMail) {

            // The attachments are kept: the form is sent again once corrected, with the same attachments

            $message = '<p><strong>' . $selfView->translate("Votre message n'a pas pu être envoyé :") . '</strong></p>';

            if (!empty($errors)) {

                foreach ($errors as $error) {
                    $text = $selfView->translate($error['message']);
                    $text = $error['argument'] === null ? $text : sprintf($text, $error['argument']);
                    $message .= '<div>' . $selfView->escape($text) . '</div>';
                }

            } else {
                $message .= $selfView->translate('Corps du message vide.');
            }

            if ($isInModal) {
                // Not a success status: the modal shows the message above the form, which keeps what was typed
                $this->getResponse()->setHttpResponseCode(422);
                return $message;
            }

            $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            return;
        }

        if ($docId !== null) {
            /** @var Episciences_Paper|false $paper */
            $paper = Episciences_PapersManager::get($docId);
        }

        $mail = $this->buildMail($post, $checkedRecipients['recipients'], $paper ?: null);

        if ($mail->writeMail()) {

            $message = '<strong>' . $selfView->translate("Votre e-mail a bien été envoyé.") . '</strong>';

            if ($paper) {

                try {
                    $paper->log(
                        Episciences_Paper_Logger::CODE_MAIL_SENT,
                        Episciences_Auth::getUid(),
                        ['id' => $mail->getId(), 'mail' => $mail->toArray()]
                    );
                } catch (Exception $e) {
                    AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE, 'context' => 'mail']);
                }

            } else {
                $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
            }

            Episciences_Auth::resetCurrentAttachmentsPath();


        } else {

            $message = '<strong>' . $selfView->translate("Une erreur interne s'est produite, veuillez recommencer.") . '</strong>';

            if ($isInModal) {
                // Not a success status: the modal keeps the form, to send it again
                $this->getResponse()->setHttpResponseCode(500);
            } else {
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            }

        }

        if ($isInModal) {
            return $message;
        }

        $this->_helper->redirector->gotoUrl($this->url(['controller' => 'administratemail', 'action' => 'send']));

    }

    /**
     * Build the mail of the mailing form (not sent)
     * @param array<string, mixed> $post
     * @param array{to: array<int, array<string, mixed>>, cc: array<int, array<string, mixed>>, bcc: array<int, array<string, mixed>>} $recipients
     * @throws Zend_Mail_Exception
     */
    private function buildMail(array $post, array $recipients, ?Episciences_Paper $paper): Episciences_Mail
    {
        $validator = new Zend_Validate_EmailAddress();

        // Récupération des destinataires
        $to = $recipients['to'];
        $cc = $recipients['cc'];
        $bcc = $recipients['bcc'];

        // récupération du contenu
        $subject = (!empty(Ccsd_Tools::ifsetor($post['subject']))) ? $post['subject'] : Zend_Registry::get('Zend_Translate')->translate('Aucun sujet');
        $content = Ccsd_Tools::clear_nl(Ccsd_Tools::ifsetor($post['content']));

        if (empty($content) && empty($post[Episciences_Mail_Send::ATTACHMENTS])) {
            $content = 'Empty message.';
        }

        $mail = new Episciences_Mail('UTF-8');
        $mail->setSubject($subject);
        // HTML of the mail editor
        $mail->setRawBody(HtmlBody::fromEditor($content));

        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_EMAIL, Episciences_Auth::getEmail());
        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, Episciences_Auth::getFullName());
        $mail->addTag(Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME, Episciences_Auth::getScreenName());

        // From & Reply-To are always built server-side: client-supplied values are ignored
        $mail->setFrom(RVCODE . '@' . DOMAIN, Episciences_Auth::getFullName());

        if ($validator->isValid(Episciences_Auth::getEmail())) {
            $mail->setReplyTo(Episciences_Auth::getEmail(), Episciences_Auth::getFullName());
        }

        foreach ($to as $recipient) {

            $postMailValidation = Episciences_Tools::postMailValidation($recipient['value']);
            $email = $postMailValidation['email'];
            $name = $postMailValidation['name'];

            if ($validator->isValid($email)) {
                $mail->addTo($email, $name);
            }
        }

        foreach ($cc as $recipient) {

            $postMailValidation = Episciences_Tools::postMailValidation($recipient['value']);
            $email = $postMailValidation['email'];
            $name = $postMailValidation['name'];

            if ($validator->isValid($email)) {
                $mail->addCc($email, $name);
            } else {
                trigger_error(RVCODE . 'FROM_MAILING_BAD_CC_MAIL: ' . $email);
            }
        }

        foreach ($bcc as $recipient) {

            $email = Episciences_Tools::postMailValidation($recipient['value'])['email'];

            if ($validator->isValid($email)) {
                $mail->addBcc($email);
            } else {
                trigger_error(RVCODE . 'FROM_MAILING_BAD_BCC_MAIL: ' . $email);
            }
        }

        if ($paper) {
            $mail->setDocid($paper->getDocid());
        }

        $mail->setUid(Episciences_Auth::getUid());

        if (isset($post[Episciences_Mail_Send::ATTACHMENTS])) {
            // Errors : si une erreur s'est produite lors de la validation d'un fichier attaché par exemple(voir es.fileupload.js)
            $attachments = Episciences_Tools::arrayFilterEmptyValues($post[Episciences_Mail_Send::ATTACHMENTS]);
            $path = Episciences_Tools::getAttachmentsPath();
            foreach ($attachments as $attachment) {
                $filepath = Episciences_Tools::resolveAttachmentPath($path, $attachment);
                if ($filepath !== null) {
                    $mail->addAttachedFile($filepath);
                }
            }
        }

        return $mail;
    }

    /**
     * Recipients search of the mail forms (JSON): GET, XHR only.
     *
     * Parameters: q (text search), role (editorial role listed without text), docid (paper of the mail: its
     * participants are listed first). Without q nor role, the participants of the paper are returned.
     * The users the caller may find are decided by RecipientAccessPolicy (the ACL only allows the editorial roles).
     */
    public function getrecipientsAction(): void
    {
        $this->_helper->getHelper('layout')->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $params = $request->isGet() && $request->isXmlHttpRequest() ? self::recipientSearchParams($request) : null;

        if ($params === null) {
            $this->sendRecipientsJson(400, ['error' => 'bad_request']);
            return;
        }

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $rvid = (int)RVID;

        try {
            $scope = $this->recipientAccessPolicy($db)->scope($params['docid']);
        } catch (RecipientAccessDenied) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'recipients_search_scope', ['docid' => $params['docid']]);
            $this->sendRecipientsJson(403, ['error' => 'forbidden']);
            return;
        }

        (new RecipientSearchAudit(
            new FilesystemAdapter('recipientSearch', RecipientSearchAudit::DEFAULT_WINDOW_SECONDS, dirname(APPLICATION_PATH) . '/cache/'),
            AppRegistry::getMonoLogger()
        ))->record((int)Episciences_Auth::getUid(), $rvid);

        $service = new RecipientSearchService($db);

        if ($params['q'] !== '') {
            $payload = ['results' => $service->search($rvid, $scope, $params['q'], $params['role'], $params['limit'] ?? RecipientSearchService::DEFAULT_LIMIT)];
        } elseif ($params['role'] !== null) {
            // truncated: the group has more users than listed
            $payload = $service->staffGroup($rvid, $scope, $params['role'], $params['limit'] ?? RecipientSearchService::STAFF_LIMIT);
        } else {
            $payload = ['results' => $service->paperParticipants($rvid, $scope)];
        }

        $this->sendRecipientsJson(200, $payload);
    }

    /**
     * @return ?array{q: string, role: ?string, docid: ?int, limit: ?int} null when a parameter is invalid
     */
    private static function recipientSearchParams(Zend_Controller_Request_Http $request): ?array
    {
        // Query string only: route parameters must not override the search
        $query = $request->getQuery('q', '');
        $role = $request->getQuery('role', '');
        $docId = $request->getQuery('docid', '');
        $limit = $request->getQuery('limit', '');

        if (!is_string($query) || !is_string($role) || !is_string($docId) || !is_string($limit) || mb_strlen($query) > 100) {
            return null;
        }

        $isValid = ($role === '' || in_array($role, RecipientSearchService::BROWSEABLE_STAFF_ROLES, true))
            && ($docId === '' || ctype_digit($docId))
            && ($limit === '' || ctype_digit($limit));

        if (!$isValid) {
            return null;
        }

        return [
            'q' => trim($query),
            'role' => $role === '' ? null : $role,
            'docid' => $docId === '' ? null : (int)$docId,
            'limit' => $limit === '' ? null : (int)$limit,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendRecipientsJson(int $httpCode, array $payload): void
    {
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setBody(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG));
    }

    /**
     * @throws RecipientAccessDenied
     */
    private function recipientAccessPolicy(Zend_Db_Adapter_Abstract $db): RecipientAccessPolicy
    {
        $roles = SenderRoles::current();

        // Refused before anything is loaded
        if (array_intersect(RecipientAccessPolicy::ALLOWED_ROLES, $roles) === []) {
            throw new RecipientAccessDenied('Recipients search is not allowed for this user');
        }

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        $papers = new AuthPaperAccessProvider(
            $db,
            (int)RVID,
            (int)Episciences_Auth::getUid(),
            static fn(Episciences_Paper $paper): bool => DefaultController::isConflictDetected($paper, $review)
        );

        return new RecipientAccessPolicy(
            $roles,
            (bool)$review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_EDITORS),
            (bool)$review->getSetting(Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS),
            (bool)$review->getSetting(Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED),
            $papers
        );
    }

    /**
     * Paper of the posted mail: null when none, false when the value is not a positive integer
     * @param array<string, mixed> $post
     */
    private static function postedDocId(array $post): int|false|null
    {
        $value = $post['docid'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && preg_match('/^[1-9]\d{0,18}$/', $value) === 1 ? (int)$value : false;
    }

    /**
     * What the logged user may know of the recipients, about a paper or not; null if refused (no recipients search
     * for their roles, or a paper they may not access)
     */
    private function recipientScope(Zend_Db_Adapter_Abstract $db, ?int $docId): ?RecipientScope
    {
        try {
            return $this->recipientAccessPolicy($db)->scope($docId);
        } catch (RecipientAccessDenied) {
            return null;
        }
    }

    /**
     * Recipient given in the URL of the form ("Contact" links): only a user the recipients search would find
     *
     * @return ?array{uid: ?int, fullname: string, username: string, mail: string, roles: list<string>, group: string, paperRole: ?string}
     */
    private function prefilledRecipient(Zend_Db_Adapter_Abstract $db, ?RecipientScope $scope, int $id, bool $isTemporaryUser, int $docId): ?array
    {
        $service = new RecipientSearchService($db);
        $recipient = null;

        if ($scope !== null) {
            $recipient = $isTemporaryUser
                ? $service->findVisibleTmpReviewer((int)RVID, $scope, $id)
                : $service->findVisible((int)RVID, $scope, $id);
        }

        if ($recipient === null) {
            // The form stays empty, without telling whether the account exists
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'mail_recipient_prefill', ['uid' => $id, 'tmp' => $isTemporaryUser, 'docid' => $docId]);
        }

        return $recipient;
    }

    /**
     * @throws Zend_Exception
     */
    public function remindersAction()
    {
        $langs = Episciences_Tools::getLanguages();
        $locale = Episciences_Tools::getLocale();

        $this->view->locale = (array_key_exists($locale, $langs)) ? $locale : 'fr';
        $this->view->langs = $langs;
        $this->view->reminders = Episciences_Mail_RemindersManager::getReminders();
        $this->view->templates = Episciences_Mail_RemindersManager::getTemplates();

    }

    /**
     * reminder edit form (ajax)
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function editreminderAction()
    {
        $this->_helper->layout->disableLayout();

        $rawId = $this->getRequest()->getParam('id');
        $reminder = null;

        // Without an id, the form creates a reminder
        if (!self::isMissingId($rawId)) {
            $reminder = $this->journalReminder($rawId);
            if ($reminder === null) {
                $this->answerWithoutContent(404);
                return;
            }
        }

        if ($reminder) {
            $this->view->reminder = $reminder;
            $this->view->js_reminder = Zend_Json::encode($reminder->toArray());
        }
        $this->view->js_recipient_options = Zend_Json::encode(Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS);
        $this->view->reminderForm = Episciences_Mail_RemindersManager::getForm($reminder);
    }

    /**
     * @throws Zend_Exception
     */
    public function savereminderAction()
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if (!$this->isValidReminderWriteRequest($request)) {
            return;
        }

        $rawId = $request->getParam('id');
        $id = null;

        // Without an id, a new reminder is created
        if (!self::isMissingId($rawId)) {
            $reminder = $this->journalReminder($rawId);
            if ($reminder === null) {
                $this->getResponse()->setHttpResponseCode(404);
                return;
            }
            $id = (int)$reminder->getId();
        }

        $recipient = $request->getParam('recipient');
        $type = $request->getParam('type');
        $templates = Episciences_Mail_RemindersManager::getTemplates();

        if (!is_string($type) || !is_string($recipient)
            || !array_key_exists($type, $templates)
            || !array_key_exists($recipient, $templates[$type])
        ) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        // Delay in days, from 1: with 0, most reminder types would be sent the day of their
        // trigger (e.g. the day of the invitation), before anything could be late or unanswered.
        // Up to 65535: the DELAY column is a SMALLINT UNSIGNED
        $delay = filter_var(
            $request->getParam('delay'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]
        );
        if ($delay === false) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $options = [
            'id' => $id,
            'rvid' => RVID,
            'type' => $request->getParam('type'),
            'recipient' => $request->getParam('recipient'),
            'delay' => $delay,
            'repetition' => $request->getParam('repetition'),
        ];

        $langs = Episciences_Tools::getLanguages();
        foreach ($langs as $code => $lang) {
            $options['custom'][$code] = $request->getParam($code . '_custom_template');
            if ($options['custom'][$code] == 1) {
                $options['subject'][$code] = $request->getParam($code . '_custom_subject');
                $options['body'][$code] = $request->getParam($code . '_custom_body');
            }
        }

        $reminder = new Episciences_Mail_Reminder($options);
        if (!$reminder->save()) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        // Success body preserved for the AJAX caller
        echo 1;
    }

    /**
     * delete reminder (ajax)
     * @return bool
     */
    public function deletereminderAction()
    {
        $this->_helper->layout->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $request = $this->getRequest();

        if (!$this->isValidReminderWriteRequest($request)) {
            return false;
        }

        $reminder = $this->journalReminder($request->getParam('id'));
        if ($reminder === null) {
            $this->getResponse()->setHttpResponseCode(404);
            return false;
        }

        if (Episciences_Mail_RemindersManager::delete((int)$reminder->getId(), (int)RVID)) {
            return true;
        }

        $this->getResponse()->setHttpResponseCode(404);
        return false;
    }

    /**
     * The reminder of the current journal with this identifier, null when the identifier is invalid,
     * unknown or belongs to another journal (all three are logged the same way).
     */
    private function journalReminder(mixed $rawId): ?Episciences_Mail_Reminder
    {
        $id = PositiveId::from($rawId);
        $reminder = $id === null ? null : Episciences_Mail_RemindersManager::find($id, (int)RVID);

        if ($reminder === null) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'reminder_not_in_journal', ['reminder_id' => self::loggableId($rawId)]);
        }

        return $reminder;
    }

    /**
     * No identifier sent: the form works on a new item.
     */
    private static function isMissingId(mixed $rawId): bool
    {
        return $rawId === null || $rawId === '';
    }

    /**
     * Requested identifier as written in the log: scalar values only, never an array.
     */
    private static function loggableId(mixed $rawId): string
    {
        return is_scalar($rawId) ? (string)$rawId : '';
    }

    /**
     * Answer a script request with an HTTP status and an empty body.
     */
    private function answerWithoutContent(int $httpCode): void
    {
        $this->_helper->viewRenderer->setNoRender();
        $this->getResponse()->setHttpResponseCode($httpCode);
    }

    /**
     * Reminder changes must come from a POST request carrying the per-session request token (CSRF);
     * otherwise the request is answered with HTTP 403.
     */
    private function isValidReminderWriteRequest(Zend_Controller_Request_Http $request): bool
    {
        if ($request->isPost() && Episciences_Csrf_Helper::validateRequestToken($request)) {
            return true;
        }

        $this->getResponse()->setHttpResponseCode(403);
        return false;
    }

    /**
     * Liste les variables à insérer dans les templates
     * @return void
     */
    public function tagslistAction(): void
    {
        $this->assignTemplateList(false);
    }

    /**
     * The same templates on both pages: their links and filters lead from one to the other. Only the variants are
     * left out of the tags page, as they have the tags of their template.
     */
    private function assignTemplateList(bool $withVariants = true): void
    {
        $templates = Episciences_Mail_TemplatesManager::getList([], RVID);

        if (!$withVariants) {
            $templates = array_filter($templates, static fn(array $template): bool => (int)($template['IS_VARIANT'] ?? 0) !== 1);
        }

        $this->view->groups = (new TemplateListBuilder(Zend_Registry::get('Zend_Translate')))->build($templates);
        $this->view->canEdit = $this->isAllowedToEdit();
    }

    /**
     *  refresh reminders display (ajax)
     * @throws Zend_Exception
     */
    public function refreshremindersAction()
    {
        $this->_helper->layout->disableLayout();
        $this->view->reminders = Episciences_Mail_RemindersManager::getReminders();
        $this->renderScript('administratemail/reminders_list.phtml');
    }

    /**
     * Recipients of the mailing form, checked (structure, addresses, number, journal accounts, anonymity)
     * @param array<string, mixed> $post
     * @param ?RecipientScope $scope what the sender may know of the recipients (see recipientScope())
     * @param bool $strict [default true: the main recipient ($to) is required ]
     * @return array{recipients: array{to: list<array{key: string, value: string, uid: ?int}>, cc: list<array{key: string, value: string, uid: ?int}>, bcc: list<array{key: string, value: string, uid: ?int}>}, errors: list<array{message: string, argument: string|int|null}>, isDetectedErrors: bool}
     */
    private function checkRecipients(Zend_Db_Adapter_Abstract $db, array $post, ?RecipientScope $scope, bool $strict = true): array
    {
        // The anonymity of the reviewers is checked for every sender; the refusal only names the reviewers to the
        // users allowed to know them
        $mayKnowReviewers = $scope !== null && $scope->withContextReviewers;
        $result = (new RecipientListValidator(new RecipientSearchService($db), (int)RVID))
            ->validate($post, $strict, $scope?->contextPaperId, $mayKnowReviewers);

        if (RecipientListValidator::isAnonymityRefused($result['errors'])) {
            // The sender (uid, roles) is added by the security log; the addresses are not logged
            AccessLog::denied(AccessLog::MAIL_RECIPIENTS_REFUSED, AccessLog::REASON_REVIEWER_ANONYMITY, [
                'paperid' => $scope?->contextPaperId,
                'reviewers_named' => $mayKnowReviewers,
            ]);
        }

        return $result;
    }

    /**
     * Check the current path for email attachments saved in session or randomly generated
     * @throws Exception
     */
    private function checkEmailAttachmentsPath(bool $isAjax): void
    {

        $currentAttachmentPath = Episciences_Tools::getAttachmentsPath();

        $subStr = substr(
            $currentAttachmentPath,
            mb_strlen(REVIEW_FILES_PATH),
            mb_strlen(Episciences_Mail_Send::ATTACHMENTS)
        );


        $isAttachments = $subStr === Episciences_Mail_Send::ATTACHMENTS;

        if (!$isAttachments) {
            Episciences_Auth::resetCurrentAttachmentsPath();
        } elseif ($isAjax) {

            if (strpos($currentAttachmentPath, Episciences_Mail_Send::FROM_MAILING) !== false) {
                Episciences_Auth::resetCurrentAttachmentsPath();
            }

        } else {

            $subStr = substr($currentAttachmentPath, mb_strlen(REVIEW_FILES_PATH . Episciences_Mail_Send::ATTACHMENTS . DIRECTORY_SEPARATOR));

            if (Episciences_Tools::startsWithNumber($subStr)) {
                Episciences_Auth::resetCurrentAttachmentsPath();
            }

        }

    }
}
