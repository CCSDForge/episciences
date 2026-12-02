<?php

namespace unit\library\Episciences\Mail;

use Episciences_Mail;
use Episciences_Mail_Tags;
use Episciences_Review;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Zend_Db_Table_Abstract;

/**
 * Unit tests for Episciences_Mail.
 *
 * The constructor requires a live DB (calls Episciences_ReviewsManager::find()).
 * All tests use getMockBuilder()->disableOriginalConstructor()->onlyMethods([])->getMock()
 * to obtain a real instance without running the constructor.
 *
 * DB-dependent methods (getHistory, getHistoryQuery, log, find) are covered via
 * source-inspection tests that verify security fixes without requiring a real DB.
 *
 * Bugs documented:
 *   S1 — getHistoryQuery(): implode(',', $docIds) injected into sprintf() without
 *        sanitisation → SQL injection if $docIds contains non-numeric strings.
 *        Fix: array_map('intval', array_filter($docIds, 'is_numeric')) before implode.
 *
 * @covers Episciences_Mail
 */
final class Episciences_MailTest extends TestCase
{
    private Episciences_Mail $mail;

    protected function setUp(): void
    {
        $this->mail = $this->getMockBuilder(Episciences_Mail::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
    }

    // =========================================================================
    // Status constants
    // =========================================================================

    public function testStatusSuccessConstant(): void
    {
        self::assertSame(1, Episciences_Mail::STATUS_SUCCESS);
    }

    public function testStatusFailedInvalidDirConstant(): void
    {
        self::assertSame(2, Episciences_Mail::STATUS_FAILED_INVALID_DIR);
    }

    public function testStatusFailedNoRecipientsConstant(): void
    {
        self::assertSame(3, Episciences_Mail::STATUS_FAILED_NO_RECIPIENTS);
    }

    public function testStatusFailedMailStorageCreationConstant(): void
    {
        self::assertSame(4, Episciences_Mail::STATUS_FAILED_MAIL_STORAGE_CREATION);
    }

    public function testStatusFailedXmlFileCreationConstant(): void
    {
        self::assertSame(5, Episciences_Mail::STATUS_FAILED_XML_FILE_CREATION);
    }

    public function testStatusFailedXmlFileNoWrittenConstant(): void
    {
        self::assertSame(6, Episciences_Mail::STATUS_FAILED_XML_FILE_NO_WRITTEN);
    }

    public function testStatusFailedDbLogConstant(): void
    {
        self::assertSame(7, Episciences_Mail::STATUS_FAILED_DB_LOG);
    }

    // =========================================================================
    // Header constants
    // =========================================================================

    public function testHeaderConstantsHaveExpectedValues(): void
    {
        self::assertSame('Reply-To', Episciences_Mail::HEADER_REPLY_TO);
        self::assertSame('Return-Path', Episciences_Mail::HEADER_RETURN_PATH);
        self::assertSame('To', Episciences_Mail::HEADER_TO);
        self::assertSame('Cc', Episciences_Mail::HEADER_CC);
        self::assertSame('Bcc', Episciences_Mail::HEADER_BCC);
        self::assertSame('Disposition-Notification-To', Episciences_Mail::HEADER_DISPOSITION_NOTIFICATION_TO);
        self::assertSame('From', Episciences_Mail::HEADER_FROM);
    }

    // =========================================================================
    // addTag / getTags / clearTags
    // =========================================================================

    public function testDefaultTagsIsEmptyArray(): void
    {
        self::assertSame([], $this->mail->getTags());
    }

    public function testAddTagStoresKeyValue(): void
    {
        $this->mail->addTag('%%FOO%%', 'bar');
        self::assertSame(['%%FOO%%' => 'bar'], $this->mail->getTags());
    }

    public function testAddTagOverwritesDuplicateKey(): void
    {
        $this->mail->addTag('%%KEY%%', 'first');
        $this->mail->addTag('%%KEY%%', 'second');
        self::assertSame(['%%KEY%%' => 'second'], $this->mail->getTags());
    }

    public function testAddMultipleTags(): void
    {
        $this->mail->addTag('%%A%%', '1');
        $this->mail->addTag('%%B%%', '2');
        self::assertSame(['%%A%%' => '1', '%%B%%' => '2'], $this->mail->getTags());
    }

    public function testClearTagsResetsToEmptyArray(): void
    {
        $this->mail->addTag('%%FOO%%', 'bar');
        $this->mail->clearTags();
        self::assertSame([], $this->mail->getTags());
    }

    public function testClearTagsOnEmptyArrayIsNoop(): void
    {
        $this->mail->clearTags();
        self::assertSame([], $this->mail->getTags());
    }

    // =========================================================================
    // cleanRemainingTags — pure regex, no DB
    // =========================================================================

    public function testCleanRemainingTagsRemovesUnreplacedPatterns(): void
    {
        $result = $this->mail->cleanRemainingTags('Hello %%UNKNOWN_TAG%% world');
        self::assertSame('Hello  world', $result);
    }

    public function testCleanRemainingTagsRemovesMultiplePatterns(): void
    {
        $result = $this->mail->cleanRemainingTags('%%A%% foo %%B_C%%');
        self::assertSame(' foo ', $result);
    }

    public function testCleanRemainingTagsLeavesNormalTextUntouched(): void
    {
        $result = $this->mail->cleanRemainingTags('No tags here.');
        self::assertSame('No tags here.', $result);
    }

    public function testCleanRemainingTagsReturnsEmptyStringAsIs(): void
    {
        $result = $this->mail->cleanRemainingTags('');
        self::assertSame('', $result);
    }

    public function testCleanRemainingTagsDoesNotRemovePartialPattern(): void
    {
        // Single % delimiters are not the %%...%% pattern
        $result = $this->mail->cleanRemainingTags('%NOT_A_TAG%');
        self::assertSame('%NOT_A_TAG%', $result);
    }

    // =========================================================================
    // replaceTags — replaces known tags, cleans remainder
    // =========================================================================

    public function testReplaceTagsSubstitutesKnownTags(): void
    {
        $this->mail->addTag('%%NAME%%', 'Alice');
        $result = $this->mail->replaceTags('Hello %%NAME%%!');
        self::assertStringContainsString('Alice', $result);
    }

    public function testReplaceTagsRemovesUnknownTags(): void
    {
        $result = $this->mail->replaceTags('Text %%GHOST_TAG%% end');
        self::assertStringNotContainsString('%%GHOST_TAG%%', $result);
    }

    public function testReplaceTagsConvertsTheLineBreaksOfAPlainTextTemplate(): void
    {
        $this->mail->addTag('%%NAME%%', 'Alice');

        self::assertSame('Dear Alice,<br />Thanks', $this->mail->replaceTags("Dear %%NAME%%,\nThanks"));
    }

    public function testReplaceTagsKeepsTheListsOfACustomisedTemplate(): void
    {
        $this->mail->addTag('%%MESSAGE%%', "line 1\nline 2");

        self::assertSame(
            '<p>Please send:</p><ul><li>sources</li><li>figures</li></ul><p>line 1<br />line 2</p>',
            $this->mail->replaceTags("<p>Please send:</p>\n<ul>\n<li>sources</li>\n<li>figures</li>\n</ul>\n<p>%%MESSAGE%%</p>")
        );
    }

    public function testReplaceTagsReturnsFalsyUnchanged(): void
    {
        // replaceTags() only processes truthy $text
        self::assertFalse($this->mail->replaceTags(false));
        self::assertNull($this->mail->replaceTags(null));
        self::assertSame('', $this->mail->replaceTags(''));
    }

    // =========================================================================
    // getRawBody / setRawBody
    // =========================================================================

    public function testGetRawBodyReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getRawBody());
    }

    public function testSetRawBodyStoresValue(): void
    {
        $this->mail->setRawBody('<p>Hello</p>');
        self::assertSame('<p>Hello</p>', $this->mail->getRawBody());
    }

    public function testSetRawBodyAcceptsEmptyString(): void
    {
        $this->mail->setRawBody('');
        self::assertSame('', $this->mail->getRawBody());
    }

    // =========================================================================
    // getId / setId — only numeric values accepted
    // =========================================================================

    public function testGetIdReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getId());
    }

    public function testSetIdWithNumericIntegerStoresValue(): void
    {
        $this->mail->setId(42);
        self::assertSame(42, $this->mail->getId());
    }

    public function testSetIdWithNumericStringStoresValue(): void
    {
        $this->mail->setId('99');
        self::assertSame('99', $this->mail->getId());
    }

    public function testSetIdWithNonNumericStringDoesNotStore(): void
    {
        $this->mail->setId('abc');
        self::assertNull($this->mail->getId());
    }

    public function testSetIdReturnsFluent(): void
    {
        self::assertInstanceOf(Episciences_Mail::class, $this->mail->setId(1));
    }

    // =========================================================================
    // setRvid / getRvid
    // =========================================================================

    public function testSetRvidStoresValue(): void
    {
        $this->mail->setRvid(10);
        self::assertSame(10, $this->mail->getRvid());
    }

    public function testSetRvidReturnsFluent(): void
    {
        self::assertInstanceOf(Episciences_Mail::class, $this->mail->setRvid(5));
    }

    // =========================================================================
    // getSendDate / setSendDate
    // =========================================================================

    public function testGetSendDateReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getSendDate());
    }

    public function testSetSendDateStoresValue(): void
    {
        $this->mail->setSendDate('2024-01-15 10:00:00');
        self::assertSame('2024-01-15 10:00:00', $this->mail->getSendDate());
    }

    public function testSetSendDateReturnsFluent(): void
    {
        self::assertInstanceOf(Episciences_Mail::class, $this->mail->setSendDate('2024-01-01'));
    }

    // =========================================================================
    // addAttachedFile / getAttachments
    // =========================================================================

    public function testGetAttachmentsReturnsEmptyArrayByDefault(): void
    {
        self::assertSame([], $this->mail->getAttachments());
    }

    public function testAddAttachedFileAppendsToArray(): void
    {
        $this->mail->addAttachedFile('/path/to/file.pdf');
        self::assertSame(['/path/to/file.pdf'], $this->mail->getAttachments());
    }

    public function testAddMultipleAttachedFiles(): void
    {
        $this->mail->addAttachedFile('/a.pdf');
        $this->mail->addAttachedFile('/b.pdf');
        self::assertSame(['/a.pdf', '/b.pdf'], $this->mail->getAttachments());
    }

    // =========================================================================
    // getUid / setUid
    // =========================================================================

    public function testGetUidReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getUid());
    }

    public function testSetUidStoresInt(): void
    {
        $this->mail->setUid(42);
        self::assertSame(42, $this->mail->getUid());
    }

    public function testSetUidWithNullResetsToNull(): void
    {
        $this->mail->setUid(42);
        $this->mail->setUid(null);
        self::assertNull($this->mail->getUid());
    }

    public function testSetUidReturnsFluent(): void
    {
        self::assertInstanceOf(Episciences_Mail::class, $this->mail->setUid(1));
    }

    // =========================================================================
    // isAutomatic / setIsAutomatic
    // =========================================================================

    public function testIsAutomaticReturnsFalseByDefault(): void
    {
        self::assertFalse($this->mail->isAutomatic());
    }

    public function testSetIsAutomaticToTrue(): void
    {
        $this->mail->setIsAutomatic(true);
        self::assertTrue($this->mail->isAutomatic());
    }

    public function testSetIsAutomaticToFalse(): void
    {
        $this->mail->setIsAutomatic(true);
        $this->mail->setIsAutomatic(false);
        self::assertFalse($this->mail->isAutomatic());
    }

    // =========================================================================
    // hasATemplate / getTemplatePath / getTemplateName
    // =========================================================================

    public function testGetTemplatePathReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getTemplatePath());
    }

    public function testGetTemplateNameReturnsNullByDefault(): void
    {
        self::assertNull($this->mail->getTemplateName());
    }

    public function testHasATemplateReturnsFalseWhenNeitherSet(): void
    {
        $rm = new \ReflectionMethod(Episciences_Mail::class, 'hasATemplate');
        $rm->setAccessible(true);
        self::assertFalse($rm->invoke($this->mail));
    }

    public function testHasATemplateReturnsFalseWhenOnlyPathSet(): void
    {
        $rp = new \ReflectionProperty(Episciences_Mail::class, '_templatePath');
        $rp->setAccessible(true);
        $rp->setValue($this->mail, '/some/path');

        $rm = new \ReflectionMethod(Episciences_Mail::class, 'hasATemplate');
        $rm->setAccessible(true);
        self::assertFalse($rm->invoke($this->mail));
    }

    public function testHasATemplateReturnsFalseForNonExistentFile(): void
    {
        $rp = new \ReflectionProperty(Episciences_Mail::class, '_templatePath');
        $rp->setAccessible(true);
        $rp->setValue($this->mail, '/non/existent/path');

        $rn = new \ReflectionProperty(Episciences_Mail::class, '_templateName');
        $rn->setAccessible(true);
        $rn->setValue($this->mail, 'template.html');

        $rm = new \ReflectionMethod(Episciences_Mail::class, 'hasATemplate');
        $rm->setAccessible(true);
        self::assertFalse($rm->invoke($this->mail));
    }

    // =========================================================================
    // addTo / addCc / addBcc — empty guard, fluent return $this — source inspection
    // =========================================================================

    public function testAddToSourceContainsEmptyGuard(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, 'addTo');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        self::assertStringContainsString('empty($email)', $source);
        // Fluent contract: the method must return $this, never break the chain with return false.
        self::assertStringContainsString('return $this', $source);
        self::assertStringNotContainsString('return false', $source);
    }

    public function testAddCcSourceContainsEmptyGuard(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, 'addCc');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        self::assertStringContainsString('empty($email)', $source);
        self::assertStringContainsString('return $this', $source);
        self::assertStringNotContainsString('return false', $source);
    }

    public function testAddBccSourceContainsEmptyGuard(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, 'addBcc');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        self::assertStringContainsString('empty($email)', $source);
        self::assertStringContainsString('return $this', $source);
        self::assertStringNotContainsString('return false', $source);
    }

    // =========================================================================
    // __construct() — %%REVIEW_CODE%% tag uses the review's custom mail display
    // code (SETTING_MAIL_DISPLAY_CODE) when set, falling back to RVCODE — source
    // inspection, since the constructor requires a live DB (Episciences_ReviewsManager::find()).
    // =========================================================================

    public function testConstructSourceFallsBackToRvcodeForReviewCodeTag(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, '__construct');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString('$review->getMailDisplayCode()', $source);
        self::assertStringContainsString(': RVCODE', $source);
        self::assertStringContainsString('TAG_REVIEW_CODE, $mailDisplayCode', $source);
    }

    // =========================================================================
    // Security S1 — SQL injection via $docIds in getHistoryQuery()
    // =========================================================================

    /**
     * Regression S1: getHistoryQuery() must sanitise $docIds via array_map('intval', ...)
     * before passing them to sprintf() / raw SQL.
     */
    public function testGetHistoryQuerySanitisesDocIdsWithIntval(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, 'getHistoryQuery');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString(
            "array_map('intval',",
            $source,
            "Security S1: getHistoryQuery() must cast \$docIds elements to int via array_map('intval', ...)"
        );
        self::assertStringContainsString(
            "array_filter(\$docIds, 'is_numeric')",
            $source,
            "Security S1: getHistoryQuery() must filter non-numeric values via array_filter(..., 'is_numeric')"
        );
    }

    /**
     * Regression S1: UID from Episciences_Auth::getUid() must also be cast to int.
     */
    public function testGetHistoryQueryCastsUidToInt(): void
    {
        $method = new ReflectionMethod(Episciences_Mail::class, 'getHistoryQuery');
        $lines  = file($method->getFileName());
        $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertMatchesRegularExpression(
            '/\(int\)\s*Episciences_Auth::getUid\(\)/',
            $source,
            'Security S1: Episciences_Auth::getUid() result must be cast to (int) before SQL injection'
        );
    }

    /**
     * Regression: the DataTable search term must be bound (quoted by the adapter),
     * never interpolated into the WHERE clause.
     */
    public function testDataTableMailsSearchQueryQuotesSearchTerm(): void
    {
        $sql = $this->buildSearchSql("'; DROP TABLE users; --");

        // The quote is escaped by the adapter, so the term stays inside the string literal
        self::assertStringContainsString("'%\\'; DROP TABLE users; --%'", $sql);
        self::assertSame(5, substr_count($sql, 'LIKE'));
    }

    /**
     * LIKE wildcards typed by the user must be matched literally.
     */
    public function testDataTableMailsSearchQueryEscapesLikeWildcards(): void
    {
        $sql = $this->buildSearchSql('50%_off');

        self::assertSame(5, substr_count($sql, "'%50\\\\%\\\\_off%'"));
    }

    private function buildSearchSql(string $word): string
    {
        $select = Zend_Db_Table_Abstract::getDefaultAdapter()->select()->from('MAIL_LOG');
        $method = new ReflectionMethod(Episciences_Mail::class, 'dataTableMailsSearchQuery');

        return $method->invoke($this->mail, $select, $word)->assemble();
    }

    // =========================================================================
    // Sanitisation logic (pure, no DB)
    // =========================================================================

    /**
     * Verify the sanitisation pattern itself: array_map('intval', array_filter(..., 'is_numeric'))
     * correctly drops non-numeric values and casts remaining ones to int.
     */
    public function testSanitisationPatternDropsMaliciousIds(): void
    {
        $malicious = ['1', '2 OR 1=1', "'; DROP TABLE mail_log; --", '3', ''];
        $safe      = array_map('intval', array_filter($malicious, 'is_numeric'));

        self::assertSame([1, 3], array_values($safe));
    }

    public function testSanitisationPatternPreservesValidIds(): void
    {
        $valid = ['42', '100', '7'];
        $safe  = array_map('intval', array_filter($valid, 'is_numeric'));

        self::assertSame([42, 100, 7], array_values($safe));
    }

    public function testSanitisationPatternReturnsEmptyArrayForAllInvalid(): void
    {
        $invalid = ['abc', 'OR 1=1', '--', ''];
        $safe    = array_map('intval', array_filter($invalid, 'is_numeric'));

        self::assertSame([], array_values($safe));
    }

    public function testSanitisationPatternCastsStringIntegersCorrectly(): void
    {
        $input = ['0', '1', '999'];
        $safe  = array_map('intval', array_filter($input, 'is_numeric'));

        self::assertSame([0, 1, 999], array_values($safe));
    }

    // =========================================================================
    // setDocid / getPaperId / static $_cache
    //
    // getPaperId() falls back to a real DB query (Episciences_PapersManager::
    // partialGetQuery()) only on a cache miss, so these tests either supply
    // $paperId explicitly to setDocid() (no query) or pre-seed the private
    // static $_cache via reflection to force a cache hit. The real query path
    // is not covered here for the same reason as getHistory()/log()/find():
    // it requires a live DB (see class docblock).
    // =========================================================================

    protected function tearDown(): void
    {
        Episciences_Mail::clearCache();
    }

    private function seedPaperIdCache(array $cache): void
    {
        $rp = new \ReflectionProperty(Episciences_Mail::class, '_cache');
        $rp->setAccessible(true);
        $rp->setValue(null, $cache);
    }

    private function invokeGetPaperId(Episciences_Mail $mail): ?int
    {
        $rm = new ReflectionMethod(Episciences_Mail::class, 'getPaperId');
        $rm->setAccessible(true);
        return $rm->invoke($mail);
    }

    public function testSetDocidCastsDocidToInt(): void
    {
        $this->mail->setDocid('5', 1);
        self::assertSame(5, $this->mail->getDocid());
    }

    public function testSetDocidUsesNormalizedDocidForTagsAndUrls(): void
    {
        $this->mail->setDocid('5foo', 1);

        $tags = $this->mail->getTags();
        self::assertSame(5, $tags[Episciences_Mail_Tags::TAG_PAPER_ID]);
        self::assertSame(5, $this->mail->getDocid());
    }

    public function testSetDocidReturnsFluent(): void
    {
        self::assertInstanceOf(Episciences_Mail::class, $this->mail->setDocid(1, 1));
    }

    public function testSetDocidAlwaysSetsPaperIdTag(): void
    {
        $this->mail->setDocid(42, 42);
        self::assertSame(42, $this->mail->getTags()[Episciences_Mail_Tags::TAG_PAPER_ID]);
    }

    public function testSetDocidWithExplicitPaperIdSetsPermanentArticleIdTag(): void
    {
        $this->mail->setDocid(10, 999);
        self::assertSame(999, $this->mail->getTags()[Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID]);
    }

    public function testSetDocidWithExplicitPaperIdDoesNotConsultCache(): void
    {
        // seed a decoy value under the same docid: the explicit $paperId must win
        $this->seedPaperIdCache([10 => 111]);

        $this->mail->setDocid(10, 999);

        self::assertSame(999, $this->mail->getTags()[Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID]);
    }

    public function testSetDocidFallsBackToCachedPaperIdWhenNoneGiven(): void
    {
        $this->seedPaperIdCache([10 => 777]);

        $this->mail->setDocid(10);

        self::assertSame(777, $this->mail->getTags()[Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID]);
    }

    public function testSetDocidRemovesStalePermanentArticleIdTagWhenResolutionFails(): void
    {
        // simulate an Episciences_Mail instance reused across documents: the
        // previous document's tag must not leak into the new one
        $this->mail->addTag(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID, 555);
        $this->seedPaperIdCache([20 => null]);

        $this->mail->setDocid(20);

        self::assertArrayNotHasKey(Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID, $this->mail->getTags());
    }

    public function testGetPaperIdCacheIsKeyedPerDocid(): void
    {
        $this->seedPaperIdCache([1 => 100, 2 => 200]);

        $rp = new \ReflectionProperty(Episciences_Mail::class, '_docid');
        $rp->setAccessible(true);

        $rp->setValue($this->mail, 1);
        self::assertSame(100, $this->invokeGetPaperId($this->mail));

        $rp->setValue($this->mail, 2);
        self::assertSame(200, $this->invokeGetPaperId($this->mail));
    }

    public function testClearCacheResetsStaticCache(): void
    {
        $this->seedPaperIdCache([1 => 100]);

        Episciences_Mail::clearCache();

        $rp = new \ReflectionProperty(Episciences_Mail::class, '_cache');
        $rp->setAccessible(true);
        self::assertSame([], $rp->getValue());
    }

    // =========================================================================
    // setDocid: generated URLs use the address of the mail's own journal
    // (RVCODE is null in CLI commands processing several journals): the manager
    // address for a journal migrated to it, its sub-domain otherwise
    // =========================================================================

    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function journalAddresses(): iterable
    {
        // [is_new_front_switched, MANAGER_APPLICATION_URL (null: not set), expected base URL (null: sub-domain)]
        yield 'not migrated' => ['no', 'https://manager.example.org/', null];
        yield 'migrated' => ['yes', 'https://manager.example.org/', 'https://manager.example.org/dev'];
        yield 'migrated, manager address not set' => ['yes', null, null];
        yield 'migrated, manager address empty' => ['yes', '', null];
    }

    /**
     * @dataProvider journalAddresses
     */
    public function testSetDocidBuildsUrlsWithTheJournalAddress(string $switched, ?string $managerUrl, ?string $expectedBaseUrl): void
    {
        $review = new Episciences_Review();
        $review->setCode('dev');
        $review->setIsNewFrontSwitched($switched);

        $hadManagerUrl = array_key_exists('MANAGER_APPLICATION_URL', $_ENV);
        $previous = $_ENV['MANAGER_APPLICATION_URL'] ?? null;

        if ($managerUrl === null) {
            unset($_ENV['MANAGER_APPLICATION_URL']);
        } else {
            $_ENV['MANAGER_APPLICATION_URL'] = $managerUrl;
        }

        try {
            (new ReflectionMethod(Episciences_Mail::class, 'applyReview'))->invoke($this->mail, $review);
            $this->mail->setDocid(42, 7);
        } finally {
            if ($hadManagerUrl) {
                $_ENV['MANAGER_APPLICATION_URL'] = $previous;
            } else {
                unset($_ENV['MANAGER_APPLICATION_URL']);
            }
        }

        $tags = $this->mail->getTags();
        $baseUrl = $expectedBaseUrl ?? SERVER_PROTOCOL . '://dev.' . DOMAIN;

        self::assertSame($baseUrl . '/42', $tags[Episciences_Mail_Tags::TAG_PAPER_VIEW_URL]);
        self::assertSame($baseUrl . '/administratepaper/view/id/42', $tags[Episciences_Mail_Tags::TAG_PAPER_ADMINISTRATION_URL]);
        self::assertSame($baseUrl . '/paper/rating/id/42', $tags[Episciences_Mail_Tags::TAG_PAPER_RATING_URL]);
    }

    // =========================================================================
    // isInHistory: a single mail log entry is scoped like the history list
    // =========================================================================

    public function testIsInHistoryRejectsNonPositiveIdWithoutQuerying(): void
    {
        self::assertFalse($this->mail->isInHistory(0, [1, 2]));
        self::assertFalse($this->mail->isInHistory(-5, [1, 2]));
    }

    private function assembleHistoryEntryQuery(int $id, array $docIds, array $options = []): string
    {
        $this->mail->setRvid(3);
        $method = new ReflectionMethod(Episciences_Mail::class, 'getHistoryEntryQuery');
        $method->setAccessible(true);
        return $method->invoke($this->mail, $id, $docIds, $options)->assemble();
    }

    public function testHistoryEntryQueryIsScopedByIdAndJournal(): void
    {
        $sql = $this->assembleHistoryEntryQuery(42, [10, 11]);

        self::assertStringContainsString('(ID = 42)', $sql);
        self::assertStringContainsString('(RVID = 3)', $sql);
        self::assertStringContainsString('DOCID IN (10,11)', $sql);
    }

    public function testHistoryEntryQueryStrictModeExcludesMailsWithoutDocument(): void
    {
        $sql = $this->assembleHistoryEntryQuery(42, [10], ['strict' => true]);

        self::assertStringNotContainsString('DOCID IS NULL', $sql);
        self::assertStringContainsString('DOCID IN (10)', $sql);
    }

    public function testHistoryEntryQueryWithoutAllowedDocumentsOnlyKeepsOwnOrGeneralMails(): void
    {
        $sql = $this->assembleHistoryEntryQuery(42, []);

        self::assertStringNotContainsString('DOCID IN', $sql);
        self::assertStringContainsString('DOCID IS NULL OR UID', $sql);
    }

    public function testHistoryEntryQueryIgnoresSearchFilter(): void
    {
        $sql = $this->assembleHistoryEntryQuery(42, [10], ['search' => 'anything']);

        self::assertStringNotContainsString('LIKE', $sql);
    }

    // =========================================================================
    // Credential-bearing links must not reach the mail log
    // =========================================================================

    public function testLoggableBodyMasksTokenLink(): void
    {
        $url = 'https://example.org/user/resetpassword/token/abc123';
        $this->mail->setRawBody('Reset: ' . Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK);
        $this->mail->addTag(Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK, $url);

        $method = new ReflectionMethod(Episciences_Mail::class, 'getLoggableBody');
        $method->setAccessible(true);
        $logged = $method->invoke($this->mail);

        self::assertStringNotContainsString('abc123', $logged);
        self::assertStringContainsString('Reset:', $logged);
        // The mail actually sent still carries the real link
        self::assertStringContainsString('abc123', $this->mail->getBody());
    }

    public function testLoggableBodyMasksUsernameList(): void
    {
        $this->mail->setRawBody('Logins: ' . Episciences_Mail_Tags::TAG_MAIL_ACCOUNT_USERNAME_LIST);
        $this->mail->addTag(Episciences_Mail_Tags::TAG_MAIL_ACCOUNT_USERNAME_LIST, '- jdoe');

        $method = new ReflectionMethod(Episciences_Mail::class, 'getLoggableBody');
        $method->setAccessible(true);

        self::assertStringNotContainsString('jdoe', $method->invoke($this->mail));
    }

    public function testLoggableBodyUnchangedWithoutTokenTag(): void
    {
        $this->mail->setRawBody('Hello');

        $method = new ReflectionMethod(Episciences_Mail::class, 'getLoggableBody');
        $method->setAccessible(true);

        self::assertSame('Hello', $method->invoke($this->mail));
    }

    public function testLoggableBodyMasksUsernameAndInvitationLinks(): void
    {
        $this->mail->setRawBody(sprintf(
            '%s %s %s',
            Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME,
            Episciences_Mail_Tags::TAG_INVITATION_URL,
            Episciences_Mail_Tags::TAG_INVITATION_LINK
        ));
        $this->mail->addTag(Episciences_Mail_Tags::TAG_RECIPIENT_USERNAME, 'jdoe');
        $this->mail->addTag(Episciences_Mail_Tags::TAG_INVITATION_URL, 'https://example.org/inv/secret1');
        $this->mail->addTag(Episciences_Mail_Tags::TAG_INVITATION_LINK, 'https://example.org/inv/secret2');

        $method = new ReflectionMethod(Episciences_Mail::class, 'getLoggableBody');
        $method->setAccessible(true);
        $logged = $method->invoke($this->mail);

        self::assertStringNotContainsString('jdoe', $logged);
        self::assertStringNotContainsString('secret1', $logged);
        self::assertStringNotContainsString('secret2', $logged);
    }

    public function testLoggableBodyMasksEmailChangeCancelLinkAndRequestIp(): void
    {
        $this->mail->setRawBody(sprintf('%s %s', Episciences_Mail_Tags::TAG_CANCEL_LINK, Episciences_Mail_Tags::TAG_REQUEST_IP));
        $this->mail->addTag(Episciences_Mail_Tags::TAG_CANCEL_LINK, 'https://example.org/user/cancelemailchange/token/secret3');
        $this->mail->addTag(Episciences_Mail_Tags::TAG_REQUEST_IP, '203.0.113.7');

        $method = new ReflectionMethod(Episciences_Mail::class, 'getLoggableBody');
        $method->setAccessible(true);
        $logged = $method->invoke($this->mail);

        self::assertStringNotContainsString('secret3', $logged);
        self::assertStringNotContainsString('203.0.113.7', $logged);
    }

    public function testLogDataContentIsMasked(): void
    {
        $url = 'https://example.org/user/reset/token/abc123';
        $this->mail->setRawBody('Reset: ' . Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK);
        $this->mail->addTag(Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK, $url);

        $method = new ReflectionMethod(Episciences_Mail::class, 'buildLogData');
        $method->setAccessible(true);
        $data = $method->invoke($this->mail, 1, 'a@example.org', 'a@example.org', 'b@example.org', null, null, null);

        self::assertStringNotContainsString('abc123', $data['CONTENT']);
        self::assertStringContainsString('Reset:', $data['CONTENT']);
    }

    public function testFailureDetailsBodyIsMasked(): void
    {
        $this->mail->setRawBody('Reset: ' . Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK);
        $this->mail->addTag(Episciences_Mail_Tags::TAG_TOKEN_VALIDATION_LINK, 'https://example.org/user/reset/token/abc123');

        $method = new ReflectionMethod(Episciences_Mail::class, 'buildFailureDetails');
        $method->setAccessible(true);
        $details = $method->invoke($this->mail);

        self::assertStringNotContainsString('abc123', $details['body']);
        self::assertStringContainsString('Reset:', $details['body']);
    }

    // =========================================================================
    // getDecodedSubject()
    // =========================================================================

    public function testGetDecodedSubjectDecodesTheEncodedSubject(): void
    {
        // Constructor-free double: the constructor looks up the journal and the mail path
        $mail = $this->getMockBuilder(Episciences_Mail::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSubject'])
            ->getMock();
        $mail->method('getSubject')->willReturn('=?UTF-8?Q?R=C3=A9vision_demand=C3=A9e?=');

        self::assertSame('Révision demandée', $mail->getDecodedSubject());
    }

    public function testGetDecodedSubjectWithoutSubjectReturnsAnEmptyStringWithoutDeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $subject = $this->mail->getDecodedSubject();
        } finally {
            restore_error_handler();
        }

        self::assertSame('', $subject);
        self::assertSame([], $deprecations);
    }
}
