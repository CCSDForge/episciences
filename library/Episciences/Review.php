<?php

use Episciences\Tca\Config\JournalSettings;
use Episciences\Tca\Dto\FeaturesEnabled;

/**
 * Class Episciences_Review
 * Journal Settings
 */
class Episciences_Review
{

    public const IS_NEW_FRONT_SWITCHED = 'is_new_front_switched';

    public const STATUS_NOTVALID = 0;
    public const STATUS_VALID = 1;
    public const STATUS_REFUSED = 2;
    /** Units accepted for the deadline settings (see the date/time relative formats of strtotime()) */
    public const DEADLINE_UNITS = ['day', 'week', 'month'];
    /** Upper bound of the numeric part of a deadline setting (keeps strtotime() computations sane) */
    public const DEADLINE_VALUE_MAX = 999;

    public const DEFAULT_INVITATION_DEADLINE = '1 month';
    public const DEFAULT_RATING_DEADLINE = '2 month';
    public const DEFAULT_RATING_DEADLINE_MIN = '2 month';
    public const DEFAULT_RATING_DEADLINE_MAX = '6 month';
    /** Deadline settings of the settings form => name of the field of their unit (review/deadline_element.phtml) */
    public const DEADLINE_SETTINGS = [
        self::SETTING_INVITATION_DEADLINE => self::SETTING_INVITATION_DEADLINE_UNIT,
        self::SETTING_RATING_DEADLINE => self::SETTING_RATING_DEADLINE_UNIT,
        self::SETTING_RATING_DEADLINE_MIN => self::SETTING_RATING_DEADLINE_MIN_UNIT,
        self::SETTING_RATING_DEADLINE_MAX => self::SETTING_RATING_DEADLINE_MAX_UNIT,
    ];

    public const ASSIGNMENT_EDITORS_MODE = ['predefined' => '0', 'default' => '1', 'advanced' => '2'];

    public const DEFAULT_LANG = 'en';

    public const SETTING_INVITATION_DEADLINE = 'invitation_deadline';
    public const SETTING_INVITATION_DEADLINE_UNIT = 'invitation_deadline_unit';
    public const SETTING_RATING_DEADLINE = 'rating_deadline';
    public const SETTING_RATING_DEADLINE_UNIT = 'rating_deadline_unit';
    public const SETTING_RATING_DEADLINE_MIN = 'rating_deadline_min';
    public const SETTING_RATING_DEADLINE_MIN_UNIT = 'rating_deadline_min_unit';
    public const SETTING_RATING_DEADLINE_MAX = 'rating_deadline_max';
    public const SETTING_RATING_DEADLINE_MAX_UNIT = 'rating_deadline_max_unit';
    public const SETTING_DESCRIPTION = 'description';
    public const SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS = 'canSpecifyUnwantedReviewers';
    public const SETTING_CAN_SUGGEST_EDITOR = 'canSuggestEditor';
    public const SETTING_CAN_PICK_EDITOR = 'canPickEditors';
    public const SETTING_CAN_ANSWER_WITH_TMP_VERSION = 'canAnswerWithTmpVersion';
    public const SETTING_MAX_EDITORS = 'max_editors';
    public const SETTING_CAN_CHOOSE_VOLUME = 'canChooseVolume';
    // git 168
    public const SETTING_CAN_PICK_SECTION = 'canPickSEction';
    public const SETTING_CAN_SUGGEST_REVIEWERS = 'canSuggestReviewers';
    public const SETTING_REVIEWERS_CAN_COMMENT_ARTICLES = 'reviewersCanCommentArticles';
    public const SETTING_REQUIRED_REVIEWERS = 'requiredReviewers';
    public const SETTING_ENCAPSULATE_EDITORS = 'encapsulateEditors';
    public const SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS = 'canAbandonContinuePublicationProcess';
    // git #155
    public const SETTING_CAN_RESUBMIT_REFUSED_PAPER = 'canResubmitRefusedPaper';
    public const SETTING_ARXIV_PAPER_PASSWORD = 'canSharePaperPassword';
    // git #922
    public const SETTING_COVER_LETTER_REQUIREMENT = 'coverLetterRequirement';
    public const COVER_LETTER_REQUIREMENT_DISABLED = 0;
    public const COVER_LETTER_REQUIREMENT_OPTIONAL = 1;
    public const COVER_LETTER_REQUIREMENT_REQUIRED = 2;
    // Journal licenses (SPDX codes)
    public const SETTING_LICENSE_DEFAULT = 'licenseDefault';
    public const SETTING_LICENSES_ALLOWED = 'licensesAllowed';

    //const SETTING_EDITORS_CAN_MAKE_DECISIONS = 'editorsCanMakeDecisions';
    public const SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS = 'editorsCanAbandonPublicationProcess';
    public const SETTING_EDITORS_CAN_ACCEPT_PAPERS = 'editorsCanAcceptPapers';
    public const SETTING_EDITORS_CAN_REJECT_PAPERS = 'editorsCanRejectPapers';
    public const SETTING_EDITORS_CAN_PUBLISH_PAPERS = 'editorsCanPublishPapers';
    public const SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS = 'editorsCanAskPaperRevisions';
    public const SETTING_EDITORS_CAN_EDIT_TEMPLATES = 'editorsCanEditTemplates';
    public const SETTING_EDITORS_CAN_ASSIGN_REVIEWERS = 'editorsCanAssignReviewers';
    public const SETTING_EDITORS_CAN_ASSIGN_EDITORS = 'editorsCanAssignEditors';
    public const SETTING_SHOW_RATINGS = 'showRatings';
    public const SETTING_DOMAINS = 'domains';
    public const SETTING_ISSN = 'ISSN';
    public const SETTING_REPOSITORIES = 'repositories';
    public const SETTING_SPECIAL_ISSUE_ACCESS_CODE = 'specialIssueAccessCode';
    public const SETTING_DISPLAY_EMPTY_VOLUMES = 'displayEmptyVolumes';
    public const SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES = 'allowEditVolumeTitleWithPublishedArticles';
    public const SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE = 'displaySecondaryVolumesOnPublicPage';
    // Turnitin similarity check (Episciences\Tca\Config\JournalSettings)
    public const SETTING_TCA_ENABLED = JournalSettings::ENABLED;
    public const SETTING_TCA_EXCLUDE_BIBLIOGRAPHY = JournalSettings::EXCLUDE_BIBLIOGRAPHY;
    public const SETTING_TCA_EXCLUDE_QUOTES = JournalSettings::EXCLUDE_QUOTES;
    public const SETTING_TCA_EXCLUDE_PREPRINTS = JournalSettings::EXCLUDE_PREPRINTS;
    public const SETTING_TCA_EXCLUDE_SMALL_MATCHES = JournalSettings::EXCLUDE_SMALL_MATCHES;
    public const SETTING_TCA_ADD_TO_INDEX = JournalSettings::ADD_TO_INDEX;
    public const SETTING_ENCAPSULATE_REVIEWERS = 'encapsulateReviewers';
    public const SETTING_EDITORS_CAN_REASSIGN_ARTICLES = 'editorsCanReassignArticle';
    public const SETTING_AUTHOR_EDITOR_COMMUNICATION = 'authorEditorCommunication';
    public const SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS = 'discloseEditorNamesToAuthors';
    //Assignation automatique de rédacteurs
    public const SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT = 'systemAutoEditorsAssignment';
    //Paramétrage avancé
    public const SETTING_EDITORS_ASSIGNMENT_DETAILS = 'editorsAssignmentDetails';
    //Details de l'assignation de rédacteurs
    public const SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS = 'systemCanAssignChiefEditors';
    public const SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS = 'systemCanAssignSuggestEditors';
    public const SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS = 'systemCanAssignSectionEditors';
    public const SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS = 'systemCanAssignOnlySpecialVolumeEditors';
    public const SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS = 'systemCanAssignAllVolumeEditors';
    const SETTING_ENCAPSULATE_COPY_EDITORS = 'encapsulateCopyEditors';
    public const SETTING_DISPLAY_STATISTICS = 'displayStatistics';
    public const SETTING_DISABLE_AUTOMATIC_TRANSFER = 'disableAutomaticTransfer';

    /**
     * Do not allow the selection of an editor in chief when the author has the option to
     * propose an editor at the time of submission
     */

    public const SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION = 'doNotAllowEditorInChiefSelection';


    // Notifications
    public const SETTING_SYSTEM_CAN_NOTIFY_CHIEF_EDITORS = 'systemCanNotifyChiefEditors';
    public const SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS = 'systemCanNotifyAdministrator';
    public const SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES = 'systemCanNotifySecretaries';
    public const SETTING_SYSTEM_NOTIFICATIONS = 'systemNotifications';
    public const SETTING_SYSTEM_IS_COI_ENABLED = 'isCoiEnabled'; //Conflict Of Interest (COI) is Disabled by default
    public const SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED = 'coiCommentsToEditorsEnabled';
    // send the document status to an external API (currently configurable in the database: must be activated directly in the database)
    // INSERT INTO `REVIEW_SETTING` (`RVID`, `SETTING`, `VALUE`) VALUES (?, 'postPaperStatus', '1');
    public const SETTING_POST_PAPER_STATUS = 'postPaperStatus'; // Valeurs possibles [0,1]

    public const ASSIGNMENT_EDITORS_DETAIL = [
        self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS => '0',
        self::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS => '1',
        self::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS => '2',
        self::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS => '3',
        self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS => '4',
        self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS => '5',
        self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES => '6'
    ];

    public const ENABLED = '1';
    public const DISABLED = '0';

    // Automatically reassign the same reviewers
    public const SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION = 'NewVersionAutomaticallyReassignSameReviewers';
    public const MAJOR_REVISION_ASSIGN_REVIEWERS = 'majorRevisionAssignReviewers';
    public const MINOR_REVISION_ASSIGN_REVIEWERS = 'minorRevisionAssignReviewers';
    public const SETTING_CONTACT_JOURNAL = 'contactJournal';
    public const SETTING_JOURNAL_NOTICE = 'contactJournalNotice';
    public const SETTING_CONTACT_JOURNAL_EMAIL = 'contactJournalEmail';
    //public const SETTING_CONTACT_TECH_SUPPORT = 'contactTechSupport'; // github#625
    public const SETTING_CONTACT_TECH_SUPPORT_EMAIL = 'contactTechSupportEmail';
    public const SETTING_ISSN_PRINT = 'ISSN_PRINT';
    public const SETTING_JOURNAL_DOI = 'journalAssignedDoi';

    public const SETTING_JOURNAL_PUBLISHER = 'journalPublisher';
    public const SETTING_JOURNAL_PUBLISHER_LOC = 'journalPublisherLoc';
    public const SETTING_JOURNAL_DESCRIPTION = 'journalDescription';
    public const SETTING_JOURNAL_KEYWORDS = 'journalKeywords';
    public const SETTING_JOURNAL_CREATION_YEAR = 'journalCreationYear';
    #git 303
    public const DEFAULT_REVISION_DEADLINE_MAX = '12 month';

    public const SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION = 'paperFinalDecisionAllowRevision';

    public const SETTING_CONTACT_ERROR_MAIL = "contactErrorMail";

    public const SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS =
        'refusedArticleAuthorsMsgSentToReviewers';
    public const SETTING_TO_REQUIRE_REVISION_DEADLINE = 'toRequireRevisionDeadline';
    public const SETTING_START_STATS_AFTER_DATE = 'startStatsAfterDate';
    // Label displayed in place of the review code (RVCODE) in the subject/body of automatic emails
    public const SETTING_MAIL_DISPLAY_CODE = 'mailDisplayCode';

    /** @var int */
    public static $_currentReviewId = null;
    protected $_db = null;
    protected $_rvid = 0;
    protected $_code = '';
    protected $_name = '';
    protected $_status = '';
    protected $_creation = null;
    /**
     * @var int
     */
    protected $_piwikid = 0;
    protected $_primary = 'RVID'; // Paramètres à encoder/décoder en JSON
    protected $_jsonSettings = []; // Noms des paramètres autorisés
    protected $_settingsKeys = []; // Paramètres de la revue
    protected $_settings = [];
    protected bool $_settingsLoaded = false;
    protected $_issn = null;
    protected $_repositories = [];
    /**
     * @var Episciences_Review_DoiSettings
     */
    protected $_doiSettings;
    private bool $isNewFrontSwitched = false;

    /**
     * Episciences_Review constructor.
     * @param array|null $options
     */
    public function __construct(array $options = null)
    {
        $this->_db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $this->_settingsKeys = [
            self::SETTING_INVITATION_DEADLINE,
            self::SETTING_INVITATION_DEADLINE_UNIT,
            self::SETTING_RATING_DEADLINE,
            self::SETTING_RATING_DEADLINE_UNIT,
            self::SETTING_RATING_DEADLINE_MIN,
            self::SETTING_RATING_DEADLINE_MIN_UNIT,
            self::SETTING_RATING_DEADLINE_MAX,
            self::SETTING_RATING_DEADLINE_MAX_UNIT,
            self::SETTING_DESCRIPTION,
            self::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS,
            //self::SETTING_CAN_SUGGEST_EDITOR,
            self::SETTING_CAN_PICK_EDITOR,
            self::SETTING_CAN_ANSWER_WITH_TMP_VERSION,
            //self::SETTING_MAX_EDITORS,
            self::SETTING_CAN_CHOOSE_VOLUME,
            self::SETTING_CAN_PICK_SECTION,
            self::SETTING_CAN_SUGGEST_REVIEWERS,
            self::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES,
            self::SETTING_REQUIRED_REVIEWERS,
            self::SETTING_ENCAPSULATE_EDITORS,
            //self::SETTING_EDITORS_CAN_MAKE_DECISIONS,
            self::SETTING_EDITORS_CAN_ACCEPT_PAPERS,
            self::SETTING_EDITORS_CAN_REJECT_PAPERS,
            self::SETTING_EDITORS_CAN_PUBLISH_PAPERS,
            self::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
            self::SETTING_EDITORS_CAN_EDIT_TEMPLATES,
            //self::SETTING_EDITORS_CAN_ASSIGN_REVIEWERS,
            //self::SETTING_EDITORS_CAN_ASSIGN_EDITORS,
            self::SETTING_SHOW_RATINGS,
            self::SETTING_DOMAINS,
            self::SETTING_ISSN,
            self::SETTING_ISSN_PRINT,
            self::SETTING_JOURNAL_DOI,
            self::SETTING_CONTACT_JOURNAL,
            self::SETTING_JOURNAL_NOTICE,
            self::SETTING_CONTACT_JOURNAL_EMAIL,
            self::SETTING_CONTACT_TECH_SUPPORT_EMAIL,
            self::SETTING_REPOSITORIES,
            self::SETTING_SPECIAL_ISSUE_ACCESS_CODE,
            self::SETTING_ENCAPSULATE_REVIEWERS,
            self::SETTING_EDITORS_CAN_REASSIGN_ARTICLES,
            self::SETTING_AUTHOR_EDITOR_COMMUNICATION,
            self::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS,
            self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT,
            self::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION,
            self::SETTING_SYSTEM_NOTIFICATIONS,
            self::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
            self::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
            self::SETTING_ENCAPSULATE_COPY_EDITORS,
            self::SETTING_CAN_RESUBMIT_REFUSED_PAPER,
            self::SETTING_SYSTEM_IS_COI_ENABLED,
            self::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED,
            self::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION,
            self::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION,
            self::SETTING_ARXIV_PAPER_PASSWORD,
            self::SETTING_COVER_LETTER_REQUIREMENT,
            self::SETTING_CONTACT_ERROR_MAIL,
            self::SETTING_DISPLAY_STATISTICS,
            self::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS,
            self::SETTING_TO_REQUIRE_REVISION_DEADLINE,
            self::SETTING_START_STATS_AFTER_DATE,
            self::SETTING_JOURNAL_PUBLISHER,
            self::SETTING_JOURNAL_PUBLISHER_LOC,
            self::SETTING_JOURNAL_DESCRIPTION,
            self::SETTING_JOURNAL_KEYWORDS,
            self::SETTING_JOURNAL_CREATION_YEAR,
            self::SETTING_DISPLAY_EMPTY_VOLUMES,
            self::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES,
            self::SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE,
            self::SETTING_MAIL_DISPLAY_CODE,
            self::SETTING_LICENSE_DEFAULT,
            self::SETTING_LICENSES_ALLOWED,
            ...JournalSettings::NAMES,
        ];


        $this->_jsonSettings = [
            self::SETTING_REPOSITORIES,
            self::SETTING_LICENSES_ALLOWED,
            self::SETTING_DOMAINS,
            self::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION,
            self::SETTING_SYSTEM_NOTIFICATIONS,
            self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT,
            self::SETTING_DISABLE_AUTOMATIC_TRANSFER
        ];

        if (is_array($options)) {
            $this->setOptions($options);
        }

        self::setCurrentReviewId($this->getRvid()); // /!\ Instead of checking if $currentReviewId !== null => Side effect: once the value is initialized (@see InboxNotifications::notifyAuthorAndEditorialCommittee)

    }

    /**
     * @param array $options
     * @return $this
     */
    public function setOptions(array $options): self
    {
        $methods = get_class_methods($this);

        $doiSet = new Episciences_Review_DoiSettings($options);

        $this->setDoiSettings($doiSet);

        foreach ($options as $key => $value) {

            if ($key === self::IS_NEW_FRONT_SWITCHED) {
                $this->setIsNewFrontSwitched($value);
                continue;
            }

            $method = 'set';
            $method .= ucfirst(strtolower($key));

            if (in_array($method, $methods, true)) {
                $this->$method($value);
            } elseif (in_array($key, $this->_settingsKeys, true)) {
                $this->setSetting($key, $value);
            }
        }

        return $this;
    }

    /**
     * @param string $name
     * @param $value
     * @return $this
     */
    public function setSetting(string $name, $value): self
    {
        $this->_settings[$name] = $value;
        return $this;
    }

    /**
     * @return int
     */
    public function getRvid(): int
    {
        return $this->_rvid;
    }

    /**
     * @param $rvId
     * @return $this
     */
    public function setRvid($rvId): self
    {
        $this->_rvid = (int)$rvId;
        return $this;
    }

    /**
     * check from database if review exists
     * @param int|string $rvid
     * @return boolean
     */
    public static function exist($rvid): bool
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (is_numeric($rvid)) {
            $select = $db->select()->from('REVIEW', 'COUNT(*)')->where('RVID = ?', (int)$rvid);
        } else {
            $select = $db->select()->from('REVIEW', 'COUNT(*)')->where('CODE = ?', $rvid);
        }
        return (int)$db->fetchOne($select) === 1;
    }

    /**
     * fetch review config from database
     * @param $rvId
     * @return array
     */
    public static function getData($rvId, $status = 1): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        if (is_numeric($rvId)) {
            $select = $db->select()->from('REVIEW')->where('RVID = ?', (int)$rvId);
        } else {
            $select = $db->select()->from('REVIEW')->where('CODE = ?', $rvId);
        }
        return $db->fetchRow($select);
    }

    public static function getCryptoFile(): string
    {
        $filePah = Episciences_Review::getCryptoFilePath();
        return file_exists($filePah) ? $filePah : '';

    }

    /**
     * @param int|null $docId
     * @param string|null $role
     * @param bool $isEditorsNotified // Assigned editors are automatically added as (hidden) copies of messages
     * @return string
     * @throws Zend_Db_Statement_Exception
     */
    private static function buildFyiStr(?int $docId, ?string $role = null, bool $isEditorsNotified = false): string
    {
        $paper = null;
        $cc = [];
        $fyi = '';


        if ($docId) {
            $paper = Episciences_PapersManager::get($docId, false);
        }


        if ($paper) {

            if (!$role) {

                self::checkReviewNotifications($cc);

                if ($isEditorsNotified) {

                    Episciences_Submit::addIfNotExists($paper->getEditors(), $cc);
                }

                Episciences_PapersManager::keepOnlyUsersWithoutConflict($paper->getPaperid(), $cc);

            } elseif ($role === Episciences_Acl::ROLE_REVIEWER) {

                $cc = $paper->getReviewers(null, true);
                self::fyiReviewersProcess($paper->getPaperid(), $cc);
            }

        }


        /** @var Episciences_User $recipient */
        foreach ($cc as $recipient) {

            $fyi .= $recipient->getFullName() . ' <' . $recipient->getEmail() . '>';
            $fyi .= '; ';
        }

        $fyi = substr($fyi, 0, -2);

        return !$fyi ? '' : $fyi;
    }

    /**
     * fetch review editors
     * if strict is true, only fetch editors.
     * if strict is false, fetch editors and chief editors
     * @param bool $strict
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getEditors(bool $strict = true): array
    {
        if ($strict) {
            return self::getUsers(Episciences_Acl::ROLE_EDITOR);
        }

        return self::getUsers([Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR]);
    }

    /**
     * fetch an array of Episciences_User, optionnaly filtered by role
     * @param array |string|null $role
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getUsers(array|string $role = null): array
    {
        $result = [];
        /** @var Episciences_User[] $users */
        $users = Episciences_UsersManager::getUsersWithRoles($role);

        if ($users) {

            foreach ($users as $uid => $user) {

                if (!empty($role)) {
                    if (is_array($role)) {
                        $role = $role[0];
                    }

                    $class_name = 'Episciences_' . ucfirst($role);

                }

                $options = $user->toArray();
                if (isset($class_name) && @class_exists($class_name)) {
                    $result[$uid] = new $class_name($options);
                } else {
                    $result[$uid] = new Episciences_User($options);
                }
            }

        }

        return $result;
    }

    /**
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getCopyEditors(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_COPY_EDITOR);
    }

    /**
     * fetch review guest editors
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getGuestEditors(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_GUEST_EDITOR);
    }

    /**
     * fetch review reviewers
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getReviewers(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_REVIEWER);
    }

    /**
     * fetch review webmasters
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getWebmasters(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_WEBMASTER);
    }

    /**
     * @return int|string|null
     * @throws Zend_Exception
     */
    public static function getDefaultLanguage()
    {
        $languages = Episciences_Tools::getLanguages();
        return (array_key_exists(self::DEFAULT_LANG, $languages)) ? self::DEFAULT_LANG : key($languages);
    }

    /**
     * @return int
     */
    public static function getCurrentReviewId(): int
    {
        return self::$_currentReviewId;
    }

    /**
     * @param int $currentReviewId
     */
    public static function setCurrentReviewId(int $currentReviewId)
    {
        self::$_currentReviewId = $currentReviewId;
    }

    /**
     * @param int|null $docId
     * @param string|null $role
     * @param bool $isEditorsNotified // Assigned editors are automatically added as (hidden) copies of messages
     * @return string
     */
    public static function forYourInformation(?int $docId = null, ?string $role = null, bool $isEditorsNotified = false): string
    {
        $fyi = '';

        try {
            $fyi = self::buildFyiStr($docId, $role, $isEditorsNotified);

        } catch (Exception $e) {
            error_log($e->getMessage());

        }

        return $fyi;
    }

    /**
     * get the list of users to be notified
     * @param array $recipients
     * @param bool $strict = false [ignore the notification's module]
     * @param int | string $rvId : (rvid or rvcode)
     * @throws Zend_Db_Statement_Exception
     */
    public static function checkReviewNotifications(array &$recipients, bool $strict = true, $rvId = RVID): void
    {
        $review = Episciences_ReviewsManager::find($rvId);

        $isChiefEditorsChecked = false;
        $isSecretariesChecked = false;
        $isAdministratorsChecked = false;

        $notificationSettings = $review->getSetting(self::SETTING_SYSTEM_NOTIFICATIONS);

        if ($notificationSettings) {
            $isChiefEditorsChecked = in_array(self::SETTING_SYSTEM_CAN_NOTIFY_CHIEF_EDITORS, $notificationSettings, true);
            $isSecretariesChecked = in_array(self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES, $notificationSettings, true);
            $isAdministratorsChecked = in_array(self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS, $notificationSettings, true);
        }

        if (
            !$strict &&
            !$isChiefEditorsChecked &&
            !$isSecretariesChecked &&
            !$isAdministratorsChecked
        ) { //github#508: If no option is checked and no restriction, the notification is sent to everyone
            Episciences_Submit::addIfNotExists(self::getChiefEditors(), $recipients);
            Episciences_Submit::addIfNotExists(self::getSecretaries(), $recipients);
            Episciences_Submit::addIfNotExists(self::getAdministrators(), $recipients);

        } else { // only checked roles receive the notification
            if ($isChiefEditorsChecked) {
                Episciences_Submit::addIfNotExists(self::getChiefEditors(), $recipients);
            }

            if ($isSecretariesChecked) {
                Episciences_Submit::addIfNotExists(self::getSecretaries(), $recipients);
            }

            if ($isAdministratorsChecked) {
                Episciences_Submit::addIfNotExists(self::getAdministrators(), $recipients);
            }

        }
    }


    /**
     * get the specified setting
     * @param $setting
     * @return mixed
     */
    public function getSetting($setting)
    {
        if (!$this->_settingsLoaded) {
            $this->loadSettings();
        }
        return Ccsd_Tools::ifsetor($this->_settings[$setting], false);
    }

    /**
     * Get the cover letter requirement setting (see COVER_LETTER_REQUIREMENT_* constants).
     * Reviews created before this setting existed have no stored value: default to
     * COVER_LETTER_REQUIREMENT_OPTIONAL so the cover letter file field keeps being
     * displayed, matching the behavior that existed for every journal prior to git #922.
     */
    public function getCoverLetterRequirement(): int
    {
        if (!$this->_settingsLoaded) {
            $this->loadSettings();
        }

        if (!array_key_exists(self::SETTING_COVER_LETTER_REQUIREMENT, $this->_settings)) {
            return self::COVER_LETTER_REQUIREMENT_OPTIONAL;
        }

        return (int)$this->_settings[self::SETTING_COVER_LETTER_REQUIREMENT];
    }

    /**
     * load review settings from database
     */
    public function loadSettings(bool $forceReload = false): void
    {
        if ($this->_settingsLoaded && !$forceReload) {
            return;
        }

        // settings set in memory (setSetting(), setOptions()) win over the stored ones, unless reloading
        $inMemorySettings = $forceReload ? [] : $this->_settings;
        $this->_settings = [];

        // review configuration
        $select = Zend_Db_Table_Abstract::getDefaultAdapter()->select()->from(T_REVIEW_SETTINGS)->where('RVID = ?', $this->_rvid);

        $rows = Zend_Db_Table_Abstract::getDefaultAdapter()->fetchAll($select);
        $this->applySettingsFromRows($rows);
        $this->_settings = array_replace($this->_settings, $inMemorySettings);
    }

    /**
     * @param array $rows Array of rows with 'SETTING' and 'VALUE' keys
     * @return void
     */
    public function applySettingsFromRows(array $rows): void
    {
        $journalDoiSettings = [];
        foreach ($rows as $row) {
            if (in_array($row['SETTING'], $this->_jsonSettings, true)) {
                $value = json_decode($row['VALUE'], true);
                $this->setSetting($row['SETTING'], $value);
            } elseif (in_array($row['SETTING'], Episciences_Review_DoiSettings::getDoiSettings(), true)) {
                $journalDoiSettings[$row['SETTING']] = $row['VALUE'];
            } else {
                $this->setSetting($row['SETTING'], $row['VALUE']);

            }
        }

        $doiSettings = new Episciences_Review_DoiSettings($journalDoiSettings);
        $this->setDoiSettings($doiSettings);
        $this->_settingsLoaded = true;

    }

    /**
     * fetch review chief editors
     * As editors, they can be tagged (Episciences_Editor::TAG_CHIEF_EDITOR) when assigned automatically to a paper,
     * so that the paper history shows why they were assigned
     * @return Episciences_Editor[] indexed by UID
     * @throws Zend_Db_Statement_Exception
     */
    public static function getChiefEditors(): array
    {
        $chiefEditors = [];

        foreach (self::getUsers(Episciences_Acl::ROLE_CHIEF_EDITOR) as $uid => $user) {
            $chiefEditors[$uid] = new Episciences_Editor($user->toArray());
        }

        return $chiefEditors;
    }

    /**
     * fetch review editorial secretaries
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getSecretaries(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_SECRETARY);
    }

    /**
     * fetch review administrators
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    public static function getAdministrators(): array
    {
        return self::getUsers(Episciences_Acl::ROLE_ADMIN);
    }

    /**
     * Journal's URL
     * @return string
     */
    public function getUrl(): string
    {
        return SERVER_PROTOCOL . '://' . $this->getCode() . '.' . DOMAIN;
    }

    /**
     * Journal's URL
     * @return string
     */
    public function getBackEndUrl(): string
    {
        $managerUrl = $_ENV['MANAGER_APPLICATION_URL'] ?? null;

        if ($managerUrl && $this->isNewFrontSwitched()) {
            return rtrim($managerUrl, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->getCode();
        }

        return $this->getUrl();
    }


    /**
     * @return string
     */
    public function getCode(): string
    {
        return $this->_code;
    }

    /**
     * Code displayed in the subject/body of automatic emails: the review's custom
     * mail display code (SETTING_MAIL_DISPLAY_CODE) if set, its own code otherwise.
     */
    public function getMailDisplayCode(): string
    {
        $customMailDisplayCode = trim((string)$this->getSetting(self::SETTING_MAIL_DISPLAY_CODE));
        return $customMailDisplayCode !== '' ? $customMailDisplayCode : $this->getCode();
    }

    /**
     * @param $code
     * @return $this
     */
    public function setCode($code): self
    {
        $this->_code = $code;
        return $this;
    }

    /**
     * Récupération d'une liste d'article de la revue, peut être filtrée par des options
     * @param array|null $options
     * $options['is']['key'] = value     : WHERE key = value
     * $options['isNot']['key'] = value : WHERE key != value
     * $options['limit'] = limit    : LIMIT limit
     * $options['offset'] = offset     : LIMIT limit, offset
     * @param bool $isFilterInfos
     * @param string|array|Zend_Db_Expr $cols //The columns to select
     * @return Episciences_Paper[]
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     */
    public function getPapers(array $options = null, bool $isFilterInfos = false, string|array|Zend_Db_Expr $cols = '*'): array
    {
        $options['is']['rvid'] = $this->getRvid();
        return Episciences_PapersManager::getList($options, $isFilterInfos, true, $cols);
    }

    /**
     * Retourne le nombre d'enregistrements
     * @param array $options
     * @param bool $isFilterInfos :  Lorsqu'un utilisateur filtre les informations dans une table,
     * un message est ajouté pour donner une idée de la force du filtrage.
     * @return string
     * @throws Zend_Exception
     */
    public function getPapersCount(array $options = [], bool $isFilterInfos = false): string
    {
        $options['is']['rvid'] = $this->getRvid();
        return Episciences_PapersManager::getCount($options, $isFilterInfos);
    }

    /**
     * @param array|null $limit
     * @return array
     */
    public function getCurrentIssues(array $limit = null): array
    {
        $subSelect = $this->_db->select()
            ->from(T_VOLUME_SETTINGS, ['VID'])
            ->where('SETTING = ?', 'current_issue')
            ->where('VALUE = ?', 1);

        $select = $this->_db->select()->from(T_VOLUMES);
        $select->where('VID IN (' . new Zend_db_Expr($subSelect) . ')');
        $select->where('RVID = ?', $this->getRvid());
        $select->order('POSITION ASC');
        if ($limit) {
            $select->limit($limit[0], $limit[1]);
        }
        $result = $this->_db->fetchAll($select);

        $volumes = [];

        foreach ($result as $volume) {
            Episciences_VolumesAndSectionsManager::dataProcess($volume, 'decode');
            $oVolume = new Episciences_Volume($volume);
            $volumes[$oVolume->getVid()] = $oVolume;
        }

        return $volumes;
    }

    /**
     * fetch all volumes with papers
     * @param array|null $limit
     * @return Episciences_Volume[]
     */
    public function getVolumesWithPapers(array $limit = null): array
    {
        return $this->getVolumesFromSql($this->getVolumesWithPapersQuery(), $limit);
    }

    /**
     * given a sql query, fetch an array of Episciences_Volume
     * @param Zend_Db_Select $select
     * @param null $limit
     * @return Episciences_Volume[]
     */
    private function getVolumesFromSql(Zend_Db_Select $select, $limit = null): array
    {
        if ($limit && is_array($limit)) {
            $select->limit($limit[0], $limit[1]);
        }
        $result = $this->_db->fetchAll($select);

        $volumes = [];
        foreach ($result as $volume) {
            Episciences_VolumesAndSectionsManager::dataProcess($volume, 'decode');
            $oVolume = new Episciences_Volume($volume);
            $volumes[$oVolume->getVid()] = $oVolume;
        }

        return $volumes;
    }

    /**
     * return a sql query for getting all volumes with papers
     * @return Zend_Db_Select
     */
    private function getVolumesWithPapersQuery(): \Zend_Db_Select
    {
        // select all papers which have a master volume
        $subSelect = $this->_db->select()
            ->from(T_PAPERS, ['VID'])
            ->where('RVID = ?', $this->getRvid())
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED)
            ->where('VID > 0');

        // select all papers which have secondary volumes
        $subSelect2 = $this->_db->select()
            ->from(['p' => T_PAPERS], [])
            ->join(['vp' => T_VOLUME_PAPER], 'p.DOCID = vp.DOCID', ['VID'])
            ->where('RVID = ?', $this->getRvid())
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED);

        // select all volumes with papers
        $select = $this->_db->select()->from(T_VOLUMES);
        $select->where('VID IN (' . new Zend_db_Expr($subSelect) . ') OR VID IN (' . new Zend_db_Expr($subSelect2) . ')');
        $select->where('RVID = ?', $this->getRvid());
        $select->order('POSITION');
        $select->order('VID DESC');

        return $select;
    }

    /**
     * fetch all special issues with papers
     * @param array|null $limit
     * @return Episciences_Volume[]
     */
    public function getSpecialIssuesWithPapers(array $limit = null): array
    {
        return $this->getVolumesFromSql($this->getSpecialIssuesWithPapersQuery(), $limit);
    }

    /**
     * return an sql query for getting all special volumes with papers
     * @return Zend_Db_Select
     */
    private function getSpecialIssuesWithPapersQuery(): \Zend_Db_Select
    {
        $select = $this->getVolumesWithPapersQuery();

        // select all special volumes
        $subSelect = $this->_db->select()
            ->from(T_VOLUME_SETTINGS, ['VID'])
            ->where('SETTING = ?', 'special_issue')
            ->where('VALUE = ?', 1);

        // select all special issues with papers
        $select->where('VID IN (' . new Zend_db_Expr($subSelect) . ')');


        return $select;
    }

    /**
     * fetch all regular issues with papers
     * @param array|null $limit
     * @return Episciences_Volume[]
     */
    public function getRegularIssuesWithPapers(array $limit = null): array
    {
        return $this->getVolumesFromSql($this->getRegularIssuesWithPapersQuery(), $limit);
    }

    /**
     * return an sql query for getting all regular volumes with papers
     * @return Zend_Db_Select
     */
    private function getRegularIssuesWithPapersQuery(): \Zend_Db_Select
    {
        $select = $this->getVolumesWithPapersQuery();

        // select all regular volumes
        $subSelect = $this->_db->select()
            ->from(T_VOLUME_SETTINGS, ['VID'])
            ->where('SETTING = ?', 'special_issue')
            ->where('VALUE = ?', 0);

        // select all regular issues with papers
        $select->where('VID IN (' . new Zend_db_Expr($subSelect) . ')');

        return $select;
    }

    /**
     * @param array|null $options
     * @param bool $toArray
     * @return array
     */
    public function getSections(array $options = null, bool $toArray = false): array
    {
        $options['where'] = 'RVID = ' . $this->getRvid();
        return Episciences_SectionsManager::getList($options, $toArray);
    }

    /**
     * Get sections with published papers
     * @param array|null $limit
     * @return array of Episciences_Section
     */
    public function getSectionsWithPapers(array $limit = null): array
    {
        $subSelect = $this->_db->select()
            ->from(T_PAPERS, ['SID'])
            ->where('RVID = ?', $this->getRvid())
            ->where('STATUS = ?', Episciences_Paper::STATUS_PUBLISHED)
            ->where('SID > 0');

        $select = $this->_db->select()->from(T_SECTIONS);
        $select->where('SID IN (' . new Zend_db_Expr($subSelect) . ')');
        $select->where('RVID = ?', $this->getRvid());
        $select->order('POSITION ASC');
        if ($limit) {
            $select->limit($limit[0], $limit[1]);
        }
        $result = $this->_db->fetchAll($select);

        $sections = [];
        foreach ($result as $section) {
            Episciences_VolumesAndSectionsManager::dataProcess($section, 'decode');
            $oSection = new Episciences_Section($section);
            $oSection->getEditors();
            $sections[$oSection->getSid()] = $oSection;
        }

        return $sections;
    }

    /**
     * Validators of the numeric part of a deadline setting (a positive integer, at most DEADLINE_VALUE_MAX, with a known unit)
     *
     * @param string $unitKey name of the posted field holding the unit
     * @return array
     */
    private static function getDeadlineValueValidators(string $unitKey): array
    {
        return [
            new \Episciences\Form\Validate\DeadlineUnit($unitKey),
            ['Digits', true],
            ['GreaterThan', true, ['min' => 0]],
            ['LessThan', true, ['max' => self::DEADLINE_VALUE_MAX + 1]],
        ];
    }

    /**
     * Sections of the journal settings form (review/settings): fieldset id => [legend, description, element names].
     * The order is the display order; the page builds its table of contents from these sections.
     */
    public const SETTINGS_FORM_SECTIONS = [
        'identity' => [
            'legend' => 'Identité de la revue',
            'description' => 'Informations bibliographiques de la revue : elles sont reprises dans le pied de page du site, les exports et les métadonnées diffusées (OAI-PMH, Crossref, DOAJ…).',
            'elements' => [
                self::SETTING_ISSN,
                self::SETTING_ISSN_PRINT,
                self::SETTING_JOURNAL_DOI,
                self::SETTING_JOURNAL_PUBLISHER,
                self::SETTING_JOURNAL_PUBLISHER_LOC,
                self::SETTING_JOURNAL_CREATION_YEAR,
                self::SETTING_JOURNAL_DESCRIPTION,
                self::SETTING_JOURNAL_KEYWORDS,
            ],
        ],
        'contacts' => [
            'legend' => 'Contacts et courriels',
            'description' => 'Liens et adresses affichés dans le pied de page du site, et réglages des courriels automatiques.',
            'elements' => [
                self::SETTING_CONTACT_JOURNAL,
                self::SETTING_JOURNAL_NOTICE,
                self::SETTING_CONTACT_JOURNAL_EMAIL,
                self::SETTING_CONTACT_TECH_SUPPORT_EMAIL,
                self::SETTING_MAIL_DISPLAY_CODE,
                self::SETTING_CONTACT_ERROR_MAIL,
            ],
        ],
        'submission' => [
            'legend' => 'Soumission',
            'description' => "Ce que l'auteur peut ou doit renseigner dans le formulaire de soumission.",
            'elements' => [
                self::SETTING_REPOSITORIES,
                self::SETTING_COVER_LETTER_REQUIREMENT,
                self::SETTING_CAN_PICK_SECTION,
                self::SETTING_CAN_CHOOSE_VOLUME,
                self::SETTING_CAN_PICK_EDITOR,
                self::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION,
                self::SETTING_CAN_SUGGEST_REVIEWERS,
                self::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS,
                self::SETTING_ARXIV_PAPER_PASSWORD,
            ],
        ],
        'authors' => [
            'legend' => 'Auteurs',
            'description' => "Ce que l'auteur peut faire après la soumission de son article.",
            'elements' => [
                self::SETTING_CAN_ANSWER_WITH_TMP_VERSION,
                self::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
                self::SETTING_CAN_RESUBMIT_REFUSED_PAPER,
                self::SETTING_AUTHOR_EDITOR_COMMUNICATION,
                self::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS,
            ],
        ],
        'reviewing' => [
            'legend' => 'Relecture',
            'description' => "Délais proposés aux relecteurs et déroulement de l'évaluation.",
            'elements' => [
                self::SETTING_INVITATION_DEADLINE,
                self::SETTING_RATING_DEADLINE,
                self::SETTING_RATING_DEADLINE_MIN,
                self::SETTING_RATING_DEADLINE_MAX,
                self::SETTING_REQUIRED_REVIEWERS,
                self::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES,
                self::SETTING_SHOW_RATINGS,
                self::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION,
            ],
        ],
        'editors' => [
            'legend' => 'Rédacteurs',
            'description' => 'Ce que les rédacteurs peuvent faire sur les articles qui leur sont assignés, et leur assignation automatique.',
            'elements' => [
                self::SETTING_ENCAPSULATE_EDITORS,
                self::SETTING_EDITORS_CAN_ACCEPT_PAPERS,
                self::SETTING_EDITORS_CAN_REJECT_PAPERS,
                self::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
                self::SETTING_EDITORS_CAN_PUBLISH_PAPERS,
                self::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
                self::SETTING_EDITORS_CAN_EDIT_TEMPLATES,
                self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT,
            ],
        ],
        'decisions' => [
            'legend' => 'Décisions éditoriales',
            'description' => 'Demandes de modifications et révisions après acceptation.',
            'elements' => [
                self::SETTING_TO_REQUIRE_REVISION_DEADLINE,
                self::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION,
            ],
        ],
        'coi' => [
            'legend' => "Conflits d'intérêts",
            'description' => "Déclaration de conflit d'intérêts (CI) demandée aux rédacteurs avant l'accès aux articles.",
            'elements' => [
                self::SETTING_SYSTEM_IS_COI_ENABLED,
                self::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED,
            ],
        ],
        'notifications' => [
            'legend' => 'Notifications',
            'description' => 'Courriels automatiques envoyés au comité éditorial et aux relecteurs.',
            'elements' => [
                self::SETTING_SYSTEM_NOTIFICATIONS,
                self::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS,
            ],
        ],
        'volumes' => [
            'legend' => 'Volumes et volumes spéciaux',
            'description' => 'Affichage des volumes sur le site et règles propres aux volumes spéciaux.',
            'elements' => [
                self::SETTING_DISPLAY_EMPTY_VOLUMES,
                self::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES,
                self::SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE,
                self::SETTING_SPECIAL_ISSUE_ACCESS_CODE,
                self::SETTING_EDITORS_CAN_REASSIGN_ARTICLES,
            ],
        ],
        'copyEditors' => [
            'legend' => 'Préparation de copie',
            'description' => 'Accès des préparateurs de copie aux articles.',
            'elements' => [
                self::SETTING_ENCAPSULATE_COPY_EDITORS,
            ],
        ],
        'similarityCheck' => [
            'legend' => 'Contrôle de similarité Turnitin',
            'description' => "Analyse anti-plagiat des manuscrits par Turnitin (Crossref Similarity Check), lancée à la main depuis la page de gestion de l'article.",
            'elements' => JournalSettings::NAMES,
        ],
        'statistics' => [
            'legend' => 'Statistiques',
            'description' => 'Visibilité de la page des statistiques de la revue et période prise en compte.',
            'elements' => [
                self::SETTING_DISPLAY_STATISTICS,
                self::SETTING_START_STATS_AFTER_DATE,
            ],
        ],
    ];

    /**
     * Decorators of a text, select or textarea element of the settings form:
     * label on the left, help text under the field
     */
    private static function settingsFieldDecorators(): array
    {
        return [
            ['ViewHelper', ['class' => 'form-control input-sm']],
            ['Description', ['tag' => 'p', 'class' => 'help-block', 'placement' => 'APPEND', 'escape' => false]],
            ['Errors', ['placement' => 'APPEND']],
            ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9']],
            ['Label', ['class' => 'col-md-3 control-label', 'escape' => false]],
        ];
    }

    /**
     * Decorators of a checkbox of the settings form: the box inside its label, aligned with the fields,
     * help text under the label
     */
    private static function settingsCheckboxDecorators(): array
    {
        return [
            'ViewHelper',
            ['Label', ['placement' => 'IMPLICIT_APPEND', 'escape' => false]],
            [['box' => 'HtmlTag'], ['tag' => 'div', 'class' => 'checkbox']],
            ['Description', ['tag' => 'p', 'class' => 'help-block', 'placement' => 'APPEND', 'escape' => false]],
            ['Errors', ['placement' => 'APPEND']],
            ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9 col-md-offset-3']],
        ];
    }

    /**
     * Decorators of a group of checkboxes of the settings form: label on the left, one box per line.
     * The label is not tied to a single box: the group is named after it (see Episciences\Form\FieldDescriptions).
     */
    private static function settingsMultiCheckboxDecorators(): array
    {
        return [
            'ViewHelper',
            ['Description', ['tag' => 'p', 'class' => 'help-block', 'placement' => 'APPEND', 'escape' => false]],
            ['Errors', ['placement' => 'APPEND']],
            ['HtmlTag', ['tag' => 'div', 'class' => 'col-md-9 journal-settings-choices']],
            ['Label', ['class' => 'col-md-3 control-label', 'disableFor' => true, 'escape' => false]],
        ];
    }

    /**
     * Sections of the journal settings form, without the similarity check one on a platform without Turnitin.
     *
     * @return array<string, array{legend: string, description: string, elements: list<string>}>
     */
    public static function settingsFormSections(bool $similarityCheck): array
    {
        $sections = self::SETTINGS_FORM_SECTIONS;

        if (!$similarityCheck) {
            unset($sections['similarityCheck']);
        }

        return $sections;
    }

    /**
     * Journal settings form (review/settings).
     * The DOI settings (doi/settings) and the licenses (review/licenses) have their own page.
     * @param FeaturesEnabled|null $tcaFeatures cached Turnitin license, null when unknown (see addSimilarityCheckForm())
     * @param bool $similarityCheck false on a platform without Turnitin configuration: no similarity check section
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function settingsForm(?FeaturesEnabled $tcaFeatures = null, bool $similarityCheck = true): Ccsd_Form
    {
        $form = new Ccsd_Form();
        $form->setAttrib('class', 'form-horizontal journal-settings-form');
        $form->setAttrib('id', 'journal-settings-form');
        $form->setAttrib('data-unsaved-warning', '1');
        $form->getDecorator('FormRequired')->setOption('style', 'float: none;');

        $form = $this->addJournalIdentitySettingsForm($form);
        $form = $this->addContactsSettingsForm($form);
        $form = $this->addRepositoriesSettingsForm($form);
        $form = $this->addContributorsSettingsForm($form);
        $form = $this->addRatingSettingsForm($form);
        $form = $this->addEditorsSettingsForm($form);
        $form = $this->addSpecialIssueSettingsForm($form);
        $form = $this->addVolumeSettingsForm($form);
        $form = $this->addNotificationSettingsForm($form);
        $form = $this->addCopyEditorForm($form);
        $form = $this->addCoiForm($form);
        $form = $this->addFinalDecisionForm($form);
        $form = $this->toRequireRevisionDeadlineForm($form);
        if ($similarityCheck) {
            $form = $this->addSimilarityCheckForm($form, $tcaFeatures);
        }
        $form = $this->addStatisticsForm($form);
        $form = $this->addRedirectionMailError($form);

        foreach (self::settingsFormSections($similarityCheck) as $id => $section) {
            $form->addDisplayGroup($section['elements'], $id, [
                'legend' => $section['legend'],
                'description' => $section['description'],
                'class' => 'journal-settings-section',
            ]);
            $form->getDisplayGroup($id)->setDecorators([
                'FormElements',
                ['Description', ['tag' => 'p', 'class' => 'journal-settings-section-description', 'placement' => 'PREPEND']],
                'Fieldset',
            ]);
        }

        // submit button
        Episciences_Csrf_Helper::addSessionTokenElement($form);

        $form->setActions(true)->createSubmitButton('submit', [
                'label' => 'Enregistrer les paramètres',
                'class' => 'btn btn-primary'
            ]
        );

        return $form;
    }

    /**
     * Bibliographic information of the journal
     * @throws Zend_Form_Exception
     */
    private function addJournalIdentitySettingsForm(Ccsd_Form $form): Ccsd_Form
    {
        $issnValidators = [
            (new Zend_Validate_Regex('/^\d{4}-\d{3}[\dX]$/i'))
                ->setMessage("Format attendu : 1234-5678 (le dernier caractère peut être X)", Zend_Validate_Regex::NOT_MATCH),
        ];

        $form->addElement('text', self::SETTING_ISSN, [
                'label' => '<abbr title="International Standard Serial Number">eISSN</abbr> (online)',
                'description' => "ISSN de la version électronique. Format attendu : <code>1234-5678</code>",
                'filters' => ['StringTrim'],
                'validators' => $issnValidators,
                'decorators' => self::settingsFieldDecorators(),
            ]
        );
        $form->addElement('text', self::SETTING_ISSN_PRINT, [
                'label' => '<abbr title="International Standard Serial Number">ISSN</abbr> (print)',
                'description' => "ISSN de la version imprimée, s'il y en a une. Format attendu : <code>1234-5678</code>",
                'filters' => ['StringTrim'],
                'validators' => $issnValidators,
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_DOI, [
                'label' => 'DOI de la revue',
                'description' => "DOI attribué à la revue elle-même (pas celui des articles), par exemple <code>10.46298/jtcam</code>. À laisser vide si la revue n'en a pas.",
                'filters' => ['StringTrim'],
                'validators' => [new Zend_Validate_StringLength(['max' => 255])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_PUBLISHER, [
                'label' => 'Éditeur',
                'description' => "Nom de l'éditeur de la revue. Obligatoire si le lieu de publication est renseigné.",
                'validators' => [new Zend_Validate_StringLength(['max' => 255])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_PUBLISHER_LOC, [
                'label' => 'Lieu de publication',
                'description' => 'Ville, Pays',
                'validators' => [new Zend_Validate_StringLength(['max' => 255])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_CREATION_YEAR, [
                'label' => 'Année de création',
                'description' => 'Année de création de la revue (format : AAAA)',
                'maxlength' => '4',
                'validators' => [
                    new Zend_Validate_Digits(),
                    new Zend_Validate_StringLength(['min' => 4, 'max' => 4]),
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('textarea', self::SETTING_JOURNAL_DESCRIPTION, [
                'label' => 'Description de la revue',
                'description' => 'Courte description en texte brut (utilisée dans les flux OAI-PMH), 2000 caractères maximum.',
                'rows' => 4,
                'validators' => [new Zend_Validate_StringLength(['max' => 2000])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_KEYWORDS, [
                'label' => 'Mots-clés',
                'description' => 'Séparés par des points-virgules (ex. : mathématiques ; physique)',
                'validators' => [new Zend_Validate_StringLength(['max' => 1000])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        return $form;
    }

    /**
     * Contact links and addresses, automatic emails
     * @throws Zend_Form_Exception
     */
    private function addContactsSettingsForm(Ccsd_Form $form): Ccsd_Form
    {
        $form->addElement('text', self::SETTING_CONTACT_JOURNAL, [
                'label' => 'Page de contact de la revue',
                'description' => 'Adresse web complète (https://…), affichée dans le pied de page du site',
                'filters' => ['StringTrim'],
                'validators' => [new Zend_Validate_StringLength(['max' => 255]), new \Episciences\User\Validate\HttpUrl()],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_JOURNAL_NOTICE, [
                'label' => 'Page de la notice dans le catalogue',
                'description' => "Adresse web complète (https://…) de la notice de la revue dans un catalogue (ex. : le portail ISSN), affichée dans le pied de page du site",
                'filters' => ['StringTrim'],
                'validators' => [new Zend_Validate_StringLength(['max' => 255]), new \Episciences\User\Validate\HttpUrl()],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_CONTACT_JOURNAL_EMAIL, [
                'label' => 'Courriel de contact de la revue',
                'description' => 'Affiché dans le pied de page du site',
                'filters' => ['StringTrim'],
                'validators' => [new Zend_Validate_EmailAddress()],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_CONTACT_TECH_SUPPORT_EMAIL, [
                'label' => 'Courriel de contact du support technique',
                'description' => 'Affiché dans le pied de page du site',
                'filters' => ['StringTrim'],
                'validators' => [new Zend_Validate_EmailAddress()],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('text', self::SETTING_MAIL_DISPLAY_CODE, [
                'label' => "Code affiché dans les courriels",
                'description' => "Remplace le code de la revue dans le sujet et le corps des courriels automatiques. Laisser vide pour utiliser le code par défaut. 100 caractères maximum.",
                'maxlength' => '100',
                'validators' => [new Zend_Validate_StringLength(['max' => 100])],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        return $form;
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addRepositoriesSettingsForm(Ccsd_Form $form): \Ccsd_form
    {
        // enabled repositories
        $repositories = [];
        foreach (Episciences_Repositories::getRepositories() as $repoId => $repo) {
            if ($repoId > 0) {
                $repositories[$repoId] = $repo[Episciences_Repositories::REPO_LABEL];
            }
        }

        $decorators = self::settingsFieldDecorators();
        $decorators[0] = ['ViewHelper', ['class' => 'form-control']];

        $form->addElement('multiselect', self::SETTING_REPOSITORIES, [
            'label' => 'Archives disponibles',
            'description' => "Archives (au moins une) depuis lesquelles les auteurs peuvent soumettre un article. Maintenir Ctrl (ou Cmd) pour en sélectionner plusieurs.",
            'multiOptions' => $repositories,
            'value' => array_keys($repositories),
            'required' => true,
            'size' => min(count($repositories), 10),
            'decorators' => $decorators,
        ]);

        return $form;
    }

    /**
     * Submission form and authors
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private function addContributorsSettingsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();

        // contributor can choose the volume
        $form->addElement('checkbox', self::SETTING_CAN_CHOOSE_VOLUME, [
                'label' => 'Permettre aux auteurs de choisir le volume',
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // choix de sections
        $form->addElement('select', self::SETTING_CAN_PICK_SECTION, [
                'label' => 'Choix de rubrique',
                'value' => 1,
                'multioptions' => [
                    '0' => "L'auteur ne peut pas choisir la rubrique",
                    '1' => "L'auteur peut choisir la rubrique",
                    '2' => "L'auteur doit choisir la rubrique"
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        // contributor can suggest reviewers
        $form->addElement('checkbox', self::SETTING_CAN_SUGGEST_REVIEWERS, [
                'label' => 'Permettre aux auteurs de suggérer des relecteurs',
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // contributor can specify unwanted reviewers
        $form->addElement('checkbox', self::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS, [
                'label' => 'Permettre aux auteurs d\'indiquer par qui ils ne souhaitent pas être relus',
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // contributor can pick an editor
        $form->addElement('select', self::SETTING_CAN_PICK_EDITOR, [
                'label' => 'Choix du rédacteur',
                'value' => 0,
                'multioptions' => [
                    '0' => "L'auteur ne peut pas choisir de rédacteurs",
                    '1' => "L'auteur peut choisir des rédacteurs",
                    '2' => "L'auteur doit choisir des rédacteurs",
                    '3' => "L'auteur doit choisir un et un seul rédacteur"
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('checkbox', self::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION, [
                'label' => "Ne pas permettre le choix d'un rédacteur en chef",
                'description' => "S'applique quand l'auteur peut choisir un rédacteur (voir « Choix du rédacteur ») : les rédacteurs en chef ne lui sont pas proposés.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators,
                'data-depends-on' => self::SETTING_CAN_PICK_EDITOR,
            ]
        );

        // contributor can answer with a tmp version
        $form->addElement('checkbox', self::SETTING_CAN_ANSWER_WITH_TMP_VERSION, [
            'label' => 'Permettre aux auteurs de répondre à une demande de modifications par une version temporaire',
            'description' => "La version temporaire est un fichier déposé directement sur la revue, en attendant la nouvelle version dans l'archive.",
            'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
            'decorators' => $checkboxDecorators]);

        // Contriburor can abandon(continue) publication process
        $form->addElement('checkbox', self::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS, [
                'label' => "Permettre aux auteurs d’abandonner le processus de publication",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // possibilité de soumettre une nouvelle version d'un article refusé
        $form->addElement('checkbox', self::SETTING_CAN_RESUBMIT_REFUSED_PAPER, [
                'label' => "Permettre aux auteurs de resoumettre un article déjà refusé (nouvelle version)",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // Possibility to share the paper password for arxiv submissions
        $form->addElement('select', self::SETTING_ARXIV_PAPER_PASSWORD, [
                'label' => 'Permettre aux auteurs de partager le mot de passe papier arXiv',
                'description' => "L’auteur peut déléguer à la revue la mise à jour de sa soumission publiée sur arXiv",
                'value' => 0,
                'multioptions' => [
                    0 => 'Non',
                    1 => 'Facultatif',
                    2 => 'Requis',
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        // Cover letter requirement (controls only the file, comment is always optional)
        $form->addElement('select', self::SETTING_COVER_LETTER_REQUIREMENT, [
                'label' => "Lettre d'accompagnement",
                'description' => "Fichier joint à la soumission. Le commentaire à l'attention de la revue reste toujours facultatif.",
                'value' => self::COVER_LETTER_REQUIREMENT_OPTIONAL,
                'multioptions' => [
                    self::COVER_LETTER_REQUIREMENT_DISABLED => 'Désactivée',
                    self::COVER_LETTER_REQUIREMENT_OPTIONAL => 'Facultative',
                    self::COVER_LETTER_REQUIREMENT_REQUIRED => 'Requise',
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('checkbox', self::SETTING_AUTHOR_EDITOR_COMMUNICATION, [
                'label' => "Permettre la communication entre auteurs et rédacteurs",
                'description' => "Si activé, les auteurs et les rédacteurs assignés peuvent s'envoyer des messages directement",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators,
            ]
        );

        $form->addElement('checkbox', self::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS, [
                'label' => "Afficher les noms des rédacteurs aux auteurs",
                'description' => "Si activé, les auteurs peuvent voir les noms des rédacteurs assignés à leur article",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators,
            ]
        );

        return $form;
    }

    /**
     * @param Ccsd_form $form
     * @return Ccsd_form|Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addRatingSettingsForm(Ccsd_form $form)
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();
        $deadlineDecorators = [['ViewScript', ['viewScript' => '/review/deadline_element.phtml']]];

        // delay before invitation expires (default: one month)
        $form->addElement('text', self::SETTING_INVITATION_DEADLINE, [
                'label' => "Délai avant expiration d'une invitation",
                'description' => "Passé ce délai, le relecteur ne peut plus accepter l'invitation.",
                'required' => true,
                'decorators' => $deadlineDecorators,
                'validators' => self::getDeadlineValueValidators(self::SETTING_INVITATION_DEADLINE_UNIT)
            ]
        );

        // default delay between invitation date and rating deadline (default: 2 months)
        $form->addElement('text', self::SETTING_RATING_DEADLINE, [
                'label' => "Délai de relecture par défaut",
                'description' => "Délai laissé au relecteur pour rendre son rapport d'évaluation. La date limite est calculée à partir de la date d'envoi de l'invitation.",
                'required' => true,
                'decorators' => $deadlineDecorators,
                'validators' => array_merge(self::getDeadlineValueValidators(self::SETTING_RATING_DEADLINE_UNIT), [new Episciences_Form_Validate_CheckDefaultRatingDeadline()])
            ]
        );

        // minimum delay between invitation date and rating deadline (default: 2 months)
        $form->addElement('text', self::SETTING_RATING_DEADLINE_MIN, [
                'label' => "Délai de relecture minimum",
                'description' => "Les rédacteurs peuvent modifier le délai de relecture de chaque relecteur, sans descendre sous ce minimum.",
                'required' => true,
                'decorators' => $deadlineDecorators,
                'validators' => array_merge(self::getDeadlineValueValidators(self::SETTING_RATING_DEADLINE_MIN_UNIT), [new Episciences_Form_Validate_CheckMinimumDeadlineDelay()])
            ]
        );

        // maximum delay between invitation date and rating deadline (default: 6 months)
        $form->addElement('text', self::SETTING_RATING_DEADLINE_MAX, [
                'label' => "Délai de relecture maximum",
                'description' => "Les rédacteurs peuvent modifier le délai de relecture de chaque relecteur, sans dépasser ce maximum.",
                'required' => true,
                'decorators' => $deadlineDecorators,
                'validators' => array_merge(self::getDeadlineValueValidators(self::SETTING_RATING_DEADLINE_MAX_UNIT), [new Episciences_Form_Validate_CheckMaximumDeadlineDelay()])
            ]
        );

        $form->addElement('text', self::SETTING_REQUIRED_REVIEWERS, [
                'label' => "Minimum de relectures requis",
                'description' => "Nombre de rapports terminés pour que l'article passe au statut « relu » ; en dessous, les rédacteurs sont relancés pour inviter des relecteurs. 0 : tous les relecteurs ayant accepté doivent rendre leur rapport.",
                'value' => 0,
                'class' => 'journal-settings-number',
                'filters' => ['StringTrim'],
                'validators' => [['Digits', true], ['LessThan', true, ['max' => 100]]],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        // reviewers can comment paper
        $form->addElement('checkbox', self::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES, [
                'label' => "Permettre aux relecteurs d'envoyer des messages à l'auteur",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // display rating reports on paper public page
        $form->addElement('checkbox', self::SETTING_SHOW_RATINGS, [
                'label' => "Afficher les rapports de relecture sur la page de consultation publique d'un article",
                'description' => 'Concerne seulement les articles publiés',
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        //Réassigner automatiquement les mêmes relecteurs quand une nouvelle version est soumise"

        return $this->AddAutomaticallyReassignSameReviewersSettingsForm($form);

    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function AddAutomaticallyReassignSameReviewersSettingsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $multiCheckboxOptions = [
            self::MAJOR_REVISION_ASSIGN_REVIEWERS => 'En cas de demande de modifications majeures',
            self::MINOR_REVISION_ASSIGN_REVIEWERS => 'En cas de demande de modifications mineures',
        ];

        return $form->addElement('multiCheckbox', self::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION, [
            'label' => 'Réassigner automatiquement les mêmes relecteurs quand une nouvelle version est soumise',
            'description' => 'Choix proposé par défaut au rédacteur lors de la demande de modifications ; il peut le changer à chaque demande.',
            'multiOptions' => $multiCheckboxOptions,
            'separator' => '',
            'decorators' => self::settingsMultiCheckboxDecorators(),
        ]);
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addEditorsSettingsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();

        $form->addElement('checkbox', self::SETTING_ENCAPSULATE_EDITORS, [
                'label' => "Cloisonner les rédacteurs",
                'description' => "S'ils sont cloisonnés, les rédacteurs ne peuvent voir que les articles qui leur sont assignés",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_ACCEPT_PAPERS, [
                'label' => "Les rédacteurs peuvent accepter les articles",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_PUBLISH_PAPERS, [
                'label' => "Les rédacteurs peuvent publier les articles",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_REJECT_PAPERS, [
                'label' => "Les rédacteurs peuvent refuser les articles",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS, [
                'label' => "Les rédacteurs peuvent demander des modifications sur les articles",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_EDIT_TEMPLATES, [
                'label' => "Permettre aux rédacteurs de modifier les templates de mails",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // Editors can abandon(continue) publication process
        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS, [
                'label' => "Permettre aux rédacteurs d’abandonner le processus de publication",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        // assignation auto des rédacteurs
        return $this->addAutoAssignationEditorsSettingsForm($form);
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addAutoAssignationEditorsSettingsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $multiCheckboxOptions = [
            self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS => 'Rédacteurs en chef',
            self::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS => 'Rédacteurs de rubrique',
            self::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS => 'Rédacteurs de volume (hors volume spécial)',
            self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS => 'Rédacteurs suggérés par le contributeur',
            self::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS => 'Rédacteurs de volume spécial',
        ];

        $form->addElement('multiCheckbox', self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT, [
            'label' => "Lorsqu'un article est soumis, assigner automatiquement les",
            'description' => 'Aucune case cochée : aucun rédacteur n\'est assigné automatiquement.',
            'multiOptions' => $multiCheckboxOptions,
            'separator' => '',
            'decorators' => self::settingsMultiCheckboxDecorators(),
        ]);

        return $form;
    }

    /**
     * Special issues
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private function addSpecialIssueSettingsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();

        $form->addElement('checkbox', self::SETTING_SPECIAL_ISSUE_ACCESS_CODE, [
                'label' => "Protéger la soumission dans les volumes spéciaux par un code d'accès",
                'description' => "Les auteurs doivent saisir le code d'accès du volume spécial pour y soumettre un article.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_EDITORS_CAN_REASSIGN_ARTICLES, [
                'label' => "Les rédacteurs peuvent réattribuer la gestion de l'article",
                'description' => "Dans un volume spécial, un rédacteur assigné à l'article peut le confier à un autre rédacteur de ce volume.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        /**
         * Réunion Epi. du 14/01/2025 :
         * Nous ne voyons pas l'intérêt de ce paramètre ;
         * désactivez-le pour l'instant et voyons si nous pouvons le supprimer définitivement si personne ne le demande
         * De plus, ce paramètre n'a plus aucun effet depuis un certain temps en raison d'un bug (@see commit 76909f4a1c254dcc69372d90b5f0372aa1a050ec)
         * (SETTING_ENCAPSULATE_REVIEWERS: "Cloisonner les relecteurs")
         */

        $form->addElement('checkbox', self::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS, [
            'label' => "Transmettre aux relecteurs le message de refus envoyé aux auteurs",
            'description' => "En cas de refus d'un article, le message envoyé aux auteurs/autrices expliquant la décision finale prise par le rédacteur/la rédactrice responsable est transmise automatiquement aux relecteurs/relectrices.",
            'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
            'decorators' => $checkboxDecorators
        ]);

        return $form;
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addVolumeSettingsForm(Ccsd_Form $form): Ccsd_Form
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();

        $form->addElement('checkbox', self::SETTING_DISPLAY_EMPTY_VOLUMES, [
                'label' => "Autoriser l'affichage des volumes vides",
                'description' => "Si activé, les volumes sans articles seront visibles sur le site",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES, [
                'label' => "Autoriser la modification du titre du volume avec des articles publiés",
                'description' => "Si activé, le titre d'un volume pourra être modifié même s'il contient des articles publiés",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        $form->addElement('checkbox', self::SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE, [
                'label' => "Afficher les volumes secondaires sur la page publique de l'article",
                'description' => "Si activé, les volumes secondaires seront visibles sur la page publique de l'article",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );

        return $form;
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    private function addNotificationSettingsForm(Ccsd_Form $form): Zend_Form
    {
        $multiCheckboxOptions = [
            self::SETTING_SYSTEM_CAN_NOTIFY_CHIEF_EDITORS => 'Rédacteurs en chef',
            self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS => 'Administrateurs',
            self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES => 'Secrétaires de rédaction',
        ];

        return $form->addElement('multiCheckbox', self::SETTING_SYSTEM_NOTIFICATIONS, [
            'label' => "Lorsqu'un article est soumis, mis à jour ou refusé, notifier les",
            'description' => "Ces rôles sont prévenus en plus des rédacteurs assignés à l'article. Aucune case cochée : les trois rôles sont quand même prévenus d'une nouvelle soumission.",
            'multiOptions' => $multiCheckboxOptions,
            'separator' => '',
            'decorators' => self::settingsMultiCheckboxDecorators(),
        ]);
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private function addCopyEditorForm(Ccsd_Form $form): \Ccsd_Form
    {
        return $form->addElement('checkbox', self::SETTING_ENCAPSULATE_COPY_EDITORS, [
                'label' => "Cloisonner les préparateurs de copie",
                'description' => "S'ils sont cloisonnés, les préparateurs de copie ne peuvent voir que les articles qui leur sont assignés",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => self::settingsCheckboxDecorators()]
        );
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private function addCoiForm(Ccsd_Form $form): \Ccsd_Form
    {
        $checkboxDecorators = self::settingsCheckboxDecorators();

        $form->addElement('checkbox', self::SETTING_SYSTEM_IS_COI_ENABLED, [
                'label' => "Activer la déclaration CI",
                'description' => "Le mode conflit d'intérêts (CI) aura les effets suivants : toutes les informations non publiques concernant une soumission ne sont pas accessibles aux éditeurs en chef et aux éditeurs tant qu'ils n'auront pas déclaré l'absence de tout conflit d'intérêts.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators]
        );
        return $form->addElement('checkbox', self::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED, [
                'label' => "Les rédacteurs reçoivent les 'commentaires pour les rédacteurs' avant la déclaration d'un conflit d'intérêt",
                'description' => "Ne s'applique que si la déclaration CI est activée : les rédacteurs reçoivent les commentaires sur l'article avant d'avoir déclaré un conflit d'intérêts.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => $checkboxDecorators,
                'data-depends-on' => self::SETTING_SYSTEM_IS_COI_ENABLED,
            ]
        );
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */
    private function addFinalDecisionForm(Ccsd_Form $form): \Ccsd_Form
    {
        return $form->addElement('checkbox', self::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION, [
                'label' => "Permettre la demande de revision",
                'description' => "Cette option permet de réviser les articles après leur acceptation, par exemple en demandant de nouvelles versions des prépublications acceptées",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => self::settingsCheckboxDecorators()]
        );
    }

    private function addRedirectionMailError(Ccsd_Form $form): \Ccsd_Form
    {
        // address receiving the delivery failures of the emails sent by the journal
        return $form->addElement('select', self::SETTING_CONTACT_ERROR_MAIL, [
                'label' => 'Courriel de retour',
                'description' => "Sélectionner l'adresse qui recevra les échecs d'envoi de courriels",
                'value' => 0,
                'multiOptions' => [
                    0 => 'error@' . DOMAIN,
                    1 => $this->getCode() . '-error@' . DOMAIN,
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );
    }

    /**
     * @param Ccsd_Form $form
     * @return Ccsd_Form
     * @throws Zend_Form_Exception
     */

    private function toRequireRevisionDeadlineForm(Ccsd_Form $form): \Ccsd_Form
    {
        return $form->addElement('checkbox', self::SETTING_TO_REQUIRE_REVISION_DEADLINE, [
                'label' => "Exiger que la demande de révision soit assortie d'un délai",
                'description' => "Le rédacteur doit fixer une date limite à l'auteur pour chaque demande de modifications.",
                'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
                'decorators' => self::settingsCheckboxDecorators()]
        );
    }

    /**
     * Turnitin similarity check (spec §6.6): off by default, the recommended exclusions on. The exclusions the
     * license does not cover are shown disabled (ReviewController keeps their saved value); the license is the one
     * cached by the worker, never fetched here.
     */
    public function addSimilarityCheckForm(Ccsd_Form $form, ?FeaturesEnabled $features): Ccsd_Form
    {
        $defaults = JournalSettings::formDefaults();
        $unlicensed = JournalSettings::unlicensedSettings($features);
        $checkbox = static fn(string $label, string $description, int $value, array $attributes = []): array => array_merge([
            'label' => $label,
            'description' => $description,
            'value' => $value,
            'options' => ['uncheckedValue' => 0, 'checkedValue' => 1],
            'decorators' => self::settingsCheckboxDecorators(),
        ], $attributes);
        $exclusion = static fn(string $name): array => in_array($name, $unlicensed, true)
            ? ['data-depends-on' => self::SETTING_TCA_ENABLED, 'disabled' => true]
            : ['data-depends-on' => self::SETTING_TCA_ENABLED];
        // A whole sentence each (Zend_Form translates the description as one string)
        $describe = static fn(string $name, string $description): string => in_array($name, $unlicensed, true)
            ? "Option non couverte par la licence Turnitin de la plateforme."
            : $description;

        $form->addElement('checkbox', self::SETTING_TCA_ENABLED, $checkbox(
            'Activer le contrôle de similarité Turnitin pour cette revue',
            $features instanceof FeaturesEnabled
                ? "Chaque analyse est facturée. Aucune analyse n'est lancée automatiquement."
                : "Chaque analyse est facturée. Aucune analyse n'est lancée automatiquement. La licence Turnitin n'a pas pu être vérifiée : toutes les options sont proposées, celles qu'elle ne couvre pas seront ignorées par Turnitin.",
            $defaults[self::SETTING_TCA_ENABLED]
        ));
        $form->addElement('checkbox', self::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY, $checkbox(
            'Exclure la bibliographie',
            $describe(self::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY, 'Les références bibliographiques ne comptent pas dans le score.'),
            $defaults[self::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY],
            $exclusion(self::SETTING_TCA_EXCLUDE_BIBLIOGRAPHY)
        ));
        $form->addElement('checkbox', self::SETTING_TCA_EXCLUDE_QUOTES, $checkbox(
            'Exclure les citations entre guillemets',
            $describe(self::SETTING_TCA_EXCLUDE_QUOTES, 'Les passages cités entre guillemets ne comptent pas dans le score.'),
            $defaults[self::SETTING_TCA_EXCLUDE_QUOTES],
            $exclusion(self::SETTING_TCA_EXCLUDE_QUOTES)
        ));
        $form->addElement('checkbox', self::SETTING_TCA_EXCLUDE_PREPRINTS, $checkbox(
            'Exclure les prépublications',
            $describe(self::SETTING_TCA_EXCLUDE_PREPRINTS, "Recommandé pour une revue épi : le manuscrit est déjà en ligne dans une archive ouverte et obtiendrait sinon un score proche de 100 %."),
            $defaults[self::SETTING_TCA_EXCLUDE_PREPRINTS],
            $exclusion(self::SETTING_TCA_EXCLUDE_PREPRINTS)
        ));
        $form->addElement('text', self::SETTING_TCA_EXCLUDE_SMALL_MATCHES, array_merge([
            'label' => 'Seuil des petites correspondances (mots)',
            'description' => $describe(self::SETTING_TCA_EXCLUDE_SMALL_MATCHES, 'Les correspondances plus courtes que ce nombre de mots ne comptent pas dans le score. 0 : aucune exclusion.'),
            'value' => $defaults[self::SETTING_TCA_EXCLUDE_SMALL_MATCHES],
            'class' => 'journal-settings-number',
            'inputmode' => 'numeric',
            'filters' => ['StringTrim'],
            'validators' => [['Digits', true], ['Between', true, ['min' => 0, 'max' => JournalSettings::MAX_SMALL_MATCHES]]],
            'decorators' => self::settingsFieldDecorators(),
            // Empty would be read as the default (8 words) while the page shows nothing; a disabled field is not posted
            'required' => !in_array(self::SETTING_TCA_EXCLUDE_SMALL_MATCHES, $unlicensed, true),
        ], $exclusion(self::SETTING_TCA_EXCLUDE_SMALL_MATCHES)));
        $form->addElement('checkbox', self::SETTING_TCA_ADD_TO_INDEX, $checkbox(
            "Ajouter les manuscrits analysés à l'index Turnitin",
            "Les manuscrits indexés servent de sources aux analyses suivantes, y compris pour d'autres revues et d'autres clients de Turnitin. Désactivé par défaut pendant l'évaluation.",
            $defaults[self::SETTING_TCA_ADD_TO_INDEX],
            ['data-depends-on' => self::SETTING_TCA_ENABLED]
        ));

        return $form;
    }

    private function addStatisticsForm(Ccsd_Form $form): \Ccsd_Form
    {
        $form->addElement('select', self::SETTING_DISPLAY_STATISTICS, [
                'label' => 'Visibilité des statistiques',
                'description' => "Page des statistiques de la revue : masquée, ouverte à tous, ou réservée aux administrateurs de la revue.",
                'value' => 0,
                'multioptions' => [
                    0 => 'Par défaut (cachée)',
                    1 => 'Publique',
                    2 => 'Réservée aux administrateurs',
                ],
                'decorators' => self::settingsFieldDecorators(),
            ]
        );

        $form->addElement('date', self::SETTING_START_STATS_AFTER_DATE, [
            'id' => self::SETTING_START_STATS_AFTER_DATE,
            'label' => 'Début des statistiques',
            'value' => '',
            'placeholder' => 'AAAA-MM-JJ',
            'class' => 'journal-settings-date',
            'size' => '10',
            'maxlength' => '10',
            'description' => "Facultatif. Seules les données postérieures à cette date sont prises en compte (format : AAAA-MM-JJ).",
            'decorators' => self::settingsFieldDecorators(),
            'pattern' => '\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])',
            // Zend_Filter_StringTrim would cast a posted array to "Array" (with a PHP warning): only trim strings
            'filters' => [new Zend_Filter_Callback(static fn($value) => is_string($value) ? trim($value) : $value)],
            // Strict YYYY-MM-DD check (Zend_Validate_Date is lenient), as expected by the API statistics filter.
            // Non-string input (e.g. a posted array) is rejected here: DateTime::createFromFormat() would throw a TypeError,
            // which Zend_Validate_Callback does not catch
            'validators' => [
                (new Zend_Validate_Callback(static fn($value): bool => is_string($value) && Episciences_Tools::isValidSQLDate($value)))
                    ->setMessage("'%value%' does not appear to be a valid date", Zend_Validate_Callback::INVALID_VALUE)
            ]
        ]);

        return $form;
    }

    /**
     * Journal licenses form (dedicated page: review/licenses)
     */
    public function licensesSettingsForm(): Ccsd_Form
    {
        $form = new Ccsd_Form();
        $form->setAttrib('class', 'form-horizontal');
        $form->setAttrib('id', 'licenses-settings-form');
        $form->setAttrib('data-unsaved-warning', '1');
        $form->getDecorator('FormRequired')->setOption('style', 'float: none;');

        $licenses = \Episciences\Paper\Spdx\LicenseManager::fetchRecommendedOptions();

        // the saved codes are always offered (and accepted on submit), even if they are not / no longer recommended;
        // the labels are built by the licenseFormSelect helper
        foreach (array_merge(array_filter([$this->getDefaultLicense()]), $this->getAllowedLicenses()) as $code) {
            $licenses[$code] ??= $code;
        }

        $form->addElement('select', self::SETTING_LICENSE_DEFAULT, [
                'label' => 'Licence par défaut',
                'description' => "Pré-sélectionnée lors du choix de la licence d'un article qui n'en a pas encore",
                'helper' => 'licenseFormSelect',
                'class' => 'form-control',
                'required' => true,
                'multioptions' => ['' => Episciences_View_Helper_LicenseFormSelect::EMPTY_LABEL] + $licenses,
            ]
        );

        $form->addElement('multiselect', self::SETTING_LICENSES_ALLOWED, [
                'label' => 'Licences autorisées',
                'description' => 'Aucune sélection : toutes les licences recommandées sont proposées.',
                'helper' => 'licenseFormSelect',
                'class' => 'form-control',
                'size' => 10,
                'multioptions' => $licenses,
            ]
        );

        $form->getElement(self::SETTING_LICENSE_DEFAULT)->getDecorator('label')->setOption('class', 'col-md-2');
        $form->getElement(self::SETTING_LICENSES_ALLOWED)->getDecorator('label')->setOption('class', 'col-md-2');

        $form->addDisplayGroup([
            self::SETTING_LICENSE_DEFAULT,
            self::SETTING_LICENSES_ALLOWED
        ], 'licenses', ['legend' => 'Licences']);
        $form->getDisplayGroup('licenses')->removeDecorator('DtDdWrapper');

        Episciences_Csrf_Helper::addSessionTokenElement($form);

        $form->setActions(true)->createSubmitButton('submit', [
                'label' => 'Enregistrer les paramètres',
                'class' => 'btn btn-primary'
            ]
        );

        return $form;
    }

    /**
     * Number and unit of a deadline setting ("2 month"), as shown by the settings form:
     * the default deadline when the value is empty.
     * @param string $name a key of DEADLINE_SETTINGS
     * @return array{0: string, 1: string} number, unit ('' when missing)
     */
    public static function deadlineParts(string $name, mixed $value): array
    {
        $delay = is_scalar($value) ? trim((string)$value) : '';

        if (empty($delay)) {
            $delay = (string)constant(self::class . '::DEFAULT_' . mb_strtoupper($name));
        }

        $parts = explode(' ', $delay);

        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * Save only the journal licenses settings (the other settings are left untouched)
     * @throws Zend_Db_Statement_Exception
     */
    public function saveLicenseSettings(): bool
    {
        return $this->upsertSettings([
            self::SETTING_LICENSE_DEFAULT => (string)$this->getDefaultLicense(),
            self::SETTING_LICENSES_ALLOWED => $this->getAllowedLicenses(),
        ]);
    }

    /**
     * SPDX code pre-selected for a paper without license
     */
    public function getDefaultLicense(): ?string
    {
        $code = trim((string)$this->getSetting(self::SETTING_LICENSE_DEFAULT));

        return $code !== '' ? $code : null;
    }

    /**
     * SPDX codes allowed by the journal; empty: no restriction.
     * When the journal restricts the licenses, the default license is always one of them.
     * @return string[]
     */
    public function getAllowedLicenses(): array
    {
        $allowed = $this->getSetting(self::SETTING_LICENSES_ALLOWED);
        $allowed = \Episciences\Paper\Spdx\LicenseManager::normalizeCodes(is_array($allowed) ? $allowed : []);
        $default = $this->getDefaultLicense();

        if ($allowed !== [] && $default !== null && !\Episciences\Paper\Spdx\LicenseManager::containsCode($default, $allowed)) {
            $allowed[] = $default;
        }

        return $allowed;
    }

    /**
     * Save review settings in DB
     * @return bool
     * @throws Zend_Db_Statement_Exception
     */
    public function save(): bool
    {
        $allSettings = [];

        $settings = [
            self::SETTING_ISSN, self::SETTING_ISSN_PRINT, self::SETTING_JOURNAL_DOI,
            self::SETTING_CONTACT_JOURNAL, self::SETTING_JOURNAL_NOTICE,
            self::SETTING_CONTACT_JOURNAL_EMAIL, self::SETTING_CONTACT_TECH_SUPPORT_EMAIL,
            self::SETTING_REPOSITORIES, self::SETTING_CAN_CHOOSE_VOLUME,
            self::SETTING_CAN_PICK_SECTION, self::SETTING_CAN_SUGGEST_REVIEWERS,
            self::SETTING_CAN_SPECIFY_UNWANTED_REVIEWERS, self::SETTING_CAN_PICK_EDITOR,
            self::SETTING_DO_NOT_ALLOW_EDITOR_IN_CHIEF_SELECTION, self::SETTING_CAN_ANSWER_WITH_TMP_VERSION,
            self::SETTING_REVIEWERS_CAN_COMMENT_ARTICLES, self::SETTING_SHOW_RATINGS,
            self::SETTING_REQUIRED_REVIEWERS, self::SETTING_ENCAPSULATE_EDITORS,
            self::SETTING_EDITORS_CAN_ACCEPT_PAPERS, self::SETTING_EDITORS_CAN_PUBLISH_PAPERS,
            self::SETTING_EDITORS_CAN_REJECT_PAPERS, self::SETTING_EDITORS_CAN_ASK_PAPER_REVISIONS,
            self::SETTING_EDITORS_CAN_EDIT_TEMPLATES, self::SETTING_SPECIAL_ISSUE_ACCESS_CODE,
            self::SETTING_ENCAPSULATE_REVIEWERS, self::SETTING_EDITORS_CAN_REASSIGN_ARTICLES,
            self::SETTING_ENCAPSULATE_COPY_EDITORS, self::SETTING_AUTOMATICALLY_REASSIGN_SAME_REVIEWERS_WHEN_NEW_VERSION,
            self::SETTING_SYSTEM_NOTIFICATIONS, self::SETTING_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS,
            self::SETTING_EDITORS_CAN_ABANDON_CONTINUE_PUBLICATION_PROCESS, self::SETTING_CAN_RESUBMIT_REFUSED_PAPER,
            self::SETTING_SYSTEM_IS_COI_ENABLED, self::SETTING_SYSTEM_COI_COMMENTS_TO_EDITORS_ENABLED,
            self::SETTING_SYSTEM_PAPER_FINAL_DECISION_ALLOW_REVISION, self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT,
            self::SETTING_ARXIV_PAPER_PASSWORD, self::SETTING_COVER_LETTER_REQUIREMENT,
            self::SETTING_DISPLAY_STATISTICS, self::SETTING_CONTACT_ERROR_MAIL,
            self::SETTING_REFUSED_ARTICLE_AUTHORS_MESSAGE_AUTOMATICALLY_SENT_TO_REVIEWERS,
            self::SETTING_TO_REQUIRE_REVISION_DEADLINE, self::SETTING_START_STATS_AFTER_DATE,
            self::SETTING_ALLOW_EDIT_VOLUME_TITLE_WITH_PUBLISHED_ARTICLES, self::SETTING_DISPLAY_EMPTY_VOLUMES,
            self::SETTING_DISPLAY_SECONDARY_VOLUMES_ON_PUBLIC_PAGE, self::SETTING_DISCLOSE_EDITOR_NAMES_TO_AUTHORS,
            self::SETTING_AUTHOR_EDITOR_COMMUNICATION,
        ];

        foreach ($settings as $setting) {
            $allSettings[$setting] = $this->getSetting($setting);
        }

        // Similarity check: only the values set, so that saving another page never stores an empty value, which the
        // settings page would show as an unchecked exclusion
        foreach (JournalSettings::NAMES as $setting) {
            if ($this->getSetting($setting) !== false) {
                $allSettings[$setting] = $this->getSetting($setting);
            }
        }

        $allSettings[self::SETTING_MAIL_DISPLAY_CODE] = trim(strip_tags((string)$this->getSetting(self::SETTING_MAIL_DISPLAY_CODE)));

        // Deadlines with units
        $deadlines = [
            self::SETTING_RATING_DEADLINE => self::SETTING_RATING_DEADLINE_UNIT,
            self::SETTING_RATING_DEADLINE_MIN => self::SETTING_RATING_DEADLINE_MIN_UNIT,
            self::SETTING_RATING_DEADLINE_MAX => self::SETTING_RATING_DEADLINE_MAX_UNIT,
            self::SETTING_INVITATION_DEADLINE => self::SETTING_INVITATION_DEADLINE_UNIT,
        ];

        foreach ($deadlines as $key => $unitKey) {
            // Only combine value and unit when the deadline value is set, otherwise store
            // '' rather than ' ' or ' weeks', which would break strtotime() downstream.
            $value = trim((string)$this->getSetting($key));
            $allSettings[$key] = ($value === '')
                ? ''
                : $value . ' ' . trim((string)$this->getSetting($unitKey));
        }

        // Publisher information
        $allSettings[self::SETTING_JOURNAL_PUBLISHER] = trim(strip_tags((string)$this->getSetting(self::SETTING_JOURNAL_PUBLISHER)));
        $allSettings[self::SETTING_JOURNAL_PUBLISHER_LOC] = trim(strip_tags((string)$this->getSetting(self::SETTING_JOURNAL_PUBLISHER_LOC)));

        // Publisher validation: location requires publisher name
        if ($allSettings[self::SETTING_JOURNAL_PUBLISHER] === '' && $allSettings[self::SETTING_JOURNAL_PUBLISHER_LOC] !== '') {
            return false;
        }

        // OAI-PMH metadata — plain text only
        $allSettings[self::SETTING_JOURNAL_DESCRIPTION] = trim(strip_tags((string)$this->getSetting(self::SETTING_JOURNAL_DESCRIPTION)));
        $allSettings[self::SETTING_JOURNAL_KEYWORDS] = trim(strip_tags((string)$this->getSetting(self::SETTING_JOURNAL_KEYWORDS)));
        $allSettings[self::SETTING_JOURNAL_CREATION_YEAR] = trim((string)$this->getSetting(self::SETTING_JOURNAL_CREATION_YEAR));

        // DOI settings

        $doiSettings = $this->getDoiSettings();
        $allSettings = array_merge($allSettings, $doiSettings->__toArray());

        if (!$this->upsertSettings($allSettings)) {
            return false;
        }

        $this->checkAndCreateIfNotExistsCryptoFile();

        return true;
    }

    /**
     * Insert or update the given review settings
     * @param array<string, mixed> $settings setting => value (arrays are stored as JSON)
     */
    private function upsertSettings(array $settings): bool
    {
        if ($settings === []) {
            return true;
        }

        $values = [];

        foreach ($settings as $setting => $value) {
            $setting = $this->_db->quote($setting);
            // Encode every array, including an empty one, so [] is stored as '[]' rather
            // than quoted to '' (which json_decode()s back to null on reload).
            if (is_array($value)) {
                $value = Zend_Json::encode($value);
            }
            $value = $this->_db->quote($value);
            $values[] = '(' . (int)$this->_rvid . ',' . $setting . ',' . $value . ')';
        }

        // MySQL 8.0.20+: VALUES() in ON DUPLICATE KEY UPDATE is deprecated; use a row alias.
        $sql = 'INSERT INTO ';
        $sql .= T_REVIEW_SETTINGS;
        $sql .= ' (RVID, SETTING, VALUE) VALUES ';
        $sql .= implode(',', $values);
        $sql .= ' AS new_row ON DUPLICATE KEY UPDATE VALUE = new_row.VALUE';

        return (bool)$this->_db->getConnection()?->query($sql);
    }

    /**
     * @return Episciences_Review_DoiSettings
     */
    public function getDoiSettings(): Episciences_Review_DoiSettings
    {
        return $this->_doiSettings;
    }

    /**
     * @param Episciences_Review_DoiSettings $doiSettings
     */
    public function setDoiSettings(Episciences_Review_DoiSettings $doiSettings): void
    {
        $this->_doiSettings = $doiSettings;
    }

    /**
     * delete settings
     */
    public function deleteSettings(): int
    {
        return $this->_db->delete(T_REVIEW_SETTINGS, 'RVID = ' . $this->_rvid . ' AND SETTING != "domains"');
    }

    /**
     * Repositories accepted by the journal; empty when the setting has never been saved
     * @return array
     */
    public function getRepositories(): array
    {
        $repositories = $this->getSetting(self::SETTING_REPOSITORIES);

        return is_array($repositories) ? $repositories : [];
    }

    /**
     * Whether the journal accepts submissions from the given repository
     * @param int|string $repoId
     * @return bool
     */
    public function acceptsRepository(int|string $repoId): bool
    {
        return in_array((string)$repoId, array_map('strval', $this->getRepositories()), true);
    }

    /**
     * get translations path
     * @return string
     */
    public function getTranslationsPath(): string
    {
        $translationPath = realpath($this->getPath() . '/languages') . '/';

        if ($translationPath === '/') {
            return APPLICATION_PATH . '/data/languages/'; //avoid loading translations from the root directory ($realpathPath == false, '/' returned)
        }

        return $translationPath;

    }

    /**
     * get review data path
     * @return bool|string
     */
    public function getPath()
    {
        return realpath(APPLICATION_PATH . '/../data/' . $this->getCode());
    }

    /**
     * get review name
     * @return string
     */
    public function getName(): string
    {
        return $this->_name;
    }

    /**
     * @param $name
     * @return $this
     */
    public function setName($name): self
    {
        $this->_name = $name;
        return $this;
    }

    public function getCreation()
    {
        return $this->_creation;
    }

    /**
     * @param $creation
     * @return $this
     */
    public function setCreation($creation): self
    {
        $this->_creation = $creation;
        return $this;
    }

    /**
     * @return string
     */
    public function getStatus(): string
    {
        return $this->_status;
    }

    /**
     * @param $status
     * @return $this
     */
    public function setStatus($status): self
    {
        $this->_status = $status;
        return $this;
    }

    /**
     * @return int
     */
    public function getPiwikid(): int
    {
        return $this->_piwikid;
    }

    /**
     * @param int $piwikid
     * @return $this
     */
    public function setPiwikid(int $piwikid): self
    {
        $this->_piwikid = $piwikid;
        return $this;
    }

    /**
     * @deprecated : see suggestions: git #182
     * @return Ccsd_Form|Zend_Form
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function getEditorsAssignationForm()
    {
        $this->loadSettings();

        $form = new Ccsd_Form();
        $form->setAttrib('class', 'form-horizontal');
        $form->getDecorator('FormRequired')->setOption('style', 'float: none;');

        $multiOptions = [];

        $multiOptions[self::ASSIGNMENT_EDITORS_MODE['default']] = $this->getDefaultLabel();
        $multiOptions[self::ASSIGNMENT_EDITORS_MODE['predefined']] = "Prédéfini (tous)";
        $multiOptions[self::ASSIGNMENT_EDITORS_MODE['advanced']] = "Assignation avancée";

        // Mode d'assignation des rédacteurs
        $form->addElement('select', self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT, [
            'label' => 'Mode',
            'description' => "Selon le mode choisi, les soumissions sont automatiquement attribuées à tous les éditeurs",
            'value' => $this->getSetting(self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT),
            'multioptions' => $multiOptions]);

        $form->addSubForm($this->getEditorsAssignationDetailForm(), 'advancedAssignation');
        Episciences_Csrf_Helper::addSessionTokenElement($form);
        return $form;
    }

    /**
     * @return string
     * @throws Zend_Db_Statement_Exception
     */
    private function getDefaultLabel(): string
    {
        if (empty(self::getChiefEditors())) {
            if (empty(self::getAdministrators())) {
                if (empty(self::getSecretaries())) {
                    $label = 'Aucun';
                } else {
                    $label = 'Par defaut, notifier les secrétaires de rédaction';
                }
            } else {
                $label = 'Par defaut, notifier les administrateurs';
            }
        } else {
            $label = 'Par defaut, seulement les rédacteurs en chef';
        }
        return $label;
    }

    /**
     * @deprecated see suggestions: git #182
     * @return Ccsd_Form_SubForm
     * @throws Zend_Exception
     * @throws Zend_Form_Exception
     */
    public function getEditorsAssignationDetailForm(): \Ccsd_Form_SubForm
    {

        $form = new Ccsd_Form_SubForm();
        $translator = Zend_Registry::get('Zend_Translate');

        $backButtonOptions = [
            'class' => 'btn btn-default',
            'label' => 'Retour aux paramètres de la revue',
            'onclick' => 'window.location.href=JS_PREFIX_URL + "review/setting";',
            'decorators' => ['ViewHelper', ['HtmlTag', ['tag' => 'div', 'closeOnly' => true]]]
        ];

        $selectedOptions = [];
        $assignmentOptionsLabels = [];

        if (!empty(self::getChiefEditors())) {
            $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS]] = 'Assigner tous les rédacteurs en chef';
        }

        if ((int)$this->getSetting(self::SETTING_CAN_PICK_SECTION) > 0) {
            $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS]] = 'Assigner tous les rédacteurs de la rubrique';

        }

        if ((int)$this->getSetting(self::SETTING_CAN_CHOOSE_VOLUME) > 0) {
            $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS]] = 'Assigner tous les rédacteurs du volume (hors volume spécial)';
        }

        $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS]] = 'Assigner tous les rédacteurs du volume spécial';

        if ((int)$this->getSetting(self::SETTING_CAN_PICK_EDITOR) > 0) {
            $assignmentOptionsLabels[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS]] = 'Assigner tous les rédacteurs suggérés par le contributeur';
        }

        if (!empty(self::getAdministrators())) {
            $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS]] = 'Notifier tous les administrateurs';
        }

        if (!empty(self::getSecretaries())) {
            $assignmentOptionsLabels [self:: ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES]] = 'Notifier tous les secrétaires de rédaction';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS]] = 'Assigner tous les rédacteurs en chef';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SECTION_EDITORS]] = 'Assigner tous les rédacteurs de la rubrique';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SPECIAL_VOLUME_EDITORS]] = 'Assigner tous les rédacteurs du volume spécial';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_VOLUME_EDITORS]] = 'Assigner tous les rédacteurs du volume (hors volume spécial)';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS]] = 'Assigner tous les rédacteurs suggérés par le contributeur';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS]] = 'Notifier tous les administraeurs';
        }

        if ($this->getSetting(self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES)) {
            $selectedOptions[self::ASSIGNMENT_EDITORS_DETAIL[self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES]] = 'Notifier tous les secrétaires de rédaction';
        }


        $advancedMultiSelectOptions = [
            'label' => "Option(s)",
            'disabled' => 'disabled',
            'multiOptions' => $assignmentOptionsLabels,
            'value' => array_keys($selectedOptions),
            'required' => $this->getSetting(self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT) === self::ASSIGNMENT_EDITORS_MODE['advanced']
        ];

        if ($this->getSetting(self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT) === self::ASSIGNMENT_EDITORS_MODE['advanced']) {
            $advancedMultiSelectOptions['description'] = "Liste des options disponibles";
            unset($advancedMultiSelectOptions['disabled']);
        }

        $form->addElement('multiselect', self::SETTING_EDITORS_ASSIGNMENT_DETAILS, $advancedMultiSelectOptions);
        $form->getElement(self::SETTING_EDITORS_ASSIGNMENT_DETAILS)->getDecorator('label')->setOptions([
            'class' => 'col-md-3 control-label',
            'data-toggle' => 'tooltip',
            'title' => $translator->translate("Choisissez au moins une option")
        ]);

        if ($this->getSetting(self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT) === self::ASSIGNMENT_EDITORS_MODE['advanced']) {

            $form->addElement('submit', 'save', [
                'label' => "Enregistrer les paramètres",
                'class' => 'btn btn-primary',
                'decorators' => [['HtmlTag', ['tag' => 'div', 'id' => 'save-content', 'openOnly' => true, 'class' => 'pull-right']], 'ViewHelper']
            ]);

            // back to settings
            $form->addElement('button', 'back', $backButtonOptions);

        } else {

            $backButtonOptions['decorators'] = [['HtmlTag', ['tag' => 'div', 'id' => 'save-content', 'openOnly' => true, 'class' => 'pull-right']], 'ViewHelper'];
            // back to
            $form->addElement('button', 'back', $backButtonOptions);

        }

        return $form;
    }

    /**
     *
     * @param bool $accessCodeFilterActivated //(default = true : check special volumes)
     * @return array
     */
    public function getVolumesOptions(bool $accessCodeFilterActivated = true): array
    {
        // Récupération des volumes
        $options[] = "Hors volume";
        $volumes = $this->getVolumes();
        $settings = $this->getSettings();
        /** @var Episciences_Volume $oVolume */
        foreach ($volumes as $oVolume) {
            $oVolume->loadSettings();

            if ($accessCodeFilterActivated) {
                if (
                    (int)$oVolume->getSetting('status') === 1 &&
                    (
                        (int)$oVolume->getSetting(Episciences_Volume::SETTING_SPECIAL_ISSUE) !== 1 ||
                        (
                            !array_key_exists(self::SETTING_SPECIAL_ISSUE_ACCESS_CODE, $settings) ||
                            (int)$settings[self::SETTING_SPECIAL_ISSUE_ACCESS_CODE] !== 1
                        )
                    )
                ) {
                    $options[$oVolume->getVid()] = $oVolume->getNameKey();
                }
            } else { // all volumes name keys
                $options[$oVolume->getVid()] = $oVolume->getNameKey();
            }

        }
        return $options;
    }

    /**
     * @param array|null $options
     * @param bool $toArray
     * @return array
     */
    public function getVolumes(array $options = null, $toArray = false): array
    {
        $options['where'] = 'RVID = ' . $this->getRvid();
        return Episciences_VolumesManager::getList($options, $toArray);
    }

    /**
     * get review settings, loaded from the database when not loaded yet
     * (settings set in memory, by setSetting() or setOptions(), are not replaced by the stored ones)
     * @return array
     */
    public function getSettings(): array
    {
        if (!$this->_settingsLoaded) {
            $this->loadSettings();
        }

        return $this->_settings;
    }


    public function isNewFrontSwitched(): bool
    {
        return $this->isNewFrontSwitched;
    }

    public function setIsNewFrontSwitched(string $value = 'no'): self
    {

        $this->isNewFrontSwitched = false;

        if ($value === 'yes') {
            $this->isNewFrontSwitched = true;
        }

        return $this;
    }

    /**
     * @deprecated see suggestions : git #182
     * Initialisation de parametres d'assignation automatique de rédacteurs
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private function editorsAssignationDetailsInit(): array
    {
        $settingsValues = [];
        $autoAssignment = $this->getSetting(self::SETTING_SYSTEM_AUTO_EDITORS_ASSIGNMENT);
        // Initialisation de paramètres d'assignation de rédacteurs
        foreach (self::ASSIGNMENT_EDITORS_DETAIL as $setting => $order) {

            if ($autoAssignment === self::ASSIGNMENT_EDITORS_MODE['default']) { // default mode

                $this->applyDefaultAssignation($setting, $settingsValues);

            } elseif ($autoAssignment === self::ASSIGNMENT_EDITORS_MODE['predefined']) { // Assigner tous les rédacteurs (volume + section + rédacteurs suggérés)
                $this->applyPredefinedAssignation($setting, $settingsValues);

            } else {
                $settingsValues[$setting] = $this->getSetting($setting);
            }
        }
        return $settingsValues;
    }

    /**
     * @deprecated see suggestions : git #182
     * @param string $setting
     * @param array $settingsValues
     * @throws Zend_Db_Statement_Exception
     */
    private function applyDefaultAssignation(string $setting, array &$settingsValues): void
    {
        if (!empty(self::getChiefEditors())) {// toutes les options sont désactivées sauf l'assignation des rédacteurs en chef
            $settingsValues[$setting] = ($setting === self::SETTING_SYSTEM_CAN_ASSIGN_CHIEF_EDITORS) ? $settingsValues[$setting] = self::ENABLED : $settingsValues[$setting] = self::DISABLED;
        } else if (!empty(self::getAdministrators())) {
            $settingsValues[$setting] = ($setting === self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS) ? $settingsValues[$setting] = self::ENABLED : $settingsValues[$setting] = self::DISABLED;
        } elseif (!empty(self::getSecretaries())) {// toutes les options sont désactivées sauf la notification des secrétaires de rédaction
            $settingsValues[$setting] = ($setting === self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES) ? $settingsValues[$setting] = self::ENABLED : $settingsValues[$setting] = self::DISABLED;
        } else { // AUCUN
            $settingsValues[$setting] = self::DISABLED;
        }
    }

    /**
     * @deprecated see suggestions : git #182
     * @param string $setting
     * @param array $settingsValues
     */
    private function applyPredefinedAssignation(string $setting, array &$settingsValues): void
    {
        if ($setting === self::SETTING_SYSTEM_CAN_ASSIGN_SUGGEST_EDITORS) {
            $settingsValues[$setting] = (int)$this->getSetting(self::SETTING_CAN_PICK_EDITOR) > 0 ? self::ENABLED : self::DISABLED;
            return;
        }

        if ($setting === self::SETTING_SYSTEM_CAN_NOTIFY_SECRETARIES || $setting === self::SETTING_SYSTEM_CAN_NOTIFY_ADMINISTRATORS) { // pas de notifications
            $settingsValues[$setting] = self::DISABLED;
            return;
        }

        $settingsValues[$setting] = self::ENABLED; // toutes les autres options sont actives
    }

    /**
     * @param Ccsd_Form $form
     * @return Zend_Form
     * @throws Zend_Form_Exception
     */
    private function addDescriptionSettingsForm(Ccsd_Form $form): \Zend_Form
    {
        $lang = ['class' => 'Episciences_Tools', 'method' => 'getLanguages'];

        return $form->addElement('MultiTextAreaLang', 'description', [
            'label' => 'Description',
            'populate' => $lang,
            'tiny' => true,
            'rows' => 5,
            //'display' => Ccsd_Form_Element_MultiText::DISPLAY_ADVANCED
        ]);

    }

    /**
     * @param array $options
     * @param string $title
     * @deprecated
     */
    private function disable(array &$options, string $title = ""): void
    {

        $options['disabled'] = true;
        $options ['data-toggle'] = 'tooltip';
        $options ['title'] = $title;
    }

    /**
     * @param array $options
     * @deprecated
     */
    private function enable(array &$options): void
    {
        if (array_key_exists('disabled', $options)) {
            unset($options['disabled']);
        }
        if (array_key_exists('data-toggle', $options)) {
            unset($options['data-toggle']);
        }

        if (array_key_exists('title', $options)) {
            unset($options['title']);
        }
    }

    /**
     * A mapping between Episciences and HAL journal IDs
     * @param bool $keysAreEpisciencesJournalIds
     * @return array
     */
    public static function getHalJournalMappings(bool $keysAreEpisciencesJournalIds = true): array
    {
        $mappingsArray = [];
        $mappingsArrayMapped = [];
        $mappings = file_get_contents(APPLICATION_PATH . '/../config/halJournalMappings.json');
        if ($mappings) {
            $mappingsArray = json_decode($mappings, true);
        }

        if ($mappingsArray === null) {
            $mappingsArray = [];
        }

        if (($keysAreEpisciencesJournalIds) && !(empty($mappingsArray))) {
            foreach ($mappingsArray as $journal) {
                $mappingsArrayMapped[$journal['episciencesJournalId']] = $journal['halReferentialId'];
            }
            $mappingsArray = $mappingsArrayMapped;
        }

        return $mappingsArray;
    }

    /**
     * @return void
     */
    protected function checkAndCreateIfNotExistsCryptoFile(?string $path = null): void
    {
        if ($this->acceptsRepository(Episciences_Repositories::ARXIV_REPO_ID) && $this->getSetting(self::SETTING_ARXIV_PAPER_PASSWORD)) {
            $path ??= self::getCryptoFilePath();

            if (!file_exists($path)) {
                try {
                    $keyJson = json_encode(
                        ['key' => Defuse\Crypto\Key::createNewRandomKey()->saveToAsciiSafeString()],
                        JSON_THROW_ON_ERROR
                    );
                } catch (\Defuse\Crypto\Exception\EnvironmentIsBrokenException|\JsonException $e) {
                    \Episciences\AppRegistry::getMonoLogger()?->error('Unable to generate journal key', [
                        'message' => $e->getMessage(),
                    ]);
                    return;
                }

                if (@file_put_contents($path, $keyJson, LOCK_EX) === false) {
                    \Episciences\AppRegistry::getMonoLogger()?->error('Unable to create journal key file', [
                        'rvid' => $this->_rvid,
                    ]);
                    throw new RuntimeException('Unable to create journal key file');
                }

                // Read-only for the owner and its group; the group of the journal folder (the web
                // server group) can read it even when a CLI script created the file. Not world-readable.
                $folderGroup = @filegroup(dirname($path));
                if ($folderGroup !== false) {
                    @chgrp($path, $folderGroup);
                }
                @chmod($path, 0440);
            }
        }
    }

    /**
     * @return string
     */
    public static function getCryptoFilePath(): string
    {
        return REVIEW_FILES_PATH . RVCODE . '-crypto.json';
    }

    /**
     * @param int $paperId
     * @param array $cc
     * @return void
     */
    private static function fyiReviewersProcess(int $paperId, array &$cc): void
    {

        try {
            $journalSettings = Zend_Registry::get('reviewSettings');
            $isCoiEnabled = isset($journalSettings[self::SETTING_SYSTEM_IS_COI_ENABLED]) && (int)$journalSettings[self::SETTING_SYSTEM_IS_COI_ENABLED] === 1;

            $cUidS = $isCoiEnabled ?
                Episciences_Paper_ConflictsManager::fetchSelectedCol('by', ['answer' => Episciences_Paper_Conflict::AVAILABLE_ANSWER['yes'], 'paper_id' => $paperId]) :
                [];

            foreach ($cc as $uid => $user) {

                if (in_array($uid, $cUidS, false)) {
                    unset($cc[$uid]);
                }
            }


        } catch (Zend_Exception $e) {
            trigger_error($e->getMessage());
        }

    }

}
