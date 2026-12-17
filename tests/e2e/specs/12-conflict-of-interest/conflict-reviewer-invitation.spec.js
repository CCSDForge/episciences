const { test, expect, E2E_USERNAMES } = require('../../fixtures/e2e-fixtures');
const { toAppPath, linksToAction } = require('../../helpers/app-url');
const {
    submitArxivPaper,
    assignEditor,
    inviteKnownReviewer,
} = require('../../helpers/editorial-workflow');

// A preprint can be submitted once only: this spec uses its own
const ARXIV_ID = '1802.05365';
const REVIEWER_EMAIL = 'e2e_reviewer@example.org';
const CONFLICT_DECLARED =
    'You declared a conflict of interest with this submission: you cannot review it.';

/**
 * @param {import('@playwright/test').Page} page administrator page
 * @returns {Promise<boolean>}
 */
async function isCoiEnabled(page) {
    await page.goto('review/settings');
    return page.locator('#isCoiEnabled').isChecked();
}

test.describe('Conflict of interest and review invitations', () => {
    test('an account that declared a conflict of interest does not take over a review invitation', async ({
        authorPage,
        adminPage,
        editorPage,
        mailpit,
    }) => {
        // eslint-disable-next-line playwright/no-skipped-test
        test.skip(
            !(await isCoiEnabled(adminPage)),
            'Conflict of interest declaration disabled (E2E_COI=1 enables it)'
        );
        test.setTimeout(180000);
        let docid;
        let invitationPath;

        await test.step('the chief editor assigns an editor, who declares a conflict of interest', async () => {
            docid = await submitArxivPaper(authorPage, { arxivId: ARXIV_ID });
            // Declares the absence of conflict of the chief editor on the way
            await assignEditor(adminPage, docid, 'E2E Editor');

            await editorPage.goto(`administratepaper/view/id/${docid}`);
            await expect(editorPage).toHaveURL(/\/coi\/report/);
            await editorPage.locator('#coi-yes').click();
            await expect(editorPage).not.toHaveURL(
                /coi\/report|administratepaper/
            );
        });

        await test.step('the chief editor invites a reviewer', async () => {
            await inviteKnownReviewer(adminPage, docid, E2E_USERNAMES.reviewer);
            const email = await mailpit.waitForEmail({
                to: REVIEWER_EMAIL,
                subjectContains: [
                    `#${docid} `,
                    'You are invited to review an article',
                ],
            });
            const invitationUrl = mailpit
                .extractLinks(email.Text)
                .find(link => linksToAction(link, 'reviewer/invitation'));
            expect(invitationUrl).toBeTruthy();
            invitationPath = toAppPath(invitationUrl);
        });

        await test.step('the editor in conflict opening the invitation link is refused with a dedicated message', async () => {
            const response = await editorPage.goto(invitationPath);
            expect(response.status()).toBe(403);
            await expect(editorPage.getByText(CONFLICT_DECLARED)).toBeVisible();
            await expect(
                editorPage.locator(
                    'input[name="submitaccept"], button[name="submitaccept"]'
                )
            ).toHaveCount(0);
        });
    });
});
