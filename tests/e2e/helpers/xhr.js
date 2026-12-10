const { expect } = require('@playwright/test');

/**
 * Requests sent the way the paper management scripts send them: with the session of the page,
 * the X-Requested-With header and the per-session request token read from the page.
 */

/**
 * Per-session request token, read from a page of the application
 * @param {import('@playwright/test').Page} page
 * @returns {Promise<string>}
 */
async function requestToken(page) {
    if (page.url() === 'about:blank') {
        await page.goto('');
    }
    return (await page.locator('meta[name="csrf-token"]').getAttribute('content')) ?? '';
}

/**
 * @param {import('@playwright/test').Page} page logged-in page
 * @param {string} path application path, without leading slash
 * @param {Record<string, string|number>} [form]
 * @returns {Promise<import('@playwright/test').APIResponse>}
 */
async function xhrPost(page, path, form = {}) {
    return page.request.post(path, {
        form,
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': await requestToken(page) },
        maxRedirects: 0,
    });
}

/**
 * @param {import('@playwright/test').Page} page logged-in page
 * @param {string} path application path, without leading slash
 * @returns {Promise<import('@playwright/test').APIResponse>}
 */
async function xhrGet(page, path) {
    return page.request.get(path, {
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': await requestToken(page) },
        maxRedirects: 0,
    });
}

/**
 * The request was refused and its answer holds none of the given texts
 * @param {import('@playwright/test').APIResponse} response
 * @param {string[]} needles texts that must not appear (reviewer e-mail, user name, paper title...)
 * @param {number[]} [statuses] accepted refusal statuses
 */
async function expectNoLeak(response, needles, statuses = [403, 404]) {
    expect(statuses, `unexpected status ${response.status()} for ${response.url()}`).toContain(response.status());
    // Names are rendered with their own capitalisation (E2E becomes E2e): compare case-insensitively
    const body = (await response.text()).toLowerCase();
    for (const needle of needles) {
        expect(body, `${response.url()} must not reveal "${needle}"`).not.toContain(needle.toLowerCase());
    }
}

module.exports = { requestToken, xhrPost, xhrGet, expectNoLeak };
