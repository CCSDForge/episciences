<?php

use Episciences\AppRegistry;
use Episciences\Mail\HtmlBody;
use Episciences\Trait\UrlBuilder;

class Episciences_Mail extends Zend_Mail
{
    /** Placeholder stored in the mail log instead of account credentials or identifiers */
    private const LOG_REDACTED_VALUE = '[not stored in the log]';

    /** Tags whose values must never be stored in the mail log (readable by journal staff) */
    private const LOG_REDACTED_TAGS = [
        Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK,
        Episciences_Mail_Tags::TAG_CANCEL_LINK,
        Episciences_Mail_Tags::TAG_REQUEST_IP,
        Episciences_Mail_Tags::TAG_MAIL_ACCOUNT_USERNAME_LIST,
        Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME,
        Episciences_Mail_Tags::TAG_INVITATION_URL,
        Episciences_Mail_Tags::TAG_INVITATION_LINK,
    ];

    use UrlBuilder;
    /**
     * We're fine
     */
    const STATUS_SUCCESS = 1;
    /**
     * invalid working directory
     */
    const STATUS_FAILED_INVALID_DIR = 2;
    /**
     * no recipients
     */
    const STATUS_FAILED_NO_RECIPIENTS = 3;
    /**
     * mail storage folder creation failed
     */
    const STATUS_FAILED_MAIL_STORAGE_CREATION = 4;
    /**
     * xml file creation failed
     */
    const STATUS_FAILED_XML_FILE_CREATION = 5;
    /**
     * xml file could not be written
     */
    const STATUS_FAILED_XML_FILE_NO_WRITTEN = 6;
    const HEADER_REPLY_TO = 'Reply-To';
    const HEADER_RETURN_PATH = 'Return-Path';
    const HEADER_TO = 'To';
    const HEADER_CC = 'Cc';
    const HEADER_BCC = 'Bcc';
    const HEADER_DISPOSITION_NOTIFICATION_TO = 'Disposition-Notification-To';
    const HEADER_FROM = 'From';
    const STATUS_FAILED_DB_LOG = 7;
    protected $path = null;
    protected $attachments = [];
    protected $_templatePath;
    protected $_templateName;
    protected $tags = [];
    /** @var array<string, string> value of a tag in the subject, when it differs from its value in the body */
    protected array $subjectTags = [];
    private $_id;
    private $_rvid;
    private $_docid;
    private $_sendDate;
    private $_rawBody;
    protected bool $_isAutomatic = false;
    private ?int $uid = null;
    // Address of the journal this mail is sent for, used in the paper links (RVCODE may be undefined or null in CLI)
    private ?string $_journalUrl = null;
    private static array $_cache = [];

    /**
     * Episciences_Mail constructor.
     * @param string|null $charset
     * @throws Zend_Mail_Exception
     */
    public function __construct($charset = null, $rvCode = RVCODE)
    {
        if (isset($charset)) {
            parent::__construct($charset);
        }

        $this->setPath(EPISCIENCES_MAIL_PATH);

        // find() returns false for an unknown review code: guard before loadSettings()
        // to avoid a fatal, falling back to the generic error return path.
        $review = Episciences_ReviewsManager::find($rvCode);
        if ($review instanceof Episciences_Review) {
            $review->loadSettings();
            $this->applyReview($review);
        }

        if (defined('RVCODE')) {
            $mailDisplayCode = ($review instanceof Episciences_Review) ? $review->getMailDisplayCode() : RVCODE;
            $this->addTag(Episciences_Mail_Tags::TAG_REVIEW_CODE, $mailDisplayCode);
        }
        if (defined('RVNAME')) {
            $this->addTag(Episciences_Mail_Tags::TAG_REVIEW_NAME, RVNAME);
        }
        if (php_sapi_name() !== 'cli' && Episciences_Auth::isLogged()) {
            $this->addTag(Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME, Episciences_Auth::getScreenName());
            $this->addTag(Episciences_Mail_Tags::TAG_SENDER_EMAIL, Episciences_Auth::getEmail());
            $this->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, Episciences_Auth::getFullName());
            $this->addTag(Episciences_Mail_Tags::TAG_SENDER_FIRST_NAME, Episciences_Auth::getFirstname());
            $this->addTag(Episciences_Mail_Tags::TAG_SENDER_LAST_NAME, Episciences_Auth::getLastname());

        }

        if (!$review instanceof Episciences_Review) {
            $this->setReturnPath('error@' . DOMAIN);
            return;
        }

        $mailError = $review->getSetting(Episciences_Review::SETTING_CONTACT_ERROR_MAIL);
        if ($mailError === false || $mailError === "0") {
            $this->setReturnPath('error@' . DOMAIN);
        } else {
            $this->setReturnPath($review->getCode() . '-error@' . DOMAIN);
        }
    }

    /**
     * Email path used for writing email
     * @param string $path
     * @throws Exception
     */
    public function setPath($path = '')
    {
        if ($path) {
            $this->path = $path;
            $this->checkAppDirectory();
        }
    }

    /**
     * check if application folders exist, and create them if they don't
     * @throws Exception
     */
    private function checkAppDirectory()
    {
        $folders = [
            $this->path,
            $this->path . 'unsent/',
            $this->path . 'sent/',
            $this->path . 'log/',
            $this->path . 'debug/'
        ];

        foreach ($folders as $folder) {
            if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
                throw new Exception('Storage folder creation failed in: ' . $folder, self::STATUS_FAILED_MAIL_STORAGE_CREATION);
            }
        }
    }

    public function addTag($name, $value)
    {
        $this->tags[$name] = $value;
    }

    /**
     * set from header : rvcode@episciences.org
     * set reply-to header : noreply@episciences.org
     * @throws Zend_Mail_Exception
     */
    public function setFromReview($rvCode = RVCODE)
    {
        $this->setFrom($rvCode . '@' . DOMAIN, $rvCode);
        $this->setReplyTo('noreply@' . DOMAIN);
    }

    /**
     * set an unique recipient from an Episciences_User, and set recipient tags
     * @param Episciences_User $recipient
     * @param array|false|string|null $rvCode
     * @return bool
     */
    public function setTo(Episciences_User $recipient, array $options = []): bool
    {
        if (empty($recipient->getEmail())) {
            return false;
        }

        $lostLoginLink = self::buildLostLoginUrl();

        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_EMAIL, $recipient->getEmail());
        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_FULL_NAME, $recipient->getFullName());
        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME, $recipient->getScreenName());
        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME, $recipient->getUsername());
        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN, $lostLoginLink);
        $this->addTag(Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN, $lostLoginLink);

        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_FIRST_NAME, $recipient->getFirstname());
        $this->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_LAST_NAME, $recipient->getLastname());

        parent::addTo($recipient->getEmail(), $recipient->getFullName());

        return true;

    }

    /**
     * @param string $rvCode
     * @param bool $debug
     * @return bool
     * @throws Zend_Mail_Exception
     * @throws Exception
     */
    public function writeMail($rvCode = RVCODE, int $rvId = RVID, bool $debug = false): bool
    {

        if (!$this->getFrom()) {
            if (php_sapi_name() !== 'cli' && Episciences_Auth::isLogged()) {
                $this->setFromWithTags(Episciences_Auth::getUser(), $rvCode);
            } else {
                $this->setFrom($rvCode . '@' . DOMAIN, $rvCode);
            }
        }


        if (!$this->getReplyTo()) {
            $tmp = explode(' ', $this->getHeaders()[self::HEADER_FROM][0]);
            $mail = array_pop($tmp);
            $name = (count($tmp)) ? implode(' ', $tmp) : null;
            $this->setReplyTo($mail, $name);
        }

        try {
            $this->write($debug);
        } catch (Exception $e) {
            $message = $e->getCode() . ' - ' . $e->getMessage() . ' - ' . Zend_Json::encode($this->buildFailureDetails());
            AppRegistry::getMonoLogger()?->warning($message, ['rvcode' => $rvCode, 'context' => 'mail']);
            return false;
        }

        try {
            if (!$debug) {
                $id = $this->log($rvId);
                $this->setId($id);
            }
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning($e->getMessage(), ['rvcode' => RVCODE, 'context' => 'mail']);
            throw $e;
        }

        return true;
    }

    /**
     * Details written to the exceptions log when a mail cannot be written (body masked like in the mail log)
     * @return array<string, mixed>
     */
    private function buildFailureDetails(): array
    {
        return [
            'headers' => $this->getHeaders(),
            'subject' => $this->getSubject(),
            'body' => $this->getLoggableBody(),
        ];
    }

    /**
     * set an unique sender from an Episciences_User, set reply-tp, and set sender tags
     * @param Episciences_User $sender
     * @param string $rvCode
     * @return bool
     * @throws Zend_Mail_Exception
     */
    public function setFromWithTags(Episciences_User $sender, $rvCode = RVCODE)
    {
        if (empty($sender->getEmail())) {
            return false;
        }

        if (!$this->getReplyTo()) {
            $this->setReplyTo($sender->getEmail(), $sender->getFullName());
        }

        $this->addTag(Episciences_Mail_Tags::TAG_SENDER_EMAIL, $sender->getEmail());
        $this->addTag(Episciences_Mail_Tags::TAG_SENDER_FULL_NAME, $sender->getFullName());
        $this->addTag(Episciences_Mail_Tags::TAG_SENDER_SCREEN_NAME, $sender->getScreenName());
        $this->addTag(Episciences_Mail_Tags::TAG_SENDER_FIRST_NAME, $sender->getFirstname());
        $this->addTag(Episciences_Mail_Tags::TAG_SENDER_LAST_NAME, $sender->getLastname());

        $this->setFrom($rvCode . '@' . DOMAIN, $sender->getFullName());

        return true;
    }

    /** create an email as an xml file
     * if debug is false, it will be located in path/unsent
     * if debug is true, it will be located in path/debug
     * path/unsent will be processed later by a script, which will send the mail
     * path/debug won't be processed, so the mail won't be really sent
     * @param bool $debug
     * @return bool
     * @throws Exception
     */
    public function write($debug = false)
    {
        if (null == $this->path) {
            throw new Exception('Invalid working directory', self::STATUS_FAILED_INVALID_DIR);
        }


        $headers = $this->getHeaders();

        if (!isset($headers[self::HEADER_TO]) && !isset($headers[self::HEADER_CC]) && !isset($headers[self::HEADER_BCC])) {
            throw new Zend_Mail_Exception('No recipient', self::STATUS_FAILED_NO_RECIPIENTS);
        }

        // create mail storage folder
        $storage_path = ($debug) ? $this->path . 'debug/' : $this->path . 'unsent/';
        $mailDirectory = $this->createMailDirectory($storage_path);

        if (!$mailDirectory) {
            throw new Exception('Storage folder creation failed in: ' . $storage_path, self::STATUS_FAILED_MAIL_STORAGE_CREATION);
        }

        // init XML
        $xmlString = '<?xml version="1.0"?>' . PHP_EOL;

        $xmlString .= '<mail errors="0" charset="' . $this->getHeaderEncoding() . '">' . PHP_EOL;

        if (isset($headers[self::HEADER_FROM])) {
            $xmlString .= $this->extractSingle($headers, self::HEADER_FROM);
        }
        if (isset($headers[self::HEADER_REPLY_TO])) {
            $xmlString .= $this->extractSingle($headers, self::HEADER_REPLY_TO);
        }
        if (isset($headers[self::HEADER_RETURN_PATH])) {
            $xmlString .= $this->extractSingle($headers, self::HEADER_RETURN_PATH);
        }
        if (isset($headers[self::HEADER_TO])) {
            $xmlString .= $this->extractList($headers, self::HEADER_TO);
        }
        if (isset($headers[self::HEADER_CC])) {
            $xmlString .= $this->extractList($headers, self::HEADER_CC);
        }
        if (isset($headers[self::HEADER_BCC])) {
            $xmlString .= $this->extractList($headers, self::HEADER_BCC);
        }
        if (isset($headers[self::HEADER_DISPOSITION_NOTIFICATION_TO])) {
            $xmlString .= $this->extractSingle($headers, self::HEADER_DISPOSITION_NOTIFICATION_TO);
        }
        $subject = $this->getDecodedSubject();
        if ($subject) {
            $xmlString .= "\t" . '<subject>' . htmlspecialchars($subject) . '</subject>' . PHP_EOL;
        }

        $xmlString .= "\t" . '<bodyHtml charset="UTF-8">' . $this->getBody() . '</bodyHtml>' . PHP_EOL;


        // attachments
        if (count($this->attachments)) {
            $xmlString .= "\t" . '<files_list>' . PHP_EOL;
            foreach ($this->attachments as $attachment) {
                if (is_array($attachment)) {
                    $filepath = (array_key_exists('path', $attachment)) ? $attachment['path'] : null;
                    $filename = (array_key_exists('name', $attachment)) ? $attachment['name'] : null;
                } else {
                    $filepath = $attachment;
                    $filename = pathinfo($filepath)['basename'];
                }
                if (is_file($filepath)) {
                    copy($filepath, $storage_path . $mailDirectory . '/' . $filename);
                    // Escape: a filename containing & or < produces invalid XML, which then
                    // fails to parse on the Sender side and silently loses the message.
                    $xmlString .= "\t\t" . '<file>' . htmlspecialchars((string)$filename) . '</file>' . PHP_EOL;
                }
            }
            $xmlString .= "\t" . '</files_list>' . PHP_EOL;
        }

        $xmlString .= '</mail>' . PHP_EOL;

        // create xml file
        $xmlFile = fopen($storage_path . $mailDirectory . '/mail.xml', 'w');
        if ($xmlFile) {
            if (fwrite($xmlFile, $xmlString)) {
                fclose($xmlFile);
                return true;
            }

            fclose($xmlFile);
            rmdir($storage_path . $mailDirectory);
            throw new Exception("Failed to write XML file.", self::STATUS_FAILED_XML_FILE_NO_WRITTEN);
        }

        rmdir($storage_path . $mailDirectory);
        throw new Exception("Failed to create XML file.", self::STATUS_FAILED_XML_FILE_CREATION);
    }

    /**
     * create a storage folder for this e-mail, as a subfolder of given path
     * @param string $path
     * @return bool|string
     */
    private function createMailDirectory(string $path)
    {
        $mailDirectory = uniqid(gethostname() . '_', true);
        // Standard concurrency-tolerant guard: fail only when mkdir() failed AND the
        // directory still does not exist. The previous condition was inverted and
        // reported success on a genuinely failed creation, masking the real error.
        if (!mkdir($concurrentDirectory = $path . $mailDirectory, 0777, true) && !is_dir($concurrentDirectory)) {
            return false;
        }
        return $mailDirectory;
    }

    /**
     * @param $value
     * @param $fieldname
     * @return string
     */
    private function extractSingle($value, $fieldname)
    {
        $value = $value[$fieldname][0];
        $xmlString = "\t";

        preg_match('#(.*)\s\s*<(.*)>#', $value, $result);
        if ($result) {
            $result[1] = iconv_mime_decode($result[1], 0, 'UTF-8');
            $result[1] = htmlspecialchars($result[1]);
            $xmlString .= '<' . strtolower($fieldname) . '><name>' . trim($result[1]) . '</name><mail>' . htmlspecialchars(trim($result[2])) . '</mail></' . strtolower($fieldname) . '>';
        } else {
            $xmlString .= '<' . strtolower($fieldname) . '><mail>' . htmlspecialchars(trim($value)) . '</mail></' . strtolower($fieldname) . '>';
        }

        return $xmlString . PHP_EOL;
    }

    private function extractList($array, $fieldname)
    {
        $xmlString = "\t<" . strtolower($fieldname) . '_list>' . PHP_EOL;
        $tmpString = '';

        foreach ($array[$fieldname] as $key => $value) {
            if (is_numeric($key)) {
                $tmpString .= "\t\t";
                preg_match('#(.*)\s\s*<(.*)>#', $value, $result);
                if ($result) {
                    $result[1] = iconv_mime_decode($result[1], 0, 'UTF-8');
                    $result[1] = htmlspecialchars($result[1]);
                    $tmpString .= '<' . strtolower($fieldname) . '><name>' . trim($result[1]) . '</name><mail>' . htmlspecialchars(trim($result[2])) . '</mail></' . strtolower($fieldname) . '>';
                } else {
                    $tmpString .= '<' . strtolower($fieldname) . '><mail>' . htmlspecialchars(trim($value)) . '</mail></' . strtolower($fieldname) . '>';
                }
                $tmpString .= PHP_EOL;
            }
        }
        $xmlString .= $tmpString;
        return $xmlString . "\t</" . strtolower($fieldname) . '_list>' . PHP_EOL;
    }

    public function getDecodedSubject()
    {
        // getSubject() is null until a subject is set
        return iconv_mime_decode((string)$this->getSubject(), 0, 'UTF-8');
    }

    /**
     * Retourne le contenu du mail (pour le débug en développement)
     * @return string
     */
    public function getBody(): string
    {

        if ($this->hasATemplate()) {
            $body = $this->renderTemplate($this->getTemplatePath(), $this->getTemplateName());
        } else {
            $body = $this->replaceTags($this->getRawBody());
        }

        return $body ? htmlspecialchars($body) : '';
    }

    /**
     * @return bool
     */
    protected function hasATemplate(): bool
    {
        $templatePath = $this->getTemplatePath();
        $templateName = $this->getTemplateName();

        return isset($templatePath, $templateName) && is_file($templatePath . '/' . $templateName);
    }

    public function getTemplatePath()
    {
        return $this->_templatePath;
    }

    public function getTemplateName()
    {
        return $this->_templateName;
    }

    public function renderTemplate($templatePath, $templateName)
    {
        $templateContent = file_get_contents($templatePath . '/' . $templateName);

        if (!$templateContent) {
            return null;
        }
        return $this->replaceTags($templateContent);
    }

    /**
     * Replaces the tags of the HTML body: the text tags (names, addresses, title… @see Episciences_Mail_Tags::TEXT_TAGS)
     * are escaped for the body decoded by Episciences_Mail_Sender::send() (@see HtmlBody::escapeForDecodedHtmlBody())
     * @param $text
     * @return mixed
     */
    public function replaceTags($text)
    {
        return $this->renderTags($text, HtmlBody::escapeTextTagsForDecodedHtmlBody($this->getTags()));
    }

    /**
     * @param string|false|null $text
     * @param array<string, mixed> $tags
     * @return string|false|null
     */
    private function renderTags($text, array $tags)
    {
        if ($text){
            // a template customised by the journal is already HTML: its line breaks are not converted
            $text = HtmlBody::render((string)$text, $tags);
            $text = $this->cleanRemainingTags($text);
        }

        return $text;
    }

    public function getTags()
    {
        return $this->tags;
    }

    /**
     * Suppression des tags non remplacés
     * @param $text
     * @return mixed
     */
    public function cleanRemainingTags($text)
    {
        return preg_replace('/%%[[:alnum:]_]+%%/', "", $text);
    }

    public function getRawBody()
    {
        if (isset($this->_rawBody)) {
            return $this->_rawBody;
        }

        return null;
    }

    public function setRawBody($body)
    {
        $this->_rawBody = $body;
    }

    /**
     * log mail to database
     * @param int $rvId
     * @return string
     * @throws Zend_Db_Adapter_Exception
     * @noinspection ForgottenDebugOutputInspection
     */
    private function log(int $rvId = RVID)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        $headers = $this->getHeaders();

        // FROM
        $keys = array_flip(array_filter(array_keys($headers[self::HEADER_FROM]), static function ($k) {
            return is_int($k);
        }));
        $from = implode(';', array_intersect_key($headers[self::HEADER_FROM], $keys));

        // REPLYTO
        $keys = array_flip(array_filter(array_keys($headers[self::HEADER_REPLY_TO]), static function ($k) {
            return is_int($k);
        }));
        $replyto = implode(';', array_intersect_key($headers[self::HEADER_REPLY_TO], $keys));

        // TO
        $keys = array_flip(array_filter(array_keys($headers[self::HEADER_TO]), static function ($k) {
            return is_int($k);
        }));
        $to = implode(';', array_intersect_key($headers[self::HEADER_TO], $keys));

        // CC
        if (array_key_exists(self::HEADER_CC, $headers) && $headers[self::HEADER_CC]) {
            $keys = array_flip(array_filter(array_keys($headers[self::HEADER_CC]), static function ($k) {
                return is_int($k);
            }));
            $cc = implode(';', array_intersect_key($headers[self::HEADER_CC], $keys));
            $cc = iconv_mime_decode($cc, 0, 'UTF-8');
        } else {
            $cc = null;
        }

        // BCC
        if (array_key_exists(self::HEADER_BCC, $headers) && $headers[self::HEADER_BCC]) {
            $keys = array_flip(array_filter(array_keys($headers[self::HEADER_BCC]), static function ($k) {
                return is_int($k);
            }));
            $bcc = implode(';', array_intersect_key($headers[self::HEADER_BCC], $keys));
            $bcc = iconv_mime_decode($bcc, 0, 'UTF-8');
        } else {
            $bcc = null;
        }

        // ATTACHMENTS
        $attachments = $this->getAttachments();
        if ($attachments) {
            foreach ($attachments as &$attachment) {
                $path = (is_array($attachment)) ? $attachment['path'] : $attachment;
                $attachment = $this->getAttachmentRelativePath($path);
            }
            unset($attachment);
            $attachments = Zend_Json::encode($attachments);
        } else {
            $attachments = null;
        }

        $data = $this->buildLogData($rvId, $from, $replyto, $to, $cc, $bcc, $attachments);

        if ($db->insert(T_MAIL_LOG, $data)) {
            return $db->lastInsertId();
        }

        error_log('Logging email in db failed.');
        $message = "Database logging failed - " . Zend_Json::encode($data);
        throw new Exception($message, self::STATUS_FAILED_DB_LOG);
    }

    /**
     * Row inserted in the mail log (the body is masked, see getLoggableBody())
     * @return array<string, mixed>
     */
    private function buildLogData(int $rvId, string $from, string $replyto, string $to, ?string $cc, ?string $bcc, ?string $attachments): array
    {
        return [
            'UID' => $this->getUid(),
            'RVID' => $rvId ?: $this->getRvid(),
            'DOCID' => $this->getDocid(),
            'FROM' => iconv_mime_decode($from, 0, 'UTF-8'),
            'REPLYTO' => iconv_mime_decode($replyto, 0, 'UTF-8'),
            'TO' => iconv_mime_decode($to, 0, 'UTF-8'),
            'CC' => $cc,
            'BCC' => $bcc,
            'SUBJECT' => $this->getDecodedSubject(),
            'CONTENT' => $this->getLoggableBody(),
            'FILES' => $attachments,
            'WHEN' => new Zend_DB_Expr('NOW()')
        ];
    }

    /**
     * Body stored in the mail log: credential-bearing links and account identifiers are masked,
     * since the log is readable by journal staff. The mail actually sent is unaffected.
     */
    private function getLoggableBody(): string
    {
        $sensitiveTags = array_intersect(self::LOG_REDACTED_TAGS, array_keys($this->tags));

        if ($sensitiveTags === []) {
            return (string)$this->getDecodedBody();
        }

        $copy = clone $this;
        foreach ($sensitiveTags as $tag) {
            $copy->tags[$tag] = self::LOG_REDACTED_VALUE;
        }

        return (string)$copy->getDecodedBody();
    }

    public function getAttachments()
    {
        return $this->attachments;
    }

    public function getAttachmentRelativePath($path)
    {
        return str_replace(REVIEW_FILES_PATH, '', realpath($path));
    }

    public function getRvid()
    {
        if ($this->_rvid) {
            return $this->_rvid;
        }
        if (defined('RVID')) {
            return RVID;
        }

        return null;
    }

    public function setRvid($rvid)
    {
        $this->_rvid = $rvid;
        return $this;
    }

    public function getDocid()
    {
        return $this->_docid;
    }

    /**
     * @param $docid
     * @param int|null $paperId Permanent article id, when the caller already has it (avoids a DB lookup).
     * @return $this
     */
    public function setDocid($docid, ?int $paperId = null): self
    {
        $this->_docid = (int)$docid;

        $this->addTag(Episciences_Mail_Tags::TAG_PAPER_ID, $this->_docid);

        $resolvedPaperId = $paperId ?? $this->getPaperId();

        if ($resolvedPaperId !== null) {
            $this->addTag(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID, $resolvedPaperId);
        } else {
            // Instances can be reused across documents: never let a previous docid's
            // permanent article id leak into a mail whose resolution just failed.
            $this->removeTag(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID);
        }

        $baseurl = $this->_journalUrl;

        if ($baseurl === null && defined('RVCODE') && !empty(RVCODE)) {
            // Journal not found by the constructor: its migration status is unknown, keep its sub-domain
            $baseurl = self::processUri(['rvCode' => RVCODE]);
        }

        if ($baseurl !== null) {
            $this->addTag(Episciences_Mail_Tags::TAG_PAPER_ADMINISTRATION_URL, $baseurl . '/administratepaper/view/id/' . $this->_docid);
            $this->addTag(Episciences_Mail_Tags::TAG_PAPER_VIEW_URL, $baseurl . '/' . $this->_docid);
            $this->addTag(Episciences_Mail_Tags::TAG_PAPER_RATING_URL, $baseurl . '/paper/rating/id/' . $this->_docid);
        }

        return $this;
    }

    /**
     * Journal this mail is sent for: the paper links use the manager address of a journal
     * migrated to it, its sub-domain otherwise.
     */
    private function applyReview(Episciences_Review $review): void
    {
        $this->_journalUrl = $review->getBackEndUrl();
    }

    private function getPaperId(): ?int
    {
        if (array_key_exists($this->_docid, self::$_cache)) {
            return self::$_cache[$this->_docid];
        }

        $select = Episciences_PapersManager::partialGetQuery($this->_docid, 'PAPERID');
        $paperId = $select?->getAdapter()->fetchOne($select);
        $paperId = ($paperId !== false && $paperId !== null) ? (int)$paperId : null;

        if ($paperId === null) {
            AppRegistry::getMonoLogger()?->warning(sprintf(
                'Episciences_Mail::getPaperId() - PAPERID not found for DOCID=%d, %%%%PERMANENT_ARTICLE_ID%%%% tag left unset',
                $this->_docid
            ));
        }

        self::$_cache[$this->_docid] = $paperId;
        return $paperId;
    }

    /**
     * Clear the internal PAPERID cache.
     * Also handy for isolating static state between unit tests.
     * @return void
     */
    public static function clearCache(): void
    {
        self::$_cache = [];
    }

    public function getDecodedBody()
    {
        return htmlspecialchars_decode($this->getBody());
    }

    public function getId()
    {
        return $this->_id;
    }

    public function setId($id)
    {
        if (is_numeric($id)) {
            $this->_id = $id;
        }
        return $this;
    }

    /**
     * @param bool $viewOnly if the returned array is used for display not saving in DB
     * @return array
     */
    public function toArray($viewOnly = false)
    {
        $result = [];
        $headers = $this->getHeaders();

        foreach ($headers as $name => $header) {
            if (array_key_exists('append', $header)) {
                unset($header['append']);
            }
            if (is_array($header)) {
                foreach ($header as $k => &$v) {
                    $v = iconv_mime_decode($v, 0, 'UTF-8');
                }
                if ($name === 'Subject') {
                    $result[$name] = $this->getDecodedSubject();
                } else {
                    $result[$name] = $header;
                }
            } else {
                $result[$name] = iconv_mime_decode($header, 0, 'UTF-8');
            }
        }

        $html = new \Html2Text\Html2Text($this->getBody());

        $result['bodyText'] = $html->getText();
        if ($viewOnly) {
            // raw content: the quoted-printable encoding may split an entity between two lines, which is then not decoded
            $part = $this->getBodyHtml();
            $result['bodyHtml'] = $part instanceof Zend_Mime_Part ? htmlspecialchars_decode((string)$part->getRawContent()) : '';
        } else {
            $result['bodyHtml'] = htmlspecialchars_decode($this->getBody());
        }
        $result[Episciences_Mail_Send::ATTACHMENTS] = $this->getAttachments();
        $result['sendDate'] = $this->getSendDate();

        return $result;
    }

    public function getSendDate()
    {
        return $this->_sendDate;
    }

    public function setSendDate($date)
    {
        $this->_sendDate = $date;
        return $this;
    }

    /**
     * Retourne l'historique des mails
     * @param array $docIds
     * @param array $options
     * @param bool $isFilterInfos
     * @return array
     */

    public function getHistory(array $docIds = [], array $options = [], bool $isFilterInfos = false): array
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $this->getHistoryQuery($docIds, $options, false, $isFilterInfos);

        // limit
        if (array_key_exists('offset', $options) && array_key_exists('limit', $options)) {
            $sql->limit($options['limit'], $options['offset']);
        } else if (array_key_exists('limit', $options)) {
            $sql->limit($options['limit']);
        }

        // order
        if (array_key_exists('order', $options)) {
            if (is_array($options['order'])) {
                foreach ($options['order'] as $option => $value) {
                    $sql->order(strtoupper($value));
                }
            } else {
                $sql->order(strtoupper($options['order']));
            }
        }

        return $db->fetchAssoc($sql);
    }

    /**
     * @param array $docIds
     * @param array $options
     * @param bool $isCount
     * @param bool $isFilterInfos : search filter
     * @return Zend_Db_Select
     */
    private function getHistoryQuery(array $docIds = [], array $options = [], bool $isCount = false, bool $isFilterInfos = false): \Zend_Db_Select
    {

        $db = Zend_Db_Table_Abstract::getDefaultAdapter();

        // related to the conflicts of interest option: @see Episciences\Mail\HistoryScope
        // display the history of articles for which an explicit declaration of no conflict has been reported
        // Note that logging in with another account will override this restriction (if the connected account is affected by the conflict declaration)
        $isStrict = isset($options['strict']) && $options['strict'];

        $sql = (!$isCount) ?
            $db->select()->from(T_MAIL_LOG) :
            $db->select()->from(T_MAIL_LOG, [new Zend_Db_Expr("COUNT(*)")]);

        $sql->where('RVID = ?', $this->getRvid());

        if (!empty($docIds)) {

            $safeIds = array_map('intval', array_filter($docIds, 'is_numeric'));
            $implodedDocId = implode(',', $safeIds);
            if (!$isStrict) {
                $sql->where(sprintf('DOCID IS NULL OR DOCID IN (%s) OR UID = %s', $implodedDocId, (int)Episciences_Auth::getUid()));
            } else {
                $sql->where(sprintf('DOCID IN (%s) OR UID = %s', $implodedDocId, (int)Episciences_Auth::getUid()));
            }


        } else {
            !$isStrict ? $sql->where('DOCID IS NULL OR UID = ?', Episciences_Auth::getUid()) : $sql->where('UID = ?', Episciences_Auth::getUid());
        }

        // DataTable search
        if ($isFilterInfos && !empty($options['search'])) {
            $sql = $this->dataTableMailsSearchQuery($sql, $options['search']);
        }

        return $sql;
    }

    /**
     * @param Zend_Db_Select $select
     * @param String $word
     * @return Zend_Db_Select
     */
    private function dataTableMailsSearchQuery(Zend_Db_Select $select, string $word = ''): Zend_Db_Select
    {
        // Escape LIKE wildcards, then let the adapter quote the pattern (same placeholder for each column)
        $pattern = '%' . addcslashes($word, '%_\\') . '%';
        $where = 'SUBJECT LIKE ? OR `TO` LIKE ? OR CC LIKE ? OR BCC LIKE ? OR CONVERT(`WHEN`, CHAR) LIKE ?';
        $select->where($where, $pattern);
        return $select;
    }

    /**
     * @param array $docIds
     * @param array $options
     * @param bool $isFilterInfos
     * @return int : the number of elements
     */
    public function getCountHistory(array $docIds = [], array $options = [], bool $isFilterInfos = false): int
    {
        $select = $this->getHistoryQuery($docIds, $options, true, $isFilterInfos);
        return (int)Zend_Db_Table_Abstract::getDefaultAdapter()->fetchOne($select);
    }

    /**
     * Whether a mail log entry belongs to the history visible with the given scope
     * (same restrictions as getHistory(): journal, allowed documents, conflicts of interest)
     * @param int $id
     * @param array $docIds
     * @param array $options
     * @return bool
     */
    public function isInHistory(int $id, array $docIds = [], array $options = []): bool
    {
        if ($id <= 0) {
            return false;
        }

        $select = $this->getHistoryEntryQuery($id, $docIds, $options);
        return (int)Zend_Db_Table_Abstract::getDefaultAdapter()->fetchOne($select) > 0;
    }

    /**
     * Mail log entries of the journal listing exactly this attachment
     * @param string $relativePath attachment path relative to REVIEW_FILES_PATH, as logged (see log())
     * @param list<int>|null $docIds only the mails of these documents (indexed); null for the whole journal, whose
     *     mail log is then read entirely
     * @return list<array{id: int, docid: int|null}>
     */
    public static function findLogEntriesWithAttachment(string $relativePath, int $rvId, ?array $docIds = null): array
    {
        if ($docIds === []) {
            return [];
        }

        // The list is logged as JSON text (escaped slashes): narrow the rows on the encoded path, LIKE wildcards
        // taken literally, then compare the decoded paths
        $encoded = json_encode($relativePath); // as Zend_Json::encode() in log(), whose failure is not documented

        // Not encodable (invalid UTF-8): it cannot have been logged, and an empty pattern would match every mail
        if ($encoded === false) {
            return [];
        }

        $encodedPath = substr($encoded, 1, -1);
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $select = $db->select()
            ->from(T_MAIL_LOG, ['ID', 'DOCID', 'FILES'])
            ->where('RVID = ?', $rvId)
            ->where('FILES LIKE ?', '%' . addcslashes($encodedPath, '%_\\') . '%');

        if ($docIds !== null) {
            $select->where('DOCID IN (?)', $docIds);
        }

        $entries = [];

        foreach ($db->fetchAll($select) as $row) {
            $files = json_decode((string)$row['FILES'], true);

            if (is_array($files) && in_array($relativePath, $files, true)) {
                $entries[] = ['id' => (int)$row['ID'], 'docid' => empty($row['DOCID']) ? null : (int)$row['DOCID']];
            }
        }

        return $entries;
    }

    /**
     * @param int $id
     * @param array $docIds
     * @param array $options
     * @return Zend_Db_Select
     */
    private function getHistoryEntryQuery(int $id, array $docIds = [], array $options = []): Zend_Db_Select
    {
        return $this->getHistoryQuery($docIds, $options, true)->where('ID = ?', $id);
    }

    /**
     * @param $id
     * @return $this|null
     * @throws Zend_Mail_Exception
     */
    public function find($id)
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        $sql = $db->select()->from(T_MAIL_LOG)->where('ID = ?', $id);
        $data = $db->fetchRow($sql);

        if ($data) {

            $recipients = explode(';', $data['TO']);
            foreach ($recipients as $recipient) {
                $tmp = explode(' ', $recipient);
                $mail = array_pop($tmp);
                $name = (count($tmp)) ? implode(' ', $tmp) : null;
                $this->addTo($mail, $name);
            }

            if ($data['CC']) {
                $recipients = explode(';', $data['CC']);
                foreach ($recipients as $recipient) {
                    $tmp = explode(' ', $recipient);
                    $mail = array_pop($tmp);
                    $name = (count($tmp)) ? implode(' ', $tmp) : null;
                    $this->addCc($mail, $name);
                }
            }

            if ($data['BCC']) {
                $recipients = explode(';', $data['BCC']);
                foreach ($recipients as $recipient) {
                    $tmp = explode(' ', $recipient);
                    $mail = array_pop($tmp);
                    $this->addBcc($mail);
                }
            }

            if ($data['FROM']) {
                $tmp = explode(' ', $data['FROM']);
                $mail = array_pop($tmp);
                $name = (count($tmp)) ? implode(' ', $tmp) : null;
                $this->setFrom($mail, $name);
            }

            if ($data['REPLYTO']) {
                $tmp = explode(' ', $data['REPLYTO']);
                $mail = array_pop($tmp);
                $name = (count($tmp)) ? implode(' ', $tmp) : null;
                $this->setReplyTo($mail, $name);
            }

            if (isset($data['FILES'])) {
                $attachments = json_decode($data['FILES'], true);
                foreach ($attachments as $attachment) {
                    $this->addAttachedFile(REVIEW_FILES_PATH . $attachment);
                }
            }

            $this->setSubject($data['SUBJECT']);
            $this->setBodyHtml($data['CONTENT']);
            $this->setSendDate($data['WHEN']);
            return $this;

        }

        return null;
    }

    public function addTo($email, $name = '')
    {
        // Keep Zend_Mail's fluent contract: always return $this so chaining works,
        // and skip empty addresses instead of returning false mid-chain.
        if (!empty($email)) {
            parent::addTo($email, $name);
        }
        return $this;
    }

    public function addCc($email, $name = '')
    {
        if (!empty($email)) {
            parent::addCc($email, $name);
        }
        return $this;
    }

    public function addBcc($email)
    {
        if (!empty($email)) {
            parent::addBcc($email);
        }
        return $this;
    }

    /**
     * Ajout d'une pièce jointe
     * @param $attachment string
     * $attachment peut être soit un string (chemin du fichier),
     * soit un array : ['name'=>$name, 'path'=>$path]
     */
    public function addAttachedFile(string $attachment): void
    {
        $this->attachments[] = $attachment;
    }

    /**
     * Value of a tag in the subject only, to be added before setSubject(): it replaces the value of the tag in the
     * subject, not in the HTML body.
     */
    public function addSubjectTag(string $name, string $value): void
    {
        $this->subjectTags[$name] = $value;
    }

    /**
     * The subject is plain text, escaped once when the mail is written and decoded once by
     * Episciences_Mail_Sender::send(): it gets the raw values of the tags, not those escaped for the HTML body
     */
    public function setSubject($subject = '', $charset = null, $encoding = Zend_Mime::ENCODING_QUOTEDPRINTABLE): void
    {
        $subject = $this->renderTags($subject, array_merge($this->getTags(), $this->subjectTags));
        parent::setSubject($subject);
    }

    /**
     * Delete all mail history of a paper
     * @return bool
     */
    public function deleteByDocid()
    {
        return Episciences_Mail_LogManager::deleteByDocid($this->getDocid());
    }

    public function clearTags()
    {
        $this->tags = [];
    }

    public function setTemplate($templatePath, $templateName): Episciences_Mail
    {
        $this->_templatePath = $templatePath;
        $this->_templateName = $templateName;

        $templateKey = Episciences_Mail_TemplatesManager::baseKey(str_replace(Episciences_Mail_Send::TEMPLATE_EXTENSION, '', $templateName));

        if (in_array($templateKey, Episciences_Mail_TemplatesManager::AUTOMATIC_TEMPLATES, true)) {

            $this->setIsAutomatic(true);

            foreach (Episciences_Mail_Tags::SENDER_TAGS as $tag) {
                $this->removeTag($tag);
            }
        }

        return $this;
    }

    /**
     * @return bool
     */
    public function isAutomatic(): bool
    {
        return $this->_isAutomatic;
    }

    /**
     * Fixed: RT #160301:
     *    the tags [%%SENDER_FULL_NAME%%, %%SENDER_SCREEN_NAME%%, %%SENDER_EMAIL%%, %%SENDER_FIRST_NAME%%', %%SENDER_LAST_NAME%% ]
     *    concerning the user of the action are filled with the data of the user connected at the time of the action.
     *    Making these variables available in the automatic mails poses a real problem: they are filled with the data of the mail recipient.
     *    So, from now on, the tags mentioned above will no longer be available in the automatic mail templates.
     * @param string $tag
     * @return void
     */
    private function removeTag(string $tag): void
    {

        if (array_key_exists($tag, $this->getTags())) {
            unset($this->tags[$tag]);
        }

    }

    /**
     * @param bool $isAutomatic
     */
    public function setIsAutomatic(bool $isAutomatic): void
    {
        $this->_isAutomatic = $isAutomatic;
    }

    public function getUid(): ?int
    {
        return $this->uid;
    }

    public function setUid(int $uid = null): self
    {
        $this->uid = $uid;
        return $this;
    }


}
