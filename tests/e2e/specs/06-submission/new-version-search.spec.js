const { test, expect } = require('../../fixtures/e2e-fixtures');
const { submitArxivPaper } = require('../../helpers/editorial-workflow');
const { xhrPost } = require('../../helpers/xhr');

// A preprint can be submitted once only: this spec uses its own
const ARXIV_ID = '1907.11692';
const ARXIV_REPO_ID = '2';
const UNKNOWN_ID = 999999999;
const REFUSED = {
    status: 0,
    error: 'This document cannot be saved as a new version of this article.',
};

/**
 * Searches a document as the new version of a paper, the way the submission form does
 * @param {import('@playwright/test').Page} page
 * @param {number} latestObsoleteDocId
 */
async function searchNewVersion(page, latestObsoleteDocId) {
    const response = await xhrPost(page, 'submit/getdoc', {
        repoId: ARXIV_REPO_ID,
        docId: ARXIV_ID,
        version: 2,
        latestObsoleteDocId,
    });
    expect(response.status()).toBe(200);
    return response.json();
}

test.describe('Search of a new version', () => {
    test('the search of a new version is refused to the users who may not record it', async ({
        authorPage,
        reviewerPage,
        guestEditorPage,
    }) => {
        test.setTimeout(120000);
        let docid;

        await test.step('the author submits a paper', async () => {
            docid = await submitArxivPaper(authorPage, { arxivId: ARXIV_ID });
        });

        await test.step('a reviewer and an unassigned guest editor are refused, before the repository is called', async () => {
            expect(await searchNewVersion(reviewerPage, docid)).toEqual(
                REFUSED
            );
            expect(await searchNewVersion(guestEditorPage, docid)).toEqual(
                REFUSED
            );
        });

        await test.step('an unknown paper is refused with the same answer', async () => {
            expect(await searchNewVersion(authorPage, UNKNOWN_ID)).toEqual(
                REFUSED
            );
        });

        await test.step('a search without repository asks to select one', async () => {
            const response = await xhrPost(authorPage, 'submit/getdoc', {
                docId: ARXIV_ID,
            });
            expect(await response.json()).toEqual({
                status: 0,
                error: 'Please select a repository.',
            });
        });
    });
});
