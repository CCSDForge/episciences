const fs = require('node:fs');
const path = require('node:path');
const { test, expect } = require('@playwright/test');
const {
    HAL_SEARCH,
    REPOSITORIES,
    fixturePath,
    getRecordUrl,
    searchFixturePath,
    searchUrl,
} = require('../../mock-repositories/repositories');
const { keyFields } = require('../../mock-repositories/key-fields');

/**
 * The CI answers the arXiv and HAL requests of the application from recorded answers
 * (tests/e2e/README.md, "Simulated repositories"). The @network tests check, against the real arXiv
 * and HAL (OAI-PMH and search API), that the recorded answers still hold the fields the application reads: they are excluded
 * from the CI and run locally with `yarn test:e2e:network`.
 *
 * When a @network test fails, the repository changed its answer: record it again with
 * `node tests/e2e/mock-repositories/record-fixtures.js --force --only <identifier>`, then check that the
 * specs still pass with the new answer.
 */

// Generic client name: the request carries no personal data
const USER_AGENT = 'episciences-e2e-fixture-recorder';
// arXiv answers within a second from its cache, but may take minutes for a record it has to build
const REQUEST_TIMEOUT_MS = 120000;

/**
 * @param {string} repository key of REPOSITORIES
 * @param {string} identifier
 * @param {string} metadataPrefix
 * @returns {string}
 */
function recordedAnswer(repository, identifier, metadataPrefix) {
    return fs.readFileSync(fixturePath(repository, identifier, metadataPrefix), 'utf8');
}

/**
 * @param {string} url
 * @returns {Promise<string>}
 */
async function realAnswer(url) {
    const response = await fetch(url, {
        headers: { 'User-Agent': USER_AGENT },
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });
    expect(response.ok, `${url} answered with HTTP ${response.status}`).toBe(true);
    return response.text();
}

/**
 * Key fields of the real answers and of the recorded ones, one metadata format after the other
 * @param {string} repository key of REPOSITORIES
 * @param {string} identifier
 * @returns {Promise<{file: string, real: object, recorded: object}[]>}
 */
async function compareWithRealAnswers(repository, identifier) {
    const { metadataPrefixes } = REPOSITORIES[repository].records.find(record => record.identifier === identifier);
    const comparisons = [];
    for (const [index, metadataPrefix] of metadataPrefixes.entries()) {
        if (index > 0) {
            // The repositories ask for a pause between two requests (arXiv: 3 seconds)
            await new Promise(resolve => setTimeout(resolve, REPOSITORIES[repository].recordDelayMs));
        }

        const real = await test.step(`${identifier} ${metadataPrefix}`, () =>
            realAnswer(getRecordUrl(REPOSITORIES[repository], identifier, metadataPrefix))
        );

        comparisons.push({
            file: path.relative(process.cwd(), fixturePath(repository, identifier, metadataPrefix)),
            real: keyFields(real, metadataPrefix),
            recorded: keyFields(recordedAnswer(repository, identifier, metadataPrefix), metadataPrefix),
        });
    }
    return comparisons;
}

test.describe('Recorded answers of the simulated repositories', () => {
    test('the comparison ignores what changes on every request', () => {
        const recorded = recordedAnswer('hal', 'hal-05428815v4', 'xml-tei');
        const sameDocument = recorded
            // Date of the answer and date of the TEI export
            .replace(/<responseDate>[^<]*<\/responseDate>/, '<responseDate>2030-01-01T00:00:00Z</responseDate>')
            .replace(/<tei:date when="[^"]*"\/>/, '<tei:date when="2030-01-01T00:00:00+01:00"/>')
            // Order of the attributes, indentation
            .replace(
                '<tei:relatedItem target="https://hal.science/hal-05758441" type="IsReviewedBy" subtype="http://purl.org/coar/resource_type/c_1843"/>',
                '<tei:relatedItem\n    subtype="http://purl.org/coar/resource_type/c_1843"  type="IsReviewedBy"\n    target="https://hal.science/hal-05758441" />'
            )
            .replace('<tei:orgName>Institute for Nonlinear Mechanics</tei:orgName>', '<tei:orgName>\n  Institute for Nonlinear Mechanics\n</tei:orgName>');

        expect(sameDocument).not.toBe(recorded);
        expect(keyFields(sameDocument, 'xml-tei')).toEqual(keyFields(recorded, 'xml-tei'));
    });

    test('the comparison reveals a change of the data the application reads', () => {
        const cases = [
            ['hal', 'hal-05428815v4', 'xml-tei', '0000-0002-9857-7080', '0000-0002-9857-7081'],
            ['hal', 'hal-05428815v4', 'xml-tei', '<tei:orgName>Institute for Nonlinear Mechanics<', '<tei:orgName>Institute of Mechanics<'],
            ['hal', 'hal-05428815v4', 'xml-tei', 'type="IsSupplementedBy"', 'type="IsReferencedBy"'],
            ['hal', 'hal-05428815v4', 'xml-tei', 'licenses/by/4.0/"', 'licenses/by-nc/4.0/"'],
            ['hal', 'hal-05428815v4', 'oai_dcterms', '<dcterms:available>2026-10-14<', '<dcterms:available>2027-10-14<'],
            ['hal', 'hal-05428815v4', 'oai_dc', '<dc:title xml:lang="en">One-dimensional', '<dc:title xml:lang="en">Two-dimensional'],
            ['arxiv', '1706.03762', 'oai_dc', '<dc:creator>Shazeer, Noam</dc:creator>', ''],
            ['arxiv', '1706.03762', 'arXivRaw', '<version version="v7">', '<version version="v8">'],
        ];

        for (const [repository, identifier, metadataPrefix, search, replacement] of cases) {
            const recorded = recordedAnswer(repository, identifier, metadataPrefix);
            const changed = recorded.replace(search, replacement);

            expect(changed, `"${search}" is in ${identifier} ${metadataPrefix}`).not.toBe(recorded);
            expect
                .soft(keyFields(changed, metadataPrefix), `${identifier} ${metadataPrefix}: "${search}" changed`)
                .not.toEqual(keyFields(recorded, metadataPrefix));
        }
    });

    test('the real arXiv answers as recorded', { tag: '@network' }, async () => {
        test.setTimeout(2 * REQUEST_TIMEOUT_MS + 60000);
        for (const { file, real, recorded } of await compareWithRealAnswers('arxiv', '1706.03762')) {
            expect.soft(real, `${file} is out of date: record it again`).toEqual(recorded);
        }
    });

    test('the real HAL answers as recorded', { tag: '@network' }, async () => {
        test.setTimeout(3 * REQUEST_TIMEOUT_MS + 60000);
        for (const { file, real, recorded } of await compareWithRealAnswers('hal', 'hal-05428815v4')) {
            expect.soft(real, `${file} is out of date: record it again`).toEqual(recorded);
        }
    });

    test('the real HAL search API answers as recorded', { tag: '@network' }, async () => {
        test.setTimeout(HAL_SEARCH.records.length * (REQUEST_TIMEOUT_MS + HAL_SEARCH.recordDelayMs) + 60000);
        for (const { identifier, version } of HAL_SEARCH.records) {
            const file = searchFixturePath(identifier, version);
            // the documents found, without the score that changes with the index
            const real = JSON.parse(await realAnswer(searchUrl(identifier, version))).response.docs;
            // HAL asks for a pause between two requests
            await new Promise(resolve => setTimeout(resolve, HAL_SEARCH.recordDelayMs));
            const recorded = JSON.parse(fs.readFileSync(file, 'utf8')).response.docs;
            expect
                .soft(real, `${path.relative(process.cwd(), file)} is out of date: record it again`)
                .toEqual(recorded);
        }
    });
});
