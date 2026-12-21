#!/usr/bin/env node
/**
 * Records the answers of the real arXiv and HAL OAI-PMH servers used by the simulated repositories of the
 * E2E suite (tests/e2e/mock-repositories/server.js), and checks them.
 *
 * Usage:
 *   node tests/e2e/mock-repositories/record-fixtures.js            records the missing answers
 *   node tests/e2e/mock-repositories/record-fixtures.js --force    records every answer again
 *   node tests/e2e/mock-repositories/record-fixtures.js --only 1706.03762   records one document
 *   node tests/e2e/mock-repositories/record-fixtures.js --check    checks the recorded answers (no network)
 *
 * To run by hand only, never in the CI: the answers are committed, so that the CI does not depend on arXiv
 * and HAL. A new preprint submitted by a spec needs its identifier in repositories.js, then a recording.
 */
const fs = require('node:fs');
const path = require('node:path');
const { ARXIV_IDS, REPOSITORIES, fixturePath, getRecordUrl } = require('./repositories');

// Generic client name: the request carries no personal data
const USER_AGENT = 'episciences-e2e-fixture-recorder';
const MAX_ATTEMPTS = 3;
const DEFAULT_RETRY_DELAY_MS = 10000;
const MAX_RETRY_DELAY_MS = 60000;
const REQUEST_TIMEOUT_MS = 20000;
const SPECS_DIR = path.join(__dirname, '..', 'specs');

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

/**
 * @param {string} xml
 * @returns {string|null} why the answer cannot be used as a fixture, or null
 */
function answerProblem(xml) {
    if (!/<OAI-PMH[\s>]/.test(xml)) {
        return 'not an OAI-PMH document';
    }
    const error = xml.match(/<error\s+code="([^"]+)"[^>]*>([^<]*)/);
    if (error) {
        return `OAI error ${error[1]}: ${error[2].trim()}`;
    }
    if (!/<GetRecord[\s>]/.test(xml)) {
        return 'no GetRecord element';
    }
    return null;
}

/**
 * @param {string} xml arXivRaw answer
 * @returns {number} number of versions listed
 */
function arxivRawVersionCount(xml) {
    return (xml.match(/<version\s+version="v\d+"/g) || []).length;
}

/**
 * One GET request
 * @param {string} url
 * @returns {Promise<{text: string|null, retryDelayMs: number|null, error: string|null}>} the body, or the
 *  delay before a new attempt when the failure is transient, or the error
 */
async function requestOnce(url) {
    let response;
    try {
        response = await globalThis.fetch(url, {
            headers: { 'User-Agent': USER_AGENT },
            signal: globalThis.AbortSignal.timeout(REQUEST_TIMEOUT_MS),
        });
    } catch (error) {
        // no answer in time, connection reset: arXiv often answers the same request later
        return { text: null, retryDelayMs: DEFAULT_RETRY_DELAY_MS, error: error.message };
    }
    if (response.ok) {
        return { text: await response.text(), retryDelayMs: null, error: null };
    }
    if (![429, 500, 502, 503, 504].includes(response.status)) {
        return { text: null, retryDelayMs: null, error: `HTTP ${response.status}` };
    }
    // arXiv answers 503 with Retry-After when asked too often
    const retryAfter = Number(response.headers.get('retry-after'));
    const delay = Math.min(retryAfter > 0 ? retryAfter * 1000 : DEFAULT_RETRY_DELAY_MS, MAX_RETRY_DELAY_MS);
    return { text: null, retryDelayMs: delay, error: `HTTP ${response.status}` };
}

/**
 * GET with a few attempts on transient failures
 * @param {string} url
 * @returns {Promise<string>}
 */
async function download(url) {
    for (let attempt = 1; ; attempt++) {
        const { text, retryDelayMs, error } = await requestOnce(url);
        if (text !== null) {
            return text;
        }
        if (retryDelayMs === null || attempt === MAX_ATTEMPTS) {
            throw new Error(`${error} for ${url}`);
        }
        console.log(`${error}, new attempt in ${retryDelayMs / 1000} s: ${url}`);
        await sleep(retryDelayMs);
    }
}

/**
 * Downloads and writes one answer
 * @param {{key: string, repository: object, record: object, metadataPrefix: string}} answer
 * @param {string} file
 */
async function recordAnswer({ repository, record: document, metadataPrefix }, file) {
    const xml = await download(getRecordUrl(repository, document.identifier, metadataPrefix));
    const problem = answerProblem(xml);
    if (problem) {
        throw new Error(problem);
    }
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, xml, { mode: 0o644 });
    console.log(`recorded ${path.relative(process.cwd(), file)}`);
}

/**
 * @returns {Array<{key: string, repository: object, record: object, metadataPrefix: string}>}
 */
function expectedAnswers() {
    return Object.entries(REPOSITORIES).flatMap(([key, repository]) =>
        repository.records.flatMap(record =>
            record.metadataPrefixes.map(metadataPrefix => ({ key, repository, record, metadataPrefix }))
        )
    );
}

/**
 * @param {{force: boolean, only: string|null}} options
 */
async function record({ force, only }) {
    const answers = expectedAnswers().filter(answer => !only || answer.record.identifier === only);
    if (answers.length === 0) {
        throw new Error(`No document "${only}" in repositories.js`);
    }

    let requested = false;
    for (const answer of answers) {
        const file = fixturePath(answer.key, answer.record.identifier, answer.metadataPrefix);
        if (!force && fs.existsSync(file)) {
            continue;
        }
        if (requested) {
            await sleep(answer.repository.recordDelayMs);
        }
        requested = true;

        try {
            await recordAnswer(answer, file);
        } catch (error) {
            // the other answers are still recorded: run the script again to record the missing ones
            console.error(
                `[fixtures] not recorded: ${answer.repository.name} ${answer.record.identifier} ` +
                    `(${answer.metadataPrefix}): ${error.message}`
            );
        }
    }
}

/**
 * Identifiers written in the specs between quotes
 * @param {RegExp} pattern global pattern, whose first group is the identifier
 * @returns {string[]}
 */
function idsOfTheSpecs(pattern) {
    const ids = new Set();
    const visit = dir => {
        for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
            const file = path.join(dir, entry.name);
            if (entry.isDirectory()) {
                visit(file);
            } else if (entry.name.endsWith('.js')) {
                for (const match of fs.readFileSync(file, 'utf8').matchAll(pattern)) {
                    ids.add(match[1]);
                }
            }
        }
    };
    visit(SPECS_DIR);
    return [...ids];
}

/**
 * Identifiers of the specs without a recorded answer: arXiv identifiers, and HAL identifiers with a
 * version (a recorded version) or without one (a recorded version of the document, the version being
 * passed apart, e.g. submitHalPaper()). A HAL identifier only expected in a page is written as a regular
 * expression, not between quotes.
 * @returns {string[]} the problems
 */
function unrecordedIdsOfTheSpecs() {
    const halIds = REPOSITORIES.hal.records.map(document => document.identifier);
    const halDocuments = halIds.map(id => id.replace(/v\d+$/, ''));
    const problems = idsOfTheSpecs(/['"](\d{4}\.\d{4,5})['"]/g)
        .filter(id => !ARXIV_IDS.includes(id))
        .map(id => `arXiv identifier ${id} used by a spec is missing from repositories.js (ARXIV_IDS)`);
    for (const id of idsOfTheSpecs(/['"](hal-\d{8}(?:v\d+)?)['"]/g)) {
        if (!(/v\d+$/.test(id) ? halIds : halDocuments).includes(id)) {
            problems.push(`HAL identifier ${id} used by a spec is missing from repositories.js (REPOSITORIES.hal.records)`);
        }
    }
    return problems;
}

/**
 * @param {{key: string, record: object, metadataPrefix: string}} answer
 * @returns {string|null} why the recorded answer is missing or unusable, or null
 */
function fixtureProblem({ key, record: document, metadataPrefix }) {
    const file = fixturePath(key, document.identifier, metadataPrefix);
    if (!fs.existsSync(file)) {
        return `missing ${path.relative(process.cwd(), file)}`;
    }
    const xml = fs.readFileSync(file, 'utf8');
    const problem = answerProblem(xml);
    if (problem) {
        return `${path.relative(process.cwd(), file)}: ${problem}`;
    }
    if (metadataPrefix === 'arXivRaw' && arxivRawVersionCount(xml) === 0) {
        return `${path.relative(process.cwd(), file)}: lists no version`;
    }
    return null;
}

/**
 * @returns {number} number of problems found
 */
function check() {
    const problems = expectedAnswers().map(fixtureProblem).filter(Boolean);
    problems.push(...unrecordedIdsOfTheSpecs());
    for (const problem of problems) {
        console.error(`[fixtures] ${problem}`);
    }
    if (problems.length === 0) {
        console.log(`[fixtures] ${expectedAnswers().length} recorded answers OK`);
    }
    return problems.length;
}

async function main() {
    const args = process.argv.slice(2);
    if (args.includes('--check')) {
        process.exitCode = check() === 0 ? 0 : 1;
        return;
    }
    const onlyIndex = args.indexOf('--only');
    await record({ force: args.includes('--force'), only: onlyIndex >= 0 ? args[onlyIndex + 1] : null });
    process.exitCode = check() === 0 ? 0 : 1;
}

main().catch(error => {
    console.error(`[fixtures] ${error.message}`);
    process.exitCode = 1;
});
