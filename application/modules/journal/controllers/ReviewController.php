<?php

use Episciences\AppRegistry;
use Episciences\Controller\RequestTokenTrait;
use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Dto\FeaturesEnabled;
use Episciences\Tca\TcaServices;

class ReviewController extends Episciences_Controller_Action
{
    use RequestTokenTrait;

    public const SETTING_JOURNAL_PUBLISHER = 'journalPublisher';
    public const SETTING_JOURNAL_PUBLISHER_LOC = 'journalPublisherLoc';

    /**
     * Checkboxes of the Turnitin section: only in the form when Turnitin is configured on the platform. Otherwise they
     * are not posted, and taking them as unchecked would store 0 (exclusions off, check switched off).
     */
    private const array TCA_CHECKBOX_SETTINGS = [
        Episciences_Review::SETTING_TCA_ENABLED,
        Episciences_Review::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY,
        Episciences_Review::SETTING_TCA_EXCLUDE_QUOTES,
        Episciences_Review::SETTING_TCA_EXCLUDE_PREPRINTS,
        Episciences_Review::SETTING_TCA_ADD_TO_INDEX,
    ];

    /**
     * Settings of the journal settings form made of several checkboxes
     */
    public const MULTI_CHECKBOX_SETTINGS = [
        Episciences_Review::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION,
        Episciences_Review::SETTING_SYSTEM_NOTIFICATIONS,
        Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT,
    ];

    public function indexAction()
    {
        $this->renderScript('index/submenu.phtml');
    }

    /**
     * Saves journal settings
     * Merge settings from this controller with DOI controller settings
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     * @throws Zend_Validate_Exception
     */
    public function settingsAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();
        $reviewDefaults = JournalSettings::withFormDefaults($review->getSettings());
        $tcaConfigured = $this->tcaConfigured();
        $tcaFeatures = $tcaConfigured ? self::cachedTcaFeatures() : null;

        $isSubmitted = $request->isPost() && array_key_exists('submit', $request->getPost());

        if ($isSubmitted && $this->rejectInvalidRequestToken($request)) {
            return;
        }

        $defaults = $isSubmitted ? $request->getPost() : $reviewDefaults;

        $form = $review->settingsForm($tcaFeatures, $tcaConfigured);

        if ($isSubmitted) {

            if ($form->isValid($request->getPost())) {

                $reviewSettingsToSave = array_merge($form->getValues(), [
                    'rating_deadline_unit' => $request->getPost('rating_deadline_unit'),
                    'rating_deadline_min_unit' => $request->getPost('rating_deadline_min_unit'),
                    'rating_deadline_max_unit' => $request->getPost('rating_deadline_max_unit'),
                    'invitation_deadline_unit' => $request->getPost('invitation_deadline_unit')]);
                $reviewSettingsToSave = JournalSettings::keepUnlicensed($reviewSettingsToSave, $reviewDefaults, $tcaFeatures);


                // DOI Settings are managed in another controller with different ACL, do not forget to merge them with new settings
                $reviewDefaultsDoi = $review->getDoiSettings();
                $reviewSettingsToSave = array_merge($reviewSettingsToSave, $reviewDefaultsDoi->__toArray());

                // Normalize checkbox values: ensure unchecked checkboxes are '0' instead of empty/null
                $checkboxSettings = [
                    Episciences_Review::SETTING_ENCAPSULATE_EDITORS,
                    Episciences_Review::SETTING_EDITORS_CAN_ACCEPT_PAPERS,
                    Episciences_Review::SETTING_EDITORS_CAN_PUBLISH_PAPERS,
                    Episciences_Review::SETTING_EDITORS_CAN_REJECT_PAPERS,
                    Episciences_Review::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
                    Episciences_Review::SETTING_EDITORS_CAN_EDIT_TEMPLATES,
                    Episciences_Review::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
                    Episciences_Review::SETTING_EDITORS_CAN_REASSIGN_ARTICLES,
                    Episciences_Review::SETTING_AUTHOR_EDITOR_COMMUNICATION,
                    Episciences_Review::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS,
                    Episciences_Review::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION,
                    Episciences_Review::SETTING_CAN_CHOOSE_VOLUME,
                    Episciences_Review::SETTING_CAN_PICK_SECTION,
                    Episciences_Review::SETTING_CAN_SUGGEST_REVIEWERS,
                    Episciences_Review::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS,
                    Episciences_Review::SETTING_CAN_ANSWER_WITH_TMP_VERSION,
                    Episciences_Review::SETTING_CAN_RESUBMIT_REFUSED_PAPER,
                    Episciences_Review::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
                    Episciences_Review::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES,
                    Episciences_Review::SETTING_SHOW_RATINGS,
                    Episciences_Review::SETTING_SPECIAL_ISSUE_ACCESS_CODE,
                    Episciences_Review::SETTING_ENCAPSULATE_REVIEWERS,
                    Episciences_Review::SETTING_ENCAPSULATE_COPY_EDITORS,
                    Episciences_Review::SETTING_ARXIV_PAPER_PASSWORD,
                    Episciences_Review::SETTING_DISPLAY_STATISTICS,
                    ...($tcaConfigured ? self::TCA_CHECKBOX_SETTINGS : []),
                    Episciences_Review::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS,
                    Episciences_Review::SETTING_TO_REQUIRE_REVISION_DEADLINE,
                    Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED,
                    Episciences_Review::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED,
                    Episciences_Review::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION,
                    Episciences_Review::SETTING_DISPLAY_EMPTY_VOLUMES,
                    Episciences_Review::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES,
                ];

                foreach ($checkboxSettings as $checkboxSetting) {
                    // If checkbox is not set, empty, or null, set it to '0'
                    if (!isset($reviewSettingsToSave[$checkboxSetting]) || $reviewSettingsToSave[$checkboxSetting] === '' || $reviewSettingsToSave[$checkboxSetting] === null) {
                        $reviewSettingsToSave[$checkboxSetting] = '0';
                    }
                }

                // Groups of checkboxes (stored as JSON lists): nothing checked is an empty list
                foreach (self::MULTI_CHECKBOX_SETTINGS as $multiCheckboxSetting) {
                    if (!is_array($reviewSettingsToSave[$multiCheckboxSetting] ?? null)) {
                        $reviewSettingsToSave[$multiCheckboxSetting] = [];
                    }
                }

                $review->setOptions($reviewSettingsToSave);
                if ($review->save()) {
                    $message = '<strong>' . $this->view->translate("Les modifications ont bien été enregistrées.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                    $url = $this->url(['action' => $this->getRequest()->getActionName(), 'controller' => $this->getRequest()->getControllerName()]);
                    $this->_helper->redirector->gotoUrl($url);
                    return;
                } else {
                    if ($reviewSettingsToSave[self::SETTING_JOURNAL_PUBLISHER] === '' && $reviewSettingsToSave[self::SETTING_JOURNAL_PUBLISHER_LOC] !== ''){
                        $message = '<strong>' . $this->view->translate("Le lieu de publication est renseigné, veuillez saisir l'éditeur également") . '</strong>';
                        $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
                    }
                    $message = '<strong>' . $this->view->translate("Les modifications n'ont pas pu être enregistrées.") . '</strong>';
                    $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                }
            } else {
                $message = '<strong>' . $this->view->translate("Le formulaire comporte des erreurs.") . '</strong>';
                $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            }
        }

        if ($defaults) {

            if ($request->isPost() && array_key_exists('submit', $request->getPost())) {
                $intervals = ['invitation_deadline', 'rating_deadline', 'rating_deadline_min', 'rating_deadline_max'];
                foreach ($intervals as $interval_name) {
                    $unit = $defaults[$interval_name . '_unit'] ?? null;
                    if (!\Episciences\Form\Validate\DeadlineUnit::isKnownUnit($unit)) {
                        // never echo back an unexpected unit: fall back to the saved one, then to the default
                        $unit = $reviewDefaults[$interval_name . '_unit'] ?? null;
                        if (!\Episciences\Form\Validate\DeadlineUnit::isKnownUnit($unit)) {
                            $unit = Episciences_Review::DEADLINE_UNITS[0];
                        }
                    }
                    $defaults[$interval_name] = trim((string)($defaults[$interval_name] ?? '')) . ' ' . $unit;
                }
            }
            $form->setDefaults($defaults);
        }

        if ($request->isPost() && array_key_exists('submit', $request->getPost())) {
            // refused: the form shows the posted values, the unsaved changes are those from the saved ones
            \Episciences\Form\SavedValues::set(
                $form,
                self::settingsFormValues($review->settingsForm($tcaFeatures, $tcaConfigured), $reviewDefaults),
                array_values(Episciences_Review::DEADLINE_SETTINGS)
            );
        }
        \Episciences\Form\FieldDescriptions::link($form);
        $this->view->form = $form;
        $this->view->sections = Episciences_Review::settingsFormSections($tcaConfigured);
        // tabs of the journal settings: the DOI tab is only shown to those who can edit the DOI settings
        $this->view->canEditDoiSettings = Episciences_Auth::isRoot();
    }

    /**
     * Whether the platform has a Turnitin configuration (TCA section of pwd.json): without it, the similarity check
     * section is not shown, since switching the check on would do nothing.
     */
    /** Overridden by the tests: the result depends on the TCA section of pwd.json. */
    protected function tcaConfigured(): bool
    {
        try {
            TcaServices::fromConstants();
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Turnitin license as last cached, for the similarity check settings: never fetched from Turnitin (the page must
     * not wait for it). Null when unknown: no Turnitin configuration on the platform, or the cache unreadable.
     */
    private static function cachedTcaFeatures(): ?FeaturesEnabled
    {
        try {
            return TcaServices::fromConstants()->cachedFeatures();
        } catch (InvalidArgumentException) {
            return null;
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->warning('Turnitin license unreadable on the journal settings page: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Values of the fields of the settings form showing $settings: as set by the form elements,
     * the deadlines split into their number and their unit (review/deadline_element.phtml).
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function settingsFormValues(Zend_Form $form, array $settings): array
    {
        $form->setDefaults($settings);
        $values = [];

        foreach ($form->getElements() as $name => $element) {
            if (!$element instanceof Zend_Form_Element_Submit && !$element instanceof Zend_Form_Element_Hash && !$element->getIgnore()) {
                $values[$name] = $element->getValue();
            }
        }

        foreach (Episciences_Review::DEADLINE_SETTINGS as $name => $unitName) {
            [$values[$name], $values[$unitName]] = Episciences_Review::deadlineParts($name, $settings[$name] ?? '');
        }

        return $values;
    }

    /**
     * Journal licenses: default license and allowed licenses
     * @throws Zend_Db_Statement_Exception
     */
    public function licensesAction(): void
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $review = Episciences_ReviewsManager::find(RVID);

        if (!$review instanceof Episciences_Review) {
            $this->getResponse()?->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');
            return;
        }

        $review->loadSettings();
        $this->view->canEditDoiSettings = Episciences_Auth::isRoot();

        $isSubmitted = $request->isPost() && array_key_exists('submit', $request->getPost());

        if ($isSubmitted && $this->rejectInvalidRequestToken($request)) {
            return;
        }

        $form = $review->licensesSettingsForm();
        $savedValues = [
            Episciences_Review::SETTING_LICENSE_DEFAULT => (string)$review->getDefaultLicense(),
            Episciences_Review::SETTING_LICENSES_ALLOWED => $review->getAllowedLicenses(),
        ];

        if ($isSubmitted) {
            if ($form->isValid($request->getPost())) {
                $values = $form->getValues();

                // setSetting() rather than setOptions(): the latter would also reset the DOI settings
                // of the (cached) review. An empty multiselect is not posted: store an empty list (no restriction)
                $review
                    ->setSetting(Episciences_Review::SETTING_LICENSE_DEFAULT, $values[Episciences_Review::SETTING_LICENSE_DEFAULT] ?? '')
                    ->setSetting(
                        Episciences_Review::SETTING_LICENSES_ALLOWED,
                        is_array($values[Episciences_Review::SETTING_LICENSES_ALLOWED] ?? null)
                            ? $values[Episciences_Review::SETTING_LICENSES_ALLOWED]
                            : []
                    );

                if ($review->saveLicenseSettings()) {
                    $message = sprintf('<strong>%s</strong>', $this->view->translate('Les modifications ont bien été enregistrées.'));
                    $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                    $url = $this->url(['action' => $request->getActionName(), 'controller' => $request->getControllerName()]);
                    $this->_helper->redirector->gotoUrl($url);
                    return;
                }

                $message = sprintf('<strong>%s</strong>', $this->view->translate("Les modifications n'ont pas pu être enregistrées."));
                $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
            } else {
                $message = sprintf('<strong>%s</strong>', $this->view->translate('Le formulaire comporte des erreurs.'));
                $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            }
        }

        $form->setDefaults($isSubmitted ? $request->getPost() : $savedValues);

        if ($isSubmitted) {
            // refused: the form shows the posted values, the unsaved changes are those from the saved ones
            \Episciences\Form\SavedValues::set($form, $savedValues);
        }

        $this->view->form = $form;
    }

    public function staffAction()
    {

        $page = new Episciences_Website_Navigation_Page_EditorialStaff();
        $page->load();


        // list for each editor to which section they belong
        // don't list an editor if he is already listed as a chief

        $chief_editors = Episciences_Review::getChiefEditors();
        $editors = Episciences_Review::getEditors();

        /* @var $editor Episciences_Editor */

        foreach ($editors as $editor) {
            $editor->loadAssignedSections();
        }


        $secretaries = Episciences_Review::getSecretaries();
        foreach ($secretaries as $secretary) {
            if (array_key_exists($secretary->getUid(), $chief_editors) ||
                array_key_exists($secretary->getUid(), $editors)) {
                unset($secretaries[$secretary->getUid()]);
            }
        }
        $webmasters = Episciences_Review::getWebmasters();
        foreach ($webmasters as $webmaster) {
            if (array_key_exists($webmaster->getUid(), $chief_editors) ||
                array_key_exists($webmaster->getUid(), $editors) ||
                array_key_exists($webmaster->getUid(), $secretaries)) {
                unset($webmasters[$webmaster->getUid()]);
            }
        }

        $staff = [
            Episciences_Acl::ROLE_CHIEF_EDITOR => $chief_editors,
            Episciences_Acl::ROLE_EDITOR => $editors,
            Episciences_Acl::ROLE_SECRETARY => $secretaries,
            Episciences_Acl::ROLE_WEBMASTER => $webmasters
        ];
        $this->view->isDisplayPhotos = $page->isDisplayPhotos();
        $this->view->staff = $staff;
    }

    /**
     * Assignation automatique de rédacteurs
     */
    public function assignationmodeAction()
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        if (!$request->isXmlHttpRequest() || !$request->isPost()) {
            $this->refuseAssignationMode('Invalid request', 405);
            return;
        }

        // A failure is logged by the helper
        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->refuseAssignationMode(Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE, 403);
            return;
        }

        $review = Episciences_ReviewsManager::find(RVID);
        if (!$review instanceof Episciences_Review) {
            $this->refuseAssignationMode("Les modifications n'ont pas pu être enregistrées.", 404);
            return;
        }

        $review->loadSettings();

        $post = $request->getPost();
        $isModeSubmitted = array_key_exists('editors_assignment_mode', $post);
        $editorsAssignmentMode = $post['editors_assignment_mode'] ?? null;

        // Only the modes offered by the settings form are saved
        if (
            $isModeSubmitted &&
            !in_array($editorsAssignmentMode, Episciences_Review::ASSIGNMENT_EDITORS_MODE, true)
        ) {
            $this->refuseAssignationMode("Les modifications n'ont pas pu être enregistrées.", 400);
            return;
        }

        if (
            $isModeSubmitted &&
            $review->getSetting(Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT) !== $editorsAssignmentMode
        ) {
            $review->setSetting(Episciences_Review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT, $editorsAssignmentMode);
            $review->save();
        }

        try {
            $review->loadSettings();
            $form = $review->getEditorsAssignationDetailForm();
            $html = (null === $form) ? '' : $form;
        } catch (Zend_Exception $e) {
            error_log('APPLICATION_EXCEPTION_ASSIGNATION_MODE_ACTION : CODE_' . $e->getCode() . 'MESSAGE_' . $e->getMessage());
            $message = '<strong>' . $this->view->translate("Les modifications n'ont pas pu être enregistrées.") . '</strong>';
            $html = $message;
        }

        echo $html;
    }

    /**
     * Answers a refused change of the editors assignment mode with {message}
     * @param string $message untranslated message
     */
    private function refuseAssignationMode(string $message, int $httpCode): void
    {
        $this->getResponse()
            ->setHttpResponseCode($httpCode)
            ->setHeader('Content-Type', 'application/json', true);
        echo Zend_Json::encode(['message' => $this->view->translate($message)]);
    }
    /**
     * @deprecated see suggestion: git #182
     * Assignation automatique des rédacteurs
     */
    public function editorsassignationAction()
    {
        /** @var Episciences_Review $review */
        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        if ($request->isPost() && $this->rejectInvalidRequestToken($request)) {
            return;
        }

        $post = $request->getPost();

        if (!$review->getSetting($review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT)) {
            // Keep the default mode in memory for rendering without persisting on GET
            $review->setSetting($review::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT, $review::ASSIGNMENT_EDITORS_MODE['predefined']);
        }

        try {
            $form = $review->getEditorsAssignationForm();

            if ($request->isPost() && isset($post['systemAutoEditorsAssignment']) && $post['systemAutoEditorsAssignment'] === $review::ASSIGNMENT_EDITORS_MODE['advanced'] && $form->isValid($post)) {

                $doSave = false;
                $selectedOptions = [];

                if (isset($post['editorsAssignmentDetails']) && is_array($post['editorsAssignmentDetails'])) {
                    $selectedOptions = $post['editorsAssignmentDetails'];
                    $doSave = array_key_exists('save', $post);
                } elseif (
                    isset($post['advancedAssignation'])
                    && is_array($post['advancedAssignation'])
                    && isset($post['advancedAssignation']['editorsAssignmentDetails'])
                    && is_array($post['advancedAssignation']['editorsAssignmentDetails'])
                ) {
                    $selectedOptions = $post['advancedAssignation']['editorsAssignmentDetails'];
                    $doSave = array_key_exists('save', $post['advancedAssignation']);
                }

                if ($doSave) {
                    $tmp = array_keys($review::ASSIGNMENT_EDITORS_DETAIL);
                    foreach ($selectedOptions as $value) {
                        if (!is_string($value) && !is_int($value)) {
                            continue;
                        }
                        $setting = array_search($value, $review::ASSIGNMENT_EDITORS_DETAIL, true);

                        if ($setting !== false) {
                            $review->setSetting($setting, $review::ENABLED);
                            unset($tmp[(int)$value]);
                        }
                    }

                    if (!empty($tmp)) {
                        foreach ($tmp as $setting) { // RAZ du reste des options d'assignation auto de rédacteurs
                            $review->setSetting($setting, $review::DISABLED);
                        }
                    }

                    if ($review->save()) {
                        $message = '<strong>' . $this->view->translate("Les modifications ont bien été enregistrées.") . '</strong>';
                        $this->_helper->FlashMessenger->setNamespace('success')->addMessage($message);
                    } else {
                        $message = '<strong>' . $this->view->translate("Les modifications n'ont pas pu être enregistrées.") . '</strong>';
                        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_ERROR)->addMessage($message);
                    }
                }
            }

            $this->view->form = $form;

        } catch (Exception $e) {
            error_log('APPLICATION_EXCEPTION_EDITORS_ASSIGNATION_ACTION : CODE_' . $e->getCode() . 'MESSAGE_' . $e->getMessage());
        }
    }
}

