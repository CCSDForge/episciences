<?php

namespace unit\library\Episciences\Repositories;

use Episciences\Paper\Spdx\LicenseManager;
use Episciences_Repositories_Common;
use Episciences_Repositories_Dataverse_Hooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

/**
 * Unit tests for Episciences_Repositories_Dataverse_Hooks.
 *
 * No test reads the database: the SPDX codes used to recognize the licenses come from a stub adapter.
 *
 * Bugs documented/fixed:
 *   D1 — dataProcess(): date_create()->format() crashes when date_create() returns false.
 *         Fix: replaced with Episciences_Repositories_Common::safeDateFormat()
 *   D3 — dataProcess(): $projectTitle used via ?? but may be undefined if neither
 *         projectName nor projectTitle typeName appears in the current iteration.
 *         Fix: initialize $projectTitle = UNIDENTIFIED at top of outer foreach loop.
 *   D4 — hookApiRecords(): fallback string '"Empty record' had a spurious leading quote.
 *         Fix: changed to 'Empty record'.
 *   D5 — hookApiRecords(): direct array access $processedData[ENRICHMENT] without guard
 *         → PHP warning "undefined index". Fix: !empty() guard added.
 *
 * @covers Episciences_Repositories_Dataverse_Hooks
 */
final class Episciences_Repositories_Dataverse_HooksTest extends TestCase
{
    /** SPDX codes of the license table (LicenseManager::loadSpdxCode()) */
    private const array SPDX_CODES = [
        'CC-BY-4.0', 'CC-BY-SA-4.0', 'MIT', 'MIT-0', 'BSD-3-Clause',
        'GPL-3.0', 'GPL-3.0-only', 'GPL-3.0-or-later', 'LGPL-3.0', 'LGPL-3.0-only',
    ];

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertNotNull($this->previousAdapter, 'a database adapter is configured');

        $adapter = $this->getMockBuilder($this->previousAdapter::class)
            ->setConstructorArgs([$this->previousAdapter->getConfig()])
            ->onlyMethods(['fetchCol'])
            ->getMock();
        $adapter->method('fetchCol')->willReturn(self::SPDX_CODES);
        Zend_Db_Table_Abstract::setDefaultAdapter($adapter);
        // The SPDX codes are cached for the process
        LicenseManager::clearCache();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        LicenseManager::clearCache();
    }

    // =========================================================================
    // hookIsRequiredVersion()
    // =========================================================================

    /**
     * hookIsRequiredVersion() delegates to Common::isRequiredVersion() which defaults to true.
     */
    public function testHookIsRequiredVersionReturnsTrue(): void
    {
        $result = Episciences_Repositories_Dataverse_Hooks::hookIsRequiredVersion();
        self::assertSame(['result' => true], $result);
    }

    // =========================================================================
    // hookIsIdentifierCommonToAllVersions()
    // =========================================================================

    /**
     * Dataverse identifiers are NOT common to all versions — each version has its own DOI.
     */
    public function testHookIsIdentifierCommonToAllVersions(): void
    {
        $result = Episciences_Repositories_Dataverse_Hooks::hookIsIdentifierCommonToAllVersions();
        self::assertSame(['result' => false], $result);
    }

    // =========================================================================
    // hookVersion()
    // =========================================================================

    /**
     * When the response already carries a version in the enrichment block,
     * hookVersion() must return it as-is.
     */
    public function testHookVersionWithResponse(): void
    {
        $hookParams = [
            'response' => [
                Episciences_Repositories_Common::ENRICHMENT => ['version' => '2.0'],
            ],
        ];

        $result = Episciences_Repositories_Dataverse_Hooks::hookVersion($hookParams);
        self::assertSame(['version' => '2.0'], $result);
    }

    /**
     * When no response or version is provided, hookVersion() must return the integer default 1.
     */
    public function testHookVersionDefault(): void
    {
        $result = Episciences_Repositories_Dataverse_Hooks::hookVersion([]);
        self::assertSame(['version' => 1], $result);
    }

    // =========================================================================
    // Bug D4: spurious double-quote in fallback string
    // =========================================================================

    /**
     * Bug D4: the original fallback was '"Empty record' (with a spurious leading quote).
     * After the fix the spurious quote must be absent from the source file.
     */
    public function testErrorStringNoSpuriousQuote(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'hookApiRecords');
        $filePath = $method->getFileName();

        self::assertNotFalse($filePath, 'Could not determine source file path via ReflectionMethod.');

        $source = file_get_contents($filePath);

        self::assertNotFalse($source, 'Could not read source file: ' . $filePath);

        self::assertStringNotContainsString(
            '"Empty record\'',
            $source,
            'Bug D4 regression: spurious double-quote at start of fallback string must not appear.'
        );

        self::assertStringContainsString(
            "'Empty record'",
            $source,
            "The corrected fallback string 'Empty record' must be present."
        );
    }

    // =========================================================================
    // Bug D5: direct array access without guard
    // =========================================================================

    /**
     * Bug D5: $processedData[ENRICHMENT] was accessed directly without isset/empty check,
     * causing PHP warnings when the key is absent.
     * After the fix the raw unguarded form must be absent, and !empty() must be present.
     */
    public function testEmptyEnrichmentUsesIsset(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'hookApiRecords');
        $filePath = $method->getFileName();

        self::assertNotFalse($filePath, 'Could not determine source file path via ReflectionMethod.');

        $source = file_get_contents($filePath);

        self::assertNotFalse($source, 'Could not read source file: ' . $filePath);

        self::assertStringNotContainsString(
            'if ($processedData[Episciences_Repositories_Common::ENRICHMENT])',
            $source,
            'Bug D5 regression: unguarded direct array access must not appear.'
        );

        self::assertStringContainsString(
            '!empty($processedData',
            $source,
            'Bug D5 fix: !empty() guard must be present in source.'
        );
    }

    // =========================================================================
    // Bug D1: date_create()->format() without false-check
    // =========================================================================

    /**
     * Bug D1: date_create($data['releaseTime'])->format('Y-m-d') crashes when
     * date_create() returns false. After the fix safeDateFormat() is used instead.
     */
    public function testSafeDateFormatUsedInDataProcess(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'dataProcess');
        $filePath = $method->getFileName();

        self::assertNotFalse($filePath, 'Could not determine source file path via ReflectionMethod.');

        $source = file_get_contents($filePath);

        self::assertNotFalse($source, 'Could not read source file: ' . $filePath);

        self::assertStringNotContainsString(
            "date_create(\$data['releaseTime'])->format",
            $source,
            'Bug D1 regression: unsafe date_create()->format() chain must not appear.'
        );

        self::assertStringContainsString(
            'Episciences_Repositories_Common::safeDateFormat(',
            $source,
            'Bug D1 fix: safeDateFormat() call must be present in source.'
        );
    }

    // =========================================================================
    // Bug D3: $projectTitle potentially undefined before use
    // =========================================================================

    /**
     * Bug D3: $projectTitle was used via ?? inside the inner foreach but was only
     * assigned conditionally. After the fix it is initialized to UNIDENTIFIED at the
     * top of the outer foreach loop.
     * Verified via source inspection: the initialization must appear before the inner loop.
     */
    public function testProjectTitleInitializedBeforeLoop(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'dataProcess');
        $filePath = $method->getFileName();

        self::assertNotFalse($filePath, 'Could not determine source file path via ReflectionMethod.');

        $source = file_get_contents($filePath);

        self::assertNotFalse($source, 'Could not read source file: ' . $filePath);

        // The fix: $projectTitle is initialized before the inner foreach ($val as $cVal)
        self::assertStringContainsString(
            '$projectTitle = Episciences_Paper_ProjectsManager::UNIDENTIFIED;',
            $source,
            'Bug D3 fix: $projectTitle must be initialized before the inner foreach loop.'
        );

        // The initialization must come BEFORE the inner foreach loop.
        $initPos = strpos($source, '$projectTitle = Episciences_Paper_ProjectsManager::UNIDENTIFIED;');
        $innerForeachPos = strpos($source, 'foreach ($val as $cVal)');

        self::assertNotFalse($initPos, 'Initialization line not found.');
        self::assertNotFalse($innerForeachPos, 'Inner foreach not found.');
        self::assertLessThan(
            $innerForeachPos,
            $initPos,
            'Bug D3 fix: $projectTitle initialization must appear before foreach ($val as $cVal).'
        );
    }

    // =========================================================================
    // getAssembledLink() — private static, tested via ReflectionMethod
    // =========================================================================

    /**
     * When pidURL is present, getAssembledLink() must return it directly.
     */
    public function testGetAssembledLinkWithPidURL(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'getAssembledLink');
        $method->setAccessible(true);

        $values = ['dataFile' => ['pidURL' => 'https://example.com/pid']];
        $result = $method->invoke(null, $values, null);

        self::assertSame('https://example.com/pid', $result);
    }

    /**
     * When no pidURL and no repoId is provided, getAssembledLink() must return '#'.
     */
    public function testGetAssembledLinkNoData(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'getAssembledLink');
        $method->setAccessible(true);

        $values = ['dataFile' => []];
        $result = $method->invoke(null, $values, null);

        self::assertSame('#', $result);
    }

    // =========================================================================
    // processFiles() — private static, tested via ReflectionMethod
    // =========================================================================

    /**
     * processFiles() with an empty files array must return an empty array.
     */
    public function testProcessFilesEmpty(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $result = $method->invoke(null, [], []);

        self::assertSame([], $result);
    }

    /**
     * processFiles() with a file entry that has 'filename' must populate file_name and file_size.
     */
    public function testProcessFilesWithFilename(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $files = [
            [
                'dataFile' => [
                    'filename'  => 'data.csv',
                    'filesize'  => 1024,
                    'checksum'  => ['value' => 'abc123', 'type' => 'MD5'],
                    'pidURL'    => 'https://example.com/file',
                ],
            ],
        ];

        $result = $method->invoke(null, $files, ['repoId' => null]);

        self::assertCount(1, $result);
        self::assertSame('data.csv', $result[0]['file_name']);
        self::assertSame(1024, $result[0]['file_size']);
    }

    /**
     * processFiles() must fall back to 'label' when 'filename' is absent.
     */
    public function testProcessFilesWithLabelFallback(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $files = [
            [
                'dataFile' => [
                    'label'    => 'readme.txt',
                    'filesize' => 512,
                    'checksum' => ['value' => 'xyz', 'type' => 'SHA1'],
                    'pidURL'   => 'https://example.com/f',
                ],
            ],
        ];

        $result = $method->invoke(null, $files, ['repoId' => null]);

        self::assertCount(1, $result);
        self::assertSame('readme.txt', $result[0]['file_name']);
    }

    /**
     * processFiles() must extract file_type via pathinfo() — the last extension only.
     * Regression: previously used explode('.') which returned the last segment of a
     * dot-split array; pathinfo(PATHINFO_EXTENSION) is the canonical replacement.
     */
    public function testProcessFilesExtractsFileTypeForSimpleExtension(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $files = [[
            'dataFile' => [
                'filename' => 'data.csv',
                'filesize' => 100,
                'checksum' => ['value' => 'a', 'type' => 'MD5'],
                'pidURL'   => 'https://example.com/f',
            ],
        ]];

        $result = $method->invoke(null, $files, ['repoId' => null]);

        self::assertSame('csv', $result[0]['file_type']);
    }

    /**
     * For a file like 'archive.tar.gz', pathinfo() returns only 'gz' (the last extension).
     * The old explode('.') approach also returned 'gz', so behaviour is preserved here.
     */
    public function testProcessFilesExtractsLastExtensionForMultiDotFilename(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $files = [[
            'dataFile' => [
                'filename' => 'archive.tar.gz',
                'filesize' => 2048,
                'checksum' => ['value' => 'b', 'type' => 'MD5'],
                'pidURL'   => 'https://example.com/f',
            ],
        ]];

        $result = $method->invoke(null, $files, ['repoId' => null]);

        self::assertSame('gz', $result[0]['file_type']);
    }

    /**
     * For a file with no extension, pathinfo() returns '' instead of the full filename.
     * The old explode('.') approach returned the full filename as the "extension", which
     * was wrong. pathinfo() fixes this — regression guard.
     */
    public function testProcessFilesReturnsEmptyStringForNoExtension(): void
    {
        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'processFiles');
        $method->setAccessible(true);

        $files = [[
            'dataFile' => [
                'filename' => 'README',
                'filesize' => 512,
                'checksum' => ['value' => 'c', 'type' => 'MD5'],
                'pidURL'   => 'https://example.com/f',
            ],
        ]];

        $result = $method->invoke(null, $files, ['repoId' => null]);

        self::assertSame('', $result[0]['file_type']);
    }

    // =========================================================================
    // hookFilesProcessing() — missing 'files' key regression
    // =========================================================================

    /**
     * Bug fix: hookFilesProcessing() used to crash with
     * "array_map(): Argument #2 must be of type array, null given"
     * when the 'files' key was absent from $hookParams.
     *
     * After the fix ($hookParams['files'] ?? []), it must silently skip
     * the loop and return the params with affectedRows = 0.
     *
     * Note: this calls into Episciences_Paper_FilesManager::insert() which
     * needs a DB. We only verify the ?? [] guard via a structural/source check
     * rather than invoking the public method end-to-end without DB.
     */
    public function testHookFilesProcessingMissingFilesKeyUsesNullCoalesceGuard(): void
    {
        $source = file_get_contents(
            (new \ReflectionClass(Episciences_Repositories_Dataverse_Hooks::class))->getFileName()
        );

        self::assertStringContainsString(
            "\$hookParams['files'] ?? []",
            $source,
            "hookFilesProcessing() must guard against missing 'files' key with ?? []."
        );
    }

    // =========================================================================
    // hookFilesProcessing() — record already loaded by the caller
    // =========================================================================

    /**
     * A record already loaded (Episciences_PapersManager::updateRecordData()) is used, not requested again:
     * the unknown repository id would fail (undefined key / TypeError) if hookApiRecords() were called.
     */
    public function testHookFilesProcessingReusesTheLoadedRecord(): void
    {
        // A warning (undefined repository) fails the test instead of letting the request go out
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            $result = Episciences_Repositories_Dataverse_Hooks::hookFilesProcessing([
                'docId' => 1,
                'repoId' => -1,
                'identifier' => 'doi:10.1234/ABC',
                'response' => [Episciences_Repositories_Common::ENRICHMENT => [Episciences_Repositories_Common::FILES => []]],
            ]);
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $result['affectedRows']);
    }

    /**
     * The loaded record carries the repository error: it is thrown, as when the hook loads the record itself.
     */
    public function testHookFilesProcessingThrowsTheErrorOfTheLoadedRecord(): void
    {
        $this->expectException(\Ccsd_Error::class);
        $this->expectExceptionMessage('record unavailable');

        Episciences_Repositories_Dataverse_Hooks::hookFilesProcessing([
            'docId' => 1,
            'repoId' => -1,
            'identifier' => 'doi:10.1234/ABC',
            'response' => ['error' => 'record unavailable'],
        ]);
    }

    // =========================================================================
    // dataProcess() — authors
    // =========================================================================

    /**
     * An author may declare the ORCID scheme without any identifier
     * (doi:10.57745/1HLI7X version 1): the author is kept, without an ORCID,
     * instead of a TypeError from normalizeOrcid(null).
     */
    public function testDataProcessKeepsAuthorWithOrcidSchemeButNoIdentifier(): void
    {
        $data = [
            'versionNumber' => 1,
            'versionMinorNumber' => 0,
            'datasetPersistentId' => 'doi:10.57745/1HLI7X',
            'metadataBlocks' => ['citation' => ['fields' => [[
                'typeName' => 'author',
                'multiple' => true,
                'value' => [
                    [
                        'authorName' => ['typeName' => 'authorName', 'value' => 'Svoboda, Pavel'],
                        'authorAffiliation' => ['typeName' => 'authorAffiliation', 'value' => 'CRI'],
                        'authorIdentifierScheme' => ['typeName' => 'authorIdentifierScheme', 'value' => 'ORCID'],
                    ],
                    [
                        'authorName' => ['typeName' => 'authorName', 'value' => 'Holubec, Vojtech'],
                        'authorIdentifierScheme' => ['typeName' => 'authorIdentifierScheme', 'value' => 'ORCID'],
                        'authorIdentifier' => ['typeName' => 'authorIdentifier', 'value' => '0000-0001-8113-0111'],
                    ],
                ],
            ]]]],
        ];

        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'dataProcess');
        $method->invokeArgs(null, [&$data, []]);

        $authors = $data[Episciences_Repositories_Common::ENRICHMENT]['authors'];
        self::assertCount(2, $authors);
        self::assertSame('Svoboda, Pavel', $authors[0]['fullname']);
        self::assertArrayNotHasKey('orcid', $authors[0]);
        self::assertSame('0000-0001-8113-0111', $authors[1]['orcid']);
    }

    /**
     * The license of the dataset is also in the enrichment, to be stored as the paper license.
     */
    public function testDataProcessPutsTheLicenseInTheEnrichment(): void
    {
        $data = [
            'versionNumber' => 1,
            'versionMinorNumber' => 0,
            'datasetPersistentId' => 'doi:10.57745/1HLI7X',
            'license' => ['name' => 'CC BY 4.0', 'uri' => 'http://creativecommons.org/licenses/by/4.0'],
            'metadataBlocks' => ['citation' => ['fields' => []]],
        ];

        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'dataProcess');
        $method->invokeArgs(null, [&$data, []]);

        self::assertSame(
            'http://creativecommons.org/licenses/by/4.0',
            $data[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::LICENSE_ENRICHMENT] ?? null
        );
    }

    /**
     * Terms of use of DaRUS doi:10.18419/DARUS-4729 (abridged): third-party software (MIT, BSD), software (LGPL),
     * scripts and data (CC BY), links to license files
     */
    private const string TERMS_OF_USE_4729 = '<ul>
<li> The software included in FEBio.7z is based on FEBio Version 4.2, which is licensed under <a href="https://opensource.org/license/mit">MIT</a>. The original license of FEBio is given in <a href="https://darus.uni-stuttgart.de/file.xhtml?fileId=361157&version=DRAFT">third_party_libraries/FEBio_LICENSE.txt</a>. The software included in this dataset contains additional user files and is thus licensed under <a href="https://www.gnu.org/licenses/lgpl-3.0">LGPL-3.0</a>. </li>
<li> The Intel® OpenMP* Runtime Library included in FEBio.7z (lib/libiomp5.so) is licensed under <a href="https://opensource.org/license/BSD-3-Clause">BSD 3-Clause License</a>.</li>
<li> SA_UT and SA_CC contain python scripts (morrisPlots.py), which are based on morris.py from  python library SALib (licensed under  <a href="https://opensource.org/license/mit">MIT</a>). The original license of SALib is given in <a href="https://darus.uni-stuttgart.de/file.xhtml?fileId=361159&version=DRAFT">third_party_libraries/SALib_LICENSE.txt</a>. The python scripts morrisPlots.py in this dataset are licensed under <a href="https://creativecommons.org/licenses/by/4.0/">CC-BY 4.0</a>.</li>
<li> The rest of the files in this dataset are licensed under <a href="https://creativecommons.org/licenses/by/4.0/">CC-BY 4.0</a>.</li>
</ul>';

    /**
     * Terms of use of DaRUS doi:10.18419/DARUS-4228: license names written as text, without links
     */
    private const string TERMS_OF_USE_4228 = "The software components have individual open-source licenses. The licenses are also included in the individual archives.\n\n* preCICE: LGPL-3.0 License\n* OpenDiHu: MIT License\n* ASTE: GPL-3.0 License\n* Meshes and setup files: CC-BY 4.0 License";

    /**
     * @param list<array<string, mixed>> $citationFields
     * @return array<string, mixed>
     */
    private static function processTermsOfUse(string $termsOfUse, array $citationFields = []): array
    {
        $data = [
            'versionNumber' => 1,
            'versionMinorNumber' => 0,
            'datasetPersistentId' => 'doi:10.18419/DARUS-4729',
            'termsOfUse' => $termsOfUse,
            'metadataBlocks' => ['citation' => ['fields' => $citationFields]],
        ];

        $method = new ReflectionMethod(Episciences_Repositories_Dataverse_Hooks::class, 'dataProcess');
        $method->invokeArgs(null, [&$data, []]);

        return $data;
    }

    /**
     * Several licenses in the terms of use of a dataset: the only data license is chosen for the record,
     * every cited license is kept in the enrichment (chosen from when stored, with the type of the paper)
     */
    public function testTermsOfUseWithSeveralLicensesKeepTheDataLicenseOfADataset(): void
    {
        $data = self::processTermsOfUse(self::TERMS_OF_USE_4729);

        self::assertSame('https://creativecommons.org/licenses/by/4.0', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);

        $enrichment = $data[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::LICENSE_ENRICHMENT];
        self::assertIsArray($enrichment);
        self::assertContains('https://opensource.org/license/mit', $enrichment);
        self::assertContains('https://www.gnu.org/licenses/lgpl-3.0', $enrichment);
        self::assertContains('https://creativecommons.org/licenses/by/4.0/', $enrichment);
    }

    public function testTermsOfUseWithLicenseNamesWrittenAsText(): void
    {
        $data = self::processTermsOfUse(self::TERMS_OF_USE_4228);

        self::assertSame('https://spdx.org/licenses/CC-BY-4.0.html', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * A software among several licenses: no single software license here (LGPL, MIT, GPL), so none is chosen
     */
    public function testTermsOfUseOfASoftwareWithSeveralSoftwareLicensesChooseNone(): void
    {
        $data = self::processTermsOfUse(self::TERMS_OF_USE_4228, [
            ['typeName' => 'kindOfData', 'multiple' => false, 'typeClass' => 'primitive', 'value' => 'Software'],
        ]);

        self::assertSame('', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * kindOfData as a multiple field (list of values): the first one gives the type
     */
    public function testTermsOfUseOfASoftwareWithMultipleKindOfData(): void
    {
        $data = self::processTermsOfUse(self::TERMS_OF_USE_4729, [
            ['typeName' => 'kindOfData', 'multiple' => true, 'typeClass' => 'primitive', 'value' => ['Software', 'Dataset']],
        ]);

        // software licenses MIT, LGPL-3.0 and BSD-3-Clause: none chosen
        self::assertSame('', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * Example of Recherche Data Gouv (doi:10.57745/3K4BYX): the same license twice, with an image
     */
    public function testTermsOfUseWithTheSameLicenseTwice(): void
    {
        $data = self::processTermsOfUse('<a rel="license" href="http://creativecommons.org/licenses/by-sa/4.0/"><img alt="Licence Creative Commons" src="https://i.creativecommons.org/l/by-sa/4.0/88x31.png" /></a><br />Ce(tte) œuvre est mise à disposition selon les termes de la <a rel="license" href="http://creativecommons.org/licenses/by-sa/4.0/">Licence Creative Commons Attribution - Partage dans les Mêmes Conditions 4.0 International</a>.');

        self::assertSame('https://creativecommons.org/licenses/by-sa/4.0', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * kindOfData "Other" then "Software": the paper is a software (same rule as Episciences_Submit::processAndPrepareType())
     */
    public function testTermsOfUseOfASoftwareWhoseFirstKindOfDataIsOther(): void
    {
        $termsOfUse = 'Code: MIT License. Documentation: CC-BY 4.0 License.';

        $software = self::processTermsOfUse($termsOfUse, [
            ['typeName' => 'kindOfData', 'multiple' => true, 'typeClass' => 'primitive', 'value' => ['Other', 'Software']],
        ]);
        $dataset = self::processTermsOfUse($termsOfUse);

        self::assertSame('https://spdx.org/licenses/MIT.html', $software[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertSame('https://spdx.org/licenses/CC-BY-4.0.html', $dataset[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * GNU license names with "-only", "-or-later" or "+" keep it
     */
    public function testTermsOfUseWithGnuLicenseNameAndItsVersionSuffix(): void
    {
        $orLater = self::processTermsOfUse('The code is licensed under GPL-3.0-or-later.');
        $plus = self::processTermsOfUse('The code is licensed under GPL-3.0+ (see COPYING).');
        $versionOnly = self::processTermsOfUse('The code is licensed under GPL-3.0.');

        self::assertSame('https://spdx.org/licenses/GPL-3.0-or-later.html', $orLater[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertSame('https://spdx.org/licenses/GPL-3.0-or-later.html', $plus[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertSame('https://spdx.org/licenses/GPL-3.0-only.html', $versionOnly[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * The same license as a link and as a name written as text counts once
     */
    public function testTermsOfUseWithTheSameGnuLicenseAsLinkAndName(): void
    {
        $data = self::processTermsOfUse('Licensed under <a href="https://www.gnu.org/licenses/lgpl-3.0">LGPL-3.0-only</a>.');

        self::assertSame('https://www.gnu.org/licenses/lgpl-3.0', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * A license name that is the prefix of another identifier (MIT in MIT-0) is not read as a second license
     */
    public function testTermsOfUseWithALicenseNamePrefixOfAnotherIdentifier(): void
    {
        $data = self::processTermsOfUse('Licensed under <a href="https://spdx.org/licenses/MIT-0.html">MIT-0</a>.');

        self::assertSame('https://spdx.org/licenses/MIT-0.html', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockElementsProvider(): array
    {
        return [
            'paragraphs' => ['<p>MIT</p><p>CC-BY 4.0</p>', 'https://spdx.org/licenses/CC-BY-4.0.html'],
            'line break' => ['MIT<br>CC-BY 4.0', 'https://spdx.org/licenses/CC-BY-4.0.html'],
            'list items' => ['<ul><li>MIT</li><li>CC-BY 4.0</li></ul>', 'https://spdx.org/licenses/CC-BY-4.0.html'],
            'address before a paragraph' => ['<p>https://creativecommons.org/licenses/by/4.0/</p><p>Thanks</p>', 'https://creativecommons.org/licenses/by/4.0'],
        ];
    }

    /**
     * License names and addresses written as text in adjacent block elements are not joined with the next block
     */
    #[DataProvider('blockElementsProvider')]
    public function testTermsOfUseWithLicensesInAdjacentBlocks(string $termsOfUse, string $expected): void
    {
        $data = self::processTermsOfUse($termsOfUse);

        self::assertSame($expected, $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
    }

    /**
     * A license address written as text, without link
     */
    public function testTermsOfUseWithALicenseAddressWrittenAsText(): void
    {
        $data = self::processTermsOfUse('These data are licensed under https://creativecommons.org/licenses/by/4.0/.');

        self::assertSame('https://creativecommons.org/licenses/by/4.0', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertSame(
            ['https://creativecommons.org/licenses/by/4.0/'],
            $data[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::LICENSE_ENRICHMENT]
        );
    }

    /**
     * An address written as text that is not a license (e.g. a paper to cite) is not a license candidate
     */
    public function testTermsOfUseWithAnotherAddressWrittenAsText(): void
    {
        $data = self::processTermsOfUse('Please cite https://doi.org/10.1234/abcd when using these data.');

        self::assertSame('', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertArrayNotHasKey(Episciences_Repositories_Common::LICENSE_ENRICHMENT, $data[Episciences_Repositories_Common::ENRICHMENT]);
    }

    public function testTermsOfUseWithoutLicense(): void
    {
        $data = self::processTermsOfUse('Please cite the paper when using these data.');

        self::assertSame('', $data[Episciences_Repositories_Dataverse_Hooks::TO_COMPILE_OAI_DC]['license']);
        self::assertArrayNotHasKey(Episciences_Repositories_Common::LICENSE_ENRICHMENT, $data[Episciences_Repositories_Common::ENRICHMENT]);
    }
}
