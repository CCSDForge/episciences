<?php

use Episciences\Mail\HtmlBody;
use Episciences\Reviewer\InvitationToken;
use Episciences\Trait\UrlBuilder;

class Episciences_Mail_Reminder
{
    use UrlBuilder;

    // event types triggering a reminder
    public const TYPE_UNANSWERED_INVITATION = 0;        // unanswered invitation
    public const TYPE_BEFORE_REVIEWING_DEADLINE = 1;    // before reviewing deadline
    public const TYPE_AFTER_REVIEWING_DEADLINE = 2;    // after reviewing deadline
    public const TYPE_BEFORE_REVISION_DEADLINE = 3;    // before revision deadline
    public const TYPE_AFTER_REVISION_DEADLINE = 4;        // after revision deadline
    public const TYPE_NOT_ENOUGH_REVIEWERS = 5;        // not enough reviewers
    public const TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE = 6; // article accepté : si rien n’est fait et qu’un article reste “bloqué” à ce stade.
    public const TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE = 7;
    public const TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE = 8;
    public const int TYPE_EXPIRED_INVITATION = 9;           // reviewer invitation expired without an answer
    /**
     * The expired invitation reminder only concerns papers that may still need reviewers: submitted, waiting for
     * reviewing, being reviewed, or reviewed (first reminder only, @see isExpiredInvitationReminderDue())
     */
    public const array EXPIRED_INVITATION_PAPER_STATUSES = [
        Episciences_Paper::STATUS_SUBMITTED,
        Episciences_Paper::STATUS_OK_FOR_REVIEWING,
        Episciences_Paper::STATUS_BEING_REVIEWED,
        Episciences_Paper::STATUS_REVIEWED,
    ];
    /**
     * Days after the expiration date during which an expired invitation is reminded: a journal that turns the reminder
     * on is not sent a reminder for every invitation that expired long ago
     */
    public const int EXPIRED_INVITATION_REMINDER_MAX_DAYS = 90;

    /** Tags holding a name or username typed by the recipient, @see HTML_TEXT_TAGS */
    public const array RECIPIENT_TEXT_TAGS = [
        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME,
        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME,
        Episciences_Mail_Tags::TAG_RECIPIENT_FIRST_NAME,
        Episciences_Mail_Tags::TAG_RECIPIENT_LAST_NAME,
        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME,
    ];

    /** Tags holding a text typed by a user or imported from a repository, @see escapeRecipientTags() */
    public const array HTML_TEXT_TAGS = [
        ...self::RECIPIENT_TEXT_TAGS,
        Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME,
        Episciences_Mail_Tags::TAG_REVIEWER_MAIL,
        Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME,
        Episciences_Mail_Tags::TAG_AUTHOR_EMAIL,
        Episciences_Mail_Tags::TAG_ARTICLE_TITLE,
    ];
    public const DEFAULT_WAITING_TIME = 0; // days

    // reminder types labels
    public static array $_typeLabel = [
        self::TYPE_UNANSWERED_INVITATION => 'Invitation de relecteur sans réponse',
        self::TYPE_BEFORE_REVIEWING_DEADLINE => 'Rappel avant date de livraison de relecture',
        self::TYPE_AFTER_REVIEWING_DEADLINE => 'Relance après date de livraison de relecture',
        self::TYPE_BEFORE_REVISION_DEADLINE => 'Rappel avant date limite de modification',
        self::TYPE_AFTER_REVISION_DEADLINE => 'Relance après date limite de modification',
        self::TYPE_NOT_ENOUGH_REVIEWERS => 'Pas assez de relecteurs',
        self::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE => "Article bloqué à l'état accepté",
        self::TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE => "Article bloqué à l'état initial (soumis)",
        self::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE => "Article bloqué à l'état relu",
        self::TYPE_EXPIRED_INVITATION => 'Invitation de relecteur expirée'
    ];

    // reminder types keys
    public static array $_typeKey = [
        self::TYPE_UNANSWERED_INVITATION => 'reminder_unanswered_reviewer_invitation',
        self::TYPE_BEFORE_REVIEWING_DEADLINE => 'reminder_before_rating_deadline',
        self::TYPE_AFTER_REVIEWING_DEADLINE => 'reminder_after_rating_deadline',
        self::TYPE_BEFORE_REVISION_DEADLINE => 'reminder_before_revision_deadline',
        self::TYPE_AFTER_REVISION_DEADLINE => 'reminder_after_revision_deadline',
        self::TYPE_NOT_ENOUGH_REVIEWERS => 'reminder_not_enough_reviewers',
        self::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE => 'reminder_article_blocked_in_accepted_state',
        self::TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE => 'reminder_submitted_article',
        self::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE => 'reminder_reviewed_article',
        self::TYPE_EXPIRED_INVITATION => 'reminder_expired_reviewer_invitation',
    ];

    public const MAPPING_REMINDER_RECIPIENTS = [
        self::TYPE_UNANSWERED_INVITATION => [Episciences_Acl::ROLE_REVIEWER => Episciences_Acl::ROLE_REVIEWER, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR,Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR,Episciences_Acl::ROLE_SECRETARY => Episciences_Acl::ROLE_SECRETARY],
        self::TYPE_BEFORE_REVIEWING_DEADLINE => [Episciences_Acl::ROLE_REVIEWER => Episciences_Acl::ROLE_REVIEWER, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR,Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR,Episciences_Acl::ROLE_SECRETARY => Episciences_Acl::ROLE_SECRETARY],
        self::TYPE_AFTER_REVIEWING_DEADLINE => [Episciences_Acl::ROLE_REVIEWER => Episciences_Acl::ROLE_REVIEWER, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR,Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR,Episciences_Acl::ROLE_SECRETARY => Episciences_Acl::ROLE_SECRETARY],
        self::TYPE_BEFORE_REVISION_DEADLINE => [Episciences_Acl::ROLE_AUTHOR => Episciences_Acl::ROLE_AUTHOR, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_AFTER_REVISION_DEADLINE => [Episciences_Acl::ROLE_AUTHOR => Episciences_Acl::ROLE_AUTHOR, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_NOT_ENOUGH_REVIEWERS => [Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE => [Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE => [Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE => [Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR],
        self::TYPE_EXPIRED_INVITATION => [Episciences_Acl::ROLE_EDITOR => Episciences_Acl::ROLE_EDITOR, Episciences_Acl::ROLE_CHIEF_EDITOR => Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_SECRETARY => Episciences_Acl::ROLE_SECRETARY]
    ];


    // reminder copies that can reach the same person through several roles, highest priority first
    public const RECIPIENT_PRIORITY = [
        Episciences_Acl::ROLE_EDITOR => 1,
        Episciences_Acl::ROLE_CHIEF_EDITOR => 2,
        Episciences_Acl::ROLE_SECRETARY => 3,
    ];

    // reminder types deduplicated across recipient roles
    public const DEDUPLICATED_TYPES = [
        self::TYPE_UNANSWERED_INVITATION,
        self::TYPE_BEFORE_REVIEWING_DEADLINE,
        self::TYPE_AFTER_REVIEWING_DEADLINE,
        self::TYPE_EXPIRED_INVITATION,
    ];

    private $_id;
    private $_rvid;
    private $_type;
    private $_recipient;
    private $_delay;
    private $_repetition;
    private $_custom;

    private $_locale;
    private $_name;
    private $_subject;
    private $_body;

    private $_deadline;
    private $_recipients;

    protected $_defaultLanguage = 'en';

    /**
     * Supervisors (chief editors / secretaries) of the recipient role,
     * loaded once per instance instead of once per invitation row (reset by setRecipient())
     * @var Episciences_User[]|null
     */
    private ?array $_supervisorsCache = null;

    /**
     * Per-paper filtering context (author, co-authors, supervisors without conflict)
     * keyed by docid, shared by all reviewers of the same paper (reset by setRecipient())
     * @var array<int, array{authorUid: int, coAuthorUids: array, supervisors: Episciences_User[]}>
     */
    private array $_supervisorFilterContextCache = [];

    /**
     * Settings of the reminder's journal, loaded once per instance (reset by setRvid())
     * @var array|null
     */
    private ?array $_journalSettingsCache = null;

    /**
     * Episciences_Mail_Reminder constructor.
     * @param array|null $options
     * @throws Zend_Exception
     */
    public function __construct(array $options = null)
    {
        if (is_array($options)) {
            $this->setOptions($options);
        }
        if (!$this->getLocale()) {
            $this->setLocale(Episciences_Tools::getLocale());
        }
    }

    /**
     * @param array $options
     */
    public function setOptions(array $options): void
    {
        $methods = get_class_methods($this);

        foreach ($options as $key => $value) {
            $method = 'set' . ucfirst(strtolower($key));
            if (in_array($method, $methods)) {
                $this->$method($value);
            }
        }
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return [
            'id' => $this->getId(),
            'rvid' => $this->getRvid(),
            'delay' => $this->getDelay(),
            'repetition' => $this->getRepetition(),
            'recipient' => $this->getRecipient(),
            'type' => $this->getType(),
            'name' => $this->getNameTranslations(),
            'subject' => $this->getSubjectTranslations(),
            'body' => $this->getBodyTranslations(),
            'custom' => $this->getCustom()
        ];
    }

    /**
     * @throws Zend_Exception
     */
    public function loadTranslations(): bool
    {
        // Special processing: additional time (@see self::DEFAULT_WAITING_TIME) to be added to the delay.
        $reminderConst = [
            'TYPE_REMINDER_REVIEWED_ARTICLE_EDITOR_VERSION',
            'TYPE_REMINDER_REVIEWED_ARTICLE_CHIEF_EDITOR_VERSION',
            'TYPE_REMINDER_SUBMITTED_ARTICLE_CHIEF_EDITOR_VERSION',
            'TYPE_REMINDER_SUBMITTED_ARTICLE_EDITOR_VERSION'
        ];
        $langs = Episciences_Tools::getLanguages();
        $translator = Zend_Registry::get('Zend_Translate');
        $translations = [];

        $review = Episciences_ReviewsManager::find($this->getRvid());
        $review_filepath = realpath(APPLICATION_PATH . '/../data') . '/' . $review->getCode() . '/';

        // load default template
        $template = new Episciences_Mail_Template(['rvcode' => $review->getCode()]);

        if (!isset(self::$_typeKey[$this->getType()])) {
            return false;
        }

        $constant_name = self::getTemplateConstantName($this->getType(), (string)$this->getRecipient());
        $cleanedConstName = str_replace('Episciences_Mail_TemplatesManager::', '', $constant_name);

        if (defined($constant_name)) {
            $templateConst = constant($constant_name);
        } else {
            trigger_error($constant_name . ' not defined');
            return false;

        }

        $template->findByKey($templateConst);
        $template->loadTranslations($langs, $review->getCode());

        $delay = in_array($cleanedConstName, $reminderConst, true) ? ($this->getDelay() + self::DEFAULT_WAITING_TIME) : $this->getDelay();

        foreach ($langs as $code => $lang) {
            // Reminder name
            if ($translator->isTranslated(self::$_typeLabel[$this->getType()], false, $code)) {
                $name = $translator->translate(self::$_typeLabel[$this->getType()], $code);
            } else {
                $name = self::$_typeLabel[$this->getType()];
            }
            $name .= ' - ' . $translator->translate('copie destinée au ' . mb_strtolower($translator->translate($this->getRecipient(), 'fr'), 'utf-8'), $code);
            $nameNote = $this->getType() === self::TYPE_EXPIRED_INVITATION
                ? self::expiredInvitationNameNote((int)$this->getDelay(), (int)$this->getRepetition(), $translator, $code)
                : '';
            $name .= sprintf(' (%s %s | %s%s %s%s)', $delay, $translator->translate(array('jour', 'jours', $this->getDelay()), $code), lcfirst($translator->translate('Répétition', $code)), $translator->translate(' :', $code), lcfirst($translator->translate(Episciences_Mail_RemindersManager::REPETITION_MAP[(int)$this->getRepetition()], $code)), $nameNote);
            $translations['name'][$code] = $name;

            // Reminder Subject & Body
            // check if a custom version of the reminder has been set
            $filepath = $review_filepath . 'languages/' . $code . '/emails/reminder_' . $this->getId() . '.phtml';
            if (file_exists($filepath)) {
                $translations['custom'][$code] = 1;
                $translations['body'][$code] = file_get_contents($filepath);
                $translations['subject'][$code] = $translator->translate('reminder_' . $this->getId() . Episciences_Mail_TemplatesManager::SUFFIX_TPL_SUBJECT, $code);
            } else {
                // else use default template
                $translations['custom'][$code] = 0;
                $translations['subject'][$code] = $template->getSubject($code);
                $translations['body'][$code] = $template->getBody($code);
            }
        }

        if (!empty($translations)) {
            $this->setCustom($translations['custom']);
            $this->setName($translations['name']);
            $this->setSubject($translations['subject']);
            $this->setBody($translations['body']);
        }

        return true;
    }

    /**
     * @return bool true on success; false when the reminder has an id but does not belong to its journal (RVID)
     * @throws Zend_Db_Adapter_Exception
     */
    public function save(): bool
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $values = [
            'RVID' => $this->getRvid(),
            'TYPE' => $this->getType(),
            'RECIPIENT' => $this->getRecipient(),
            'DELAY' => $this->getDelay(),
            'REPETITION' => $this->getRepetition()
        ];

        // Enregistrement en base
        if ($this->getId()) {
            $edit = true;

            // An UPDATE reports 0 affected rows when nothing changed, so ownership is checked explicitly:
            // nothing (database, templates, translations) is written for a reminder of another journal.
            $owned = $db->fetchOne(
                'SELECT 1 FROM ' . T_MAIL_REMINDERS . ' WHERE ID = ? AND RVID = ?',
                [$this->getId(), $this->getRvid()]
            );
            if (!$owned) {
                return false;
            }

            $db->update(T_MAIL_REMINDERS, $values, ['ID = ?' => $this->getId(), 'RVID = ?' => $this->getRvid()]);
        } else {
            $edit = false;
            $db->insert(T_MAIL_REMINDERS, $values);
            $this->setId($db->lastInsertId());
        }

        $key = 'reminder_' . $this->getId();

        // fetch translation file
        $translations = Episciences_Tools::getTranslations(REVIEW_LANG_PATH, Episciences_Mail_TemplatesManager::TPL_TRANSLATION_FILE_NAME);

        foreach ($this->getCustom() as $lang => $custom) {
            $custom = (int)$custom;
            $path = REVIEW_LANG_PATH . $lang . '/emails/';
            if (!file_exists($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
                throw new \RuntimeException(sprintf('Directory "%s" was not created', $path));
            }
            $filename = $key . '.phtml';
            if ($custom === 1) {
                // write file (body)
                file_put_contents($path . $filename, $this->getBody($lang));

                // subject translations
                $translations[$lang][$key . Episciences_Mail_TemplatesManager::SUFFIX_TPL_SUBJECT] = $this->getSubject($lang);
            } else {
                // back to the default text: neither the body nor the subject is kept
                unset($translations[$lang][$key . Episciences_Mail_TemplatesManager::SUFFIX_TPL_SUBJECT]);

                if ($edit && file_exists($path . $filename)) {
                    unlink($path . $filename);
                }
            }
        }

        // update translation file
        Episciences_Tools::writeTranslations($translations, REVIEW_LANG_PATH, Episciences_Mail_TemplatesManager::TPL_TRANSLATION_FILE_NAME);

        return true;
    }

    /**
     * load recipients list
     * @param bool $debug if debug is true, each query is displayed
     * @param mixed $date if date is not null, reminders are loaded for this specific date (default date is today)
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function loadRecipients(bool $debug = false, $date = null): void
    {
        $date = ($date) ? Zend_Db_Table_Abstract::getDefaultAdapter()->quote((string)$date) : 'CURDATE()';
        $recipients = [];

        $filters = [
            Episciences_Paper::STATUS_PUBLISHED,
            Episciences_Paper::STATUS_REFUSED,
            Episciences_Paper::STATUS_OBSOLETE,
            Episciences_Paper::STATUS_REMOVED,
            Episciences_Paper::STATUS_DELETED,
            Episciences_Paper::STATUS_ABANDONED,
        ];

        if (
            in_array(
                $this->getType(),
                [self::TYPE_AFTER_REVISION_DEADLINE, self::TYPE_BEFORE_REVISION_DEADLINE],
                true)
        ) {
            $filters = array_merge($filters, [Episciences_Paper::STATUS_ACCEPTED]);
        }

        $revisionStatus = [
            Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION, Episciences_Paper::STATUS_WAITING_FOR_MAJOR_REVISION
        ];

        $filtersToIgnoreReminders = array_merge($filters, $revisionStatus, Episciences_Paper::ACCEPTED_SUBMISSIONS);

        switch ($this->getType()) {

            // After author revision deadline
            case self::TYPE_AFTER_REVISION_DEADLINE:
                $recipients = $this->getAfterRevisionDeadlineRecipients($debug, $date, $filters);
                break;

            // Before author revision deadline
            case self::TYPE_BEFORE_REVISION_DEADLINE:
                $recipients = $this->getBeforeRevisionDeadlineRecipients($debug, $date, $filters);
                break;

            // Editor did not assign enough reviewers to the paper
            case self::TYPE_NOT_ENOUGH_REVIEWERS:
                $recipients = $this->getNotEnoughReviewersRecipients($debug, $date, $filtersToIgnoreReminders);
                break;

            // Unanswered reviewer invitation
            case self::TYPE_UNANSWERED_INVITATION:
                $recipients = $this->getUnansweredInvitationRecipients($debug, $date, $filtersToIgnoreReminders);
                break;

            // Reviewer invitation expired without an answer
            case self::TYPE_EXPIRED_INVITATION:
                $recipients = $this->getExpiredInvitationRecipients($debug, $date);
                break;

            // Before reviewer rating deadline
            case self::TYPE_BEFORE_REVIEWING_DEADLINE:
                $recipients = $this->getBeforeReviewingDeadlineRecipients($debug, $date, $filtersToIgnoreReminders);
                break;

            // After reviewer rating deadline
            case self::TYPE_AFTER_REVIEWING_DEADLINE:
                $recipients = $this->getAfterReviewingDeadlineRecipients($debug, $date, $filtersToIgnoreReminders);
                break;

            // article blocked at accepted state
            case self::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE:
            case self::TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE:
            case self::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE:

                $time = self::DEFAULT_WAITING_TIME;
                $currentState = Episciences_Paper::STATUS_SUBMITTED;

                if ((int)$this->getType() === self::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE) {
                    $time = 0;
                    $currentState = Episciences_Paper::STATUS_ACCEPTED;
                } elseif ((int)$this->getType() === self::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE) {
                    $currentState = Episciences_Paper::STATUS_REVIEWED;
                }

                try {
                    $recipients = $this->getArticlesBlockedAtCurrentState($currentState, $debug, $date, $time);
                } catch (Exception $e) {
                    trigger_error($e->getMessage());
                }
                break;

            // default: no recipients
            default:
                break;
        }

        $this->setRecipients($recipients);
    }

    /**
     * Lost login link tags added to every reminder of a journal, whatever its recipient.
     *
     * @param string $journalUrl Journal URL, e.g. Episciences_Review::getUrl()
     * @return array<string, string>
     */
    public static function getLostLoginTags(string $journalUrl): array
    {
        $lostLoginLink = rtrim($journalUrl, '/') . '/user/lostlogin';

        return [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink, // present in custom templates
        ];
    }

    /**
     * returns recipients list
     * @return mixed
     */
    public function getRecipients()
    {
        return $this->_recipients;
    }

    /**
     * Sets reminder id
     * @param $id
     * @return $this
     */
    public function setId($id): self
    {
        $this->_id = $id;
        return $this;
    }

    /**
     * Sets reminder rvid
     * @param $rvid
     * @return $this
     */
    public function setRvid($rvid): self
    {
        $this->_rvid = $rvid;
        $this->_journalSettingsCache = null;
        return $this;
    }

    /**
     * Sets the reminder type
     * @param $type
     * @return $this
     */
    public function setType($type): self
    {
        $this->_type = (int)$type;
        return $this;
    }

    /**
     * Defines if template is custom or default
     * @param $custom
     * @return $this
     */
    public function setCustom($custom): self
    {
        $this->_custom = $custom;
        return $this;
    }

    /**
     * Sets the delay before the reminder is sent (after an event determined by its type)
     * @param $delay
     * @return $this
     */
    public function setDelay($delay): self
    {
        $this->_delay = $delay;
        return $this;
    }

    /**
     * Sets the frequency between each reminder sending
     * @param $repetition
     * @return $this
     */
    public function setRepetition($repetition): self
    {
        $this->_repetition = $repetition;
        return $this;
    }

    /**
     * set recipient type (editor, reviewer, author...)
     * @param $recipient
     * @return $this
     */
    public function setRecipient($recipient): self
    {
        $this->_recipient = $recipient;
        // the supervisor caches depend on the recipient role
        $this->_supervisorsCache = null;
        $this->_supervisorFilterContextCache = [];
        return $this;
    }

    /**
     * @param $body
     * @return $this
     */
    public function setBody($body): self
    {
        $this->_body = $body;
        return $this;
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

    /**
     * @param $subject
     * @return $this
     */
    public function setSubject($subject): self
    {
        $this->_subject = $subject;
        return $this;
    }

    /**
     * @param $locale
     * @return $this
     * @throws Zend_Exception
     */
    public function setLocale($locale): self
    {
        $availableLanguages = Episciences_Tools::getLanguages();

        if (array_key_exists($locale, $availableLanguages)) {
            // La langue choisie est disponible
            $this->_locale = $locale;
        } // Si elle n'est pas dispo, on regarde si la langue par défaut est dispo
        elseif (array_key_exists($this->_defaultLanguage, $availableLanguages)) {
            $this->_locale = $this->_defaultLanguage;
        } // Sinon, on prend la première langue dispo dans l'appli
        else {
            reset($availableLanguages);
            $this->_locale = key($availableLanguages);
        }
        return $this;
    }

    /**
     * @param $recipients
     * @return $this
     */
    public function setRecipients($recipients): self
    {
        $this->_recipients = $recipients;
        return $this;
    }

    /**
     * @param $deadline
     * @return $this
     */
    public function setDeadline($deadline): self
    {
        $this->_deadline = $deadline;
        return $this;
    }


    // GETTERS **********************************************************

    /**
     * Returns reminder id
     * @return mixed
     */
    public function getId()
    {
        return $this->_id;
    }

    /**
     * Returns reminder rvid
     * @return mixed
     */
    public function getRvid()
    {
        return $this->_rvid;
    }

    /**
     * Returns reminder type
     * @return mixed
     */
    public function getType()
    {
        return $this->_type;
    }

    /**
     * Returns the delay before the reminder is sent
     * Cast to int when set: this admin-configured, untyped value is interpolated raw
     * into several Zend_Db_Expr SQL clauses — a non-numeric value would break the query
     * or allow injection. null is preserved (unset on a freshly constructed reminder).
     * @return int|null
     */
    public function getDelay(): ?int
    {
        return $this->_delay === null ? null : (int)$this->_delay;
    }

    /**
     * Returns the frequency between each reminder sending
     * null: never; otherwise 1 day, 1 week, 2 week, 1 month
     * Cast to int when set for the same SQL-interpolation safety as getDelay().
     * @return int|null
     */
    public function getRepetition(): ?int
    {
        return $this->_repetition === null ? null : (int)$this->_repetition;
    }

    /**
     * returns recipient type (reviewer, editor, author...)
     * @return mixed
     */
    public function getRecipient()
    {
        return $this->_recipient;
    }

    /**
     * @return mixed
     */
    public function getLocale()
    {
        return $this->_locale;
    }

    /**
     * @return mixed
     */
    public function getNameTranslations()
    {
        return $this->_name;
    }

    /**
     * Renvoie le nom du reminder dans la langue voulue, ou la langue par défaut
     * @param null $lang
     * @return mixed|null
     */
    public function getName($lang = null)
    {
        if (!$lang) {
            $lang = $this->getLocale();
        }
        if (is_array($this->_name) && array_key_exists($lang, $this->_name)) {
            return $this->_name[$lang];
        }

        return null;
    }

    // Renvoie le sujet dans la langue voulue, ou la langue par défaut

    /**
     * fetch subject translation, from a given (or default) lang
     * if no translation is found, force a result
     * @param null $lang
     * @return string|null
     */
    public function getSubject($lang = null): ?string
    {
        if (!$lang) {
            $lang = $this->getLocale();
        }

        return Episciences_Tools::getTranslation($this->getSubjectTranslations(), $lang);
    }

    /**
     * @return mixed
     */
    public function getSubjectTranslations()
    {
        return $this->_subject;
    }

    /**
     * fetch body translation, from a given (or default) lang
     * @param null $lang
     * @return string|null
     */
    public function getBody($lang = null): ?string
    {
        if (!$lang) {
            $lang = $this->getLocale();
        }
        return Episciences_Tools::getTranslation($this->getBodyTranslations(), $lang);
    }

    /**
     * @return mixed
     */
    public function getBodyTranslations()
    {
        return $this->_body;
    }

    /**
     * Returns true if template is custom, false if default
     * @return mixed
     */
    public function getCustom()
    {
        return $this->_custom;
    }

    /**
     * @param $lang
     * @return mixed|null
     */
    public function getCustomFor($lang)
    {
        if (is_array($this->_custom) && array_key_exists($lang, $this->_custom)) {
            return $this->_custom[$lang];
        }
        return null;
    }

    /**
     * Returns rating deadline
     * @return string | null
     */
    public function getDeadline(): ?string
    {
        if ($this->_deadline) {
            return $this->_deadline;
        }
        if ($this->getRvid()) {
            $review = Episciences_ReviewsManager::find($this->getRvid());
            $review->loadSettings();
            $deadline = ($review->getSetting('rating_deadline')) ?: Episciences_Review::DEFAULT_RATING_DEADLINE;
            $this->setDeadline($deadline);
            return $this->_deadline;
        }
        return null;
    }

    /**
     * @param $debug
     * @param $date
     * @param $filters
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function getBeforeRevisionDeadlineRecipients($debug, $date, $filters): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $this->getBeforeRevisionDeadlineRecipientsQuery($debug, $date);
        $tmp = $db?->fetchAll($sql);
        return $this->processRevisionRecipients($tmp, $filters);
    }

    /**
     * @param $debug
     * @param $date
     * @param $filters
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function getAfterRevisionDeadlineRecipients($debug, $date, $filters): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $sql = $this->getAfterRevisionDeadlineRecipientsQuery($debug, $date);

        $tmp = $db?->fetchAll($sql);

        return $this->processRevisionRecipients($tmp, $filters);

    }

    /**
     * Retrieves a list of recipients who need to be notified due to an insufficient
     * number of reviewers for assigned papers based on the specified conditions
     * @param $debug
     * @param $date
     * @param $filters
     * @return array
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     * @throws JsonException
     */

    private function getNotEnoughReviewersRecipients($debug, $date, $filters): array
    {
        $recipients = [];
        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $requiredReviewers = (int)$review->getSetting('requiredReviewers');

        if ($requiredReviewers <= 0) {
            return $recipients;
        }

        $settings = [
            'is' => ['RVID' => $this->getRvid()],
            'isNot' => ['STATUS' => $filters]];
        $papers = Episciences_PapersManager::getList($settings);


        $today = new DateTimeImmutable('today');

        /** @var Episciences_Paper $paper */
        foreach ($papers as $paper) {
            // L'ajout d'une relecture supplémentaire ne passe pas par les invitations, on doit donc d'abord vérifier cela.
            $nbReports = count($paper->getReports());

            if ($nbReports >= $requiredReviewers){
                continue;
            }

            $pendingAndAcceptedInvitations = $paper->getInvitations(
                [Episciences_User_Assignment::STATUS_ACTIVE, Episciences_User_Assignment::STATUS_PENDING],
                true,
                $review->getRvid()
            );

            $acceptedInvitations = $pendingAndAcceptedInvitations[Episciences_User_Assignment::STATUS_ACTIVE] ?? [];
            $nbAcceptedInvitations = count($acceptedInvitations);

            if ($nbAcceptedInvitations >= $requiredReviewers) {
                continue;
            }

            $lostLoginLink = self::buildLostLoginUrl($journalOptions);

            $commonTags = [
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
                Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink, // present in custom templates
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_LINK => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions),
                Episciences_Mail_Tags::TAG_INVITED_REVIEWERS_COUNT => $nbAcceptedInvitations,
                Episciences_Mail_Tags::TAG_REQUIRED_REVIEWERS_COUNT => $requiredReviewers,
            ];

            $pendingInvitations = $pendingAndAcceptedInvitations[Episciences_User_Assignment::STATUS_PENDING] ?? [];

            // pour chacun des rédacteurs de l'article
            /** @var Episciences_Editor $editor */
            foreach ($paper->getEditors() as $editor) {
                $originDate = $this->resolveOriginDate([...$acceptedInvitations, ...$pendingInvitations], $editor);
                if (!$originDate) {
                    continue;
                }

                // intervalle entre la deadline et aujourd'hui ( en nombre de jours)
                $deadline = $originDate->modify(sprintf('+%d days', $this->getDelay()));
                $intervalDays = (int)$today->diff($deadline)->format('%a');

                $editorTags = [
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername(),
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                ];

                if ($this->shouldSendReminder($intervalDays)) {
                    $recipients[] = [
                        'uid' => $editor->getUid(),
                        'fullname' => $editor->getFullName(),
                        'email' => $editor->getEmail(),
                        'lang' => $editor->getLangueid(true),
                        'tags' => array_merge($commonTags, $editorTags)
                    ];
                }
            }
        }

        return $recipients;
    }

    /**
     * Invitation page URL sent in an unanswered invitation reminder.
     * An invitation with a row value (USER_INVITATION.TOKEN) gets its link token;
     * a legacy one keeps its former URL (md5 of the e-mail for a reviewer without an account).
     */
    public static function buildInvitationUrl(
        string           $reviewUrl,
        int              $invitationId,
        string           $lang,
        ?string          $rowSecret,
        ?string          $tmpUserEmail,
        ?InvitationToken $invitationToken = null
    ): string
    {
        $url = $reviewUrl . '/reviewer/invitation/id/' . $invitationId . '/lang/' . $lang;

        if ($rowSecret !== null && $rowSecret !== '') {
            $invitationToken ??= new InvitationToken();
            return $url . '/' . InvitationToken::URL_PARAM . '/' . $invitationToken->compute($invitationId, $rowSecret);
        }

        if ($tmpUserEmail !== null) {
            $url .= '/tmp/' . md5($tmpUserEmail);
        }

        return $url;
    }

    /**
     * Whether buildInvitationUrl() can produce a working link: an invitation with a row value
     * needs the global secret (a legacy URL would be refused by the invitation page).
     */
    public static function canBuildInvitationUrl(?string $rowSecret, ?InvitationToken $invitationToken = null): bool
    {
        if ($rowSecret === null || $rowSecret === '') {
            return true;
        }

        $invitationToken ??= new InvitationToken();
        return $invitationToken->isConfigured();
    }

    /**
     * fetch recipients for unanswered invitations reminder
     * @param $debug
     * @param $date
     * @param $filters
     * @param array $commonTags
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function getUnansweredInvitationRecipients($debug, $date, $filters, array $commonTags = []): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $recipients = [];
        $review = Episciences_ReviewsManager::find($this->getRvid());
        $translator = Zend_Registry::get('Zend_Translate');

        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $lostLoginLink = self::buildLostLoginUrl($journalOptions);

        $commonTags = [...[
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ], ...$commonTags];

        $sql = $this->getLatestPendingInvitationsQuery()
            ->where("EXPIRATION_DATE >= $date"); // don't send reminders for expired invitations

        $this->addDelayAndRepetitionConditions($sql, $date, 'SENDING_DATE', (int)$this->getDelay());

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }
        $tmp = $db->fetchAll($sql);

        foreach ($tmp as $data) {
            $paper = Episciences_PapersManager::get($data['DOCID']);
            // filter papers that don't need reminders
            if (!$paper || in_array($paper->getStatus(), $filters, true)) {
                continue;
            }

            // skip this invitation only: an exception here would stop the reminders of every journal
            if (!self::canBuildInvitationUrl($data['TOKEN'] ?? null)) {
                trigger_error(
                    sprintf('Unanswered invitation reminder skipped for invitation %s: %s is not configured', $data['INVITATION_ID'], InvitationToken::SECRET_CONSTANT_NAME),
                    E_USER_WARNING
                );
                continue;
            }

            $lang = $this->_defaultLanguage;
            $fullname = 'is probably undefined';
            $tmpUserEmail = null;
            $isReviewerFound = true;

            if ((int)$data['TMP_USER'] === 1) {
                // not Episciences_User_Tmp::find(): it returns [false] (not empty) for a missing row
                $user = Episciences_TmpUsersManager::findById($data['UID']);

                if (!$user) {
                    $user = new Episciences_User_Tmp;
                    // the temporary reviewer no longer exists (no name, no email, no personal link):
                    // the assigned editors are still told that the invitation is pending, so that they can invite someone else
                    if ($this->getRecipient() !== 'editor') {
                        continue;
                    }
                    $isReviewerFound = false;
                } else {
                    $user->generateScreen_name();
                    $fullname = $user->getFullName();
                    $lang = $user->getLangueid(true);
                    $tmpUserEmail = (string)$user->getEmail();
                }

            } else {
                $user = new Episciences_User;
                $user->findWithCAS($data['UID']);
                $fullname = $user->getScreenName();
                $lang = $user->getLangueid(true);
            }

            // dates and link depend on the language of the recipient
            $localizedTags = static fn(string $tagLang): array => [
                Episciences_Mail_Tags::TAG_INVITATION_LINK => self::buildInvitationUrl(
                    $review->getBackEndUrl(),
                    (int)$data['INVITATION_ID'],
                    $tagLang,
                    $data['TOKEN'] ?? null,
                    $tmpUserEmail
                ),
                Episciences_Mail_Tags::TAG_INVITATION_DATE => Episciences_View_Helper_Date::Date($data['INVITATION_DATE'], $tagLang),
                Episciences_Mail_Tags::TAG_EXPIRATION_DATE => Episciences_View_Helper_Date::Date($data['EXPIRATION_DATE'], $tagLang)
            ];

            $tags = array_merge([
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            ], $localizedTags($lang));

            if ($this->getRecipient() === 'editor') {
                foreach ($paper->getEditors(true, true) as $editor) {
                    $editorLang = $editor->getLangueid(true);
                    $editorTags = array_merge($commonTags, $tags, $localizedTags($editorLang), [
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                        Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $isReviewerFound ? $fullname : $translator->translate('Relecteur inconnu', $editorLang),
                        Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $isReviewerFound ? $user->getEmail() : $translator->translate('adresse inconnue', $editorLang),
                        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername()
                    ]);

                    $recipients[] = [
                        'uid' => $editor->getUid(),
                        'fullname' => $editor->getFullName(),
                        'email' => $editor->getEmail(),
                        'lang' => $editorLang,
                        'tags' => $editorTags,
                        'deadline' => $data['INVITATION_DATE']
                    ];
                }
            } elseif ($this->isSupervisorRecipient()) {
                // a temporary reviewer has no account UID
                $reviewerUid = (int)$data['TMP_USER'] === 1 ? null : (int)$data['UID'];
                $supervisorTags = self::withPaperManagementLink(
                    $localizedTags, self::buildAdminPaperUrl($paper->getDocid(), $journalOptions)
                );
                array_push($recipients, ...$this->getSupervisorRecipients(
                    $paper, $reviewerUid, $user->getEmail(), $fullname, array_merge($commonTags, $tags), $data['INVITATION_DATE'], $supervisorTags
                ));
            } else {

                $reviewerTags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($lang, true),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $user->getUsername(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $user->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $fullname,

                ];

                $recipients[] = [
                    'uid' => $data['UID'],
                    'fullname' => $fullname,
                    'email' => $user->getEmail(),
                    'lang' => $lang,
                    'tags' => array_merge($commonTags, $tags, $reviewerTags),
                    'deadline' => $data['INVITATION_DATE']
                ];
            }

        }
        return $recipients;
    }

    /**
     * Editorial team of the papers whose reviewer invitation expired without an answer, DELAY days after the
     * expiration date (then every REPETITION days), so that they invite the reviewer again or someone else.
     *
     * @param bool $debug display the query
     * @param string $date SQL expression of the reference date (quoted date or CURDATE())
     * @return array<int, array<string, mixed>>
     * @throws Zend_Db_Statement_Exception
     */
    private function getExpiredInvitationRecipients(bool $debug, string $date): array
    {
        $sql = $this->getExpiredInvitationQuery($date);

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }

        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];
        $lostLoginLink = self::buildLostLoginUrl($journalOptions);
        $lostLoginTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ];
        $recipients = [];

        foreach (Zend_Db_Table_Abstract::getDefaultAdapter()->fetchAll($sql) as $invitation) {
            $paper = Episciences_PapersManager::get($invitation['DOCID']);
            // filter papers that don't need reminders
            if (
                !$paper
                || !self::isExpiredInvitationReminderDue($paper->getStatus(), (bool)$invitation['IS_FIRST_REMINDER'])
            ) {
                continue;
            }

            $reviewer = $this->findInvitedReviewer((int)$invitation['UID'], (int)$invitation['TMP_USER'] === 1);
            // the expired invitation link is useless: the editorial team gets the paper management page
            $paperUrl = self::buildAdminPaperUrl($paper->getDocid(), $journalOptions);

            foreach ($this->getEditorialAddressees($paper) as $addressee) {
                $recipient = self::buildExpiredInvitationRecipient($addressee, $paper, $reviewer, $invitation, $paperUrl);
                $recipient['tags'] += $lostLoginTags;
                $recipients[] = $recipient;
            }
        }

        return $recipients;
    }

    /**
     * The invited reviewer: an account, or a temporary user (invited without an account).
     *
     * @param int $uid account UID, or temporary user id if $isTmpUser
     * @param bool $isTmpUser
     * @return array{uid: ?int, email: ?string, fullname: ?string} email and name are null when the reviewer no longer
     * exists; uid is null for a temporary user (temporary ids are unrelated to account UIDs)
     * @throws Zend_Db_Statement_Exception
     */
    private function findInvitedReviewer(int $uid, bool $isTmpUser): array
    {
        if ($isTmpUser) {
            // not Episciences_User_Tmp::find(): it returns [false] (not empty) for a missing row
            $user = Episciences_TmpUsersManager::findById($uid);
            if (!$user) {
                return ['uid' => null, 'email' => null, 'fullname' => null];
            }
            $user->generateScreen_name();

            return ['uid' => null, 'email' => self::nullIfEmpty($user->getEmail()), 'fullname' => self::nullIfEmpty($user->getFullName())];
        }

        $user = new Episciences_User();
        if (!$user->findWithCAS($uid)) {
            return ['uid' => $uid, 'email' => null, 'fullname' => null];
        }

        return ['uid' => $uid, 'email' => self::nullIfEmpty($user->getEmail()), 'fullname' => self::nullIfEmpty($user->getScreenName())];
    }

    private static function nullIfEmpty(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * Recipients of a reminder about a paper, depending on the recipient role of the reminder:
     * the editors assigned to the paper, or the chief editors / secretaries of the journal without conflict of interest
     * on the paper (the author and the co-authors are excluded).
     * The invited reviewer is not excluded: their invitation expired, nothing is asked of them as a reviewer, and in
     * each of their editorial roles they are part of the team that has to act on it.
     *
     * @param Episciences_Paper $paper
     * @return Episciences_User[]
     * @throws Zend_Db_Statement_Exception
     */
    private function getEditorialAddressees(Episciences_Paper $paper): array
    {
        if ($this->getRecipient() === Episciences_Acl::ROLE_EDITOR) {
            return $paper->getEditors(true, true);
        }

        if (!$this->isSupervisorRecipient()) {
            return [];
        }

        $context = $this->getSupervisorFilterContext($paper);

        return self::filterSupervisors(
            $context['supervisors'],
            $context['authorUid'],
            $context['coAuthorUids'],
            null,
            null
        );
    }

    /**
     * End of the name of an expired invitation reminder, in the reminders list (@see loadTranslations()):
     * - a delay of more than EXPIRED_INVITATION_REMINDER_MAX_DAYS days never sends a reminder, the first one would fall
     *   after the end of the reminder window, whose last day is included (@see getExpiredInvitationQuery());
     * - with a repetition, the reminders stop EXPIRED_INVITATION_REMINDER_MAX_DAYS days after the expiration.
     *
     * @param int $delay days after the expiration date
     * @param int $repetition days between two reminders (0: a single reminder)
     * @param Zend_Translate $translator
     * @param string $lang
     * @return string '' when there is nothing to add
     */
    public static function expiredInvitationNameNote(int $delay, int $repetition, Zend_Translate $translator, string $lang): string
    {
        if ($delay > self::EXPIRED_INVITATION_REMINDER_MAX_DAYS) {
            return ' | ' . sprintf(
                $translator->translate('aucune relance envoyée : délai de plus de %d jours', $lang),
                self::EXPIRED_INVITATION_REMINDER_MAX_DAYS
            );
        }

        if ($repetition > 0) {
            return ', ' . sprintf(
                $translator->translate('%d jours au plus après l’expiration', $lang),
                self::EXPIRED_INVITATION_REMINDER_MAX_DAYS
            );
        }

        return '';
    }

    /**
     * Only papers that may still need reviewers are reminded (@see EXPIRED_INVITATION_PAPER_STATUSES).
     * A reviewed paper has enough reports (@see Episciences_Paper::isReviewed()): the editorial team is told once that
     * the invitation expired, without repeated reminders to invite someone else.
     *
     * @param int $paperStatus
     * @param bool $isFirstReminder the reminder is the first one, DELAY days after the expiration
     * @return bool
     */
    public static function isExpiredInvitationReminderDue(int $paperStatus, bool $isFirstReminder): bool
    {
        if (!in_array($paperStatus, self::EXPIRED_INVITATION_PAPER_STATUSES, true)) {
            return false;
        }

        return $isFirstReminder || $paperStatus !== Episciences_Paper::STATUS_REVIEWED;
    }

    /**
     * Escapes the text tags of a reminder (@see HTML_TEXT_TAGS) for its HTML body and keeps their raw values in the
     * subject (@see Episciences_Mail::addSubjectTag()). The only place where they are escaped, for every reminder type:
     * the recipients built by loadRecipients() hold raw values.
     * These values are typed by a user or imported, and Episciences_Mail_Sender::send() decodes the HTML body once:
     * markup stored as entities in a name (&lt;a href=…&gt;) would otherwise become live HTML in the sent mail.
     * To be called once per recipient: a second call would escape the values again.
     *
     * @param array<string, mixed> $recipient recipient built by loadRecipients()
     * @return array<string, mixed> the recipient, with its escaped tags and the raw values in subject_tags
     */
    public static function escapeRecipientTags(array $recipient): array
    {
        $tags = $recipient['tags'] ?? [];
        $subjectTags = $recipient['subject_tags'] ?? [];

        foreach (self::HTML_TEXT_TAGS as $name) {
            if (!isset($tags[$name])) {
                continue;
            }

            $rawValue = (string)$tags[$name];
            $tags[$name] = HtmlBody::escapeForDecodedHtmlBody($rawValue);
            $subjectTags[$name] = $rawValue;
        }

        $recipient['tags'] = $tags;
        $recipient['subject_tags'] = $subjectTags;

        return $recipient;
    }

    /**
     * Expired invitation reminder for one member of the editorial team, in his language.
     * A reviewer who no longer exists is replaced by "unknown reviewer / unknown address": the editorial team
     * still has to invite someone else.
     *
     * @param Episciences_User $addressee
     * @param Episciences_Paper $paper
     * @param array{uid: ?int, email: ?string, fullname: ?string} $reviewer @see findInvitedReviewer()
     * @param array<string, mixed> $invitation row of getExpiredInvitationQuery() (INVITATION_ID, INVITATION_DATE, EXPIRATION_DATE)
     * @param string $paperUrl paper management page
     * @return array<string, mixed>
     */
    public static function buildExpiredInvitationRecipient(
        Episciences_User $addressee,
        Episciences_Paper $paper,
        array $reviewer,
        array $invitation,
        string $paperUrl
    ): array {
        $lang = $addressee->getLangueid(true);
        $translator = Zend_Registry::get('Zend_Translate');

        // raw values: the title and the reviewer's name and email are escaped for the HTML body by escapeRecipientTags()
        return [
            'uid' => $addressee->getUid(),
            'fullname' => $addressee->getFullName(),
            'email' => $addressee->getEmail(),
            'lang' => $lang,
            'tags' => [
                Episciences_Mail_Tags::TAG_ARTICLE_TITLE => (string)$paper->getTitle($lang, true),
                Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $reviewer['fullname'] ?? $translator->translate('Relecteur inconnu', $lang),
                Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $reviewer['email'] ?? $translator->translate('adresse inconnue', $lang),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_INVITATION_DATE => Episciences_View_Helper_Date::Date($invitation['INVITATION_DATE'], $lang),
                Episciences_Mail_Tags::TAG_EXPIRATION_DATE => Episciences_View_Helper_Date::Date($invitation['EXPIRATION_DATE'], $lang),
                Episciences_Mail_Tags::TAG_PAPER_URL => $paperUrl,
                Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $addressee->getScreenName(),
                Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $addressee->getFullName(),
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $addressee->getUsername(),
            ],
            // %%REMINDER_DELAY%%: days since the expiration (scripts/reminders.php)
            'deadline' => $invitation['EXPIRATION_DATE'],
            // identifies the reminder in getDeduplicationKey(): two deleted reviewers have the same "unknown address"
            'invitation_id' => (int)$invitation['INVITATION_ID'],
        ];
    }

    /**
     * Invitations of the reminder's journal whose latest row (highest ID of the assignment, @see USER_INVITATION.AID)
     * is still pending: neither accepted, declined nor cancelled.
     * Shared by the unanswered and expired invitation reminders, which add their own date conditions.
     *
     * @return Zend_Db_Select
     */
    private function getLatestPendingInvitationsQuery(): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $latestInvitations = $db->select()
            ->from(T_USER_INVITATIONS, ['ID' => new Zend_Db_Expr('MAX(ID)')])
            ->group('AID');

        return $db->select()
            ->from(
                ['ui1' => T_USER_INVITATIONS],
                [
                    'INVITATION_ID' => 'ui1.ID',
                    'TOKEN' => 'ui1.TOKEN',
                    'ASSIGNMENT_ID' => 'ui1.AID',
                    'ua.UID',
                    'ua.TMP_USER',
                    'INVITATION_DATE' => 'ui1.SENDING_DATE',
                    'ui1.EXPIRATION_DATE',
                    'ua.RVID',
                    'DOCID' => 'ua.ITEMID'
                ])
            ->joinInner(['ui2' => $latestInvitations], 'ui1.ID = ui2.ID', [])
            ->joinInner(['ua' => T_ASSIGNMENTS], 'ui1.ID = ua.INVITATION_ID', [])
            ->where('ua.RVID = ?', $this->getRvid())
            ->where('ui1.STATUS = ?', 'pending')
            ->group(['DOCID', 'ua.UID', 'ui1.ID', 'ua.TMP_USER']);
    }

    /**
     * Pending invitations whose reminder is due on $date: delay days (at least 1) after their expiration date,
     * then every repetition days, until the editorial team acts on the expired invitation (re-invites the reviewer,
     * removes them or accepts the invitation on their behalf), and at most EXPIRED_INVITATION_REMINDER_MAX_DAYS days
     * after the expiration date.
     * The IS_FIRST_REMINDER column tells the first reminder from the repeated ones.
     *
     * @param string $date SQL expression of the reference date (quoted date or CURDATE())
     * @return Zend_Db_Select
     */
    private function getExpiredInvitationQuery(string $date): Zend_Db_Select
    {
        // at least one day: an invitation is not expired yet on the day of its expiration date
        $delay = max(1, (int)$this->getDelay());

        $sql = $this->getLatestPendingInvitationsQuery();
        $sql->columns([
            'IS_FIRST_REMINDER' => new Zend_Db_Expr("DATE($date) = DATE_ADD(DATE(ui1.EXPIRATION_DATE), INTERVAL $delay DAY)"),
        ]);
        $this->addDelayAndRepetitionConditions($sql, $date, 'EXPIRATION_DATE', $delay);

        // invitations that expired long ago are not reminded: the first run would remind the whole backlog
        $sql->where(sprintf(
            'DATE(ui1.EXPIRATION_DATE) >= DATE_SUB(DATE(%s), INTERVAL %d DAY)',
            $date,
            self::EXPIRED_INVITATION_REMINDER_MAX_DAYS
        ));

        // removing the reviewer cancels the invitation and accepting it on their behalf answers it: the invitation
        // is no longer pending. Re-inviting them leaves it pending, with a newer assignment of the same reviewer
        $sql->where('NOT EXISTS (' . $this->getNewerAssignmentOfTheReviewerQuery()->assemble() . ')');

        return $sql;
    }

    /**
     * Correlated subquery (on ui1 and ua of getLatestPendingInvitationsQuery()): a newer assignment of the same
     * reviewer on the same paper than the one of the expired invitation (re-invitation, review entered on their
     * behalf...). Another reviewer invited on the paper does not count: they may be a second reviewer as well as a
     * replacement, and only the editorial team knows it (it removes the reviewer whose invitation expired).
     *
     * @return Zend_Db_Select
     */
    private function getNewerAssignmentOfTheReviewerQuery(): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        return $db->select()
            ->from(['later_ua' => T_ASSIGNMENTS], [new Zend_Db_Expr('1')])
            ->where('later_ua.RVID = ua.RVID')
            ->where('later_ua.ITEMID = ua.ITEMID')
            ->where('later_ua.ITEM = ?', Episciences_User_Assignment::ITEM_PAPER)
            ->where('later_ua.ROLEID = ?', Episciences_User_Assignment::ROLE_REVIEWER)
            ->where('later_ua.UID = ua.UID')
            ->where('later_ua.TMP_USER = ua.TMP_USER')
            // the re-invitation saves its pending row before its invitation: without INVITATION_ID, the invitation was
            // not saved and nobody was invited. An active row without invitation (review entered on behalf) counts
            ->where('later_ua.STATUS <> ? OR later_ua.INVITATION_ID IS NOT NULL', Episciences_User_Assignment::STATUS_PENDING)
            // highest ID: two assignments can have the same date
            ->where('later_ua.ID > ui1.AID');
    }

    /**
     * Restricts $sql to the rows whose reminder is due on $date: $delay days after the date in $referenceColumn,
     * then every REPETITION days (no repetition: only once).
     *
     * @param Zend_Db_Select $sql
     * @param string $date SQL expression of the reference date (quoted date or CURDATE())
     * @param string $referenceColumn column holding the start date (e.g. SENDING_DATE, EXPIRATION_DATE)
     * @param int $delay days between the start date and the first reminder
     */
    private function addDelayAndRepetitionConditions(Zend_Db_Select $sql, string $date, string $referenceColumn, int $delay): void
    {
        $repetition = (int)$this->getRepetition();

        if ($repetition <= 0) {
            $sql->where("$date = DATE_ADD(DATE($referenceColumn), INTERVAL $delay DAY)");
            return;
        }

        $sql->where("$referenceColumn < $date"); // RT#204568

        // first reminder: $delay days after the start date
        $firstReminder = "TIMESTAMPDIFF(DAY, DATE_ADD(DATE($referenceColumn), INTERVAL $delay DAY), DATE($date)) = 0";

        // next reminders: only after the first one RT#208269
        $afterFirstReminder = "DATEDIFF(DATE($date), DATE($referenceColumn)) > $delay";

        // ... every $repetition days
        $repetitionDay = "MOD(TIMESTAMPDIFF(DAY, $date, DATE_ADD(DATE($referenceColumn), INTERVAL $delay DAY)), $repetition) = 0";

        $sql->where("$firstReminder OR ( $afterFirstReminder AND $repetitionDay)");
    }

    /**
     * The reviewers whose latest invitation row is accepted and whose report is not completed, before the reviewing
     * deadline of the reminder
     * @param string $date SQL expression of the reference date (quoted date or CURDATE())
     * @param array $filters paper statuses to ignore
     * @return Zend_Db_Select
     */
    private function getBeforeReviewingDeadlineQuery(string $date, array $filters): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // the latest row of each invitation (highest ID: two rows can have the same date)
        $subquery = $db->select()
            ->from(
                T_USER_INVITATIONS,
                array('ID' => new Zend_Db_Expr('MAX(ID)')))
            ->group('AID');

        // Left Join Subquery
        $leftSQ = $db->select()->from(T_REVIEWER_REPORTS, array('DOCID', 'UID', 'RATING_STATUS' => 'STATUS'));

        $sql = $db->select()
            ->from(
                array('ui1' => T_USER_INVITATIONS),
                array(
                    'INVITATION_ID' => 'ui1.ID',
                    'ASSIGNMENT_ID' => 'ui1.AID',
                    'ua.UID',
                    'RECIPIENT_UID' => 'ua.UID',
                    //'ui1.TOKEN',
                    'INVITATION_DATE' => 'ui1.SENDING_DATE',
                    'ua.RVID',
                    'DOCID' => 'ua.ITEMID',
                    'DEADLINE' => 'ua.DEADLINE'

                ))
            ->joinInner(
                array('ui2' => $subquery),
                'ui1.ID = ui2.ID',
                array())
            ->joinInner(
                array('ua' => T_ASSIGNMENTS),
                'ui1.ID = ua.INVITATION_ID',
                array())
            ->joinLeft(
                array('pr' => $leftSQ),
                'pr.DOCID = ua.ITEMID AND pr.UID = ua.UID',
                array('RATING_STATUS')
            )
            ->joinLeft(array('p' => T_PAPERS), 'p.DOCID = ua.ITEMID', array())
            ->where('p.STATUS NOT IN (?)', $filters)
            ->where('ua.RVID = ?', $this->getRvid())
            ->where('ui1.STATUS = ?', 'accepted')
            ->where('RATING_STATUS = ' . Episciences_Rating_Report::STATUS_PENDING . ' OR RATING_STATUS = ' . Episciences_Rating_Report::STATUS_WIP)
            ->where("DEADLINE >= $date");


        if ($this->getRepetition()) {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, $date, DEADLINE) <= " . $this->getDelay()));
            $sql->where(new Zend_Db_Expr('MOD(TIMESTAMPDIFF(DAY, DATE_SUB(DEADLINE, INTERVAL ' . $this->getDelay() . " DAY), $date), " . $this->getRepetition() . ') = 0'));
        } else {
            $sql->where(new Zend_Db_Expr('DATE_SUB(DEADLINE, INTERVAL ' . $this->getDelay() . " DAY) = $date"));
        }

        return $sql;
    }

    /**
     * @param $debug
     * @param $date
     * @param $filters
     * @return array
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */

    private function getBeforeReviewingDeadlineRecipients($debug, $date, $filters): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $recipients = [];
        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $deadline_interval = $this->getDeadline();
        if (!$deadline_interval) {
            return $recipients;
        }

        $sql = $this->getBeforeReviewingDeadlineQuery($date, $filters);

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }
        $tmp = $db->fetchAll($sql);

        $lostLoginLink = self::buildLostLoginUrl($journalOptions);

        $commonTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ];


        if ($this->getRecipient() === 'editor') {
            foreach ($tmp as $data) {

                $paper = Episciences_PapersManager::get($data['DOCID']);

                if (!$paper || $this->isPaperNotNeedToReminders($paper, $filters)) {
                    continue;
                }

                $reviewer = new Episciences_User;
                $reviewer->findWithCAS($data['UID']);

                foreach ($paper->getEditors(true, true) as $editor) {
                    $tags = [
                        Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                        Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                        Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $reviewer->getScreenName(),
                        Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $reviewer->getEmail(),
                        Episciences_Mail_Tags::TAG_ARTICLE_LINK => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions)
                    ];

                    $recipients[] = [
                        'uid' => $editor->getUid(),
                        'fullname' => $editor->getFullName(),
                        'email' => $editor->getEmail(),
                        'lang' => $editor->getLangueid(true),
                        'tags' => array_merge($commonTags, $tags),
                        'deadline' => $data['DEADLINE']
                    ];
                }
            }
        } elseif ($this->isSupervisorRecipient()) {
            $recipients = $this->getReviewingDeadlineSupervisorRecipients($tmp, $filters, $review, $commonTags);
        } else {
            foreach ($tmp as $data) {

                $paper = Episciences_PapersManager::get($data['DOCID']);
                // filter papers that don't need reminders
                if (!$paper || $this->isPaperNotNeedToReminders($paper, $filters)) {
                    continue;
                }
                $reviewer = new Episciences_User;
                $reviewer->findWithCAS($data['UID']);

                $tags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                    Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($reviewer->getLangueid(), true),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $reviewer->getUsername(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $reviewer->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $reviewer->getFullName(),
                    Episciences_Mail_Tags::TAG_ARTICLE_RATING_LINK => $review->getBackEndUrl() . '/paper/rating/id/' . $paper->getDocid()
                ];

                $recipients[] = [
                    'uid' => $reviewer->getUid(),
                    'fullname' => $reviewer->getFullName(),
                    'email' => $reviewer->getEmail(),
                    'lang' => $reviewer->getLangueid(true),
                    'tags' => array_merge($commonTags, $tags),
                    'deadline' => $data['DEADLINE']
                ];
            }
        }

        return $recipients;
    }

    /**
     * The active reviewers (latest assignment of each reviewer to each paper) whose report is not completed, past the
     * reviewing deadline of the reminder
     * @param string $date SQL expression of the reference date (quoted date or CURDATE())
     * @return Zend_Db_Select
     */
    private function getAfterReviewingDeadlineQuery(string $date): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // inner join (last assignments: highest ID, two assignments can have the same date)
        // restricted to the journal of the reminder, like the outer query (RVID is part of the grouping)
        // and to the reviewers with an account: a temporary reviewer id is not a UID, both can be equal
        $innerSQ = $db->select()
            ->from(T_ASSIGNMENTS, array('LAST_ID' => new Zend_Db_Expr('MAX(ID)')))
            ->where('RVID = ?', $this->getRvid())
            ->where('ROLEID = ?', 'reviewer')
            ->where('TMP_USER = ?', 0)
            ->group('RVID')
            ->group('ITEMID')
            ->group('ITEM')
            ->group('UID');

        // left join (reviewer rating grids)
        $leftSQ = $db->select()->from(T_REVIEWER_REPORTS, array('DOCID', 'UID', 'RATING_STATUS' => 'STATUS'));

        $sql = $db->select()
            ->from(
                array('ua1' => T_ASSIGNMENTS),
                array('ua1.RVID',
                    'ua1.ITEM',
                    'DOCID' => 'ua1.ITEMID',
                    'ua1.UID',
                    'INVITATION_STATUS' => 'ua1.STATUS',
                    'DEADLINE' => 'ua1.DEADLINE'
                    //, 'RATING_STATUS'
                )
            )
            ->joinInner(
                array('ua2' => $innerSQ),
                'ua1.ID = ua2.LAST_ID',
                array()
            )
            ->joinLeft(
                array('pr' => $leftSQ),
                'pr.DOCID = ua1.ITEMID
                        AND pr.UID = ua1.UID',
                array('RATING_STATUS')
            )
            ->where('ROLEID = ?', 'reviewer')
            ->where('ua1.RVID = ?', $this->getRvid())
            ->where('ua1.TMP_USER = ?', 0)
            ->where('ua1.STATUS = ?', 'active')
            ->where('RATING_STATUS = ' . Episciences_Rating_Report::STATUS_PENDING . ' OR RATING_STATUS = ' . Episciences_Rating_Report::STATUS_WIP)
            ->where("DEADLINE <= $date");

        if ($this->getRepetition()) {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, DEADLINE, $date) >= " . $this->getDelay()));
            $sql->where(new Zend_Db_Expr('MOD(TIMESTAMPDIFF(DAY, DATE_ADD(DEADLINE, INTERVAL ' . $this->getDelay() . " DAY), $date), " . $this->getRepetition() . ') = 0'));
        } else {
            $sql->where(new Zend_Db_Expr('DATE_ADD(DEADLINE, INTERVAL ' . $this->getDelay() . " DAY) = $date"));
        }

        return $sql;
    }

    /**
     * @param $debug
     * @param $date
     * @param $filters
     * @return array
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function getAfterReviewingDeadlineRecipients($debug, $date, $filters): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $recipients = [];
        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $deadline_interval = $this->getDeadline();
        if (!$deadline_interval) {
            return $recipients;
        }

        $sql = $this->getAfterReviewingDeadlineQuery($date);

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }
        $tmp = $db->fetchAll($sql);

        $lostLoginLink = self::buildLostLoginUrl($journalOptions);

        $commonTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ];


        if ($this->getRecipient() === 'editor') {
            foreach ($tmp as $data) {

                $paper = Episciences_PapersManager::get($data['DOCID']);
                // filter papers that don't need reminders
                if (!$paper || $this->isPaperNotNeedToReminders($paper, $filters)) {
                    continue;
                }
                $reviewer = new Episciences_User;
                $reviewer->findWithCAS($data['UID']);

                foreach ($paper->getEditors(true, true) as $editor) {
                    $editorTags = [
                        Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                        Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                        Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $reviewer->getScreenName(),
                        Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $reviewer->getEmail(),
                        Episciences_Mail_Tags::TAG_ARTICLE_LINK => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions)
                    ];

                    $recipients[] = [
                        'uid' => $editor->getUid(),
                        'fullname' => $editor->getFullName(),
                        'email' => $editor->getEmail(),
                        'lang' => $editor->getLangueid(true),
                        'tags' => array_merge($commonTags, $editorTags),
                        'deadline' => $data['DEADLINE']
                    ];
                }
            }
        } elseif ($this->isSupervisorRecipient()) {
            $recipients = $this->getReviewingDeadlineSupervisorRecipients($tmp, $filters, $review, $commonTags);
        } else {
            foreach ($tmp as $data) {

                $paper = Episciences_PapersManager::get($data['DOCID']);
                // filter papers that don't need reminders
                if (!$paper || $this->isPaperNotNeedToReminders($paper, $filters)) {
                    continue;
                }
                $reviewer = new Episciences_User;
                $reviewer->findWithCAS($data['UID']);

                $reviewerTags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                    Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($reviewer->getLangueid(), true),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $reviewer->getUsername(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $reviewer->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $reviewer->getFullName(),
                    Episciences_Mail_Tags::TAG_ARTICLE_RATING_LINK => $review->getBackEndUrl() . '/paper/rating/id/' . $paper->getDocid()];

                $recipients[] = [
                    'uid' => $reviewer->getUid(),
                    'fullname' => $reviewer->getFullName(),
                    'email' => $reviewer->getEmail(),
                    'lang' => $reviewer->getLangueid(true),
                    'tags' => array_merge($commonTags, $reviewerTags),
                    'deadline' => $data['DEADLINE']
                ];
            }
        }

        return $recipients;
    }

    /**
     * @param Episciences_Paper $paper
     * @param array $filters
     * @return bool
     */
    private function isPaperNotNeedToReminders(Episciences_Paper $paper, array $filters = []): bool
    {

        $latestDocId = (int)$paper->getLatestVersionId();

        if ($paper->getDocid() !== $latestDocId) {
            return true;
        }

        return in_array($paper->getStatus(), $filters, true);

    }

    /**
     * La relance n'est envoyée que si rien n'est fait pendant une période > (reminder delay + $time) = x (jours).
     * Désormais basé uniquement sur le champ delay (DEFAULT_WAITING_TIME = 0). todo $time à supprimer par conséquent
     * @param int $status
     * @param $debug
     * @param $date
     * @param int $waitingTime (days) : sensible à la date de modification "MODIFICATION_DATE"
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Select_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function getArticlesBlockedAtCurrentState(int $status, $debug, $date, int $waitingTime = self::DEFAULT_WAITING_TIME): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $recipients = [];
        $rRecipient = $this->getRecipient();
        $editors = [];

        $delay = (int)$this->getDelay() + $waitingTime;
        $repetition = $this->getRepetition();

        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $settings = [
            'is' => [
                'RVID' => $this->getRvid(),
                'STATUS' => $status,
            ]
        ];

        $pq = Episciences_PapersManager::getListQuery($settings);

        $paperQuery = $db
            ->select()
            ->from(['p' => $pq])
            ->join(['pl' => T_LOGS], 'pl.DOCID = p.DOCID', ['status', 'max(DATE) as  date'])
            ->where('pl.status = ?', $status)
            ->group('pl.DOCID');

        $refDate = 'date'; // not based on the "MODIFICATION_DATE" column, which is not immutable: (e.g. modified when metadata is updated)
        $deadline = new Zend_Db_Expr("DATE_ADD(DATE_FORMAT(`$refDate`,'%Y-%m-%d'), INTERVAL $waitingTime DAY)");
        $date = new Zend_Db_Expr("DATE_FORMAT($date,'%Y-%m-%d')");

        if ($repetition) {
            $paperQuery->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, $deadline, $date) >= $delay"));
            $paperQuery->where(new Zend_Db_Expr("MOD(TIMESTAMPDIFF(DAY, DATE_ADD($deadline, INTERVAL $delay DAY), $date), $repetition ) = 0"));
        } else {
            $paperQuery->where(new Zend_Db_Expr("DATE_ADD($deadline, INTERVAL $delay DAY) = $date"));
        }

        if ($debug) {
            $qToStr = $paperQuery->__toString();
            echo Episciences_Tools::$bashColors['light_blue'] . $qToStr . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }

        $resultQuery = $db->fetchAssoc($paperQuery);

        foreach ($resultQuery as $item) {
            $paper = new Episciences_Paper($item);

            // Default to no editors so a recipient role other than chief_editor/editor
            // does not leave $editors undefined (or stale) for the foreach below.
            $editors = [];
            if (Episciences_Acl::ROLE_CHIEF_EDITOR === $rRecipient) {
                $editors = Episciences_Review::getChiefEditors();
            } elseif (Episciences_Acl::ROLE_EDITOR === $rRecipient) {
                $editors = $paper->getEditors(true, true);
            }

            $acceptanceDate = $paper->isAcceptedSubmission() ? $paper->getModification_date() : '';

            $lostLoginLink = self::buildLostLoginUrl($journalOptions);

            $lostLoginTags = [
                Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
                Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
            ];

            $tags = [...$lostLoginTags, ...[
                Episciences_Mail_Tags::TAG_ARTICLE_LINK => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions),
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            ]];

            /** @var Episciences_Editor $editor */
            foreach ($editors as $editor) {

                $editosTags = [
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername(),
                    Episciences_Mail_Tags::TAG_ACCEPTANCE_DATE => $acceptanceDate !== '' ? Episciences_View_Helper_Date::Date($acceptanceDate, $editor->getLangueid()) : '',
                    Episciences_Mail_Tags::TAG_SUBMISSION_DATE => Episciences_View_Helper_Date::Date($paper->getWhen(), $editor->getLangueid())
                ];


                $recipients[] = [
                    'uid' => $editor->getUid(),
                    'fullname' => $editor->getFullName(),
                    'email' => $editor->getEmail(),
                    'lang' => $editor->getLangueid(true),
                    'tags' => array_merge($tags, $editosTags),
                    'deadline' => $item['date']
                ];

            }

        }

        return $recipients;

    }


    /**
     * @param $debug
     * @param $date
     * @return Zend_Db_Select
     */
    private function getAfterRevisionDeadlineRecipientsQuery($debug, $date): Zend_Db_Select
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // recupere la dernière demande de modification de chaque article
        $subquery1 = $db->select()
            ->from(T_PAPER_COMMENTS, array('DOCID', 'REQUEST_DATE' => new Zend_Db_Expr('MAX(`WHEN`)')))
            ->where('`TYPE` = ?', Episciences_CommentsManager::TYPE_REVISION_REQUEST)
            ->group('DOCID');

        $sql = $db->select()
            ->from(array('x' => new Zend_Db_Expr('(' . $subquery1 . ')')), array())
            ->join(array('c' => T_PAPER_COMMENTS),
                'x.DOCID = c.DOCID AND x.REQUEST_DATE = c.WHEN',
                array('DEADLINE'))
            ->joinLeft(array('p' => T_PAPERS), 'p.DOCID = c.DOCID', array('DOCID', 'UID' => 'p.UID'))
            ->where('p.RVID = ?', $this->getRvid())
            ->where('c.DEADLINE IS NOT NULL')
            ->where('(p.STATUS = ' . Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION
                . ' OR p.STATUS = ' . Episciences_Paper::STATUS_WAITING_FOR_MAJOR_REVISION . ')')
            ->where("DEADLINE <= $date");

        if ($this->getRepetition()) {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, DEADLINE, $date) >= " . $this->getDelay()));
            $sql->where(new Zend_Db_Expr("MOD(TIMESTAMPDIFF(DAY, DEADLINE, $date), " . $this->getRepetition() . ') = 0'));
        } else {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, DEADLINE, $date) = " . $this->getDelay()));
        }

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }

        return $sql;
    }

    /**
     * @param $debug
     * @param $date
     * @return Zend_Db_Select
     */

    private function getBeforeRevisionDeadlineRecipientsQuery($debug, $date): Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $subquery1 = $db?->select()
            ->from(T_PAPER_COMMENTS, array('DOCID', 'REQUEST_DATE' => new Zend_Db_Expr('MAX(`WHEN`)')))
            ->where('`TYPE` = ?', Episciences_CommentsManager::TYPE_REVISION_REQUEST)
            ->group('DOCID');

        $sql = $db?->select()
            ->from(array('x' => new Zend_Db_Expr('(' . $subquery1 . ')')), array())
            ->join(array('c' => T_PAPER_COMMENTS),
                'x.DOCID = c.DOCID AND x.REQUEST_DATE = c.WHEN',
                array('DEADLINE'))
            ->joinLeft(array('p' => T_PAPERS), 'p.DOCID = c.DOCID', array('DOCID', 'UID' => 'p.UID'))
            ->where('p.RVID = ?', $this->getRvid())
            ->where('c.DEADLINE IS NOT NULL')
            ->where('(p.STATUS = ' . Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION
                . ' OR p.STATUS = ' . Episciences_Paper::STATUS_WAITING_FOR_MAJOR_REVISION . ')')
            ->where("DEADLINE >= $date");

        if ($this->getRepetition()) {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, $date, DEADLINE) <= " . $this->getDelay()));
            $sql->where(new Zend_Db_Expr("MOD(TIMESTAMPDIFF(DAY, $date, DEADLINE), " . $this->getRepetition() . ') = 0'));
        } else {
            $sql->where(new Zend_Db_Expr("TIMESTAMPDIFF(DAY, $date, DEADLINE) = " . $this->getDelay()));
        }

        if ($debug) {
            echo Episciences_Tools::$bashColors['light_blue'] . $sql . Episciences_Tools::$bashColors['default'] . PHP_EOL;
        }

        return $sql;

    }

    /**
     * @param array $data
     * @param array $filters
     * @return array
     * @throws Zend_Date_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */

    private function processRevisionRecipients(array $data, array $filters): array
    {

        $recipients = [];
        $review = Episciences_ReviewsManager::find($this->getRvid());
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        $lostLoginLink = self::buildLostLoginUrl($journalOptions);

        $commonTags = [
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN =>  $lostLoginLink,
            Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => $lostLoginLink // present in custom templates
        ];


        foreach ($data as $current) {

            $paper = Episciences_PapersManager::get($current['DOCID'], false);

            if (!$paper || in_array($paper->getStatus(), $filters, true)) {
                continue;
            }

            $author = new Episciences_User;
            $author->findWithCAS($current['UID']);

            $tags = [
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
            ];

            if ($this->getRecipient() === 'editor') {
                foreach ($paper->getEditors(true, true) as $editor) {

                    $editorTags = [
                        Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $editor->getScreenName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $editor->getFullName(),
                        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $editor->getUsername(),
                        Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME => $author->getFullName(),
                        Episciences_Mail_Tags::TAG_AUTHOR_EMAIL => $author->getEmail(),
                        Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($editor->getLangueid(), true),
                        Episciences_Mail_Tags::TAG_PAPER_URL => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions),
                        Episciences_Mail_Tags::TAG_REVISION_DEADLINE => Episciences_View_Helper_Date::Date($current['DEADLINE'], $editor->getLangueid()),
                    ];

                    $recipients[] = [
                        'uid' => $editor->getUid(),
                        'fullname' => $editor->getFullName(),
                        'email' => $editor->getEmail(),
                        'lang' => $editor->getLangueid(true),
                        'tags' => array_merge($commonTags, $tags, $editorTags),
                        'deadline' => $current['DEADLINE']
                    ];


                }
            } else {

                $contribTags = [
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $author->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $author->getFullName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $author->getUsername(),
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($author->getLangueid(), true),
                    Episciences_Mail_Tags::TAG_PAPER_URL => self::buildPublicPaperUrl($paper->getDocid(), $journalOptions),
                    Episciences_Mail_Tags::TAG_REVISION_DEADLINE => Episciences_View_Helper_Date::Date($current['DEADLINE'], $author->getLangueid()),
                ];

                $recipients[] = [
                    'uid' => $author->getUid(),
                    'fullname' => $author->getFullName(),
                    'email' => $author->getEmail(),
                    'lang' => $author->getLangueid(true),
                    'tags' => array_merge($commonTags, $tags, $contribTags),
                    'deadline' => $current['DEADLINE']
                ];
            }
        }


        return $recipients;

    }

    private function resolveOriginDate(array $invitations, Episciences_Editor $editor): ?DateTimeImmutable
    {
        $latestInvitationDate = $this->getLatestInvitationDate($invitations);

        if ($latestInvitationDate) {
            return $latestInvitationDate;
        }

        $editorAssignmentDate = $this->createDateWithoutTime($editor->getWhen());

        if (!$editorAssignmentDate) {
            return null;
        }

        return $editorAssignmentDate;
    }

    private function getLatestInvitationDate(array $acceptedInvitations): ?DateTimeImmutable
    {
        $dates = array_filter(array_column($acceptedInvitations, 'ASSIGNMENT_DATE'));
        if (empty($dates)) {
            return null;
        }

        rsort($dates); // latest first
        return $this->createDateWithoutTime($dates[0]);
    }

    private function createDateWithoutTime(string $date): ?DateTimeImmutable
    {
        try {
            $dt = new DateTimeImmutable($date);
            return new DateTimeImmutable($dt->format('Y-m-d'));
        } catch (Exception) {
            return null;
        }
    }


    private function shouldSendReminder(int $intervalDays): bool
    {
        if ($intervalDays === 0) {
            return true;
        }

        $repetition = (int)$this->getRepetition();
        return $repetition > 0 && ($intervalDays % $repetition) === 0;
    }

    /**
     * Filter supervisors (chief_editor, secretary) - pure logic, no database access.
     *
     * Excludes:
     * - Author of the paper
     * - Co-authors of the paper
     * - The reviewer targeted by the reminder (by UID if not temp, and by email)
     *
     * Conflicts of interest are handled upstream by Episciences_PapersManager::keepOnlyUsersWithoutConflict().
     *
     * @param Episciences_User[] $supervisors keyed by UID
     * @param int $authorUid Author UID
     * @param array $coAuthorUids Array of co-author UIDs
     * @param int|null $reviewerUid Reviewer UID (null if TMP_USER)
     * @param string|null $reviewerEmail Reviewer email for fallback check
     * @return Episciences_User[] kept supervisors, keyed by UID
     */
    public static function filterSupervisors(
        array $supervisors,
        int $authorUid,
        array $coAuthorUids,
        ?int $reviewerUid,
        ?string $reviewerEmail
    ): array {
        if (empty($supervisors)) {
            return [];
        }

        $filtered = [];
        $reviewerEmailLower = !empty($reviewerEmail) ? strtolower($reviewerEmail) : null;

        foreach ($supervisors as $uid => $supervisor) {
            $email = $supervisor->getEmail();

            // Skip supervisors without email: nothing to send, and strtolower(null) is deprecated
            if (empty($email)) {
                continue;
            }

            // Exclude author
            if ($uid === $authorUid) {
                continue;
            }

            // Exclude co-authors
            if (in_array($uid, $coAuthorUids, true)) {
                continue;
            }

            // Exclude reviewer by UID (only for non-temp users)
            if ($reviewerUid !== null && $uid === $reviewerUid) {
                continue;
            }

            // Exclude reviewer by email (case-insensitive)
            if ($reviewerEmailLower !== null && strtolower($email) === $reviewerEmailLower) {
                continue;
            }

            $filtered[$uid] = $supervisor;
        }

        return $filtered;
    }

    /**
     * Sort reminder rows by journal, type, then recipient priority (@see self::RECIPIENT_PRIORITY),
     * so that a person holding several roles receives the copy of the highest priority role.
     * Other roles (reviewer, author) come first and keep their order (usort() is stable).
     *
     * @param array $remindersData rows of T_MAIL_REMINDERS
     * @return array
     */
    public static function sortByRecipientPriority(array $remindersData): array
    {
        usort($remindersData, static fn(array $a, array $b): int =>
            [(int)$a['RVID'], (int)$a['TYPE'], self::RECIPIENT_PRIORITY[$a['RECIPIENT']] ?? 0]
            <=>
            [(int)$b['RVID'], (int)$b['TYPE'], self::RECIPIENT_PRIORITY[$b['RECIPIENT']] ?? 0]
        );

        return $remindersData;
    }

    /**
     * Key identifying the same reminder sent to the same person in a run:
     * reminder type | docid | recipient UID | reviewer email (lowercase), or "invitation:" invitation id when the
     * recipient has one (expired invitation: the reviewer may no longer exist, his email is then unknown).
     *
     * @param int $type reminder type
     * @param string $role recipient role of the reminder
     * @param array $recipient recipient built by loadRecipients()
     * @return string|null null when the recipient is not deduplicated
     */
    public static function getDeduplicationKey(int $type, string $role, array $recipient): ?string
    {
        $tags = $recipient['tags'] ?? [];

        if (
            !in_array($type, self::DEDUPLICATED_TYPES, true) ||
            !isset(self::RECIPIENT_PRIORITY[$role]) ||
            empty($recipient['uid']) ||
            !isset($tags[Episciences_Mail_Tags::TAG_ARTICLE_ID])
        ) {
            return null;
        }

        $reminderSubject = isset($recipient['invitation_id'])
            ? 'invitation:' . (int)$recipient['invitation_id']
            : strtolower((string)($tags[Episciences_Mail_Tags::TAG_REVIEWER_MAIL] ?? ''));

        return implode('|', [
            $type,
            (int)$tags[Episciences_Mail_Tags::TAG_ARTICLE_ID],
            (int)$recipient['uid'],
            $reminderSubject,
        ]);
    }

    /**
     * Whether the recipient already received this reminder through another recipient role in this run.
     * Several reminders of the same role are all sent.
     *
     * @param array $sentKeys deduplication keys already sent => recipient role that sent them
     * @param string|null $key deduplication key of the recipient, @see getDeduplicationKey()
     * @param string $role recipient role of the current reminder
     * @return bool
     */
    public static function isAlreadySentThroughAnotherRole(array $sentKeys, ?string $key, string $role): bool
    {
        return $key !== null && isset($sentKeys[$key]) && $sentKeys[$key] !== $role;
    }

    /**
     * Build the supervisor (chief_editor, secretary) recipients of the reminders before and after the reviewing deadline.
     *
     * @param array $rows Reviewing rows (DOCID, UID, DEADLINE)
     * @param array $filters Paper statuses that don't need reminders
     * @param Episciences_Review $review
     * @param array $commonTags Tags shared by all recipients (lost login link)
     * @return array
     * @throws Zend_Db_Statement_Exception
     */
    private function getReviewingDeadlineSupervisorRecipients(array $rows, array $filters, Episciences_Review $review, array $commonTags = []): array
    {
        $recipients = [];
        // papers loaded once: a paper has one row per reviewer
        $papers = [];
        $journalOptions = ['rvCode' => $review->getCode(), Episciences_Review::IS_NEW_FRONT_SWITCHED => $review->isNewFrontSwitched()];

        foreach ($rows as $data) {
            $paper = $papers[$data['DOCID']] ??= Episciences_PapersManager::get($data['DOCID']);
            if (!$paper || $this->isPaperNotNeedToReminders($paper, $filters)) {
                continue;
            }

            $reviewer = new Episciences_User;
            $reviewer->findWithCAS($data['UID']);

            $tags = array_merge($commonTags, [
                Episciences_Mail_Tags::TAG_ARTICLE_ID => $paper->getDocid(),
                Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $paper->getPaperid(),
                Episciences_Mail_Tags::TAG_ARTICLE_LINK => self::buildAdminPaperUrl($paper->getDocid(), $journalOptions)
            ]);

            array_push($recipients, ...$this->getSupervisorRecipients(
                $paper, (int)$data['UID'], $reviewer->getEmail(), $reviewer->getScreenName(), $tags, $data['DEADLINE']
            ));
        }

        return $recipients;
    }

    /**
     * Build the reminder recipients for supervisors (chief_editor, secretary) about a reviewer of a paper.
     *
     * @param Episciences_Paper $paper
     * @param int|null $reviewerUid Reviewer UID (null if TMP_USER: temp IDs are unrelated to account UIDs)
     * @param string|null $reviewerEmail
     * @param string $reviewerFullName
     * @param array $tags Tags shared by all supervisors
     * @param string|null $deadline
     * @param callable|null $localizedTags Builds the language-dependent tags (dates, links) for a given language
     * @return array
     */
    private function getSupervisorRecipients(
        Episciences_Paper $paper,
        ?int $reviewerUid,
        ?string $reviewerEmail,
        string $reviewerFullName,
        array $tags,
        ?string $deadline,
        ?callable $localizedTags = null
    ): array {
        // reviewer not found (deleted account, CAS lookup failure): the reminder would be sent with an empty %%REVIEWER_MAIL%%
        if (empty($reviewerEmail)) {
            return [];
        }

        $context = $this->getSupervisorFilterContext($paper);

        $supervisors = self::filterSupervisors(
            $context['supervisors'],
            $context['authorUid'],
            $context['coAuthorUids'],
            $reviewerUid,
            $reviewerEmail
        );

        $recipients = [];

        foreach ($supervisors as $supervisor) {
            $supervisorLang = $supervisor->getLangueid(true);

            $recipients[] = [
                'uid' => $supervisor->getUid(),
                'fullname' => $supervisor->getFullName(),
                'email' => $supervisor->getEmail(),
                'lang' => $supervisorLang,
                'tags' => array_merge($tags, $localizedTags ? $localizedTags($supervisorLang) : [], [
                    Episciences_Mail_Tags::TAG_ARTICLE_TITLE => $paper->getTitle($supervisor->getLangueid(), true),
                    Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME => $supervisor->getUsername(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => $supervisor->getScreenName(),
                    Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME => $supervisor->getFullName(),
                    Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $reviewerFullName,
                    Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $reviewerEmail,
                ]),
                'deadline' => $deadline
            ];
        }

        return $recipients;
    }

    /**
     * Name of the TemplatesManager constant holding the default template of a reminder type for a recipient role.
     * Chief editors and secretaries share the editor template when the reminder type has no version of its own.
     *
     * @param int $type
     * @param string $recipient
     * @return string
     */
    public static function getTemplateConstantName(int $type, string $recipient): string
    {
        $buildName = static fn(string $role): string => 'Episciences_Mail_TemplatesManager::TYPE_' . strtoupper(self::$_typeKey[$type] . '_' . $role . '_version');
        $constantName = $buildName($recipient);

        if (
            !defined($constantName) &&
            in_array($recipient, [Episciences_Acl::ROLE_CHIEF_EDITOR, Episciences_Acl::ROLE_SECRETARY], true)
        ) {
            return $buildName(Episciences_Acl::ROLE_EDITOR);
        }

        return $constantName;
    }

    /**
     * The invitation link is intended for the reviewer and the assigned editors only:
     * supervisors receive the paper management page instead.
     *
     * @param callable $localizedTags fn(string $lang): array tags depending on the recipient's language
     * @param string $paperManagementUrl
     * @return callable fn(string $lang): array
     */
    public static function withPaperManagementLink(callable $localizedTags, string $paperManagementUrl): callable
    {
        return static fn(string $tagLang): array => array_merge($localizedTags($tagLang), [
            Episciences_Mail_Tags::TAG_INVITATION_LINK => $paperManagementUrl,
        ]);
    }

    /**
     * Author, co-authors and supervisors without conflict of interest for a paper,
     * loaded once per paper (shared by all reviewers of the paper).
     *
     * @param Episciences_Paper $paper
     * @return array{authorUid: int, coAuthorUids: array, supervisors: Episciences_User[]}
     * @throws Zend_Db_Statement_Exception
     */
    private function getSupervisorFilterContext(Episciences_Paper $paper): array
    {
        $docId = (int)$paper->getDocid();

        if (isset($this->_supervisorFilterContextCache[$docId])) {
            return $this->_supervisorFilterContextCache[$docId];
        }

        $supervisors = $this->getSupervisors();

        if (!empty($supervisors)) {

            Episciences_PapersManager::keepOnlyUsersWithoutConflict((int)$paper->getPaperid(),
                $supervisors, (int)$this->getRvid(), $this->getJournalSettings());
        }

        // co-authors are only needed to filter the remaining supervisors
        $coAuthorUids = [];
        if (!empty($supervisors)) {
            try {
                $coAuthorUids = array_keys($paper->getCoAuthors());
            } catch (Zend_Db_Statement_Exception $e) {
                trigger_error($e->getMessage());
                // co-authors unknown: no supervisor can be safely kept for this paper
                $supervisors = [];
            }
        }

        return $this->_supervisorFilterContextCache[$docId] = [
            'authorUid' => (int)$paper->getUid(),
            'coAuthorUids' => $coAuthorUids,
            'supervisors' => $supervisors,
        ];
    }

    /**
     * Settings of the reminder's journal, loaded once per instance.
     *
     * @return array
     */
    private function getJournalSettings(): array
    {
        if ($this->_journalSettingsCache === null) {
            $review = Episciences_ReviewsManager::find($this->getRvid());

            if ($review) {
                $review->loadSettings();
                $this->_journalSettingsCache = $review->getSettings();
            } else {
                $this->_journalSettingsCache = [];
            }
        }

        return $this->_journalSettingsCache;
    }

    /**
     * Get supervisors (chief_editors or secretaries) based on recipient role, loaded once per instance.
     *
     * @return array Array of Episciences_User objects keyed by UID
     * @throws Zend_Db_Statement_Exception
     */
    private function getSupervisors(): array
    {
        if ($this->_supervisorsCache === null) {
            $recipient = $this->getRecipient();

            if ($recipient === Episciences_Acl::ROLE_CHIEF_EDITOR) {
                $this->_supervisorsCache = Episciences_Review::getChiefEditors();
            } elseif ($recipient === Episciences_Acl::ROLE_SECRETARY) {
                $this->_supervisorsCache = Episciences_Review::getSecretaries();
            } else {
                $this->_supervisorsCache = [];
            }
        }

        return $this->_supervisorsCache;
    }

    /**
     * Check if the current recipient role is a supervisor (chief_editor or secretary).
     */
    private function isSupervisorRecipient(): bool
    {
        $recipient = $this->getRecipient();
        return $recipient === Episciences_Acl::ROLE_CHIEF_EDITOR
            || $recipient === Episciences_Acl::ROLE_SECRETARY;
    }
}
