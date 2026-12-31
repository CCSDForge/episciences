<?php

namespace unit\library\Episciences\submit;

use Ccsd_Error;
use Episciences_Paper;
use Episciences_Repositories;
use Episciences_Submit;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Unit tests for Episciences_Submit private methods.
 *
 * GROUP A — Private helpers of getDoc():
 *   assertDateTimeVersion(), assertVersion(), assertHalSubmissionAllowed(),
 *   buildCcsdErrorResult(), buildGenericErrorResult(), assertNewVersionConsistency()
 *
 * GROUP C — Private helpers of saveDoc():
 *   parseEnrichment(), errorResult(), canAutoAssign(), getSuggestedEditorsFromPost()
 *
 * All tests are DB-free where possible. Methods that require an Episciences_Submit
 * instance use new Episciences_Submit() which sets $this->_db from the default adapter.
 * Tests for instance methods only exercise logic that does not reach $this->_db.
 *
 * @covers Episciences_Submit
 */
final class Episciences_Submit_PrivateMethodsTest extends TestCase
{
    // =========================================================================
    // Helpers
    // =========================================================================

    private function invoke(string $method, array $args = [], bool $static = true): mixed
    {
        $rm = new ReflectionMethod(Episciences_Submit::class, $method);
        $rm->setAccessible(true);
        return $static ? $rm->invokeArgs(null, $args) : $rm->invokeArgs(new Episciences_Submit(), $args);
    }

    private const FAKE_DSPACE_REPOID = 9999;

    /** Create a mock Episciences_Paper with getVersion(), getIdentifier(), and getRepoid() stubs. */
    private function mockPaper(float $version, string $identifier = '', int $repoid = 0): Episciences_Paper
    {
        $mock = $this->createMock(Episciences_Paper::class);
        $mock->method('getVersion')->willReturn($version);
        $mock->method('getIdentifier')->willReturn($identifier);
        $mock->method('getRepoid')->willReturn($repoid);
        return $mock;
    }

    /** Inject a fake DSpace repository into the static Repositories cache. */
    private function setUpFakeDspaceRepo(): void
    {
        $rp = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $rp->setAccessible(true);
        $rp->setValue(null, [
            self::FAKE_DSPACE_REPOID => [
                Episciences_Repositories::REPO_LABEL => 'Fake DSpace',
                Episciences_Repositories::REPO_TYPE  => Episciences_Repositories::TYPE_DSPACE,
            ],
        ]);
    }

    /** Reset the static Repositories cache after DSpace tests. */
    private function tearDownFakeDspaceRepo(): void
    {
        $rp = new ReflectionProperty(Episciences_Repositories::class, '_repositories');
        $rp->setAccessible(true);
        $rp->setValue(null, []);
    }

    // =========================================================================
    // GROUP E — isDataCiteShapedRepo() — processDatasets() DataCite-shaped
    // repositories guard
    // =========================================================================
    //
    // processDatasets() itself touches the database and cannot be exercised end
    // to end here, but the repository-shape guard it delegates to is pure and
    // is exercised directly. Without BAOBAB listed here, a BAOBAB submission's
    // related identifiers would be iterated key-by-key and
    // "IsDerivedFrom"/"dataset" would be typed as if they were identifiers
    // themselves.

    public function testIsDataCiteShapedRepoRecognisesBaobab(): void
    {
        $result = $this->invoke('isDataCiteShapedRepo', [(int)Episciences_Repositories::BAOBAB_REPO_ID]);
        self::assertTrue($result);
    }

    public function testIsDataCiteShapedRepoRecognisesZenodoAndArche(): void
    {
        self::assertTrue($this->invoke('isDataCiteShapedRepo', [(int)Episciences_Repositories::ZENODO_REPO_ID]));
        self::assertTrue($this->invoke('isDataCiteShapedRepo', [(int)Episciences_Repositories::ARCHE_ID]));
    }

    public function testIsDataCiteShapedRepoRejectsOtherRepos(): void
    {
        $result = $this->invoke('isDataCiteShapedRepo', [(int)Episciences_Repositories::HAL_REPO_ID]);
        self::assertFalse($result);
    }

    // =========================================================================
    // GROUP A — assertDateTimeVersion()
    // =========================================================================

    /**
     * If $docId is falsy (null / 0 / ''), the method returns immediately.
     */
    public function testAssertDateTimeVersionEarlyReturnWhenDocIdFalsy(): void
    {
        $docId = null;
        $result = ['update' => '20240315:120000'];
        $this->invoke('assertDateTimeVersion', [&$docId, null, &$result, false]);
        self::assertNull($docId); // unchanged
    }

    /**
     * If result has no UPDATE_DATETIME key, the method returns immediately.
     */
    public function testAssertDateTimeVersionEarlyReturnWhenNoUpdateDatetime(): void
    {
        $docId = 42;
        $result = [];
        $paper = $this->mockPaper(1.0, 'some-id-no-datetime');
        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, false]);
        self::assertSame(42, $docId); // unchanged
    }

    /**
     * previousPaper identifier has no datetime pattern → previousDatetime = ''.
     * '' < '20240315:120000' → new version: docId reset to null, hookVersion incremented.
     */
    public function testAssertDateTimeVersionResetsDocIdWhenCurrentIsNewer(): void
    {
        $docId = 42;
        $result = ['update' => '20240315:120000', 'hookVersion' => 1.0];
        // identifier has no YYYYMMDD:HHMMSS pattern → getDateTimePattern returns ''
        $paper = $this->mockPaper(1.0, 'some-id-without-datetime');
        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, true]);
        self::assertNull($docId);
        self::assertSame(2.0, $result['hookVersion']);
    }

    /**
     * previousPaper identifier has the same datetime as current → no update.
     */
    public function testAssertDateTimeVersionNoChangeWhenDatetimesEqual(): void
    {
        $docId = 42;
        $datetime = '20240315:120000';
        $result = ['update' => $datetime, 'hookVersion' => 1.0];
        $paper = $this->mockPaper(1.0, 'some-id/' . $datetime);
        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, true]);
        // same datetime → previousDatetime is NOT < current → no change
        self::assertSame(42, $docId);
        self::assertSame(1.0, $result['hookVersion']);
    }

    /**
     * previousPaper has older datetime → treated as new version.
     */
    public function testAssertDateTimeVersionResetsDocIdWhenPreviousIsOlder(): void
    {
        $docId = 99;
        $result = ['update' => '20250101:000000', 'hookVersion' => 3.0];
        $paper = $this->mockPaper(3.0, 'paper/20240101:000000'); // older
        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, true]);
        self::assertNull($docId);
        self::assertSame(4.0, $result['hookVersion']);
    }

    /**
     * previousPaper has newer datetime than current → no update.
     */
    public function testAssertDateTimeVersionNoChangeWhenPreviousIsNewer(): void
    {
        $docId = 77;
        $result = ['update' => '20230101:000000', 'hookVersion' => 2.0]; // current is older
        $paper = $this->mockPaper(2.0, 'paper/20250101:000000'); // previous is newer
        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, true]);
        self::assertSame(77, $docId); // unchanged — previous > current, NOT a new version
    }

    /**
     * No previousPaper → early return, and no "Attempt to read property on null"
     * warning: the guard used to dereference $previousPaper->hasHook before
     * checking that $previousPaper was there at all.
     */
    public function testAssertDateTimeVersionEarlyReturnWhenNoPreviousPaper(): void
    {
        $docId = 42;
        $result = ['update' => '20240315:120000', 'hookVersion' => 1.0];

        $raised = [];
        set_error_handler(static function (int $errno, string $message) use (&$raised): bool {
            $raised[] = $message;
            return true;
        });

        try {
            $this->invoke('assertDateTimeVersion', [&$docId, null, &$result, true]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $raised);
        self::assertSame(42, $docId);
        self::assertSame(1.0, $result['hookVersion']);
    }

    /**
     * The date-time versioning branch is selected by the UPDATE_DATETIME key alone.
     *
     * That key only ever reaches $result from a repository's hookApiRecords(), so
     * the extra "does this repository have a hooks class" guard the method used to
     * carry was redundant — and it silently disabled the branch for a paper whose
     * hasHook property had not been populated.
     */
    public function testAssertDateTimeVersionDependsOnTheUpdateKeyOnly(): void
    {
        $docId = 42;
        $result = ['update' => '20250101:000000', 'hookVersion' => 1.0];
        // hasHook left unset, as on any Episciences_Paper built without setRepoid()
        $paper = $this->mockPaper(1.0, 'paper/20240101:000000');

        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, true]);

        self::assertNull($docId);
        self::assertSame(2.0, $result['hookVersion']);
        self::assertArrayNotHasKey('status', $result, 'The new version is not reported as already submitted');
    }

    /**
     * Same document found with the form meant for first submissions: reported as already submitted.
     */
    public function testAssertDateTimeVersionReportsTheDocumentAsSubmittedOutsideANewVersion(): void
    {
        $docId = 42;
        $result = ['update' => '20250101:000000', 'hookVersion' => 1.0];
        $paper = $this->mockPaper(1.0, 'paper/20240101:000000');

        $this->invoke('assertDateTimeVersion', [&$docId, $paper, &$result, false]);

        self::assertSame(42, $docId);
        self::assertSame(2.0, $result['hookVersion']);
        self::assertSame(2, $result['status']);
    }

    // =========================================================================
    // GROUP A — assertVersion()
    // =========================================================================

    /**
     * No previousPaper → returns immediately, docId unchanged.
     */
    public function testAssertDspaceVersionEarlyReturnWhenNoPreviousPaper(): void
    {
        $docId = 42;
        $result = ['hookVersion' => 2.0];
        $this->invoke('assertVersion', [&$docId, null, &$result, false]);
        self::assertSame(42, $docId);
        self::assertArrayNotHasKey('status', $result);
    }

    /**
     * previousPaper version (1.0) < hookVersion (2.0) and isNewVersion=true → docId set to null, return.
     */
    public function testAssertDspaceVersionResetsDocIdWhenNewVersionIsHigher(): void
    {
        $docId = 42;
        $result = ['hookVersion' => 2.0];
        $paper = $this->mockPaper(1.0);
        $this->invoke('assertVersion', [&$docId, $paper, &$result, true]);
        self::assertNull($docId);
        self::assertArrayNotHasKey('status', $result);
    }

    /**
     * previousPaper version (2.0) equal to hookVersion (2.0) and isNewVersion=true → sets status=2 (no throw).
     */
    public function testAssertDspaceVersionThrowsWhenVersionNotHigherThanPrevious(): void
    {
        $docId = 42;
        $result = ['hookVersion' => 2.0];
        $paper = $this->mockPaper(2.0);
        $this->invoke('assertVersion', [&$docId, $paper, &$result, true]);
        self::assertSame(42, $docId);
        self::assertSame(2, $result['status']);
    }

    /**
     * previousPaper version (3.0) > hookVersion (2.0) and isNewVersion=true → sets status=2 (no throw).
     */
    public function testAssertDspaceVersionThrowsWhenVersionLowerThanPrevious(): void
    {
        $docId = 42;
        $result = ['hookVersion' => 2.0];
        $paper = $this->mockPaper(3.0);
        $this->invoke('assertVersion', [&$docId, $paper, &$result, true]);
        self::assertSame(42, $docId);
        self::assertSame(2, $result['status']);
    }

    // =========================================================================
    // GROUP A — assertHalSubmissionAllowed()
    // =========================================================================

    /**
     * Record contains the HAL document URL → not a notice → oai=null → no throw.
     */
    public function testAssertHalSubmissionAllowedDoesNotThrowForValidDoc(): void
    {
        $record = '<record><dc:identifier>https://hal.science/hal-01234567/document</dc:identifier></record>';
        // No exception expected
        $this->invoke('assertHalSubmissionAllowed', [$record, 'hal-01234567', 'oai:HAL:hal-01234567v1', null]);
        $this->addToAssertionCount(1);
    }

    /**
     * Record does NOT contain the HAL document URL → is a notice → throws 'docIsNotice:'.
     */
    public function testAssertHalSubmissionAllowedThrowsForNotice(): void
    {
        $this->expectException(Ccsd_Error::class);
        $this->expectExceptionMessageMatches('/docIsNotice/');
        $record = '<record><dc:title>Just a notice, no file</dc:title></record>';
        $this->invoke('assertHalSubmissionAllowed', [$record, 'hal-01234567', 'oai:HAL:hal-01234567v1', null]);
    }

    /**
     * Valid HAL record with versioned document URL → not a notice, oai=null → no throw.
     */
    public function testAssertHalSubmissionAllowedAcceptsVersionedUrl(): void
    {
        $record = '<record><dc:identifier>https://hal.science/hal-01234567v2/document</dc:identifier></record>';
        $this->invoke('assertHalSubmissionAllowed', [$record, 'hal-01234567', 'oai:HAL:hal-01234567v2', null]);
        $this->addToAssertionCount(1);
    }

    // =========================================================================
    // GROUP A — buildGenericErrorResult()
    // =========================================================================

    public function testBuildGenericErrorResultReturnsStatusZero(): void
    {
        $e = new \Exception('Something went wrong');
        $result = $this->invoke('buildGenericErrorResult', [$e]);
        self::assertSame(0, $result['status']);
        self::assertArrayHasKey('error', $result);
    }

    public function testBuildGenericErrorResultContainsExceptionMessage(): void
    {
        $e = new \Exception('Network timeout');
        $result = $this->invoke('buildGenericErrorResult', [$e]);
        // Without translator (CLI mode), error = raw getMessage()
        self::assertStringContainsString('Network timeout', $result['error']);
    }

    public function testBuildGenericErrorResultWithEmptyMessage(): void
    {
        $e = new \Exception('');
        $result = $this->invoke('buildGenericErrorResult', [$e]);
        self::assertSame(0, $result['status']);
    }

    // =========================================================================
    // GROUP A — buildCcsdErrorResult()
    // =========================================================================

    public function testBuildCcsdErrorResultReturnsStatusZero(): void
    {
        $e = new Ccsd_Error('docIsNotice:');
        $result = $this->invoke('buildCcsdErrorResult', [$e, 9999]);
        self::assertSame(0, $result['status']);
        self::assertArrayHasKey('error', $result);
    }

    public function testBuildCcsdErrorResultWithIdDoesNotExistCode(): void
    {
        $e = new Ccsd_Error(Ccsd_Error::ID_DOES_NOT_EXIST_CODE . ':');
        $result = $this->invoke('buildCcsdErrorResult', [$e, 9999]);
        self::assertSame(0, $result['status']);
        self::assertArrayHasKey('error', $result);
    }

    public function testBuildCcsdErrorResultWithArxivVersionCode(): void
    {
        $e = new Ccsd_Error(Ccsd_Error::ARXIV_VERSION_DOES_NOT_EXIST_CODE . ':');
        $result = $this->invoke('buildCcsdErrorResult', [$e, 9999]);
        self::assertSame(0, $result['status']);
        self::assertArrayHasKey('error', $result);
    }

    public function testBuildCcsdErrorResultWithGenericCode(): void
    {
        $e = new Ccsd_Error('some random error message');
        $result = $this->invoke('buildCcsdErrorResult', [$e, 9999]);
        self::assertSame(0, $result['status']);
        self::assertArrayHasKey('error', $result);
        // Generic errors contain DEFAULT_PREFIX_CODE pattern
        self::assertStringContainsString('operation ended', $result['error']);
    }

    public function testBuildCcsdErrorResultEscapesTheRawErrorMessageOnTheWeb(): void
    {
        $hadServerSoftware = array_key_exists('SERVER_SOFTWARE', $_SERVER);
        $previousServerSoftware = $_SERVER['SERVER_SOFTWARE'] ?? null;
        $_SERVER['SERVER_SOFTWARE'] = 'Apache';

        try {
            $result = $this->invoke('buildCcsdErrorResult', [new Ccsd_Error('unexpected <b>answer</b> & more'), 9999]);
        } finally {
            if ($hadServerSoftware) {
                $_SERVER['SERVER_SOFTWARE'] = $previousServerSoftware;
            } else {
                unset($_SERVER['SERVER_SOFTWARE']);
            }
        }

        self::assertStringContainsString('unexpected &lt;b&gt;answer&lt;/b&gt; &amp; more', $result['error']);
        self::assertStringNotContainsString('<b>answer</b>', $result['error']);
    }

    public function testBuildCcsdErrorResultKeepsTheRawErrorMessageFromTheCommandLine(): void
    {
        $result = $this->invoke('buildCcsdErrorResult', [new Ccsd_Error('unexpected <b>answer</b> & more'), 9999]);

        // The diagnostic is kept as it is, the markup of the message itself is removed
        self::assertStringContainsString('[unexpected <b>answer</b> & more]', $result['error']);
        self::assertStringNotContainsString('<strong>', $result['error']);
        self::assertStringNotContainsString('<a ', $result['error']);
    }

    // =========================================================================
    // GROUP A — assertNewVersionConsistency()
    // =========================================================================

    /**
     * No old paper → returns immediately, no throw.
     */
    public function testAssertNewVersionConsistencyNoThrowWithNullOldPaper(): void
    {
        $submission = $this->mockPaper(2.0);
        $this->invoke('assertNewVersionConsistency', [null, $submission, []]);
        $this->addToAssertionCount(1);
    }

    /**
     * Old paper and submission have the same concept identifier → no throw.
     */
    public function testAssertNewVersionConsistencyNoThrowWhenConceptIdentifierMatches(): void
    {
        $oldPaper = $this->createMock(Episciences_Paper::class);
        $oldPaper->method('getRepoid')->willReturn(9999); // no hook class
        $oldPaper->method('getConcept_identifier')->willReturn('doi:10.5281/zenodo.123456');
        $oldPaper->method('getIdentifier')->willReturn('123456');

        $submission = $this->createMock(Episciences_Paper::class);
        $submission->method('getConcept_identifier')->willReturn('doi:10.5281/zenodo.123456');
        $submission->method('getIdentifier')->willReturn('123456');

        $result = ['record' => ''];
        $this->invoke('assertNewVersionConsistency', [$oldPaper, $submission, $result]);
        $this->addToAssertionCount(1);
    }

    /**
     * Concept identifiers differ → throws Ccsd_Error.
     */
    public function testAssertNewVersionConsistencyThrowsWhenConceptIdentifiersDiffer(): void
    {
        $this->expectException(Ccsd_Error::class);

        $oldPaper = $this->createMock(Episciences_Paper::class);
        $oldPaper->method('getRepoid')->willReturn(9999);
        $oldPaper->method('getConcept_identifier')->willReturn('doi:10.5281/zenodo.AAAAAA');
        $oldPaper->method('getIdentifier')->willReturn('AAAAAA');

        $submission = $this->createMock(Episciences_Paper::class);
        $submission->method('getConcept_identifier')->willReturn('doi:10.5281/zenodo.BBBBBB'); // different
        $submission->method('getIdentifier')->willReturn('BBBBBB');

        $result = ['record' => ''];
        $this->invoke('assertNewVersionConsistency', [$oldPaper, $submission, $result]);
    }

    /**
     * No concept identifier, but identifiers differ → throws Ccsd_Error.
     */
    public function testAssertNewVersionConsistencyThrowsWhenNoConceptButIdentifiersDiffer(): void
    {
        $this->expectException(Ccsd_Error::class);

        $oldPaper = $this->createMock(Episciences_Paper::class);
        $oldPaper->method('getRepoid')->willReturn(9999);
        $oldPaper->method('getConcept_identifier')->willReturn(null); // no concept
        $oldPaper->method('getIdentifier')->willReturn('old-id');

        $submission = $this->createMock(Episciences_Paper::class);
        $submission->method('getConcept_identifier')->willReturn(null);
        $submission->method('getIdentifier')->willReturn('different-id'); // different

        $result = ['record' => ''];
        $this->invoke('assertNewVersionConsistency', [$oldPaper, $submission, $result]);
    }

    /**
     * No concept identifier, same identifier → no throw.
     */
    public function testAssertNewVersionConsistencyNoThrowWhenNoConceptButSameIdentifier(): void
    {
        $oldPaper = $this->createMock(Episciences_Paper::class);
        $oldPaper->method('getRepoid')->willReturn(9999);
        $oldPaper->method('getConcept_identifier')->willReturn(null);
        $oldPaper->method('getIdentifier')->willReturn('same-id');

        $submission = $this->createMock(Episciences_Paper::class);
        $submission->method('getConcept_identifier')->willReturn(null);
        $submission->method('getIdentifier')->willReturn('same-id');

        $result = ['record' => ''];
        $this->invoke('assertNewVersionConsistency', [$oldPaper, $submission, $result]);
        $this->addToAssertionCount(1);
    }

    // =========================================================================
    // GROUP C — parseEnrichment()
    // =========================================================================

    public function testParseEnrichmentWithEmptyData(): void
    {
        $result = $this->invoke('parseEnrichment', [[]], false);
        self::assertSame([], $result);
    }

    public function testParseEnrichmentWithEmptyHEnrichment(): void
    {
        $result = $this->invoke('parseEnrichment', [[Episciences_Submit::ENRICHMENT_ELEMENT_NAME => '']], false);
        self::assertSame([], $result);
    }

    public function testParseEnrichmentWithValidJson(): void
    {
        $enrichment = ['authors' => ['Alice', 'Bob'], 'keywords' => ['PHP']];
        $result = $this->invoke('parseEnrichment', [[Episciences_Submit::ENRICHMENT_ELEMENT_NAME => json_encode($enrichment)]], false);
        self::assertSame($enrichment, $result);
    }

    public function testParseEnrichmentConvertsTextTypeToDefault(): void
    {
        $data = [Episciences_Submit::ENRICHMENT_ELEMENT_NAME => json_encode(['type' => Episciences_Paper::TEXT_TYPE_TITLE])];
        $result = $this->invoke('parseEnrichment', [$data], false);
        self::assertSame(Episciences_Paper::DEFAULT_TYPE_TITLE, $result['type']);
    }

    public function testParseEnrichmentWithInvalidJsonReturnsEmpty(): void
    {
        // trigger_error() inside catch block emits E_USER_NOTICE — suppress it
        $result = @$this->invoke('parseEnrichment', [[Episciences_Submit::ENRICHMENT_ELEMENT_NAME => 'not-valid-json']], false);
        self::assertSame([], $result);
    }

    public function testParseEnrichmentPreservesOtherTypes(): void
    {
        $data = [Episciences_Submit::ENRICHMENT_ELEMENT_NAME => json_encode(['type' => 'article'])];
        $result = $this->invoke('parseEnrichment', [$data], false);
        self::assertSame('article', $result['type']);
    }

    public function testParseEnrichmentIgnoresAScalar(): void
    {
        // Valid JSON, but not an object: the method returns an array
        $result = $this->invoke('parseEnrichment', [[Episciences_Submit::ENRICHMENT_ELEMENT_NAME => '42']], false);
        self::assertSame([], $result);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function submittedFilesProvider(): iterable
    {
        yield 'file records' => [[['key' => 'article.pdf', 'size' => 12, 'links' => ['self' => 'https://example.test/a.pdf']]]];
        yield 'a string' => ['article.pdf'];
        yield 'a list of strings' => [['article.pdf']];
        yield 'a record and a string' => [[['key' => 'article.pdf'], 'x']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('submittedFilesProvider')]
    public function testParseEnrichmentLeavesTheFilesToTheFilesHooks(mixed $files): void
    {
        // The files hooks load the files from the repository
        $data = [Episciences_Submit::ENRICHMENT_ELEMENT_NAME => json_encode(['files' => $files, 'type' => 'article'])];

        self::assertSame(['type' => 'article'], Episciences_Submit::parseEnrichment($data));
    }

    public function testParseEnrichmentIgnoresANonStringValue(): void
    {
        self::assertSame([], Episciences_Submit::parseEnrichment([Episciences_Submit::ENRICHMENT_ELEMENT_NAME => ['files' => []]]));
    }

    // =========================================================================
    // GROUP C — errorResult()
    // =========================================================================

    public function testErrorResultReturnsCorrectStructure(): void
    {
        $result = $this->invoke('errorResult', [], false);
        self::assertSame(['code' => 0, 'message' => ''], $result);
    }

    // =========================================================================
    // GROUP C — canAutoAssign()
    // =========================================================================

    public function testCanAutoAssignReturnsTrueWhenSettingPresent(): void
    {
        $auto = ['canAssignEditors', 'canAssignChiefEditors'];
        $result = $this->invoke('canAutoAssign', [$auto, 'canAssignEditors'], false);
        self::assertTrue($result);
    }

    public function testCanAutoAssignReturnsFalseWhenSettingAbsent(): void
    {
        $auto = ['canAssignEditors'];
        $result = $this->invoke('canAutoAssign', [$auto, 'canAssignChiefEditors'], false);
        self::assertFalse($result);
    }

    public function testCanAutoAssignReturnsFalseForEmptyArray(): void
    {
        $result = $this->invoke('canAutoAssign', [[], 'canAssignEditors'], false);
        self::assertFalse($result);
    }

    public function testCanAutoAssignIsStrictComparison(): void
    {
        // Uses in_array strict=true → '1' !== 1
        $auto = [1, 2];
        $result = $this->invoke('canAutoAssign', [$auto, '1'], false);
        self::assertFalse($result);
    }

    // =========================================================================
    // GROUP C — getSuggestedEditorsFromPost()
    // =========================================================================

    public function testGetSuggestedEditorsFromPostReturnsEditors(): void
    {
        $post = ['suggestEditors' => [5, 12]];
        $result = $this->invoke('getSuggestedEditorsFromPost', [$post], false);
        self::assertSame([5, 12], array_values($result));
    }

    public function testGetSuggestedEditorsFromPostFiltersEmptyValues(): void
    {
        $post = ['suggestEditors' => [5, '', 0, 12]];
        $result = $this->invoke('getSuggestedEditorsFromPost', [$post], false);
        // array_filter removes falsy values (0, '')
        self::assertNotContains('', $result);
        self::assertNotContains(0, $result);
        self::assertContains(5, $result);
        self::assertContains(12, $result);
    }

    public function testGetSuggestedEditorsFromPostReturnsEmptyWhenCanReplace(): void
    {
        $post = ['suggestEditors' => [5, 12], 'can_replace' => true];
        $result = $this->invoke('getSuggestedEditorsFromPost', [$post], false);
        self::assertSame([], $result);
    }

    public function testGetSuggestedEditorsFromPostReturnsEmptyWhenNoKey(): void
    {
        $post = ['some_other_key' => 'value'];
        $result = $this->invoke('getSuggestedEditorsFromPost', [$post], false);
        self::assertSame([], $result);
    }

    public function testGetSuggestedEditorsFromPostWithSingleEditor(): void
    {
        $post = ['suggestEditors' => 42]; // scalar, not array
        $result = $this->invoke('getSuggestedEditorsFromPost', [$post], false);
        // (array)42 = [42] → filter → [42]
        self::assertContains(42, $result);
    }

    // =========================================================================
    // GROUP D — resolveVolumeAndSectionTags()  (hotfix PR #1037 / feat #930)
    // =========================================================================
    //
    // Before the fix, $volume could be `false` (ZF1 find() returns false when
    // the row is not found). The nullsafe operator ?-> only skips null, not
    // false, causing "Call to a member function getVol_num() on bool".
    // The helper now uses !$volume to handle both null and false.

    /** @return array<string, string> */
    private function invokeTags(mixed $volume, mixed $section, string $locale = 'en'): array
    {
        return $this->invoke(
            'resolveVolumeAndSectionTags',
            [$volume, $section, $locale, 'None_F', 'None_M', 'Out_of_vol', 'Out_of_sec']
        );
    }

    private function mockVolume(
        string $name = 'Vol A',
        ?int   $num  = 3,
        string $year = '2024',
        string $type = 'special',
        string $bib  = 'BIB-1'
    ): \Episciences_Volume {
        $v = $this->createMock(\Episciences_Volume::class);
        $v->method('getName')->willReturn($name);
        $v->method('getVol_num')->willReturn($num);
        $v->method('getVol_year')->willReturn($year);
        $v->method('getVol_type')->willReturn($type);
        $v->method('getBib_reference')->willReturn($bib);
        return $v;
    }

    private function mockSection(string $name = 'Sec A'): \Episciences_Section
    {
        $s = $this->createMock(\Episciences_Section::class);
        $s->method('getName')->willReturn($name);
        return $s;
    }

    // --- volume is false (ZF1 find() returns false on no result) ---

    public function testVolumeTagsWhenVolumeIsFalse(): void
    {
        $tags = $this->invokeTags(false, false);

        self::assertSame('Out_of_vol', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NAME]);
        self::assertSame('None_F',     $tags[\Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF]);
        self::assertSame('None_F',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_YEAR]);
        self::assertSame('None_M',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_NUMBER]);
        self::assertSame('None_M',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_TYPE]);
    }

    // --- volume is null (paper without volume) ---

    public function testVolumeTagsWhenVolumeIsNull(): void
    {
        $tags = $this->invokeTags(null, null);

        self::assertSame('Out_of_vol', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NAME]);
        self::assertSame('None_M',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_NUMBER]);
        self::assertSame('None_F',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_YEAR]);
        self::assertSame('None_M',     $tags[\Episciences_Mail_Tags::TAG_VOLUME_TYPE]);
        self::assertSame('None_F',     $tags[\Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF]);
    }

    // --- volume object with all fields populated ---

    public function testVolumeTagsWithCompleteVolume(): void
    {
        $tags = $this->invokeTags($this->mockVolume('Volume Alpha', 7, '2025', 'proceedings', 'REF-42'), null);

        self::assertSame('Volume Alpha', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NAME]);
        self::assertSame(7,              $tags[\Episciences_Mail_Tags::TAG_VOLUME_NUMBER]);
        self::assertSame('2025',         $tags[\Episciences_Mail_Tags::TAG_VOLUME_YEAR]);
        self::assertSame('proceedings',  $tags[\Episciences_Mail_Tags::TAG_VOLUME_TYPE]);
        self::assertSame('REF-42',       $tags[\Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF]);
    }

    // --- volume with empty/null fields falls back to None placeholders ---

    public function testVolumeTagsWithNullSubFieldsFallBackToPlaceholders(): void
    {
        $v = $this->createMock(\Episciences_Volume::class);
        $v->method('getName')->willReturn('');        // empty → ?: None_M
        $v->method('getVol_num')->willReturn(null);   // null  → ?: None_M
        $v->method('getVol_year')->willReturn(null);  // null  → ?: None_F
        $v->method('getVol_type')->willReturn(null);  // null  → ?: None_M
        $v->method('getBib_reference')->willReturn(''); // ''  → ?: None_F

        $tags = $this->invokeTags($v, null);

        self::assertSame('None_M', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NAME]);
        self::assertSame('None_M', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NUMBER]);
        self::assertSame('None_F', $tags[\Episciences_Mail_Tags::TAG_VOLUME_YEAR]);
        self::assertSame('None_M', $tags[\Episciences_Mail_Tags::TAG_VOLUME_TYPE]);
        self::assertSame('None_F', $tags[\Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF]);
    }

    // --- locale is forwarded to getName() ---

    public function testVolumeNameLocaleIsForwarded(): void
    {
        $v = $this->createMock(\Episciences_Volume::class);
        $v->expects(self::once())->method('getName')->with('fr')->willReturn('Nom FR');
        $v->method('getVol_num')->willReturn(1);
        $v->method('getVol_year')->willReturn('2024');
        $v->method('getVol_type')->willReturn('regular');
        $v->method('getBib_reference')->willReturn('X');

        $tags = $this->invoke(
            'resolveVolumeAndSectionTags',
            [$v, null, 'fr', 'None_F', 'None_M', 'Out_of_vol', 'Out_of_sec']
        );

        self::assertSame('Nom FR', $tags[\Episciences_Mail_Tags::TAG_VOLUME_NAME]);
    }

    // --- section is false ---

    public function testSectionTagWhenSectionIsFalse(): void
    {
        $tags = $this->invokeTags(false, false);
        self::assertSame('Out_of_sec', $tags[\Episciences_Mail_Tags::TAG_SECTION_NAME]);
    }

    // --- section is null ---

    public function testSectionTagWhenSectionIsNull(): void
    {
        $tags = $this->invokeTags(null, null);
        self::assertSame('Out_of_sec', $tags[\Episciences_Mail_Tags::TAG_SECTION_NAME]);
    }

    // --- section object with a name ---

    public function testSectionTagWithValidSection(): void
    {
        $tags = $this->invokeTags($this->mockVolume(), $this->mockSection('My Section'));
        self::assertSame('My Section', $tags[\Episciences_Mail_Tags::TAG_SECTION_NAME]);
    }

    // --- section locale is forwarded to getName() ---

    public function testSectionNameLocaleIsForwarded(): void
    {
        $s = $this->createMock(\Episciences_Section::class);
        $s->expects(self::once())->method('getName')->with('de')->willReturn('Abschnitt DE');

        $tags = $this->invoke(
            'resolveVolumeAndSectionTags',
            [$this->mockVolume(), $s, 'de', 'None_F', 'None_M', 'Out_of_vol', 'Out_of_sec']
        );

        self::assertSame('Abschnitt DE', $tags[\Episciences_Mail_Tags::TAG_SECTION_NAME]);
    }

    // --- return array contains all 6 expected keys ---

    public function testAllSixTagKeysAlwaysPresent(): void
    {
        $expected = [
            \Episciences_Mail_Tags::TAG_VOLUME_NAME,
            \Episciences_Mail_Tags::TAG_VOLUME_NUMBER,
            \Episciences_Mail_Tags::TAG_VOLUME_YEAR,
            \Episciences_Mail_Tags::TAG_VOLUME_TYPE,
            \Episciences_Mail_Tags::TAG_VOL_BIBLIOG_REF,
            \Episciences_Mail_Tags::TAG_SECTION_NAME,
        ];

        foreach ([null, false, $this->mockVolume()] as $volume) {
            $tags = $this->invokeTags($volume, null);
            foreach ($expected as $key) {
                self::assertArrayHasKey($key, $tags, "Missing tag $key when volume=" . gettype($volume));
            }
        }
    }

    // =========================================================================
    // removeConflictingRecipients()
    // =========================================================================

    public function testRemoveConflictingRecipientsMatchesUidValuesNotListPositions(): void
    {
        $recipients = [0 => 'uid0', 1 => 'uid1', 42 => 'uid42', 1234 => 'uid1234'];

        // fetchCol() list: [0 => '42', 1 => '1234']
        $result = $this->invoke('removeConflictingRecipients', [$recipients, ['42', '1234']]);

        self::assertSame([0 => 'uid0', 1 => 'uid1'], $result);
    }

    public function testRemoveConflictingRecipientsWithoutConflictsKeepsEveryone(): void
    {
        $recipients = [7 => 'uid7', 8 => 'uid8'];

        self::assertSame($recipients, $this->invoke('removeConflictingRecipients', [$recipients, []]));
    }

    public function testFilterConflictRecipientsKeepsEveryoneWhenConflictsAreDisabled(): void
    {
        $previous = \Zend_Registry::isRegistered('reviewSettings') ? \Zend_Registry::get('reviewSettings') : null;
        \Zend_Registry::set('reviewSettings', [\Episciences_Review::SETTING_SYSTEM_IS_COI_ENABLED => '0']);

        try {
            $recipients = [2 => 'editor', 3 => 'secretary'];
            $paper = $this->createMock(Episciences_Paper::class);
            // Conflict declarations are not even read
            $paper->expects($this->never())->method('getPaperid');

            self::assertSame($recipients, Episciences_Submit::filterConflictRecipients($recipients, $paper));
        } finally {
            \Zend_Registry::set('reviewSettings', $previous);
        }
    }

    public function testNewPaperKeepsTheNotificationFallbackEvenWithAssignedEditors(): void
    {
        self::assertFalse(Episciences_Submit::isStrictNotification(false, [2 => 'editor']));
        self::assertFalse(Episciences_Submit::isStrictNotification(false, []));
    }

    public function testUpdatedPaperOnlyNotifiesTheCheckedRolesWhenItHasEditors(): void
    {
        self::assertTrue(Episciences_Submit::isStrictNotification(true, [2 => 'editor']));
        self::assertFalse(Episciences_Submit::isStrictNotification(true, []));
    }

    // =========================================================================
    // cleanIdentifier() / stripArxivPrefix() - issue #1481
    // =========================================================================

    /**
     * @dataProvider arxivPrefixProvider
     */
    public function testStripArxivPrefix(string $input, string $expected): void
    {
        self::assertSame($expected, $this->invoke('stripArxivPrefix', [$input]));
    }

    public static function arxivPrefixProvider(): array
    {
        return [
            'capitalized prefix' => ['arXiv:2409.09809', '2409.09809'],
            'lowercase prefix' => ['arxiv:2409.09809', '2409.09809'],
            'uppercase prefix with spaces' => ['ARXIV : 2409.09809', '2409.09809'],
            'prefix with version' => ['arXiv:2409.09809v3', '2409.09809v3'],
            'old-style identifier' => ['arXiv:math/0601001', 'math/0601001'],
            'no prefix' => ['2409.09809', '2409.09809'],
            'old-style identifier without prefix' => ['math/0601001', 'math/0601001'],
            'prefix not at the start' => ['2409.09809arXiv:', '2409.09809arXiv:'],
            'non-breaking spaces around the prefix' => ["\u{00A0}arXiv\u{00A0}:\u{00A0}2409.09809", '2409.09809'],
        ];
    }

    public function testCleanIdentifierStripsArxivPrefixForArxiv(): void
    {
        self::assertSame(
            '2409.09809',
            $this->invoke('cleanIdentifier', [' arXiv:2409.09809 ', Episciences_Repositories::ARXIV_REPO_ID])
        );
    }

    public function testCleanIdentifierKeepsPrefixForOtherRepositories(): void
    {
        self::assertSame(
            'arXiv:2409.09809',
            $this->invoke('cleanIdentifier', ['arXiv:2409.09809', Episciences_Repositories::HAL_REPO_ID])
        );
    }

    public function testArxivPrefixIsStrippedBeforeVersionExtraction(): void
    {
        $id = $this->invoke('cleanIdentifier', ['arXiv:2409.09809v3', Episciences_Repositories::ARXIV_REPO_ID]);
        $version = null;
        $this->invoke('extractVersionSuffix', [&$id, &$version]);

        self::assertSame('2409.09809', $id);
        self::assertEquals(3, $version);
    }
}
