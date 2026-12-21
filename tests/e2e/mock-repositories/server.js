#!/usr/bin/env node
/**
 * Simulated arXiv and HAL OAI-PMH servers of the E2E suite in the CI (see tests/e2e/README.md,
 * "Simulated repositories"). Answers the GetRecord requests of the application from the recorded answers of
 * tests/e2e/fixtures/repositories/ (tests/e2e/mock-repositories/record-fixtures.js).
 *
 * Usage: node tests/e2e/mock-repositories/server.js [--host 127.0.0.1] [--port 8090]
 *
 * Base URLs to set in metadata_sources.base_url:
 *   arXiv: http://<host>:<port>/arxiv
 *   HAL:   http://<host>:<port>/hal/
 * GET /health answers "ok" once the server listens.
 *
 * Every request is logged on the standard output. A request without recorded answer gets an OAI-PMH error
 * (the application reports the document as not found) and a "MISSING" log line naming the fixture to record.
 */
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { REPOSITORIES, fixturePath } = require('./repositories');

const DEFAULT_HOST = '127.0.0.1';
const DEFAULT_PORT = 8090;
const OAI_NAMESPACE = 'http://www.openarchives.org/OAI/2.0/';

/**
 * @param {string} name
 * @param {string} fallback
 * @returns {string}
 */
function option(name, fallback) {
    const index = process.argv.indexOf(`--${name}`);
    return index >= 0 && process.argv[index + 1] ? process.argv[index + 1] : fallback;
}

/**
 * @param {string} value
 * @returns {string}
 */
function escapeXml(value) {
    return value.replace(/[<>&"']/g, char => `&#${char.charCodeAt(0)};`);
}

/**
 * OAI-PMH error answer, as a real repository sends it (HTTP 200)
 * @param {string} baseUrl
 * @param {string} code OAI-PMH error code
 * @param {string} message
 * @returns {string}
 */
function oaiError(baseUrl, code, message) {
    return [
        '<?xml version="1.0" encoding="UTF-8"?>',
        `<OAI-PMH xmlns="${OAI_NAMESPACE}">`,
        `<responseDate>${new Date().toISOString().replace(/\.\d{3}Z$/, 'Z')}</responseDate>`,
        `<request>${escapeXml(baseUrl)}</request>`,
        `<error code="${code}">${escapeXml(message)}</error>`,
        '</OAI-PMH>',
    ].join('\n');
}

/**
 * @param {string} pathname
 * @returns {string|null} key of REPOSITORIES served at this path
 */
function repositoryOfPath(pathname) {
    // "/hal/" and "/hal" are the same repository
    const key = pathname.split('/').filter(Boolean).join('/');
    return Object.prototype.hasOwnProperty.call(REPOSITORIES, key) ? key : null;
}

/**
 * @param {string} key key of REPOSITORIES
 * @param {URLSearchParams} params
 * @param {string} baseUrl
 * @returns {{body: string, outcome: string}}
 */
function answerOaiRequest(key, params, baseUrl) {
    const verb = params.get('verb') || '';
    const identifier = params.get('identifier') || '';
    const metadataPrefix = params.get('metadataPrefix') || '';
    const prefix = REPOSITORIES[key].oaiIdentifierPrefix;

    if (verb !== 'GetRecord') {
        return { body: oaiError(baseUrl, 'badVerb', `Verb not simulated: ${verb}`), outcome: 'UNSUPPORTED VERB' };
    }
    if (!identifier.startsWith(prefix) || metadataPrefix === '') {
        return { body: oaiError(baseUrl, 'badArgument', 'Unexpected identifier or metadataPrefix'), outcome: 'BAD ARGUMENT' };
    }

    const file = fixturePath(key, identifier.slice(prefix.length), metadataPrefix);
    if (!fs.existsSync(file)) {
        return {
            body: oaiError(baseUrl, 'idDoesNotExist', `No recorded answer for ${identifier} (${metadataPrefix})`),
            outcome:
                `MISSING ${path.relative(process.cwd(), file)} ` +
                '(add the document to tests/e2e/mock-repositories/repositories.js, then run record-fixtures.js)',
        };
    }
    return { body: fs.readFileSync(file, 'utf8'), outcome: 'fixture' };
}

/**
 * @param {http.IncomingMessage} request
 * @param {http.ServerResponse} response
 */
function handle(request, response) {
    const url = new URL(request.url, `http://${request.headers.host || 'localhost'}`);

    if (url.pathname === '/health') {
        response.writeHead(200, { 'Content-Type': 'text/plain' }).end('ok');
        return;
    }

    const key = repositoryOfPath(url.pathname);
    if (request.method !== 'GET' || key === null) {
        console.log(`[mock-repositories] ${request.method} ${request.url} -> 404`);
        response.writeHead(404, { 'Content-Type': 'text/plain' }).end('Not found');
        return;
    }

    const { body, outcome } = answerOaiRequest(key, url.searchParams, `${url.origin}${url.pathname}`);
    console.log(
        `[mock-repositories] ${REPOSITORIES[key].name} ${request.method} ${url.searchParams.get('verb')} ` +
            `${url.searchParams.get('identifier')} ${url.searchParams.get('metadataPrefix')} -> ${outcome}`
    );
    response.writeHead(200, { 'Content-Type': 'text/xml; charset=utf-8' }).end(body);
}

const host = option('host', DEFAULT_HOST);
const port = Number(option('port', String(DEFAULT_PORT)));
const server = http.createServer(handle);

server.listen(port, host, () => {
    console.log(`[mock-repositories] listening on http://${host}:${port} (arXiv: /arxiv, HAL: /hal/)`);
});

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => server.close(() => process.exit(0)));
}
