const path = require('node:path');

/**
 * Repositories simulated for the E2E suite in the CI (see tests/e2e/README.md, "Simulated repositories").
 *
 * The application fetches a preprint over OAI-PMH from the base URL of its repository
 * (metadata_sources.base_url). The CI points this base URL to tests/e2e/mock-repositories/server.js,
 * which answers from the recorded answers of tests/e2e/fixtures/repositories/.
 *
 * Each document lists the metadata formats the application asks for:
 * - arXiv: oai_dc (Episciences_Submit::loadRecord()) and arXivRaw (versions of the document,
 *   Episciences_Submit::assertArxivRequestedVersion());
 * - HAL: oai_dc (record), oai_dcterms (embargo date) and xml-tei (ORCIDs, affiliations, licence and
 *   linked data of the requested version, HalTeiSource::ofPaper()).
 */

const FIXTURES_DIR = path.join(__dirname, '..', 'fixtures', 'repositories');

/** Identifiers of the arXiv preprints submitted by the specs: a preprint can be submitted once only */
const ARXIV_IDS = [
    '1301.3781', '1311.2524', '1312.5602', '1312.6114', '1406.1078', '1406.2661', '1409.0473', '1409.1556',
    '1409.3215', '1409.4842', '1411.4038', '1412.6980', '1502.01852', '1502.03167', '1502.05477', '1503.02531',
    '1505.04597', '1506.01497', '1506.02640', '1511.06434', '1512.00567', '1512.02325', '1512.03385', '1602.07261',
    '1603.04467', '1603.05027', '1605.07146', '1606.06565', '1607.06450', '1608.03983', '1608.06993', '1608.08710',
    '1610.02357', '1611.05431', '1611.07004', '1703.06870', '1704.04861', '1706.03762', '1707.06347', '1709.01507',
    '1710.10903', '1801.04381', '1802.05365', '1804.02767', '1810.04805', '1905.11946', '1907.11692', '2005.14165',
    '2010.11929', '2103.00020',
];

const REPOSITORIES = {
    arxiv: {
        name: 'arXiv',
        // metadata_sources.id
        repoId: 2,
        // metadata_sources.base_url in production and in the development dataset
        realBaseUrl: 'https://oaipmh.arxiv.org/oai',
        // metadata_sources.identifier: oai:arXiv.org:%%ID (the OAI identifier has no version)
        oaiIdentifierPrefix: 'oai:arXiv.org:',
        // arXiv asks for at least 3 seconds between two requests
        recordDelayMs: 4000,
        records: ARXIV_IDS.map(id => ({ identifier: id, metadataPrefixes: ['oai_dc', 'arXivRaw'] })),
    },
    hal: {
        name: 'HAL',
        repoId: 1,
        realBaseUrl: 'https://api.archives-ouvertes.fr/oai/hal/',
        // metadata_sources.identifier: oai:HAL:%%IDv%%VERSION, oai:HAL:%%ID without version
        oaiIdentifierPrefix: 'oai:HAL:',
        recordDelayMs: 1000,
        records: [
            // hal-metadata-submission.spec.js submits version 4; the TEI of this version gives the ORCIDs,
            // affiliations, licence and linked data (HalTeiSource::ofPaper(), one cached request)
            { identifier: 'hal-05428815v4', metadataPrefixes: ['oai_dc', 'oai_dcterms', 'xml-tei'] },
        ],
    },
};

/**
 * File of the recorded answer to a GetRecord request
 * @param {string} repository key of REPOSITORIES
 * @param {string} identifier identifier without the OAI prefix (e.g. "1706.03762", "hal-05428815v4")
 * @param {string} metadataPrefix OAI metadata format
 * @returns {string}
 */
function fixturePath(repository, identifier, metadataPrefix) {
    const safe = value => value.replace(/[^A-Za-z0-9._-]/g, '_');
    return path.join(FIXTURES_DIR, repository, `${safe(identifier)}.${safe(metadataPrefix)}.xml`);
}

/**
 * URL of a GetRecord request to the real repository
 * @param {object} repository entry of REPOSITORIES
 * @param {string} identifier identifier without the OAI prefix
 * @param {string} metadataPrefix OAI metadata format
 * @returns {string}
 */
function getRecordUrl(repository, identifier, metadataPrefix) {
    const url = new URL(repository.realBaseUrl);
    url.searchParams.set('verb', 'GetRecord');
    url.searchParams.set('identifier', repository.oaiIdentifierPrefix + identifier);
    url.searchParams.set('metadataPrefix', metadataPrefix);
    return url.toString();
}

module.exports = { ARXIV_IDS, FIXTURES_DIR, REPOSITORIES, fixturePath, getRecordUrl };
