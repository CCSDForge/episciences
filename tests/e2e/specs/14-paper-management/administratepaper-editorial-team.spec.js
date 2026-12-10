const { test, expect, E2E_USERNAMES } = require('../../fixtures/e2e-fixtures');
const { submitArxivPaper, openPaperManagement, inviteKnownReviewer } = require('../../helpers/editorial-workflow');
const { xhrPost, xhrGet } = require('../../helpers/xhr');

// Names are displayed with their case normalised ("E2e Reviewer")
const REVIEWER_NAME = /e2e reviewer/i;

/**
 * Id of the most recent log of the paper, read from its history
 * @param {import('@playwright/test').Page} page editorial page
 * @param {number} docid
 * @returns {Promise<number>}
 */
async function latestLogId(page, docid) {
    await openPaperManagement(page, docid);
    const href = await page.locator('#history a[href*="administratepaper/log"]').first().getAttribute('href');
    const logId = Number(/[?&/]id[=/](\d+)/.exec(href ?? '')?.[1]);
    expect(logId).toBeGreaterThan(0);
    return logId;
}

test.describe('Paper management endpoints for the editorial team', () => {
    test('the administrator reads the partials and forms of a paper', async ({ authorPage, adminPage }) => {
        test.setTimeout(180000);
        const docid = await submitArxivPaper(authorPage, { arxivId: '1905.11946' });
        await inviteKnownReviewer(adminPage, docid, E2E_USERNAMES.reviewer);
        const logId = await latestLogId(adminPage, docid);

        for (const action of ['displayinvitations', 'displaylogs', 'displayeditors', 'editorsform', 'doiform']) {
            const response = await xhrPost(adminPage, `administratepaper/${action}`, { docid });
            expect(response.status(), action).toBe(200);
        }
        const invitations = await xhrPost(adminPage, 'administratepaper/displayinvitations', { docid });
        expect(await invitations.text()).toMatch(REVIEWER_NAME);

        const log = await xhrGet(adminPage, `administratepaper/log?id=${logId}`);
        expect(log.status()).toBe(200);
    });
});
