const { test, expect, E2E_USERNAMES } = require('../../fixtures/e2e-fixtures');
const {
    submitArxivPaper,
    openPaperManagement,
    inviteKnownReviewer,
    createVolume,
    createSection,
    assignMasterVolume,
} = require('../../helpers/editorial-workflow');
const { xhrPost, xhrGet, expectNoLeak } = require('../../helpers/xhr');

const REVIEWER_EMAIL = 'e2e_reviewer@example.org';
const REVIEWER_NAME = 'E2E Reviewer';
const SECRETARY_EMAIL = 'e2e_secretary@example.org';
const UNKNOWN_ID = 999999999;

/**
 * Paper management endpoints answered for a paper identifier, with the name of the identifier
 */
const DOCID_ENDPOINTS = [
    ['displayinvitations', 'docid'],
    ['refreshothervolumes', 'docid'],
    ['refreshmastervolume', 'docId'],
    ['invitereviewer', 'docid'],
    ['displayeditors', 'docid'],
    ['displaycopyeditors', 'docid'],
    ['displaylogs', 'docid'],
    ['displaysection', 'docid'],
    ['latestversioneditingform', 'docid'],
    ['doiform', 'docid'],
    ['publicationdateform', 'docid'],
    ['revisiondeadlineform', 'docid'],
    ['refusedmonitoringform', 'docId'],
    ['editorsform', 'docid'],
    ['copyeditorsform', 'docid'],
    ['volumeform', 'docid'],
    ['othervolumesform', 'docid'],
    ['sectionform', 'docid'],
];

/**
 * DOI shown on the paper management page, empty when the paper has none
 * @param {import('@playwright/test').Page} page editorial page
 * @param {number} docid
 * @returns {Promise<string>}
 */
async function displayedDoi(page, docid) {
    await openPaperManagement(page, docid);
    return ((await page.locator('#doi-link').textContent()) ?? '').trim();
}

/**
 * Sets the section of a paper from its management page.
 * @param {import('@playwright/test').Page} page editorial page
 * @param {number} docid
 * @param {string} title title of the section
 */
async function assignSection(page, docid, title) {
    await openPaperManagement(page, docid);
    await page.locator(`button[data-modal="section"][data-docid="${docid}"]`).first().click();

    const select = page.locator('#section_select');
    await expect(select).toBeAttached();
    // The select is enhanced by Tom Select, which hides the native element
    await select.evaluate((element, sectionTitle) => {
        const option = [...element.options].find(candidate => candidate.textContent.trim() === sectionTitle);
        element.tomselect.setValue(option.value);
    }, title);

    const saved = page.waitForResponse(response => response.url().includes('/administratepaper/savesection'));
    await page.locator('dialog[open] .paper-modal__save').click();
    expect((await saved).ok()).toBe(true);
}

/**
 * Assignment id of the pending invitation of the reviewer, read from the paper management page
 * @param {import('@playwright/test').Page} page editorial page
 * @param {number} docid
 * @returns {Promise<number>}
 */
async function pendingInvitationAid(page, docid) {
    await openPaperManagement(page, docid);
    await page.locator('[data-target="#pending-invitations"]').click();
    const pending = page.locator('#pending-invitations');
    await expect(pending).toBeVisible();
    await pending.locator('.reviewer', { hasText: REVIEWER_NAME }).locator('.popover-link').click();

    const href = await page
        .locator('.popover .context-menu a[href*="/administratepaper/removereviewer/"]')
        .getAttribute('href');
    const aid = Number(/\/aid\/(\d+)/.exec(href ?? '')?.[1]);
    expect(aid).toBeGreaterThan(0);
    return aid;
}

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

test.describe('Paper management endpoints by role', () => {
    test('a guest editor not assigned to the paper', async ({
        authorPage,
        adminPage,
        guestEditorPage,
    }) => {
        test.setTimeout(240000);
        let docid;
        let aid;
        let logId;

        await test.step('a paper has a pending reviewer invitation', async () => {
            docid = await submitArxivPaper(authorPage, { arxivId: '2005.14165' });
            await inviteKnownReviewer(adminPage, docid, E2E_USERNAMES.reviewer);
            aid = await pendingInvitationAid(adminPage, docid);
            logId = await latestLogId(adminPage, docid);
        });

        const needles = [REVIEWER_EMAIL, REVIEWER_NAME, E2E_USERNAMES.reviewer];

        await test.step('partials and forms identified by the paper are refused', async () => {
            await guestEditorPage.goto('');
            for (const [action, key] of DOCID_ENDPOINTS) {
                await expectNoLeak(await xhrPost(guestEditorPage, `administratepaper/${action}`, { [key]: docid }), needles);
            }
            await expectNoLeak(
                await xhrPost(guestEditorPage, 'administratepaper/refreshallmastervolumes', { docid, vid: 0, old_vid: 0 }),
                needles
            );
        });

        await test.step('assignments and logs of the paper are refused', async () => {
            await expectNoLeak(await xhrPost(guestEditorPage, `administratepaper/updatedeadline/aid/${aid}`), needles);
            await expectNoLeak(await xhrPost(guestEditorPage, `administratepaper/removereviewer/aid/${aid}`), needles);
            await expectNoLeak(await xhrGet(guestEditorPage, `administratepaper/log?id=${logId}`), needles);
        });

        await test.step('a reviewer account is not resolved from a posted uid', async () => {
            const response = await xhrPost(guestEditorPage, 'administratepaper/displayccsdusers', {
                paper_id: docid,
                post: JSON.stringify([{ UID: 1, LASTNAME: 'Doe' }]),
            });
            await expectNoLeak(response, [SECRETARY_EMAIL, ...needles]);
        });

        await test.step('the DOI of the paper is not changed', async () => {
            const doiBefore = await displayedDoi(adminPage, docid);
            await expectNoLeak(
                await xhrPost(guestEditorPage, 'administratepaper/savedoi', {
                    docid,
                    paperid: docid,
                    doi: '10.5555/e2e.unexpected',
                }),
                needles
            );
            await expectNoLeak(
                await xhrPost(guestEditorPage, 'administratepaper/ajaxrequestremovedoi', {
                    docId: docid,
                    paperId: docid,
                    doi: doiBefore,
                }),
                needles
            );
            await expectNoLeak(await xhrPost(guestEditorPage, 'administratepaper/ajaxrequestnewdoi', { docid }), needles);
            expect(await displayedDoi(adminPage, docid)).toBe(doiBefore);
        });

        await test.step('no reviewer is invited to the paper', async () => {
            const response = await xhrPost(guestEditorPage, `administratepaper/savereviewerinvitation?docid=${docid}`, {
                reviewer: JSON.stringify({
                    id: 1,
                    invitation_type: 1,
                    email: 'e2e.unexpected@example.org',
                    full_name: 'E2E Unexpected',
                }),
                subject: 'E2E unexpected invitation',
                body: 'E2E unexpected invitation',
            });
            // Refused by the paper access check, before the form token is read
            await expectNoLeak(response, needles);

            await openPaperManagement(adminPage, docid);
            await expect(adminPage.locator('body')).not.toContainText('E2E Unexpected');
        });

        await test.step('no status suggestion is saved for the paper', async () => {
            const get = await xhrGet(guestEditorPage, `administratepaper/suggeststatus?id=${docid}`);
            expect(get.status()).toBe(405);

            const post = await xhrPost(guestEditorPage, `administratepaper/suggeststatus?id=${docid}`, {
                confirm_accept: '1',
                comment_accept: 'E2E unexpected suggestion',
            });
            expect([403, 404]).toContain(post.status());

            await openPaperManagement(adminPage, docid);
            await expect(adminPage.locator('body')).not.toContainText('E2E unexpected suggestion');
        });
    });

    test('the secretary changes the DOI, the volume and the section of a paper', async ({
        authorPage,
        adminPage,
        secretaryPage,
    }) => {
        test.setTimeout(240000);
        const docid = await submitArxivPaper(authorPage, { arxivId: '2010.11929' });
        const stamp = Date.now();
        const volumeTitle = `E2E Access volume ${stamp}`;
        const sectionTitle = `E2E Access section ${stamp}`;
        const firstDoi = `10.5555/e2e.${stamp}`;
        const secondDoi = `10.5555/e2e.${stamp}.2`;

        await test.step('a DOI is added, then changed', async () => {
            // Declares the absence of conflict of interest when the journal asks for it
            await openPaperManagement(secretaryPage, docid);
            for (const doi of [firstDoi, secondDoi]) {
                const response = await xhrPost(secretaryPage, 'administratepaper/savedoi', { docid, paperid: docid, doi });
                expect(response.status()).toBe(200);
                expect(await response.json()).toMatchObject({ success: true, doi });
            }
            expect(await displayedDoi(secretaryPage, docid)).toContain(secondDoi);
        });

        await test.step('the DOI is removed', async () => {
            const response = await xhrPost(secretaryPage, 'administratepaper/ajaxrequestremovedoi', {
                paperId: docid,
                docId: docid,
                doi: secondDoi,
            });
            expect(response.status()).toBe(200);
            expect(await response.json()).toMatchObject({ success: true });
            expect(await displayedDoi(secretaryPage, docid)).toBe('');
        });

        await test.step('the volume and the section are changed', async () => {
            const vid = await createVolume(adminPage, volumeTitle);
            await createSection(adminPage, sectionTitle);

            await assignMasterVolume(secretaryPage, docid, vid);
            await assignSection(secretaryPage, docid, sectionTitle);

            await openPaperManagement(secretaryPage, docid);
            const volumesPanel = secretaryPage.locator('.panel:has(h2:has-text("Volumes & sections"))');
            await expect(volumesPanel).toContainText(volumeTitle);
            await expect(volumesPanel).toContainText(sectionTitle);
        });
    });

    test('author and reviewer', async ({ authorPage, reviewerPage }) => {
        test.setTimeout(120000);
        const docid = await submitArxivPaper(authorPage, { arxivId: '2103.00020' });

        for (const page of [authorPage, reviewerPage]) {
            await page.goto('');
            for (const [action, key] of DOCID_ENDPOINTS) {
                const response = await xhrPost(page, `administratepaper/${action}`, { [key]: docid });
                expect(response.status(), `${action} must be refused`).not.toBe(200);
            }
        }
    });

    test('unknown identifiers', async ({ adminPage }) => {
        await adminPage.goto('');
        for (const [action, key] of DOCID_ENDPOINTS) {
            const response = await xhrPost(adminPage, `administratepaper/${action}`, { [key]: UNKNOWN_ID });
            expect(response.status(), action).toBe(404);
        }
        expect((await xhrPost(adminPage, `administratepaper/updatedeadline/aid/${UNKNOWN_ID}`)).status()).toBe(404);
        expect((await xhrPost(adminPage, `administratepaper/removereviewer/aid/${UNKNOWN_ID}`)).status()).toBe(404);
        expect((await xhrGet(adminPage, `administratepaper/log?id=${UNKNOWN_ID}`)).status()).toBe(404);
    });
});
