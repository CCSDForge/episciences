<?php


use Episciences\Paper\Spdx\EnrichmentLicense;
use Episciences\Paper\Spdx\LicenseSpdxResolver;
use Episciences\Repositories\CommonHooksInterface;
use Episciences\Repositories\FilesEnrichmentInterface;
use Episciences\Repositories\InputSanitizerInterface;
use GuzzleHttp\Exception\GuzzleException;

class Episciences_Repositories_Dataverse_Hooks implements CommonHooksInterface, InputSanitizerInterface, FilesEnrichmentInterface
{
    public const IDENTIFIER_PREFIX = 'doi:';
    public const DATAVERSE_IDENTIFIER_EXEMPLE = '(DOI) 10.15454/GXXVJW / doi:10.15454/GXXVJW';
    public const SUCCESS_CODE = 'ok';
    public const ERROR_CODE = 'error';
    public const TO_COMPILE_OAI_DC = 'toCompileOaiDc';
    public const VERSION_MINOR_NUMBER = 0;

    /**
     * License names written as text in the terms of use, e.g. "MIT License", "CC-BY 4.0", "LGPL-3.0",
     * "GPL-3.0-or-later", "GPL-2.0+", "BSD 3-Clause"; a name followed by a hyphen is the prefix of another identifier
     * (e.g. "MIT" in "MIT-0") and is not read
     */
    private const string LICENSE_NAME_PATTERN = '/\b(?:(?:A|L)?GPL[- ]\d\.\d\+|(?:CC[- ]?BY(?:[- ](?:NC|ND|SA)){0,2}[- ]\d(?:\.\d)?|CC0[- ]1\.0|MIT|Apache[- ]\d\.\d|(?:A|L)?GPL[- ]\d\.\d(?:-only|-or-later)?|BSD[- ]\d[- ]Clause)(?![-\w]))/i';

    /** HTTP(S) addresses written as text in the terms of use (the final punctuation of a sentence is not part of them) */
    private const string TEXT_URL_PATTERN = '~https?://[^\s<>"\']+(?<![.,;:!?)\]])~i';

    public static function hookFilesProcessing(array $hookParams): array
    {

        $files = $hookParams['files'] ?? [];
        $docId = $hookParams['docId'];
        $repoId = $hookParams['repoId'];

        if (empty($files)) {
            // Loaded from the repository;
            // a record the caller already loaded (Episciences_PapersManager::updateRecordData()) is not loaded again
            $response = !empty($hookParams['response']) && is_array($hookParams['response'])
                ? $hookParams['response']
                : self::hookApiRecords($hookParams);
            if (isset($response['error'])) {
                throw new Ccsd_Error((string)$response['error']);
            }
            $files = $response[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::FILES] ?? [];
            $hookParams['response'] = $response;
        }

        $files = array_map(static function ($file) use ($docId, $repoId) {
            $file['doc_id'] = $docId;
            $file['source'] = $repoId;
            return $file;

        }, $files);


        $hookParams['affectedRows'] = Episciences_Paper_FilesManager::insert($files);

        return $hookParams;
    }

    /**
     * @param array $hookParams
     * @return array
     * @throws Ccsd_Error
     */
    public static function hookApiRecords(array $hookParams): array
    {
        $options = [];

        if (!isset($hookParams['identifier'])) {
            return [];
        }

        $url = Episciences_Repositories::getRepositories()[$hookParams['repoId']][Episciences_Repositories::REPO_API_URL];

        $url .= 'datasets/:persistentId/versions/';
        $url .= (float)$hookParams['version'];
        $url .= '/?persistentId=';
        $url .= $hookParams['identifier'];

        try {
            $response = Episciences_Tools::callApi($url, $options);

            if (false === $response || !isset($response['data'])) {
                throw new Ccsd_Error(Ccsd_Error::ID_DOES_NOT_EXIST_CODE);
            }


        } catch (GuzzleException $e) {
            throw new Ccsd_Error($e->getMessage());
        }

        $status = $response['status'] ?? null;

        if (

            $status &&
            mb_strtolower($status) !== self::SUCCESS_CODE

        ) {


            $result = $response['message'] ?? 'Empty record';

            return ['error' => $result, 'record' => null];
        }


        $processedData = $response['data'];

        self::dataProcess($processedData, $hookParams);

        $elements = [
            'headers' => $processedData[self::TO_COMPILE_OAI_DC]['headers'],
            'body' => [
                'title' => $processedData[self::TO_COMPILE_OAI_DC]['titles'][0] ?? '',
                'creator' => $processedData[self::TO_COMPILE_OAI_DC]['creators'] ?? [],
                'subject' => $processedData[self::TO_COMPILE_OAI_DC]['subjects'] ?? [],
                'description' => $processedData[self::TO_COMPILE_OAI_DC]['dsDescriptions'] ?? '',
                'date' => $processedData[self::TO_COMPILE_OAI_DC]['date'],
                'type' => $processedData[self::TO_COMPILE_OAI_DC]['kindOfDatas'][0] ?? '',
                'identifier' => [$processedData[self::TO_COMPILE_OAI_DC]['headers']['identifier']],
                'language' => $processedData[self::TO_COMPILE_OAI_DC]['languages'] ?? ['en']
            ]
        ];


        if (isset($processedData[self::TO_COMPILE_OAI_DC]['license'])) {
            $elements['body']['rights'] = $processedData[self::TO_COMPILE_OAI_DC]['license'];
        }

        $result = ['record' => Episciences_Repositories_Common::toDublinCore($elements)];

        if (!empty($processedData[Episciences_Repositories_Common::ENRICHMENT])) {
            $result[Episciences_Repositories_Common::ENRICHMENT] = $processedData[Episciences_Repositories_Common::ENRICHMENT];

        }

        return $result;

    }

    public static function hookCleanIdentifiers(array $hookParams): array
    {
        return Episciences_Repositories_Common::cleanAndPrepare($hookParams);
    }

    public static function hookVersion(array $hookParams): array
    {
        $version = $hookParams['response'][Episciences_Repositories_Common::ENRICHMENT]['version'] ?? $hookParams['version'] ?? 1;
        return ['version' => $version];
    }

    public static function hookIsRequiredVersion(): array
    {
        return ['result' => Episciences_Repositories_Common::isRequiredVersion()];
    }

    private static function dataProcess(array &$data, array $hookParams = []): void
    {

        $result = [];
        $urlIdentifier = '';
        $license = '';
        $termsOfUseLicenses = [];
        $creators = [];

        $version = $data['versionNumber'] ?? 1;

        if (isset($data['versionMinorNumber'])) {
            $version = sprintf('%s.%s', $version, $data['versionMinorNumber']);
        }

        $result[Episciences_Repositories_Common::ENRICHMENT]['version'] = $version; // version form reposository

        $fieldsToBeProcessed = [
            'title',
            'author',
            'language',
            'dsDescription',
            'subject',
            'keyword',
            'kindOfData',
            'publication',
            'project',
        ];

        $extractedOaiDcFields = ['titles', 'languages', 'dsDescriptions', 'subjects', 'keywords', 'kindOfDatas'];

        if (isset($data['datasetPersistentId'])) {

            $urlIdentifier = 'https://doi.org/';
            $urlIdentifier .= mb_substr(
                $data['datasetPersistentId'], strlen(self::IDENTIFIER_PREFIX)
            );
        }

        if ($urlIdentifier === '') {
            $message = 'toDublinCore Error @ Episciences_Repositories_Dataverse::hookApiRecords: ';
            $message .= 'Undefined identifier';
            trigger_error($message);
        }

        $headers = [
            'identifier' => $urlIdentifier,
        ];

        $result[self::TO_COMPILE_OAI_DC]['headers'] = $headers;
        $result[self::TO_COMPILE_OAI_DC]['date'] = isset($data['releaseTime'])
            ? Episciences_Repositories_Common::safeDateFormat($data['releaseTime'])
            : '';

        if (isset($data['license']['uri'])) {
            $license = $data['license']['uri'];

        } elseif (isset($data['termsOfUse']) && is_string($data['termsOfUse'])) {
            // Free text (HTML), which may cite several licenses (e.g. DaRUS doi:10.18419/DARUS-4729):
            // chosen once the type of the dataset is known (kindOfData), see below
            $termsOfUseLicenses = self::termsOfUseLicenses($data['termsOfUse']);
        }

        $metadata = $data['metadataBlocks'];

        $citationFields = $metadata['citation']['fields'] ?? [];

        foreach ($citationFields as $field) {

            if (!isset($field['typeName'], $field['value']) || !in_array($field['typeName'], $fieldsToBeProcessed, true)) {
                continue;
            }

            $isMultipleField = isset($field['multiple']) && $field['multiple'];

            $key = $field['typeName'] . 's';
            $$key = [];

            if ($isMultipleField) {

                $fieldValues = $field['value'];

                foreach ($fieldValues as $val) {

                    $tmp = [];
                    $currentAuthorAffiliations = [];
                    $projectTitle = Episciences_Paper_ProjectsManager::UNIDENTIFIED;

                    if (!is_array($val)) {
                        $val = (array)$val;
                    }

                    foreach ($val as $cVal) {

                        $isMultipleValue = isset($cVal['multiple']) && $cVal['multiple'];

                        if (!$isMultipleValue) {

                            $extractedValue = $cVal['value'] ?? $cVal;

                            if ($key === 'authors') {

                                if (isset($cVal['typeName'])) {


                                    if ($cVal['typeName'] !== 'authorName' && $cVal['typeName'] !== 'authorAffiliation') {
                                        continue;
                                    }

                                    if ($cVal['typeName'] === 'authorName') {

                                        $currentAuthor = $extractedValue;
                                        $creators[] = $currentAuthor;
                                        $explodedAuthor = explode(', ', $currentAuthor);

                                        /**
                                         *
                                         * {
                                         * "fullname": "xxxxxxxx",
                                         * "given": "xxxxxxxx",
                                         * "family": "",
                                         * "orcid": "0000-0000-0000-0000",
                                         * "affiliation": {
                                         * "0": {
                                         * "name": "xxxxxxxx",
                                         * }
                                         * }
                                         * }
                                         */


                                        $tmp['fullname'] = $currentAuthor;
                                        $tmp['given'] = isset($explodedAuthor[1]) ? trim($explodedAuthor[1]) : '';
                                        $tmp['family'] = isset($explodedAuthor[0]) ? trim($explodedAuthor[0]) : '';
                                        // The ORCID scheme may be declared without an identifier
                                        // (e.g. doi:10.57745/1HLI7X version 1)
                                        $authorIdentifier = $val['authorIdentifier']['value'] ?? null;
                                        if (
                                            isset($val['authorIdentifierScheme']['value']) &&
                                            $val['authorIdentifierScheme']['value'] === 'ORCID' &&
                                            is_string($authorIdentifier) &&
                                            trim($authorIdentifier) !== ''
                                        ) {
                                            $tmp['orcid'] = Episciences_Paper_AuthorsManager::normalizeOrcid($authorIdentifier);
                                        }

                                    } else {
                                        $currentAuthorAffiliations[] = ['name' => $extractedValue];
                                        $tmp['affiliation'] = $currentAuthorAffiliations;
                                    }

                                }


                            } elseif ($key === 'dsDescriptions') {

                                if (
                                    $cVal['typeName'] !== 'dsDescriptionValue' &&
                                    $cVal['typeName'] !== 'dsDescriptionDate' &&
                                    $cVal['typeName'] !== 'dsDescriptionLanguage'
                                ) {
                                    continue;
                                }

                                if ($cVal['typeName'] === 'dsDescriptionValue') {
                                    $tmp['value'] = strip_tags($extractedValue);
                                } elseif ($cVal['typeName'] === 'dsDescriptionLanguage') {
                                    $tmp['language'] = lcfirst(mb_substr($extractedValue, 0, 2));
                                } elseif ($cVal['typeName'] === 'dsDescriptionDate') {
                                    $tmp['date'] = $extractedValue;
                                }


                            } elseif ($key === 'subjects' || $key === 'keywords' || $key === 'languages' || $key === 'kindOfDatas') {
                                $tmp = ($key !== 'languages') ? $extractedValue : lcfirst(mb_substr($extractedValue, 0, 2));

                            } elseif ($key === 'publications') { // citations > The article or report using the dataset

                                /**
                                 * {
                                 * "0": {
                                 * "author": "xxx, xxxxx",
                                 * "year": "2019",
                                 * "title": "xxxxxx",
                                 * "source_title": "xxxxxxxx"
                                 * "volume": "27",
                                 * "issue": "2",
                                 * "page": "187",
                                 * "doi": "10.123/xx-2019-0014",
                                 * "oa_link": ""
                                 * }
                                 * }
                                 */

                                if ($cVal['typeName'] === 'publicationCitation') {
                                    $tmp['title'] = $extractedValue;
                                } elseif ($cVal['typeName'] === 'publicationIDType') {
                                    $tmp['source_title'] = $extractedValue;
                                } elseif ($cVal['typeName'] === 'publicationIDNumber') {
                                    $tmp['IDNumber'] = $extractedValue;
                                } elseif ($cVal['typeName'] === 'publicationURL') {
                                    $tmp['oa_link'] = $extractedValue;
                                }


                            } elseif ($key === 'projects') {

                                /**
                                 * project
                                 *
                                 *
                                 * {
                                 * "0": {
                                 * "projectTitle": "xxxxxxxx",
                                 * "acronym": "XXXXX",
                                 * "funderName": "xxxxxxxxxx",
                                 * "code": "658162"
                                 * }
                                 * }
                                 */


                                if ($cVal['typeName'] === 'projectName') {
                                    $projectTitle = $extractedValue;
                                } elseif ($cVal['typeName'] === 'projectTitle') {
                                    $projectTitle = $extractedValue;
                                } elseif ($cVal['typeName'] === 'projectAcronym') {

                                    $tmp['acronym'] = $extractedValue;

                                } elseif ($cVal['typeName'] === 'projectURL') {
                                    $tmp['url'] = $extractedValue;
                                }

                                $tmp['projectTitle'] = $projectTitle ?? Episciences_Paper_ProjectsManager::UNIDENTIFIED;
                                $tmp['acronym'] = $tmp['acronym'] ?? Episciences_Paper_ProjectsManager::UNIDENTIFIED;
                                $tmp['funderName'] = $tmp['funderName'] ?? Episciences_Paper_ProjectsManager::UNIDENTIFIED;
                                $tmp['code'] = $tmp['code'] ?? Episciences_Paper_ProjectsManager::UNIDENTIFIED;

                            }

                        }

                    }

                    if (!empty($tmp)) {
                        $$key[] = $tmp;
                    }
                }

            } else {
                $$key[] = $field['value'];
            }

            if (in_array($key, $extractedOaiDcFields, true)) {
                $result[self::TO_COMPILE_OAI_DC][$key] = $$key;

                if ($key === 'kindOfDatas') {
                    $result[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::RESOURCE_TYPE_ENRICHMENT] = $$key;
                }

            } elseif ($key === 'publications') {
                $result[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::CITATIONS] = $$key;
            } else {
                $result[Episciences_Repositories_Common::ENRICHMENT][$key] = $$key;
            }


        }

        $result[self::TO_COMPILE_OAI_DC]['creators'] = $creators;

        if ($termsOfUseLicenses !== []) {
            // The record shows the chosen license only; the enrichment keeps every license, chosen from when stored
            // Same rule as the type of the paper (Episciences_Submit::processAndPrepareType()), used when the license is stored
            $isSoftware = Episciences_Submit::isSoftwareType($result[self::TO_COMPILE_OAI_DC]['kindOfDatas'] ?? []);
            $license = (new EnrichmentLicense())->normalize($termsOfUseLicenses, $isSoftware) ?? '';
            $result[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::LICENSE_ENRICHMENT] = $termsOfUseLicenses;
        } elseif ($license !== '') {
            $result[Episciences_Repositories_Common::ENRICHMENT][Episciences_Repositories_Common::LICENSE_ENRICHMENT] = $license;
        }

        $result[self::TO_COMPILE_OAI_DC]['license'] = $license;

        $files = $data['files'] ?? [];

        $result[Episciences_Repositories_Common::ENRICHMENT]['files'] = self::processFiles($files, $hookParams);

        $data = $result;
    }

    /**
     * Licenses cited by the terms of use of a dataset: the addresses of the links, then the license addresses and
     * names written as text, in their order. An address written as text is kept only if it is a license address
     * (unlike a link, it is often another address, e.g. the DOI of a paper to cite).
     *
     * @return list<string>
     */
    private static function termsOfUseLicenses(string $termsOfUse): array
    {
        $document = new DOMDocument();

        if (trim($termsOfUse) === '' || !$document->loadHTML('<?xml encoding="utf-8"?><div>' . $termsOfUse . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $licenses = [];

        foreach ($document->getElementsByTagName('a') as $link) {
            $href = trim($link->getAttribute('href'));

            if (Episciences_Tools::isHttpUrl($href)) {
                $licenses[] = $href;
            }
        }

        $text = self::textWithBlockBreaks($document);
        preg_match_all(self::TEXT_URL_PATTERN, $text, $urls);

        if ($urls[0] !== []) {
            $resolver = new LicenseSpdxResolver();
            $licenses = [...$licenses, ...array_filter(
                $urls[0],
                static fn(string $url): bool => $resolver->resolve($url) !== LicenseSpdxResolver::NO_ASSERTION
            )];
        }

        preg_match_all(self::LICENSE_NAME_PATTERN, $text, $names);

        return [...$licenses, ...$names[0]];
    }

    /**
     * Text of the document with a line break after each block element and each <br>: without it, the text of two
     * paragraphs is joined ("<p>MIT</p><p>CC-BY 4.0</p>" gives "MITCC-BY 4.0") and no license name is found.
     * Inline elements (links, emphasis) keep their text unchanged.
     */
    private static function textWithBlockBreaks(DOMDocument $document): string
    {
        $blocks = (new DOMXPath($document))->query(
            '//br|//p|//div|//li|//dt|//dd|//tr|//td|//th|//h1|//h2|//h3|//h4|//h5|//h6|//blockquote|//pre|//table|//ul|//ol|//dl'
        );

        foreach ($blocks === false ? [] : $blocks as $block) {
            $block->parentNode?->insertBefore($document->createTextNode("\n"), $block->nextSibling);
        }

        return (string)$document->textContent;
    }

    private static function processFiles(array $files = [], $hookParams = []): array
    {

        if (empty($files)) {
            return $files;
        }

        $processedFiles = [];

        foreach ($files as $val) {

            $tmp = [];
            $dataFile = $val['dataFile'];

            $fileName = $dataFile['filename'] ?? $dataFile['label'];

            $tmp['file_name'] = $fileName;
            $tmp['file_type'] = pathinfo($fileName, PATHINFO_EXTENSION);
            $tmp['file_size'] = $dataFile['filesize'];
            $tmp['checksum'] = $dataFile['checksum']['value'];
            $tmp['checksum_type'] = $dataFile['checksum']['type'];
            $tmp['self_link'] = self::getAssembledLink($val, $hookParams['repoId']);

            $processedFiles[] = $tmp;
        }

        return $processedFiles;

    }

    private static function getAssembledLink(array $values, ?int $repoId = null): string
    {

        if (isset($values['dataFile']['pidURL'])) {
            return $values['dataFile']['pidURL'];
        }

        if ($repoId && isset($values['dataFile']['id'])) {
            $assembledLink = preg_replace('#api/v\d/#', '', Episciences_Repositories::getApiUrl($repoId));
            $assembledLink .= 'file.xhtml?fileId=';
            $assembledLink .= $values['dataFile']['id'];
            if (isset($values['version'])) {
                $assembledLink .= sprintf('&version=%s', $values['version']);
            }

            return $assembledLink;

        }

        return Episciences_Paper_File::DEFAULT_SELF_LINK_VALUE;

    }

    public static function hookIsIdentifierCommonToAllVersions(): array
    {
        return ['result' => false];
    }
}