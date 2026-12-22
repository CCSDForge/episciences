<?php
/**
 * Episciences automatic reminders
 */


define('DEFAULT_ENV', 'development');
define('APPLICATION_PATH', __DIR__ . '/../application');
define('SCRIPT_NAME', pathinfo($_SERVER['PHP_SELF'], PATHINFO_FILENAME));

$localopts = [
    'date=s' => 'Fetch reminders for the specified date (default date is today)',
    'rvcode=s' => 'Fetch reminders for the specified journal (default: all)'
];

if (file_exists(__DIR__ . "/loadHeader.php")) {
    require_once __DIR__ . '/loadHeader.php';
} else {
    require_once 'loadHeader.php';
}

/**
 * display messages
 * @param $msg
 * @param string $color
 * @param bool $localDebug
 * @param bool $logInFile
 */
function displayMessage($msg, string $color = 'default', bool $localDebug = false, bool $logInFile = true): void
{

    if (!$msg) {
        return;
    }

    $coloredMsg = $localDebug ? formatColored($msg, $color) . PHP_EOL : '';
    echo $coloredMsg;

    if ($logInFile) {
        file_put_contents(buildLogFilePath(), $msg . PHP_EOL, FILE_APPEND);
    }
}

/**
 * Build the log file path for the current script/environment
 */

function buildLogFilePath(string $dirName = '/tmp'): string
{
    $normalizedDirName = rtrim($dirName, DIRECTORY_SEPARATOR);
    $logFileName = SCRIPT_NAME . '_' . APPLICATION_ENV . '.log';
    return DIRECTORY_SEPARATOR . $normalizedDirName . DIRECTORY_SEPARATOR . $logFileName;
}

/**
 * Wrap a message with bash color codes.
 */
function formatColored(string $msg, string $color): string
{
    $colors = Episciences_Tools::$bashColors;
    $start = $colors[$color] ?? $colors['default'];
    return $start . $msg . $colors['default'];
}


// Autoloader
require_once('Zend/Loader/Autoloader.php');
$autoloader = Zend_Loader_Autoloader::getInstance();
$autoloader->setFallbackAutoloader(true);


$db = Zend_Db_Table_Abstract::getDefaultAdapter();


// init translator (locale detected from the environment)
try {
    $translator = \Episciences\Translation\TranslatorFactory::create(PATH_TRANSLATION, null, 'auto');

    Zend_Registry::set('Zend_Translate', $translator);
    Zend_Registry::set('Zend_Locale', new Zend_Locale($translator->getLocale()));
    Zend_Registry::set('metadataSources', Episciences_Paper_MetaDataSourcesManager::all(false));

    $date = new Zend_Date();

    displayMessage(PHP_EOL . PHP_EOL, 'default', true);
    displayMessage("********* Starting reminders script ***********", 'bold', true);
    displayMessage("********* " . $date . " ***********" . PHP_EOL, 'default', true);

    if (!isset($opts->rvcode)) {
        die('ERROR: MISSING RVCODE' . PHP_EOL);
    }

    defineJournalConstants($opts->rvcode);

// fetch reminders
    $sql = $db->select()->from(T_MAIL_REMINDERS)->order('RVID')->order('TYPE');
    $isDebug = isset($opts->debug);

    if ($isDebug) {
        displayMessage('SQL REQUEST: ');
        displayMessage($sql . PHP_EOL);
    }

    $reviews = Episciences_ReviewsManager::getList(['is' => ['code' => $opts->rvcode]]);

    if (empty($reviews)) {
        die(sprintf('Oops! Journal %s Not Found' . PHP_EOL, $opts->rvcode));
    }

    $remindersData = Episciences_Mail_Reminder::sortByRecipientPriority($db->fetchAll($sql));

    // loop through each journal
    foreach ($reviews as $review) {


        $rvCode = $review->getCode();
        $rvId = $review->getRvid();
        $status = $review->getStatus();

        if (empty($status)) {
            displayMessage($rvCode . ': NOT ACTIVATED ( STATUS = ' . $status . ' )', 'red', true);
            continue;
        }

        // update translator with journal translations
        $journalTranslationPath = $review->getTranslationsPath();
        if (is_readable($journalTranslationPath)) {
            echo PHP_EOL;
            displayMessage("Loading journal translations from: " . $journalTranslationPath, 'default', true);
            Zend_Registry::get('Zend_Translate')->addTranslation($journalTranslationPath);
        } else {
            displayMessage("Cannot read journal translations from: " . $journalTranslationPath . PHP_EOL, 'default', true);
        }

        displayMessage("Checking reminders for " . Episciences_Tools::$bashColors['bold'] . $rvCode . Episciences_Tools::$bashColors['default'] . PHP_EOL, 'default', true);

        displayMessage('Details: ', 'bold', true);

        // journal settings
        $website = new Ccsd_Website_Common($review->getRvid(), ['sidField' => 'SID']);
        $review->loadSettings();
        // reminders already sent in this journal (key => recipient role), @see Episciences_Mail_Reminder::getDeduplicationKey()
        $sentKeys = [];

        $languages = $website->getLanguages();
        if (empty($languages)) {
            displayMessage($rvCode . ': EMPTY WEBSITE LANGUAGES', 'red', true);
            continue;
        }

        Zend_Registry::set('languages', $languages);

        // loop through reminders
        foreach ($remindersData as $index => $data) {

            if ((int)$data['RVID'] !== $review->getRvid()) {
                continue;
            }

            $reminder = new Episciences_Mail_Reminder($data);
            $reminder->loadTranslations();

            displayMessage(PHP_EOL . PHP_EOL . '- ' . $reminder->getName(), 'default', true);

            // Sauf les relances de relecture dépendent du paramètre "rating_deadline"
            $ratingReminders = [Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE, Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE];

            if (in_array($reminder->getType(), $ratingReminders, false)) {
                $reminder->setDeadline($review->getSetting('rating_deadline'));
            }

            $reminder->loadRecipients($isDebug, $opts->date);
            $recipients = $reminder->getRecipients();

            displayMessage(' > ' . count($recipients) . ' mails', 'default', true);

            if (empty($recipients)) {
                unset($remindersData[$index]);
                continue;
            }

            $origin = !$opts->date ? new DateTime("now") : date_create($opts->date);
            $origin->setTime(0, 0); // otherwise, the number of days before the review deadline was calculated incorrectly (one day difference).

            // papers loaded once per reminder: several recipients (editors, chief editors, secretaries) share the same paper
            $papers = [];

            foreach ($recipients as $recipient) {

                $deduplicationKey = Episciences_Mail_Reminder::getDeduplicationKey(
                    (int)$reminder->getType(), (string)$reminder->getRecipient(), $recipient
                );
                if (Episciences_Mail_Reminder::isAlreadySentThroughAnotherRole(
                    $sentKeys, $deduplicationKey, (string)$reminder->getRecipient()
                )) {
                    displayMessage('Skipped > ' . $recipient['fullname'] . ' (' . $recipient['uid'] . ') already received this reminder through another role', 'default', true);
                    continue;
                }

                // names, username, addresses and title: escaped for the HTML body, raw in the subject
                $recipient = Episciences_Mail_Reminder::escapeRecipientTags($recipient);

                $tags = (array_key_exists('tags', $recipient)) ? $recipient['tags'] : [];
                $paper = null;

                $mail = new Episciences_Mail('UTF-8', $rvCode);
                if (isset($tags['%%ARTICLE_ID%%'])) {
                    $docId = (int)$tags['%%ARTICLE_ID%%'];
                    $paper = $papers[$docId] ??= Episciences_PapersManager::get($docId);
                    $mail->setDocid($paper->getDocid(), $paper->getPaperid());
                    displayMessage('DOCID > #' . $paper->getDocid(), 'default', true);
                }

                $mail->setFrom($rvCode . '@' . DOMAIN, $rvCode);
                $mail->setRvid($review->getRvid());
                $mail->addTag(Episciences_Mail_Tags::TAG_REVIEW_CODE, $review->getMailDisplayCode());
                $mail->addTag(Episciences_Mail_Tags::TAG_REVIEW_NAME, $review->getName());

                if (isset($recipient['deadline'])) {

                    displayMessage('Deadline: ' . date('Y-m-d', strtotime($recipient['deadline'])), 'default', true);

                    $target = date_create($recipient['deadline']);
                    $target->setTime(0, 0);
                    $interval = $origin->diff($target, true)->format('%a'); // in days

                    $mail->addTag(Episciences_Mail_Tags::TAG_REMINDER_DELAY, $interval);
                }

                // offered by the reminder templates; addTo() does not set it (only setTo() does).
                // Escaped for the HTML body only: addTo() and the subject get the raw address
                $mail->addTag(
                    Episciences_Mail_Tags::TAG_RECIPIENT_EMAIL,
                    \Episciences\Mail\HtmlBody::escapeForDecodedHtmlBody((string)$recipient['email'])
                );
                $mail->addSubjectTag(Episciences_Mail_Tags::TAG_RECIPIENT_EMAIL, (string)$recipient['email']);

                foreach ($tags as $name => $value) {
                    $mail->addTag($name, $value);
                }

                // raw values of the tags escaped for the HTML body
                foreach ($recipient['subject_tags'] ?? [] as $name => $value) {
                    $mail->addSubjectTag($name, $value);
                }

                $mail->addTo($recipient['email'], $recipient['fullname']);

                displayMessage('Recipient > to ' . $recipient['fullname'] . ' (' . $recipient['email'] . ')', 'default', true);

                $mail->setSubject($reminder->getSubject($recipient['lang']));
                $mail->setRawBody($reminder->getBody($recipient['lang']));

                if (!$mail->writeMail($rvCode, $rvId, $isDebug)) {
                    // not marked as sent: the copy intended for another role of this person can still be sent
                    displayMessage('Failed to write the reminder to ' . $recipient['fullname'] . ' (' . $recipient['uid'] . ')', 'red', true);
                    continue;
                }

                if ($deduplicationKey !== null) {
                    $sentKeys[$deduplicationKey] = (string)$reminder->getRecipient();
                }

                $msg = "reminder sent to " . $recipient['fullname'] . ' (' . $recipient['uid'] . ')';
                if (isset($tags['%%ARTICLE_ID%%'])) {
                    $msg .= ' - #' . $tags['%%ARTICLE_ID%%'];
                }

                $msg .= ' (' . $reminder->getName() . ')';
                displayMessage($msg, 'default', $isDebug);

                $mailDetails = ['id' => $mail->getId(), 'mail' => $mail->toArray()];

                // log mail
                if (!$isDebug && $paper) {
                    $paper->log(Episciences_Paper_Logger::CODE_REMINDER_SENT, null, $mailDetails);
                }

                displayMessage('Mail details: ' . PHP_EOL . Zend_Json::encode($mailDetails), 'default', $isDebug);
            }
            unset($remindersData[$index]);

        }

        // reset default translator
        Zend_Registry::set('Zend_Translate', $translator);
    }

} catch (Exception $e) {
    error_log('APPLICATION EXCEPTION : ' . $e->getCode() . ' ' . $e->getMessage());
    displayMessage('APPLICATION EXCEPTION : ' . $e->getCode() . ' ' . $e->getMessage(), 'red', true);
}
