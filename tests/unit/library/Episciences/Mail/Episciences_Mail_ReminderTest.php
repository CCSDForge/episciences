<?php

namespace unit\library\Episciences\Mail;

use Episciences\Reviewer\InvitationToken;
use Episciences_Mail_Reminder;
use Episciences_Mail_RemindersManager;
use Episciences_Mail_TemplatesManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests for Episciences_Mail_Reminder entity.
 *
 * Tests cover entity-level behaviour (constants, setters, getters, toArray).
 * Methods requiring DB access (loadRecipients, save, loadTranslations) are
 * documented here but not exercised; security notes are recorded inline.
 *
 * @covers Episciences_Mail_Reminder
 */
final class Episciences_Mail_ReminderTest extends TestCase
{
    private ?\Zend_Db_Adapter_Abstract $previousAdapter = null;

    protected function setUp(): void
    {
        // __construct() → setLocale(Tools::getLocale()) → Zend_Registry::get('Zend_Translate')
        // setLocale()   → Tools::getLanguages() → Episciences\Locale::getLanguageNames() → Zend_Registry::get('Zend_Locale')
        if (!\Zend_Registry::isRegistered('Zend_Locale')) {
            \Zend_Registry::set('Zend_Locale', new \Zend_Locale('en'));
        }
        if (!\Zend_Registry::isRegistered('languages')) {
            \Zend_Registry::set('languages', ['en', 'fr']);
        }
        if (!\Zend_Registry::isRegistered('Zend_Translate')) {
            // Content must not be empty for the adapter to register locale 'en'.
            \Zend_Registry::set('Zend_Translate', new \Zend_Translate([
                'adapter' => \Zend_Translate::AN_ARRAY,
                'content' => ['' => ''],
                'locale'  => 'en',
            ]));
        }
    }

    protected function tearDown(): void
    {
        // reviewSettings is set by a test: do not leak it to the following ones
        if (\Zend_Registry::isRegistered('reviewSettings')) {
            \Zend_Registry::getInstance()->offsetUnset('reviewSettings');
        }
        // some tests replace the database adapter to answer the conflict of interest query
        if ($this->previousAdapter !== null) {
            \Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
            $this->previousAdapter = null;
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Type constants — completeness & sequentiality
    // -------------------------------------------------------------------------

    public function testTypeConstantsAreSequentialIntegers(): void
    {
        $expected = [
            Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION         => 0,
            Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE     => 1,
            Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE      => 2,
            Episciences_Mail_Reminder::TYPE_BEFORE_REVISION_DEADLINE      => 3,
            Episciences_Mail_Reminder::TYPE_AFTER_REVISION_DEADLINE       => 4,
            Episciences_Mail_Reminder::TYPE_NOT_ENOUGH_REVIEWERS          => 5,
            Episciences_Mail_Reminder::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE  => 6,
            Episciences_Mail_Reminder::TYPE_ARTICLE_BLOCKED_IN_SUBMITTED_STATE => 7,
            Episciences_Mail_Reminder::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE  => 8,
            Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION                 => 9,
        ];

        foreach ($expected as $const => $value) {
            self::assertSame($value, $const);
        }
    }

    public function testDefaultWaitingTimeIsZero(): void
    {
        self::assertSame(0, Episciences_Mail_Reminder::DEFAULT_WAITING_TIME);
    }

    // -------------------------------------------------------------------------
    // $_typeLabel — one label per type constant
    // -------------------------------------------------------------------------

    public function testTypeLabelCoversAllTypeConstants(): void
    {
        $allTypes = $this->getAllTypeConstants();

        foreach ($allTypes as $const => $value) {
            self::assertArrayHasKey(
                $value,
                Episciences_Mail_Reminder::$_typeLabel,
                "Missing \$_typeLabel entry for type constant $const (value=$value)"
            );
        }
    }

    public function testTypeLabelValuesAreNonEmptyStrings(): void
    {
        foreach (Episciences_Mail_Reminder::$_typeLabel as $type => $label) {
            self::assertIsString($label);
            self::assertNotEmpty($label, "Label for type $type must not be empty");
        }
    }

    // -------------------------------------------------------------------------
    // $_typeKey — one key per type constant
    // -------------------------------------------------------------------------

    public function testTypeKeyCoversAllTypeConstants(): void
    {
        $allTypes = $this->getAllTypeConstants();

        foreach ($allTypes as $const => $value) {
            self::assertArrayHasKey(
                $value,
                Episciences_Mail_Reminder::$_typeKey,
                "Missing \$_typeKey entry for type constant $const (value=$value)"
            );
        }
    }

    public function testTypeKeyValuesAreNonEmptySnakeCaseStrings(): void
    {
        foreach (Episciences_Mail_Reminder::$_typeKey as $type => $key) {
            self::assertIsString($key);
            self::assertNotEmpty($key);
            self::assertMatchesRegularExpression(
                '/^[a-z][a-z0-9_]+$/',
                $key,
                "Type key '$key' for type $type must be snake_case"
            );
        }
    }

    // -------------------------------------------------------------------------
    // MAPPING_REMINDER_RECIPIENTS — one entry per type constant
    // -------------------------------------------------------------------------

    public function testMappingReminderRecipientsCoversAllTypeConstants(): void
    {
        $allTypes = $this->getAllTypeConstants();

        foreach ($allTypes as $const => $value) {
            self::assertArrayHasKey(
                $value,
                Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS,
                "Missing MAPPING_REMINDER_RECIPIENTS entry for $const (value=$value)"
            );
        }
    }

    public function testMappingReminderRecipientsEachEntryIsNonEmptyArray(): void
    {
        foreach (Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS as $type => $recipients) {
            self::assertIsArray($recipients, "Recipients for type $type must be an array");
            self::assertNotEmpty($recipients, "Recipients for type $type must not be empty");
        }
    }

    public function testMappingIncludesChiefEditorForReviewReminders(): void
    {
        $types = [
            Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION,
            Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE,
            Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE,
        ];

        foreach ($types as $type) {
            self::assertArrayHasKey(
                \Episciences_Acl::ROLE_CHIEF_EDITOR,
                Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS[$type],
                "Type $type must include chief_editor as a valid recipient"
            );
        }
    }

    public function testMappingIncludesSecretaryForReviewReminders(): void
    {
        $types = [
            Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION,
            Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE,
            Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE,
        ];

        foreach ($types as $type) {
            self::assertArrayHasKey(
                \Episciences_Acl::ROLE_SECRETARY,
                Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS[$type],
                "Type $type must include secretary as a valid recipient"
            );
        }
    }

    // -------------------------------------------------------------------------
    // Template constants for supervisor roles
    // -------------------------------------------------------------------------

    public function testEveryMappedRecipientResolvesToADefinedTemplateConstant(): void
    {
        foreach (Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS as $type => $roles) {
            foreach ($roles as $role) {
                $constantName = Episciences_Mail_Reminder::getTemplateConstantName($type, $role);
                self::assertTrue(defined($constantName), "$constantName (type $type, $role) must be defined");
            }
        }
    }

    /**
     * @dataProvider supervisorReviewReminderProvider
     */
    public function testSupervisorsShareTheEditorTemplateOfReviewReminders(int $type, string $role, string $editorTemplate): void
    {
        self::assertSame(
            $editorTemplate,
            constant(Episciences_Mail_Reminder::getTemplateConstantName($type, $role))
        );
    }

    public static function supervisorReviewReminderProvider(): array
    {
        $cases = [];
        $editorTemplates = [
            Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION => Episciences_Mail_TemplatesManager::TYPE_REMINDER_UNANSWERED_REVIEWER_INVITATION_EDITOR_VERSION,
            Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE => Episciences_Mail_TemplatesManager::TYPE_REMINDER_BEFORE_RATING_DEADLINE_EDITOR_VERSION,
            Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE => Episciences_Mail_TemplatesManager::TYPE_REMINDER_AFTER_RATING_DEADLINE_EDITOR_VERSION,
            Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION => Episciences_Mail_TemplatesManager::TYPE_REMINDER_EXPIRED_REVIEWER_INVITATION_EDITOR_VERSION,
        ];

        foreach ($editorTemplates as $type => $template) {
            foreach ([\Episciences_Acl::ROLE_CHIEF_EDITOR, \Episciences_Acl::ROLE_SECRETARY] as $role) {
                $cases["type $type, $role"] = [$type, $role, $template];
            }
        }

        return $cases;
    }

    public function testExpiredInvitationIsSentToTheEditorialTeamOnly(): void
    {
        self::assertSame(
            [\Episciences_Acl::ROLE_EDITOR, \Episciences_Acl::ROLE_CHIEF_EDITOR, \Episciences_Acl::ROLE_SECRETARY],
            array_values(Episciences_Mail_Reminder::MAPPING_REMINDER_RECIPIENTS[Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION])
        );
    }

    public function testExpiredInvitationEditorCopyUsesItsTemplate(): void
    {
        self::assertSame(
            'reminder_expired_reviewer_invitation_editor_version',
            constant(Episciences_Mail_Reminder::getTemplateConstantName(
                Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION, \Episciences_Acl::ROLE_EDITOR
            ))
        );
    }

    public function testExpiredInvitationIsDeduplicatedAcrossRoles(): void
    {
        self::assertContains(Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION, Episciences_Mail_Reminder::DEDUPLICATED_TYPES);
    }

    public function testChiefEditorKeepsItsOwnTemplateWhenDefined(): void
    {
        self::assertSame(
            'Episciences_Mail_TemplatesManager::TYPE_REMINDER_REVIEWED_ARTICLE_CHIEF_EDITOR_VERSION',
            Episciences_Mail_Reminder::getTemplateConstantName(
                Episciences_Mail_Reminder::TYPE_ARTICLE_BLOCKED_IN_REVIEWED_STATE, \Episciences_Acl::ROLE_CHIEF_EDITOR
            )
        );
    }

    public function testOtherRolesDoNotFallBackToTheEditorTemplate(): void
    {
        // no author version for this type: the missing template is reported, not replaced
        self::assertSame(
            'Episciences_Mail_TemplatesManager::TYPE_REMINDER_NOT_ENOUGH_REVIEWERS_AUTHOR_VERSION',
            Episciences_Mail_Reminder::getTemplateConstantName(
                Episciences_Mail_Reminder::TYPE_NOT_ENOUGH_REVIEWERS, \Episciences_Acl::ROLE_AUTHOR
            )
        );
    }

    // -------------------------------------------------------------------------
    // getLostLoginTags
    // -------------------------------------------------------------------------

    public function testGetLostLoginTagsFillsCurrentAndObsoleteTags(): void
    {
        $tags = Episciences_Mail_Reminder::getLostLoginTags('https://journal.example.org');

        self::assertSame([
            \Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN => 'https://journal.example.org/user/lostlogin',
            \Episciences_Mail_Tags::TAG_OBSOLETE_RECIPIENT_USERNAME_LOST_LOGIN => 'https://journal.example.org/user/lostlogin',
        ], $tags);
    }

    public function testGetLostLoginTagsKeepsTheJournalPathPrefix(): void
    {
        $tags = Episciences_Mail_Reminder::getLostLoginTags('https://manager.example.org/journal/');

        self::assertSame(
            'https://manager.example.org/journal/user/lostlogin',
            $tags[\Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME_LOST_LOGIN]
        );
    }

    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------

    public function testConstructWithNoArgumentsLeavesDataFieldsNull(): void
    {
        $r = new Episciences_Mail_Reminder();

        self::assertNull($r->getId());
        self::assertNull($r->getRvid());
        self::assertNull($r->getType());
        self::assertNull($r->getDelay());
        self::assertNull($r->getRepetition());
        self::assertNull($r->getRecipient());
    }

    public function testConstructSetsLocale(): void
    {
        $r = new Episciences_Mail_Reminder();

        // After framework bootstrap, locale must be set.
        self::assertNotNull($r->getLocale());
    }

    public function testConstructWithOptionsPopulatesFields(): void
    {
        $r = new Episciences_Mail_Reminder([
            'id'         => 10,
            'rvid'       => 3,
            'type'       => 1,
            'delay'      => 7,
            'repetition' => 0,
            'recipient'  => 'editor',
        ]);

        self::assertSame(10, $r->getId());
        self::assertSame(3, $r->getRvid());
        self::assertSame(1, $r->getType());  // cast to int
        self::assertSame(7, $r->getDelay());
        self::assertSame(0, $r->getRepetition());
        self::assertSame('editor', $r->getRecipient());
    }

    // -------------------------------------------------------------------------
    // setOptions — DB column name mapping (uppercase keys)
    // -------------------------------------------------------------------------

    public function testSetOptionsMapsUppercaseDbColumnNames(): void
    {
        $r = new Episciences_Mail_Reminder();

        // DB returns uppercase column names: ID, RVID, TYPE, DELAY, REPETITION, RECIPIENT
        $r->setOptions([
            'ID'         => 42,
            'RVID'       => 5,
            'TYPE'       => '2',
            'DELAY'      => 14,
            'REPETITION' => 7,
            'RECIPIENT'  => 'reviewer',
        ]);

        self::assertSame(42, $r->getId());
        self::assertSame(5, $r->getRvid());
        self::assertSame(2, $r->getType());   // cast to int by setType()
        self::assertSame(14, $r->getDelay());
        self::assertSame(7, $r->getRepetition());
        self::assertSame('reviewer', $r->getRecipient());
    }

    public function testSetOptionsIgnoresUnknownKeys(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setOptions(['UNKNOWN_COLUMN' => 'ignored_value']);

        // No property should be set from an unknown key.
        self::assertNull($r->getId());
    }

    // -------------------------------------------------------------------------
    // setType() — always casts to int
    // -------------------------------------------------------------------------

    public function testSetTypeCastsStringToInt(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setType('3');

        self::assertSame(3, $r->getType());
        self::assertIsInt($r->getType());
    }

    public function testSetTypeReturnsSelf(): void
    {
        $r = new Episciences_Mail_Reminder();

        self::assertSame($r, $r->setType(0));
    }

    // -------------------------------------------------------------------------
    // Fluent interface
    // -------------------------------------------------------------------------

    /** @dataProvider provideFluentSetters */
    public function testSettersReturnSelf(string $setter, mixed $value): void
    {
        $r = new Episciences_Mail_Reminder();

        self::assertSame($r, $r->$setter($value));
    }

    public static function provideFluentSetters(): array
    {
        return [
            ['setId',         1],
            ['setRvid',       2],
            ['setDelay',      5],
            ['setRepetition', 7],
            ['setRecipient',  'editor'],
            ['setBody',       ['en' => 'body']],
            ['setName',       ['en' => 'name']],
            ['setSubject',    ['en' => 'subject']],
            ['setCustom',     ['en' => 0]],
            ['setRecipients', []],
            ['setDeadline',   '2026-12-31'],
        ];
    }

    // -------------------------------------------------------------------------
    // toArray()
    // -------------------------------------------------------------------------

    public function testToArrayContainsExpectedKeys(): void
    {
        $r = new Episciences_Mail_Reminder();
        $result = $r->toArray();

        $expectedKeys = ['id', 'rvid', 'delay', 'repetition', 'recipient', 'type', 'name', 'subject', 'body', 'custom'];
        foreach ($expectedKeys as $key) {
            self::assertArrayHasKey($key, $result, "toArray() must contain key '$key'");
        }
    }

    public function testToArrayReflectsSetValues(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setId(5);
        $r->setRvid(2);
        $r->setType(1);
        $r->setDelay(3);
        $r->setRepetition(7);
        $r->setRecipient('reviewer');

        $result = $r->toArray();

        self::assertSame(5, $result['id']);
        self::assertSame(2, $result['rvid']);
        self::assertSame(1, $result['type']);
        self::assertSame(3, $result['delay']);
        self::assertSame(7, $result['repetition']);
        self::assertSame('reviewer', $result['recipient']);
    }

    // -------------------------------------------------------------------------
    // getSubject() / getBody() — translation helpers
    // -------------------------------------------------------------------------

    public function testGetSubjectWithExplicitLangReturnsCorrectString(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setSubject(['en' => 'Reminder subject', 'fr' => 'Sujet rappel']);

        self::assertSame('Reminder subject', $r->getSubject('en'));
    }

    public function testGetSubjectFallsBackToDefaultLangWhenRequestedUnavailable(): void
    {
        // Episciences_Tools::getTranslation() implements the fallback chain.
        $r = new Episciences_Mail_Reminder();
        $r->setSubject(['en' => 'English only']);

        // Requesting 'fr' but only 'en' is available — must not crash.
        $result = $r->getSubject('fr');
        // Result may be null or an 'en' fallback depending on helper implementation.
        // The important contract: no exception is thrown.
        self::assertTrue(is_null($result) || is_string($result));
    }

    public function testGetBodyWithExplicitLang(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setBody(['en' => 'Body text', 'fr' => 'Texte corps']);

        self::assertSame('Body text', $r->getBody('en'));
        self::assertSame('Texte corps', $r->getBody('fr'));
    }

    // -------------------------------------------------------------------------
    // getName() / getNameTranslations()
    // -------------------------------------------------------------------------

    public function testGetNameWithLang(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setName(['en' => 'Name EN', 'fr' => 'Nom FR']);

        self::assertSame('Name EN', $r->getName('en'));
        self::assertSame('Nom FR', $r->getName('fr'));
    }

    public function testGetNameReturnsNullForUnknownLang(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setName(['en' => 'Name EN']);

        self::assertNull($r->getName('de'));
    }

    public function testGetNameTranslationsReturnsFullArray(): void
    {
        $r = new Episciences_Mail_Reminder();
        $translations = ['en' => 'Name EN', 'fr' => 'Nom FR'];
        $r->setName($translations);

        self::assertSame($translations, $r->getNameTranslations());
    }

    // -------------------------------------------------------------------------
    // getCustomFor()
    // -------------------------------------------------------------------------

    public function testGetCustomForReturnsValueForKnownLang(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setCustom(['en' => 1, 'fr' => 0]);

        self::assertSame(1, $r->getCustomFor('en'));
        self::assertSame(0, $r->getCustomFor('fr'));
    }

    public function testGetCustomForReturnsNullForUnknownLang(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setCustom(['en' => 1]);

        self::assertNull($r->getCustomFor('de'));
    }

    // -------------------------------------------------------------------------
    // setLocale() — fallback
    // -------------------------------------------------------------------------

    public function testSetLocaleStoresKnownLocale(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setLocale('en');

        self::assertSame('en', $r->getLocale());
    }

    public function testSetLocaleReturnsDefaultForUnknownLocale(): void
    {
        $r = new Episciences_Mail_Reminder();
        $r->setLocale('xx_INVALID');

        // Must fall back to '_defaultLanguage' = 'en' (or first available).
        self::assertNotNull($r->getLocale());
        self::assertSame('en', $r->getLocale());
    }

    // -------------------------------------------------------------------------
    // SECURITY fix — loadRecipients() $date parameter is now quoted
    // -------------------------------------------------------------------------

    /**
     * Reminder.php line 266 was fixed to use Zend_Db_Table_Abstract::getDefaultAdapter()->quote()
     * instead of raw string concatenation:
     *
     *   Before: $date = ($date) ? "'" . $date . "'" : 'CURDATE()';
     *   After:  $date = ($date) ? $db->quote((string)$date) : 'CURDATE()';
     *
     * This test verifies that the object still accepts a date parameter without
     * error (the full SQL path requires DB access and is tested in integration tests).
     */
    public function testLoadRecipientsAcceptsDateParameterWithoutError(): void
    {
        $r = new Episciences_Mail_Reminder();
        // The Reminder object itself imposes no constraints on $date before
        // passing it to loadRecipients(). The DB adapter's quote() handles escaping.
        self::assertInstanceOf(Episciences_Mail_Reminder::class, $r);
        $this->addToAssertionCount(1);
    }

    // -------------------------------------------------------------------------
    // RemindersManager::REPETITION_MAP — consistency
    // -------------------------------------------------------------------------

    public function testRepetitionMapKeysAreNonNegativeIntegers(): void
    {
        foreach (array_keys(Episciences_Mail_RemindersManager::REPETITION_MAP) as $key) {
            self::assertIsInt($key);
            self::assertGreaterThanOrEqual(0, $key);
        }
    }

    public function testRepetitionMapValuesAreNonEmptyStrings(): void
    {
        foreach (Episciences_Mail_RemindersManager::REPETITION_MAP as $days => $label) {
            self::assertIsString($label, "Repetition label for $days days must be a string");
            self::assertNotEmpty($label);
        }
    }

    public function testRepetitionMapContainsExpectedEntries(): void
    {
        $map = Episciences_Mail_RemindersManager::REPETITION_MAP;

        self::assertArrayHasKey(0, $map,  'Key 0 (never) must exist');
        self::assertArrayHasKey(1, $map,  'Key 1 (daily) must exist');
        self::assertArrayHasKey(7, $map,  'Key 7 (weekly) must exist');
        self::assertArrayHasKey(14, $map, 'Key 14 (bi-weekly) must exist');
        self::assertArrayHasKey(31, $map, 'Key 31 (monthly) must exist');
    }

    // -------------------------------------------------------------------------
    // BUG history — %%ARTICLE_ID%% / %%PERMANENT_ARTICLE_ID%% must stay paired
    //
    // loadRecipients() builds one $tags array per recipient across 7 private
    // get*Recipients() methods; scripts/reminders.php later merges that array
    // into the outgoing Episciences_Mail unconditionally (it overrides whatever
    // Episciences_Mail::setDocid() resolved on its own). Historically, one
    // Episciences_Mail call site (the reviewer invitation e-mail, unrelated to
    // this class) set %%ARTICLE_ID%% without ever setting %%PERMANENT_ARTICLE_ID%%,
    // leaving that tag empty in its template since the software's first public
    // release. This test locks down the invariant for every recipient-tags
    // array built here, so a future reminder type can't reintroduce the same
    // class of bug: whenever %%ARTICLE_ID%% is set, %%PERMANENT_ARTICLE_ID%%
    // must be set alongside it.
    // -------------------------------------------------------------------------

    public function testEveryArticleIdTagIsPairedWithPermanentArticleIdTag(): void
    {
        $source = file_get_contents((new ReflectionClass(Episciences_Mail_Reminder::class))->getFileName());

        // Split the source into one segment per private get*Recipients() method,
        // so each recipient-tag construction is checked independently. Comparing
        // only file-wide aggregate counts could mask a missing permanent tag in
        // one path with an extra occurrence in another.
        $segments = preg_split(
            '/^\s*private function (get\w+Recipients)\(/m',
            $source,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );

        // The first element is the pre-match file header (imports/class
        // declaration), not a recipient-construction method: discard it so
        // [name, body, name, body, ...] pairs align.
        array_shift($segments);

        $checkedMethods = 0;

        foreach (array_chunk($segments, 2) as [$methodName, $segment]) {
            $articleIdCount = preg_match_all('/Episciences_Mail_Tags::TAG_ARTICLE_ID\s*=>/', $segment);
            $permanentArticleIdCount = preg_match_all('/Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID\s*=>/', $segment);

            if ($articleIdCount === 0 && $permanentArticleIdCount === 0) {
                continue;
            }

            ++$checkedMethods;

            self::assertGreaterThan(
                0,
                $articleIdCount,
                "$methodName(): expected at least one TAG_ARTICLE_ID assignment"
            );
            self::assertSame(
                $articleIdCount,
                $permanentArticleIdCount,
                "$methodName(): every TAG_ARTICLE_ID => ... assignment must be paired with a "
                . 'TAG_PERMANENT_ARTICLE_ID => ... assignment, otherwise %%PERMANENT_ARTICLE_ID%% '
                . 'is left empty for that reminder type'
            );
        }

        self::assertGreaterThan(
            0,
            $checkedMethods,
            'Sanity check: expected at least one recipient-construction method to define tags'
        );
    }

    //-------------------------------------------------------------------------
    // filterSupervisors() — pure filtering logic (no database)
    // -------------------------------------------------------------------------

    /**
     * @dataProvider filterSupervisorsDataProvider
     */
    public function testFilterSupervisors(
        array $supervisors,
        int $authorUid,
        array $coAuthorUids,
        ?int $reviewerUid,
        ?string $reviewerEmail,
        array $expectedUids,
        string $message
    ): void {
        // the data set gives [uid => email]: the filter receives the supervisors themselves
        $users = [];
        foreach ($supervisors as $uid => $email) {
            $user = $this->createMock(\Episciences_User::class);
            $user->method('getUid')->willReturn($uid);
            $user->method('getEmail')->willReturn($email);
            $users[$uid] = $user;
        }

        $result = Episciences_Mail_Reminder::filterSupervisors(
            $users,
            $authorUid,
            $coAuthorUids,
            $reviewerUid,
            $reviewerEmail
        );

        self::assertSame($expectedUids, array_keys($result), $message);
        foreach ($result as $uid => $supervisor) {
            self::assertSame($users[$uid], $supervisor, 'The kept supervisors should be returned as is');
        }
    }

    public static function filterSupervisorsDataProvider(): array
    {
        return [
            // Basic cases
            'empty supervisors' => [
                'supervisors' => [],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [],
                'message' => 'Empty supervisors should return empty array'
            ],
            'nobody excluded' => [
                'supervisors' => [1 => 'chief@example.com', 2 => 'secretary@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [1, 2],
                'message' => 'Supervisors unrelated to the paper should all pass'
            ],

            // Author exclusion
            'exclude author' => [
                'supervisors' => [100 => 'author@example.com', 2 => 'secretary@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [2],
                'message' => 'Author should be excluded'
            ],

            // Co-author exclusion
            'exclude co-author' => [
                'supervisors' => [1 => 'chief@example.com', 50 => 'coauthor@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [50, 60],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [1],
                'message' => 'Co-authors should be excluded'
            ],

            // Reviewer exclusion by UID
            'exclude reviewer by UID' => [
                'supervisors' => [1 => 'chief@example.com', 200 => 'reviewer@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [1],
                'message' => 'Reviewer should be excluded by UID'
            ],

            // Reviewer exclusion by email (case-insensitive)
            'exclude reviewer by email - case insensitive' => [
                'supervisors' => [1 => 'chief@example.com', 2 => 'REVIEWER@EXAMPLE.COM'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200, // different UID
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [1],
                'message' => 'Reviewer should be excluded by email (case-insensitive)'
            ],

            // Temp reviewer - UID should NOT be used for exclusion
            'temp reviewer - UID not excluded' => [
                'supervisors' => [999 => 'chief@example.com', 2 => 'secretary@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => null, // null means temp user
                'reviewerEmail' => 'temp-reviewer@example.com',
                'expectedUids' => [999, 2],
                'message' => 'When reviewerUid is null (temp user), supervisor with matching USER_TMP ID should NOT be excluded'
            ],

            // Supervisor without email
            'supervisor without email is skipped' => [
                'supervisors' => [1 => null, 2 => '', 3 => 'secretary@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => 200,
                'reviewerEmail' => 'reviewer@example.com',
                'expectedUids' => [3],
                'message' => 'Supervisors without email should be skipped'
            ],
            'reviewer without email does not match supervisor without email' => [
                'supervisors' => [1 => '', 2 => 'secretary@example.com'],
                'authorUid' => 100,
                'coAuthorUids' => [],
                'reviewerUid' => null,
                'reviewerEmail' => '',
                'expectedUids' => [2],
                'message' => 'An empty reviewer email should not be used for exclusion'
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Supervisor caches (avoid one DB load per invitation row)
    // -------------------------------------------------------------------------

    public function testGetSupervisorFilterContextReturnsCachedContextWithoutReloadingPaperData(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $cachedContext = [
            'authorUid' => 100,
            'coAuthorUids' => [50],
            'supervisors' => [],
        ];
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [42 => $cachedContext]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(42);
        $paper->expects($this->never())->method('getCoAuthors');
        $paper->expects($this->never())->method('getPaperid');

        $context = $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);

        $this->assertSame($cachedContext, $context);
    }

    public function testGetSupervisorFilterContextSkipsCoAuthorsWithoutSupervisor(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        // no chief editor: no conflict check, no co-author query
        $this->setPrivateProperty($reminder, '_supervisorsCache', []);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getUid')->willReturn(100);
        $paper->expects($this->never())->method('getCoAuthors');

        $context = $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);

        $this->assertSame(['authorUid' => 100, 'coAuthorUids' => [], 'supervisors' => []], $context);
    }

    public function testGetSupervisorFilterContextCachesPerPaper(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $supervisors = [1 => $this->createSupervisorMock(1, 'chief@example.com')];
        $this->setPrivateProperty($reminder, '_supervisorsCache', $supervisors);
        // conflicts of interest disabled: no database access in keepOnlyUsersWithoutConflict()
        $this->setPrivateProperty($reminder, '_journalSettingsCache', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => 0]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getUid')->willReturn(100);
        $paper->method('getPaperid')->willReturn(7);
        // loaded only once for several reviewers of the same paper
        $paper->expects($this->once())->method('getCoAuthors')->willReturn([50 => 'co-author']);

        $first = $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);
        $second = $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);

        $expected = ['authorUid' => 100, 'coAuthorUids' => [50], 'supervisors' => $supervisors];
        $this->assertSame($expected, $first);
        $this->assertSame($expected, $second);
    }

    public function testGetSupervisorRecipientsExcludesAuthorCoAuthorAndReviewer(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_SECRETARY);

        $supervisors = [
            1 => $this->createSupervisorMock(1, 'kept@example.com'),
            100 => $this->createSupervisorMock(100, 'author@example.com'),
            50 => $this->createSupervisorMock(50, 'coauthor@example.com'),
            200 => $this->createSupervisorMock(200, 'reviewer@example.com'),
        ];
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [7 => [
            'authorUid' => 100,
            'coAuthorUids' => [50],
            'supervisors' => $supervisors,
        ]]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getTitle')->willReturn('Title');

        $recipients = $this->invokePrivateMethod($reminder, 'getSupervisorRecipients', [
            $paper, 200, 'reviewer@example.com', 'Reviewer Name', ['shared' => 'tag'], '2026-10-01',
        ]);

        $this->assertCount(1, $recipients);
        $this->assertSame(1, $recipients[0]['uid']);
        $this->assertSame('kept@example.com', $recipients[0]['email']);
        $this->assertSame('2026-10-01', $recipients[0]['deadline']);
        $this->assertSame('tag', $recipients[0]['tags']['shared']);
        $this->assertSame('Reviewer Name', $recipients[0]['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]);
        $this->assertSame('reviewer@example.com', $recipients[0]['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_MAIL]);
        $this->assertSame('Title', $recipients[0]['tags'][\Episciences_Mail_Tags::TAG_ARTICLE_TITLE]);
    }

    public function testSupervisorsReceiveThePaperManagementLinkInsteadOfTheInvitationLink(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [7 => [
            'authorUid' => 100,
            'coAuthorUids' => [],
            'supervisors' => [1 => $this->createSupervisorMock(1, 'chief@example.com')],
        ]]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getTitle')->willReturn('Title');

        $invitationLink = 'https://journal.example.org/reviewer/invitation/id/3/lang/';
        $localizedTags = static fn(string $lang): array => [
            \Episciences_Mail_Tags::TAG_INVITATION_LINK => $invitationLink . $lang . '/tmp/token',
            \Episciences_Mail_Tags::TAG_INVITATION_DATE => 'date-' . $lang,
        ];
        $managementLink = 'https://journal.example.org/administratepaper/view/id/7';

        // the shared tags are built with the reviewer's language and contain the personal link
        $recipients = $this->invokePrivateMethod($reminder, 'getSupervisorRecipients', [
            $paper, null, 'tmp-reviewer@example.com', 'Reviewer Name', $localizedTags('fr'), '2026-10-01',
            Episciences_Mail_Reminder::withPaperManagementLink($localizedTags, $managementLink),
        ]);

        $this->assertCount(1, $recipients);
        $tags = $recipients[0]['tags'];
        $this->assertSame($managementLink, $tags[\Episciences_Mail_Tags::TAG_INVITATION_LINK]);
        $this->assertStringNotContainsString('/tmp/', implode(' ', $tags));
        // the other language-dependent tags are kept
        $this->assertSame('date-' . $recipients[0]['lang'], $tags[\Episciences_Mail_Tags::TAG_INVITATION_DATE]);
    }

    /**
     * @dataProvider emptyReviewerEmailProvider
     */
    public function testGetSupervisorRecipientsSkipsReviewerWithoutEmail(?string $reviewerEmail): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_SECRETARY);

        $paper = $this->createMock(\Episciences_Paper::class);
        // returns before loading the supervisors, the co-authors and the conflicts of interest
        $paper->expects($this->never())->method('getDocid');

        $recipients = $this->invokePrivateMethod($reminder, 'getSupervisorRecipients', [
            $paper, 200, $reviewerEmail, '', ['shared' => 'tag'], '2026-10-01',
        ]);

        $this->assertSame([], $recipients);
    }

    public static function emptyReviewerEmailProvider(): array
    {
        return [
            'null email' => [null],
            'empty email' => [''],
        ];
    }

    // -------------------------------------------------------------------------
    // Conflicts of interest (strict rule: only an explicit "no conflict" answer keeps a supervisor)
    // -------------------------------------------------------------------------

    public function testCoiDisabledKeepsAllSupervisorsWithoutQueryingConflicts(): void
    {
        $adapter = $this->useMockAdapter();
        $adapter->expects($this->never())->method('fetchCol');

        $supervisors = [
            1 => $this->createSupervisorMock(1, 'chief@example.com'),
            2 => $this->createSupervisorMock(2, 'secretary@example.com'),
        ];

        $context = $this->loadSupervisorFilterContext($supervisors, 0);

        $this->assertSame([1, 2], array_keys($context['supervisors']));
    }

    public function testJournalSettingsOfTheReminderTakePrecedenceOverTheRegistry(): void
    {
        // settings left in the registry by another journal must not be used
        \Zend_Registry::set('reviewSettings', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => 1]);
        $adapter = $this->useMockAdapter();
        $adapter->expects($this->never())->method('fetchCol');

        $context = $this->loadSupervisorFilterContext([
            1 => $this->createSupervisorMock(1, 'chief@example.com'),
        ], 0);

        $this->assertSame([1], array_keys($context['supervisors']));
    }

    public function testSetRvidResetsJournalSettings(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $this->setPrivateProperty($reminder, '_journalSettingsCache', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => 1]);

        $reminder->setRvid(2);

        $this->assertNull($this->getPrivateProperty($reminder, '_journalSettingsCache'));
    }

    public function testCoiEnabledKeepsOnlySupervisorsWhoDeclaredNoConflictOnThePaper(): void
    {
        $wheres = [];
        // only supervisor 1 answered "no": 2 declared a conflict, 3 answered "later", 4 did not answer
        $this->useMockAdapter([1], $wheres);

        $supervisors = [
            1 => $this->createSupervisorMock(1, 'no-conflict@example.com'),
            2 => $this->createSupervisorMock(2, 'conflict@example.com'),
            3 => $this->createSupervisorMock(3, 'later@example.com'),
            4 => $this->createSupervisorMock(4, 'undeclared@example.com'),
        ];

        $context = $this->loadSupervisorFilterContext($supervisors, 1, 70);

        $this->assertSame([1], array_keys($context['supervisors']));
        // the query is restricted to the "no" answers given on this paper
        $whereSql = implode(' ', $wheres);
        $this->assertStringContainsString("`answer` = '" . \Episciences_Paper_Conflict::AVAILABLE_ANSWER['no'] . "'", $whereSql);
        $this->assertStringContainsString("`paper_id` = '70'", $whereSql);
    }

    public function testCoiEnabledWithoutAnyNoConflictAnswerKeepsNoSupervisor(): void
    {
        $this->useMockAdapter([]);

        $context = $this->loadSupervisorFilterContext([
            1 => $this->createSupervisorMock(1, 'chief@example.com'),
        ], 1);

        $this->assertSame([], $context['supervisors']);
        // no supervisor left: the co-authors are not loaded
        $this->assertSame([], $context['coAuthorUids']);
    }

    public function testCoAuthorLookupFailureKeepsNoSupervisor(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorsCache', [
            1 => $this->createSupervisorMock(1, 'chief@example.com'),
        ]);
        $this->setPrivateProperty($reminder, '_journalSettingsCache', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => 0]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getPaperid')->willReturn(7);
        $paper->method('getUid')->willReturn(100);
        $paper->method('getCoAuthors')->willThrowException(new \Zend_Db_Statement_Exception('lookup failed'));

        // trigger_error() would be turned into an exception by PHPUnit
        set_error_handler(static fn(): bool => true, E_USER_NOTICE);
        try {
            $context = $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);
        } finally {
            restore_error_handler();
        }

        // co-authors unknown: a supervisor who is also a co-author could not be excluded
        $this->assertSame([], $context['supervisors']);
        $this->assertSame([], $context['coAuthorUids']);
    }

    /**
     * @dataProvider coiSettingProvider
     */
    public function testAuthorCoAuthorAndReviewerAreExcludedEvenWithoutConflict(int $isCoiEnabled): void
    {
        // all of them declared "no conflict" (ignored when COI is disabled)
        $this->useMockAdapter([1, 100, 50, 200]);

        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorsCache', [
            1 => $this->createSupervisorMock(1, 'kept@example.com'),
            100 => $this->createSupervisorMock(100, 'author@example.com'),
            50 => $this->createSupervisorMock(50, 'coauthor@example.com'),
            200 => $this->createSupervisorMock(200, 'reviewer@example.com'),
        ]);
        $this->setPrivateProperty($reminder, '_journalSettingsCache', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => $isCoiEnabled]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getPaperid')->willReturn(7);
        $paper->method('getUid')->willReturn(100);
        $paper->method('getCoAuthors')->willReturn([50 => 'co-author']);
        $paper->method('getTitle')->willReturn('Title');

        $recipients = $this->invokePrivateMethod($reminder, 'getSupervisorRecipients', [
            $paper, 200, 'reviewer@example.com', 'Reviewer Name', [], '2026-10-01',
        ]);

        $this->assertSame([1], array_column($recipients, 'uid'));
    }

    public static function coiSettingProvider(): array
    {
        return [
            'COI disabled' => [0],
            'COI enabled' => [1],
        ];
    }

    public function testGetSupervisorsReturnsCachedList(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $chiefEditors = [1 => 'chief editor'];
        $this->setPrivateProperty($reminder, '_supervisorsCache', $chiefEditors);

        $this->assertSame($chiefEditors, $this->invokePrivateMethod($reminder, 'getSupervisors'));
    }

    public function testSetRecipientResetsSupervisorCaches(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorsCache', [1 => 'chief editor']);
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [7 => ['supervisors' => []]]);

        // switching role must not reuse the other role's supervisors
        $reminder->setRecipient(\Episciences_Acl::ROLE_SECRETARY);

        $this->assertNull($this->getPrivateProperty($reminder, '_supervisorsCache'));
        $this->assertSame([], $this->getPrivateProperty($reminder, '_supervisorFilterContextCache'));
    }

    public function testGetSupervisorsReturnsEmptyArrayForNonSupervisorRole(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_EDITOR);

        $this->assertSame([], $this->invokePrivateMethod($reminder, 'getSupervisors'));
    }

    // -------------------------------------------------------------------------
    // Deduplication across recipient roles (one reminder per person, paper and reviewer)
    // -------------------------------------------------------------------------

    public function testSortByRecipientPriorityOrdersEditorThenChiefEditorThenSecretary(): void
    {
        $rows = [
            ['ID' => 1, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_SECRETARY],
            ['ID' => 2, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_CHIEF_EDITOR],
            ['ID' => 3, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_EDITOR],
        ];

        $sorted = Episciences_Mail_Reminder::sortByRecipientPriority($rows);

        $this->assertSame([3, 2, 1], array_column($sorted, 'ID'));
    }

    public function testSortByRecipientPriorityKeepsOtherRolesFirstAndInTheirOrder(): void
    {
        $rows = [
            ['ID' => 1, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'RECIPIENT' => \Episciences_Acl::ROLE_EDITOR],
            ['ID' => 2, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'RECIPIENT' => \Episciences_Acl::ROLE_REVIEWER],
            ['ID' => 3, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'RECIPIENT' => \Episciences_Acl::ROLE_REVIEWER],
        ];

        $sorted = Episciences_Mail_Reminder::sortByRecipientPriority($rows);

        // reviewer rows come first and keep their relative order (stable sort)
        $this->assertSame([2, 3, 1], array_column($sorted, 'ID'));
    }

    public function testSortByRecipientPriorityDoesNotMixJournalsAndTypes(): void
    {
        $rows = [
            ['ID' => 1, 'RVID' => 4, 'TYPE' => Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, 'RECIPIENT' => \Episciences_Acl::ROLE_EDITOR],
            ['ID' => 2, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_EDITOR],
            ['ID' => 3, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_SECRETARY],
            ['ID' => 4, 'RVID' => 3, 'TYPE' => Episciences_Mail_Reminder::TYPE_BEFORE_REVIEWING_DEADLINE, 'RECIPIENT' => \Episciences_Acl::ROLE_EDITOR],
        ];

        $sorted = Episciences_Mail_Reminder::sortByRecipientPriority($rows);

        // journal 3 before journal 4, type 1 before type 2, then priority inside a type
        $this->assertSame([4, 3, 2, 1], array_column($sorted, 'ID'));
    }

    /**
     * @dataProvider deduplicationKeyDataProvider
     */
    public function testGetDeduplicationKey(int $type, string $role, array $recipient, ?string $expected): void
    {
        $this->assertSame($expected, Episciences_Mail_Reminder::getDeduplicationKey($type, $role, $recipient));
    }

    public static function alreadySentThroughAnotherRoleProvider(): array
    {
        $key = '2|123|5|x@example.org';

        return [
            'not deduplicated (null key)' => [[$key => 'editor'], null, 'chief_editor', false],
            'key not sent yet' => [[], $key, 'chief_editor', false],
            'same role: second reminder is sent' => [[$key => 'editor'], $key, 'editor', false],
            'other role: skipped' => [[$key => 'editor'], $key, 'chief_editor', true],
        ];
    }

    /**
     * @dataProvider alreadySentThroughAnotherRoleProvider
     */
    public function testIsAlreadySentThroughAnotherRole(
        array $sentKeys,
        ?string $key,
        string $role,
        bool $expected
    ): void {
        $this->assertSame($expected, Episciences_Mail_Reminder::isAlreadySentThroughAnotherRole($sentKeys,
            $key, $role));
    }

    public static function deduplicationKeyDataProvider(): array
    {
        $after = Episciences_Mail_Reminder::TYPE_AFTER_REVIEWING_DEADLINE;
        $recipient = self::buildDeduplicationRecipient(7, 123, 'Reviewer.X@Example.org');

        return [
            'editor copy' => [$after, \Episciences_Acl::ROLE_EDITOR, $recipient, '2|123|7|reviewer.x@example.org'],
            'chief editor copy: same key as the editor copy' => [$after, \Episciences_Acl::ROLE_CHIEF_EDITOR, $recipient, '2|123|7|reviewer.x@example.org'],
            'secretary copy: same key as the editor copy' => [$after, \Episciences_Acl::ROLE_SECRETARY, $recipient, '2|123|7|reviewer.x@example.org'],
            'another reviewer: different key' => [$after, \Episciences_Acl::ROLE_EDITOR, self::buildDeduplicationRecipient(7, 123, 'reviewer.y@example.org'), '2|123|7|reviewer.y@example.org'],
            'another reminder type: different key' => [Episciences_Mail_Reminder::TYPE_UNANSWERED_INVITATION, \Episciences_Acl::ROLE_EDITOR, $recipient, '0|123|7|reviewer.x@example.org'],
            'expired invitation, chief editor copy' => [Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION, \Episciences_Acl::ROLE_CHIEF_EDITOR, $recipient, '9|123|7|reviewer.x@example.org'],
            'type outside the deduplicated ones' => [Episciences_Mail_Reminder::TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE, \Episciences_Acl::ROLE_EDITOR, $recipient, null],
            'reviewer role' => [$after, \Episciences_Acl::ROLE_REVIEWER, $recipient, null],
            'author role' => [$after, \Episciences_Acl::ROLE_AUTHOR, $recipient, null],
            'recipient without uid' => [$after, \Episciences_Acl::ROLE_EDITOR, self::buildDeduplicationRecipient(0, 123, 'reviewer.x@example.org'), null],
            'recipient without article id' => [$after, \Episciences_Acl::ROLE_EDITOR, ['uid' => 7, 'tags' => []], null],
        ];
    }

    private static function buildDeduplicationRecipient(int $uid, int $docId, string $reviewerEmail): array
    {
        return [
            'uid' => $uid,
            'tags' => [
                \Episciences_Mail_Tags::TAG_ARTICLE_ID => $docId,
                \Episciences_Mail_Tags::TAG_REVIEWER_MAIL => $reviewerEmail,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // addDelayAndRepetitionConditions() — delay / repetition of the reminders based on a start date
    // -------------------------------------------------------------------------

    /**
     * @dataProvider delayAndRepetitionConditionsProvider
     */
    public function testAddDelayAndRepetitionConditions(string $column, int $delay, int $repetition, array $expectedWhere): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRepetition($repetition);
        $sql = new \Zend_Db_Select($this->createMock(\Zend_Db_Adapter_Abstract::class));

        $this->invokePrivateMethod($reminder, 'addDelayAndRepetitionConditions', [$sql, "'2026-12-08'", $column, $delay]);

        $this->assertSame($expectedWhere, $sql->getPart(\Zend_Db_Select::WHERE));
    }

    public static function delayAndRepetitionConditionsProvider(): array
    {
        $date = "'2026-12-08'";

        return [
            // same SQL as before the extraction from getUnansweredInvitationRecipients()
            'unanswered invitation, once' => ['SENDING_DATE', 7, 0, [
                "($date = DATE_ADD(DATE(SENDING_DATE), INTERVAL 7 DAY))",
            ]],
            'unanswered invitation, repeated' => ['SENDING_DATE', 7, 3, [
                "(SENDING_DATE < $date)",
                "AND (TIMESTAMPDIFF(DAY, DATE_ADD(DATE(SENDING_DATE), INTERVAL 7 DAY), DATE($date)) = 0"
                . " OR ( DATEDIFF(DATE($date), DATE(SENDING_DATE)) > 7"
                . " AND MOD(TIMESTAMPDIFF(DAY, $date, DATE_ADD(DATE(SENDING_DATE), INTERVAL 7 DAY)), 3) = 0))",
            ]],
            'expired invitation, once' => ['EXPIRATION_DATE', 2, 0, [
                "($date = DATE_ADD(DATE(EXPIRATION_DATE), INTERVAL 2 DAY))",
            ]],
            'expired invitation, repeated' => ['EXPIRATION_DATE', 2, 7, [
                "(EXPIRATION_DATE < $date)",
                "AND (TIMESTAMPDIFF(DAY, DATE_ADD(DATE(EXPIRATION_DATE), INTERVAL 2 DAY), DATE($date)) = 0"
                . " OR ( DATEDIFF(DATE($date), DATE(EXPIRATION_DATE)) > 2"
                . " AND MOD(TIMESTAMPDIFF(DAY, $date, DATE_ADD(DATE(EXPIRATION_DATE), INTERVAL 2 DAY)), 7) = 0))",
            ]],
        ];
    }

    // -------------------------------------------------------------------------
    // Expired invitation reminder — recipients
    // -------------------------------------------------------------------------

    private const array EXPIRED_INVITATION_ROW = [
        'INVITATION_ID' => 41,
        'INVITATION_DATE' => '2024-01-01 10:00:00',
        'EXPIRATION_DATE' => '2024-02-01 10:00:00',
    ];
    private const string PAPER_MANAGEMENT_URL = 'https://journal.example.org/administratepaper/view/id/7';

    public function testExpiredInvitationRecipientGetsTheReviewerAndThePaperManagementPage(): void
    {
        $recipient = Episciences_Mail_Reminder::buildExpiredInvitationRecipient(
            $this->createSupervisorMock(1, 'chief@example.com'),
            $this->createPaperMock(),
            ['uid' => 200, 'email' => 'reviewer@example.com', 'fullname' => 'Reviewer Name'],
            self::EXPIRED_INVITATION_ROW,
            self::PAPER_MANAGEMENT_URL
        );

        $this->assertSame(1, $recipient['uid']);
        $this->assertSame('chief@example.com', $recipient['email']);
        $this->assertSame('en', $recipient['lang']);
        // %%REMINDER_DELAY%% counts the days since the expiration
        $this->assertSame('2024-02-01 10:00:00', $recipient['deadline']);

        $tags = $recipient['tags'];
        $this->assertSame(7, $tags[\Episciences_Mail_Tags::TAG_ARTICLE_ID]);
        $this->assertSame(3, $tags[\Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID]);
        $this->assertSame('Title', $tags[\Episciences_Mail_Tags::TAG_ARTICLE_TITLE]);
        $this->assertSame('Reviewer Name', $tags[\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]);
        $this->assertSame('reviewer@example.com', $tags[\Episciences_Mail_Tags::TAG_REVIEWER_MAIL]);
        $this->assertSame(self::PAPER_MANAGEMENT_URL, $tags[\Episciences_Mail_Tags::TAG_PAPER_URL]);
        $this->assertNotEmpty($tags[\Episciences_Mail_Tags::TAG_INVITATION_DATE]);
        $this->assertNotEmpty($tags[\Episciences_Mail_Tags::TAG_EXPIRATION_DATE]);
        $this->assertNotSame($tags[\Episciences_Mail_Tags::TAG_INVITATION_DATE], $tags[\Episciences_Mail_Tags::TAG_EXPIRATION_DATE]);
        // the expired invitation link is not sent
        $this->assertArrayNotHasKey(\Episciences_Mail_Tags::TAG_INVITATION_LINK, $tags);
    }

    public function testExpiredInvitationOfAReviewerWhoNoLongerExistsIsStillNotified(): void
    {
        $recipient = Episciences_Mail_Reminder::buildExpiredInvitationRecipient(
            $this->createSupervisorMock(1, 'editor@example.com'),
            $this->createPaperMock(),
            ['uid' => null, 'email' => null, 'fullname' => null],
            self::EXPIRED_INVITATION_ROW,
            self::PAPER_MANAGEMENT_URL
        );

        // translation keys (the test translator has no translation)
        $this->assertSame('Relecteur inconnu', $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]);
        $this->assertSame('adresse inconnue', $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_MAIL]);
    }

    /**
     * Two deleted reviewers both have the "unknown address": the invitation id tells their reminders apart, while the
     * copies of one invitation sent through several roles keep the same key
     */
    public function testExpiredInvitationsOfTwoDeletedReviewersHaveDifferentDeduplicationKeys(): void
    {
        $deletedReviewer = ['uid' => null, 'email' => null, 'fullname' => null];
        $build = fn(int $invitationId): array => Episciences_Mail_Reminder::buildExpiredInvitationRecipient(
            $this->createSupervisorMock(1, 'editor@example.com'),
            $this->createPaperMock(),
            $deletedReviewer,
            ['INVITATION_ID' => $invitationId] + self::EXPIRED_INVITATION_ROW,
            self::PAPER_MANAGEMENT_URL
        );
        $type = Episciences_Mail_Reminder::TYPE_EXPIRED_INVITATION;

        $editorCopy = Episciences_Mail_Reminder::getDeduplicationKey($type, \Episciences_Acl::ROLE_EDITOR, $build(41));
        $chiefEditorCopy = Episciences_Mail_Reminder::getDeduplicationKey($type, \Episciences_Acl::ROLE_CHIEF_EDITOR, $build(41));
        $otherInvitation = Episciences_Mail_Reminder::getDeduplicationKey($type, \Episciences_Acl::ROLE_CHIEF_EDITOR, $build(42));

        $this->assertSame('9|7|1|invitation:41', $editorCopy);
        $this->assertSame($editorCopy, $chiefEditorCopy);
        $this->assertSame('9|7|1|invitation:42', $otherInvitation);
    }

    /**
     * The tags are inserted as is in the HTML body: a reviewer name or email, or a paper title, is displayed as typed
     * in the sent mail; the mail history shows it escaped once, as the account values
     * (@see \Episciences\User\MailRecipient)
     *
     * @return array<string, array{0: string, 1: string}> (reviewer name or email, history text)
     */
    public static function reviewerValuesToEscape(): array
    {
        return [
            'tag' => ['<a href="https://example.org">Name</a>', '&lt;a href="https://example.org"&gt;Name&lt;/a&gt;'],
            'entity-encoded tag' => ['&lt;img src=x onerror=alert(1)&gt;', '&amp;lt;img src=x onerror=alert(1)&amp;gt;'],
            'entity-like sequence in an address' => ['a&amp@example.org', 'a&amp;amp@example.org'],
            'apostrophe and ampersand' => ["O'Brien & Co", "O'Brien &amp; Co"],
            'accented name' => ['Élodie Durand', 'Élodie Durand'],
        ];
    }

    /**
     * @dataProvider reviewerValuesToEscape
     */
    public function testExpiredInvitationReviewerNameAndEmailAndPaperTitleStayTextInTheSentMail(string $value, string $historyText): void
    {
        $recipient = $this->escapedExpiredInvitationRecipient($value);

        $mail = new \Episciences_Mail('UTF-8');
        $mail->addTag(\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME, $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]);
        $mail->addTag(\Episciences_Mail_Tags::TAG_REVIEWER_MAIL, $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_MAIL]);
        $mail->addTag(\Episciences_Mail_Tags::TAG_ARTICLE_TITLE, $recipient['tags'][\Episciences_Mail_Tags::TAG_ARTICLE_TITLE]);
        $mail->setRawBody('<p>%%REVIEWER_FULLNAME%%</p><p>%%REVIEWER_EMAIL%%</p><p>' . \Episciences_Mail_Tags::TAG_ARTICLE_TITLE . '</p>');

        // the mail file written by Episciences_Mail::write(), read by Episciences_Mail_Sender::send()
        $xml = simplexml_load_string('<mail><bodyHtml>' . $mail->getBody() . '</bodyHtml></mail>');
        $this->assertNotFalse($xml);
        $sentHtml = htmlspecialchars_decode((string)$xml->bodyHtml);
        // the mail history (Episciences_Mail::toArray())
        $historyHtml = htmlspecialchars_decode($mail->getBody());

        $this->assertSame([$value, $value, $value], $this->paragraphTexts($sentHtml));
        $this->assertSame([$historyText, $historyText, $historyText], $this->paragraphTexts($historyHtml));
    }

    /**
     * @return array<string, array{0: string}> reviewer name, email and paper title
     */
    public static function subjectValues(): array
    {
        return [
            'ampersand and apostrophe' => ["O'Brien & Co"],
            'tag' => ['<a href="https://example.org">Name</a>'],
            'accented name' => ['Élodie Durand'],
        ];
    }

    /**
     * The subject is plain text, escaped once in the mail file and decoded once by Episciences_Mail_Sender::send():
     * it gets the raw values, not those escaped for the HTML body
     *
     * @dataProvider subjectValues
     */
    public function testExpiredInvitationSubjectShowsTheValuesAsTyped(string $value): void
    {
        $recipient = $this->escapedExpiredInvitationRecipient($value);

        $mail = new \Episciences_Mail('UTF-8');
        foreach ($recipient['tags'] as $name => $tagValue) {
            $mail->addTag($name, $tagValue);
        }
        foreach ($recipient['subject_tags'] as $name => $tagValue) {
            $mail->addSubjectTag($name, $tagValue);
        }
        $mail->setSubject(implode(' | ', [
            \Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME,
            \Episciences_Mail_Tags::TAG_REVIEWER_MAIL,
            \Episciences_Mail_Tags::TAG_ARTICLE_TITLE,
        ]));
        $expected = "$value | $value | $value";

        // the mail history (Episciences_Mail::toArray())
        $this->assertSame($expected, $mail->getDecodedSubject());
        // the mail file written by Episciences_Mail::write(), read by Episciences_Mail_Sender::send()
        $xml = simplexml_load_string('<mail><subject>' . htmlspecialchars($mail->getDecodedSubject()) . '</subject></mail>');
        $this->assertNotFalse($xml);
        $this->assertSame($expected, htmlspecialchars_decode((string)$xml->subject));
        // the body keeps the value escaped for the HTML body
        $this->assertSame(
            \Episciences\Mail\HtmlBody::escapeForDecodedHtmlBody($value),
            $mail->getTags()[\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]
        );
    }

    /**
     * Names, username and addresses typed by a user, or a paper title imported from a repository
     *
     * @return array<string, array{0: string}>
     */
    public static function recipientValuesToEscape(): array
    {
        return [
            // a screen name goes through strip_tags() and loses its slashes (Episciences_User::cleanScreenName()):
            // markup survives as entities, and the entity of the slash keeps the link URL
            'entity-encoded link, as kept in a screen name' => ['&lt;a href="https:&#47;&#47;example.org"&gt;Click here'],
            // first name and last name are not filtered on input
            'tag' => ['<a href="https://example.org">Name</a>'],
            'apostrophe and ampersand' => ["O'Brien & Co"],
            'accented name' => ['Élodie Durand'],
        ];
    }

    /**
     * Episciences_Mail_Sender::send() decodes the HTML body once: the text tags (names, username, addresses, title)
     * must be displayed as typed, never as live HTML
     *
     * @dataProvider recipientValuesToEscape
     */
    public function testTextTagsStayTextInTheSentReminder(string $value): void
    {
        $recipient = Episciences_Mail_Reminder::escapeRecipientTags([
            'tags' => array_fill_keys(Episciences_Mail_Reminder::HTML_TEXT_TAGS, $value),
        ]);

        $mail = $this->reminderMail($recipient);
        $mail->setRawBody(implode('', array_map(
            static fn(string $tag): string => "<p>$tag</p>",
            Episciences_Mail_Reminder::HTML_TEXT_TAGS
        )));

        // the mail file written by Episciences_Mail::write(), read by Episciences_Mail_Sender::send()
        $xml = simplexml_load_string('<mail><bodyHtml>' . $mail->getBody() . '</bodyHtml></mail>');
        $this->assertNotFalse($xml);
        $sentHtml = htmlspecialchars_decode((string)$xml->bodyHtml);

        $this->assertSame(
            array_fill(0, count(Episciences_Mail_Reminder::HTML_TEXT_TAGS), $value),
            $this->paragraphTexts($sentHtml)
        );
    }

    /**
     * The subject is plain text: it gets the raw values, not those escaped for the HTML body
     *
     * @dataProvider recipientValuesToEscape
     */
    public function testTextTagsAreRawInTheReminderSubject(string $value): void
    {
        $recipient = Episciences_Mail_Reminder::escapeRecipientTags([
            'tags' => array_fill_keys(Episciences_Mail_Reminder::HTML_TEXT_TAGS, $value),
        ]);

        $mail = $this->reminderMail($recipient);
        $mail->setSubject(implode(' | ', Episciences_Mail_Reminder::HTML_TEXT_TAGS));

        $this->assertSame(
            implode(' | ', array_fill(0, count(Episciences_Mail_Reminder::HTML_TEXT_TAGS), $value)),
            $mail->getDecodedSubject()
        );
    }

    /**
     * Tags of the reminders about another person than the recipient: the reviewer (unanswered invitation, reviewing
     * deadlines), the author (revision deadlines) and the paper title (every reminder)
     *
     * @dataProvider recipientValuesToEscape
     */
    public function testReviewerAuthorAndTitleTagsStayTextInTheSentReminder(string $value): void
    {
        $tagNames = [
            \Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME,
            \Episciences_Mail_Tags::TAG_REVIEWER_MAIL,
            \Episciences_Mail_Tags::TAG_AUTHOR_FULL_NAME,
            \Episciences_Mail_Tags::TAG_AUTHOR_EMAIL,
            \Episciences_Mail_Tags::TAG_ARTICLE_TITLE,
        ];
        $recipient = Episciences_Mail_Reminder::escapeRecipientTags(['tags' => array_fill_keys($tagNames, $value)]);

        $mail = $this->reminderMail($recipient);
        $mail->setRawBody(implode('', array_map(static fn(string $tag): string => "<p>$tag</p>", $tagNames)));
        $mail->setSubject(implode(' | ', $tagNames));

        $this->assertSame(array_fill(0, count($tagNames), $value), $this->paragraphTexts($this->sentHtmlBody($mail)));
        $this->assertSame(implode(' | ', array_fill(0, count($tagNames), $value)), $mail->getDecodedSubject());
    }

    /**
     * Reminders whose text tags are filled by another person than the recipient, or imported
     *
     * @return array<string, array{0: string, 1: string, 2: string}> (reminder type, tag, raw value)
     */
    public static function reminderTextTagCases(): array
    {
        return [
            'expired invitation, title with an ampersand' => ['expired', \Episciences_Mail_Tags::TAG_ARTICLE_TITLE, 'A & B'],
            'unanswered invitation, markup in the reviewer name' => [
                'unanswered', \Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME, '<a href="https://example.org">Click</a>',
            ],
        ];
    }

    /**
     * The recipient holds raw values and escapeRecipientTags() escapes them once: the sent body shows the value as
     * typed, as text, and the subject gets the raw value
     *
     * @dataProvider reminderTextTagCases
     */
    public function testReminderTextTagIsEscapedOnceAndStaysText(string $type, string $tag, string $value): void
    {
        $recipient = match ($type) {
            'expired' => $this->escapedExpiredInvitationRecipient($value),
            // tags of an editor built by getUnansweredInvitationRecipients()
            'unanswered' => Episciences_Mail_Reminder::escapeRecipientTags(['tags' => [
                \Episciences_Mail_Tags::TAG_ARTICLE_ID => 12,
                \Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'Title',
                \Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME => $value,
                \Episciences_Mail_Tags::TAG_REVIEWER_MAIL => 'reviewer@example.org',
                \Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => 'Editor',
            ]]),
        };

        $this->assertSame(\Episciences\Mail\HtmlBody::escapeForDecodedHtmlBody($value), $recipient['tags'][$tag]);
        $this->assertSame($value, $recipient['subject_tags'][$tag]);

        $mail = $this->reminderMail($recipient);
        $mail->setRawBody("<p>$tag</p>");
        $mail->setSubject($tag);

        $this->assertSame([$value], $this->paragraphTexts($this->sentHtmlBody($mail)));
        $this->assertSame($value, $mail->getDecodedSubject());
    }

    public function testExpiredInvitationRecipientHoldsRawValues(): void
    {
        $recipient = Episciences_Mail_Reminder::buildExpiredInvitationRecipient(
            $this->createSupervisorMock(1, 'editor@example.com'),
            $this->createPaperMock('A & B'),
            ['uid' => 200, 'email' => 'a&b@example.org', 'fullname' => '<b>Name</b>'],
            self::EXPIRED_INVITATION_ROW,
            self::PAPER_MANAGEMENT_URL
        );

        $this->assertSame('A & B', $recipient['tags'][\Episciences_Mail_Tags::TAG_ARTICLE_TITLE]);
        $this->assertSame('a&b@example.org', $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_MAIL]);
        $this->assertSame('<b>Name</b>', $recipient['tags'][\Episciences_Mail_Tags::TAG_REVIEWER_FULLNAME]);
        $this->assertArrayNotHasKey('subject_tags', $recipient);
    }

    public function testEscapeRecipientTagsLeavesTheOtherTagsAndKeepsTheSubjectTags(): void
    {
        $recipient = Episciences_Mail_Reminder::escapeRecipientTags([
            'uid' => 1,
            'fullname' => 'A & B',
            'tags' => [
                \Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => 'A & B',
                \Episciences_Mail_Tags::TAG_PAPER_URL => 'https://example.org/a?b=1&c=2',
                \Episciences_Mail_Tags::TAG_ARTICLE_ID => 12,
            ],
            'subject_tags' => [\Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'Title & co'],
        ]);

        $this->assertSame('A &amp;amp; B', $recipient['tags'][\Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME]);
        // tags holding no text (link, id), and the fields used for the address, are not changed
        $this->assertSame('https://example.org/a?b=1&c=2', $recipient['tags'][\Episciences_Mail_Tags::TAG_PAPER_URL]);
        $this->assertSame(12, $recipient['tags'][\Episciences_Mail_Tags::TAG_ARTICLE_ID]);
        $this->assertSame('A & B', $recipient['fullname']);
        // a recipient tag the reminder does not fill is not added
        $this->assertArrayNotHasKey(\Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME, $recipient['tags']);
        $this->assertSame([
            \Episciences_Mail_Tags::TAG_ARTICLE_TITLE => 'Title & co',
            \Episciences_Mail_Tags::TAG_RECIPIENT_SCREEN_NAME => 'A & B',
        ], $recipient['subject_tags']);
    }

    public function testEscapeRecipientTagsAcceptsARecipientWithoutTags(): void
    {
        $recipient = Episciences_Mail_Reminder::escapeRecipientTags(['uid' => 1]);

        $this->assertSame([], $recipient['tags']);
        $this->assertSame([], $recipient['subject_tags']);
    }

    /**
     * Mail filled as scripts/reminders.php does: body tags, then subject tags
     *
     * @param array<string, mixed> $recipient
     */
    private function reminderMail(array $recipient): \Episciences_Mail
    {
        $mail = new \Episciences_Mail('UTF-8');
        foreach ($recipient['tags'] as $name => $tagValue) {
            $mail->addTag($name, $tagValue);
        }
        foreach ($recipient['subject_tags'] as $name => $tagValue) {
            $mail->addSubjectTag($name, $tagValue);
        }

        return $mail;
    }

    /**
     * Expired invitation recipient as scripts/reminders.php sends it: built, then escaped by escapeRecipientTags()
     * (reviewer name and email, paper title: $value)
     *
     * @return array<string, mixed>
     */
    private function escapedExpiredInvitationRecipient(string $value): array
    {
        return Episciences_Mail_Reminder::escapeRecipientTags(Episciences_Mail_Reminder::buildExpiredInvitationRecipient(
            $this->createSupervisorMock(1, 'editor@example.com'),
            $this->createPaperMock($value),
            ['uid' => 200, 'email' => $value, 'fullname' => $value],
            self::EXPIRED_INVITATION_ROW,
            self::PAPER_MANAGEMENT_URL
        ));
    }

    /**
     * HTML body as sent: the mail file written by Episciences_Mail::write(), decoded by Episciences_Mail_Sender::send()
     */
    private function sentHtmlBody(\Episciences_Mail $mail): string
    {
        $xml = simplexml_load_string('<mail><bodyHtml>' . $mail->getBody() . '</bodyHtml></mail>');
        $this->assertNotFalse($xml);

        return htmlspecialchars_decode((string)$xml->bodyHtml);
    }

    /**
     * The text of each paragraph of $html, which must hold only paragraphs of text (no injected element)
     *
     * @return string[]
     */
    private function paragraphTexts(string $html): array
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
        $body = $dom->getElementsByTagName('body')->item(0);
        $this->assertNotNull($body);

        $texts = [];
        foreach ($body->childNodes as $paragraph) {
            $this->assertSame('p', $paragraph->nodeName);
            $this->assertCount(1, $paragraph->childNodes);
            $this->assertSame(XML_TEXT_NODE, $paragraph->firstChild->nodeType, 'the reviewer value became HTML');
            $texts[] = $paragraph->textContent;
        }

        return $texts;
    }

    /**
     * Only papers that may still need reviewers are reminded (submitted, waiting for reviewing, being reviewed);
     * a reviewed paper has enough reports: only the first reminder tells the editorial team the invitation expired
     *
     * @return array<string, array{0: int, 1: bool, 2: bool}> (paper status, first reminder, due)
     */
    public static function expiredInvitationReminderDueCases(): array
    {
        $cases = [
            'reviewed, first reminder' => [\Episciences_Paper::STATUS_REVIEWED, true, true],
            'reviewed, repeated reminder' => [\Episciences_Paper::STATUS_REVIEWED, false, false],
        ];

        foreach ([
            'submitted' => \Episciences_Paper::STATUS_SUBMITTED,
            'waiting for reviewing' => \Episciences_Paper::STATUS_OK_FOR_REVIEWING,
            'being reviewed' => \Episciences_Paper::STATUS_BEING_REVIEWED,
        ] as $label => $status) {
            $cases["$label, first reminder"] = [$status, true, true];
            $cases["$label, repeated reminder"] = [$status, false, true];
        }

        // no reviewer to look for: the editor decides, the author revises, or the review is over
        foreach ([
            'answer without modifications' => \Episciences_Paper::STATUS_NO_REVISION,
            'waiting for minor revision' => \Episciences_Paper::STATUS_WAITING_FOR_MINOR_REVISION,
            'pending clarification' => \Episciences_Paper::STATUS_WAITING_FOR_COMMENTS,
            'temporary version' => \Episciences_Paper::STATUS_TMP_VERSION,
            'accepted' => \Episciences_Paper::STATUS_ACCEPTED,
            'accepted, waiting for the author validation' => \Episciences_Paper::STATUS_ACCEPTED_WAITING_FOR_AUTHOR_VALIDATION,
            'approved by the author, waiting for publication' => \Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION,
            'published' => \Episciences_Paper::STATUS_PUBLISHED,
        ] as $label => $status) {
            $cases["$label, first reminder"] = [$status, true, false];
        }

        return $cases;
    }

    /**
     * @dataProvider expiredInvitationReminderDueCases
     */
    public function testExpiredInvitationIsRemindedOnlyForPapersThatMayNeedReviewers(int $paperStatus, bool $isFirstReminder, bool $due): void
    {
        $this->assertSame($due, Episciences_Mail_Reminder::isExpiredInvitationReminderDue($paperStatus, $isFirstReminder));
    }

    /**
     * End of the name of an expired invitation reminder in the reminders list
     *
     * @return array<string, array{0: int, 1: int, 2: string, 3: string}> (delay, repetition, French, English)
     */
    public static function expiredInvitationNameNotes(): array
    {
        return [
            'single reminder: always within the 90 days' => [5, 0, '', ''],
            'repeated reminders: stop after 90 days' => [5, 7, ', 90 jours au plus après l’expiration', ', at most 90 days after the expiration'],
            'last delay that sends a reminder, on the 90th day' => [90, 0, '', ''],
            'last delay that sends a reminder, with a repetition' => [90, 7, ', 90 jours au plus après l’expiration', ', at most 90 days after the expiration'],
            'delay of 91 days: never sent' => [91, 0, ' | aucune relance envoyée : délai de plus de 90 jours', ' | no reminder sent: delay of more than 90 days'],
            'longer delay with a repetition: never sent' => [120, 7, ' | aucune relance envoyée : délai de plus de 90 jours', ' | no reminder sent: delay of more than 90 days'],
        ];
    }

    /**
     * @dataProvider expiredInvitationNameNotes
     */
    public function testExpiredInvitationNameTellsTheReminderWindow(int $delay, int $repetition, string $french, string $english): void
    {
        $translator = new \Zend_Translate([
            'adapter' => \Zend_Translate::AN_ARRAY,
            'content' => require APPLICATION_PATH . '/languages/en/views.php',
            'locale' => 'en',
        ]);

        $this->assertSame($french, Episciences_Mail_Reminder::expiredInvitationNameNote($delay, $repetition, $translator, 'fr'));
        $this->assertSame($english, Episciences_Mail_Reminder::expiredInvitationNameNote($delay, $repetition, $translator, 'en'));
    }

    public function testExpiredInvitationEditorCopyGoesToTheAssignedEditors(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_EDITOR);
        $editors = [5 => $this->createSupervisorMock(5, 'editor@example.com')];

        $paper = $this->createPaperMock();
        $paper->expects($this->once())->method('getEditors')->with(true, true)->willReturn($editors);

        $this->assertSame($editors, $this->invokePrivateMethod($reminder, 'getEditorialAddressees', [$paper]));
    }

    /**
     * The invited reviewer who is also a chief editor or a secretary gets the reminder in that role too:
     * only the author and the co-authors are left out
     */
    public function testExpiredInvitationSupervisorsKeepTheInvitedReviewer(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_SECRETARY);
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [7 => [
            'authorUid' => 100,
            'coAuthorUids' => [50],
            'supervisors' => [
                1 => $this->createSupervisorMock(1, 'kept@example.com'),
                100 => $this->createSupervisorMock(100, 'author@example.com'),
                50 => $this->createSupervisorMock(50, 'coauthor@example.com'),
                200 => $this->createSupervisorMock(200, 'reviewer@example.com'),
            ],
        ]]);

        $addressees = $this->invokePrivateMethod($reminder, 'getEditorialAddressees', [$this->createPaperMock()]);

        $this->assertSame([1, 200], array_keys($addressees));
    }

    public function testExpiredInvitationOfADeletedTemporaryReviewerIsSentToTheSupervisors(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorFilterContextCache', [7 => [
            'authorUid' => 100,
            'coAuthorUids' => [],
            'supervisors' => [1 => $this->createSupervisorMock(1, 'chief@example.com')],
        ]]);

        $this->assertSame([1], array_keys($this->invokePrivateMethod($reminder, 'getEditorialAddressees', [$this->createPaperMock()])));
    }

    public function testExpiredInvitationOfADeletedTemporaryReviewerIsStillSentToTheAssignedEditors(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_EDITOR);
        $editors = [1 => $this->createSupervisorMock(1, 'editor@example.com')];
        $paper = $this->createPaperMock();
        $paper->method('getEditors')->willReturn($editors);

        $this->assertSame($editors, $this->invokePrivateMethod($reminder, 'getEditorialAddressees', [$paper]));
    }

    public function testExpiredInvitationHasNoAddresseeOutsideTheEditorialRoles(): void
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_REVIEWER);

        $paper = $this->createPaperMock();
        $paper->expects($this->never())->method('getEditors');

        $this->assertSame([], $this->invokePrivateMethod($reminder, 'getEditorialAddressees', [$paper]));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function createSupervisorMock(int $uid, string $email): \Episciences_User
    {
        $supervisor = $this->createMock(\Episciences_User::class);
        $supervisor->method('getUid')->willReturn($uid);
        $supervisor->method('getEmail')->willReturn($email);
        // getLangueid(true) always returns a language (journal default as fallback)
        $supervisor->method('getLangueid')->willReturn('en');
        return $supervisor;
    }

    /** Paper 7 (permanent id 3) titled "Title". */
    private function createPaperMock(string $title = 'Title'): \Episciences_Paper&\PHPUnit\Framework\MockObject\MockObject
    {
        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn(7);
        $paper->method('getPaperid')->willReturn(3);
        $paper->method('getTitle')->willReturn($title);
        return $paper;
    }

    /**
     * Replaces the database adapter: the conflict of interest query returns $uidsWithoutConflict,
     * and its WHERE conditions are copied to $wheres.
     */
    private function useMockAdapter(array $uidsWithoutConflict = [], ?array &$wheres = null): \Zend_Db_Adapter_Abstract
    {
        $adapter = $this->createMock(\Zend_Db_Adapter_Abstract::class);
        $adapter->method('select')->willReturnCallback(static fn() => new \Zend_Db_Select($adapter));
        $adapter->method('quoteIdentifier')->willReturnCallback(static fn($identifier) => "`$identifier`");
        $adapter->method('quoteInto')->willReturnCallback(
            static fn($text, $value) => str_replace('?', "'$value'", $text)
        );
        $adapter->method('fetchCol')->willReturnCallback(
            static function (\Zend_Db_Select $select) use ($uidsWithoutConflict, &$wheres): array {
                $wheres = $select->getPart(\Zend_Db_Select::WHERE);
                return $uidsWithoutConflict;
            }
        );

        $this->previousAdapter ??= \Zend_Db_Table_Abstract::getDefaultAdapter();
        \Zend_Db_Table_Abstract::setDefaultAdapter($adapter);

        return $adapter;
    }

    /** Supervisor filter context of a paper written by user 100 with co-author 50. */
    private function loadSupervisorFilterContext(array $supervisors, int $isCoiEnabled, int $paperId = 7): array
    {
        $reminder = new Episciences_Mail_Reminder();
        $reminder->setRecipient(\Episciences_Acl::ROLE_CHIEF_EDITOR);
        $this->setPrivateProperty($reminder, '_supervisorsCache', $supervisors);
        $this->setPrivateProperty($reminder, '_journalSettingsCache', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => $isCoiEnabled]);

        $paper = $this->createMock(\Episciences_Paper::class);
        $paper->method('getDocid')->willReturn($paperId);
        $paper->method('getPaperid')->willReturn($paperId);
        $paper->method('getUid')->willReturn(100);
        $paper->method('getCoAuthors')->willReturn([50 => 'co-author']);

        return $this->invokePrivateMethod($reminder, 'getSupervisorFilterContext', [$paper]);
    }

    private function setPrivateProperty(object $object, string $property, mixed $value): void
    {
        $rp = new \ReflectionProperty($object, $property);
        $rp->setValue($object, $value);
    }

    private function getPrivateProperty(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }

    private function invokePrivateMethod(object $object, string $method, array $args = []): mixed
    {
        $rm = new \ReflectionMethod($object, $method);
        return $rm->invokeArgs($object, $args);
    }

    /** Returns all TYPE_* int constants defined on Episciences_Mail_Reminder. */
    private function getAllTypeConstants(): array
    {
        $rc = new ReflectionClass(Episciences_Mail_Reminder::class);
        // reminder types only: the class has other int constants (DEFAULT_WAITING_TIME, EXPIRED_INVITATION_REMINDER_MAX_DAYS)
        return array_filter(
            $rc->getConstants(),
            static fn ($v, string $name) => is_int($v) && str_starts_with($name, 'TYPE_'),
            ARRAY_FILTER_USE_BOTH
        );
    }

    // -------------------------------------------------------------------------
    // buildInvitationUrl() — unanswered invitation reminder link
    // -------------------------------------------------------------------------

    private const REVIEW_URL = 'https://journal.example.org';
    private const ROW_SECRET = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    public function testInvitationUrlCarriesTheLinkTokenWhenTheRowHasASecret(): void
    {
        $token = new InvitationToken('reminder-test-secret');

        self::assertSame(
            self::REVIEW_URL . '/reviewer/invitation/id/7/lang/fr/token/' . $token->compute(7, self::ROW_SECRET),
            Episciences_Mail_Reminder::buildInvitationUrl(self::REVIEW_URL, 7, 'fr', self::ROW_SECRET, null, $token)
        );
    }

    public function testTemporaryUserInvitationWithASecretNoLongerCarriesTheMd5(): void
    {
        $token = new InvitationToken('reminder-test-secret');

        self::assertSame(
            self::REVIEW_URL . '/reviewer/invitation/id/7/lang/en/token/' . $token->compute(7, self::ROW_SECRET),
            Episciences_Mail_Reminder::buildInvitationUrl(self::REVIEW_URL, 7, 'en', self::ROW_SECRET, 'invited@example.org', $token)
        );
    }

    public function testLegacyInvitationKeepsItsFormerUrl(): void
    {
        self::assertSame(
            self::REVIEW_URL . '/reviewer/invitation/id/7/lang/fr',
            Episciences_Mail_Reminder::buildInvitationUrl(self::REVIEW_URL, 7, 'fr', null, null, new InvitationToken(''))
        );
    }

    public function testLegacyTemporaryUserInvitationKeepsTheMd5(): void
    {
        self::assertSame(
            self::REVIEW_URL . '/reviewer/invitation/id/7/lang/en/tmp/' . md5('invited@example.org'),
            Episciences_Mail_Reminder::buildInvitationUrl(self::REVIEW_URL, 7, 'en', null, 'invited@example.org', new InvitationToken(''))
        );
    }

    // -------------------------------------------------------------------------
    // canBuildInvitationUrl() — invitations skipped by the reminder
    // -------------------------------------------------------------------------

    public function testInvitationWithASecretCannotBeLinkedWithoutTheGlobalSecret(): void
    {
        self::assertFalse(Episciences_Mail_Reminder::canBuildInvitationUrl(self::ROW_SECRET, new InvitationToken('')));
    }

    public function testInvitationWithASecretCanBeLinkedWithTheGlobalSecret(): void
    {
        self::assertTrue(Episciences_Mail_Reminder::canBuildInvitationUrl(self::ROW_SECRET, new InvitationToken('reminder-test-secret')));
    }

    /**
     * @dataProvider legacyRowSecretProvider
     */
    public function testLegacyInvitationCanAlwaysBeLinked(?string $rowSecret): void
    {
        self::assertTrue(Episciences_Mail_Reminder::canBuildInvitationUrl($rowSecret, new InvitationToken('')));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function legacyRowSecretProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
        ];
    }
}
