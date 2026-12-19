const { test, expect } = require('../../fixtures/e2e-fixtures');
const { xhrPost } = require('../../helpers/xhr');

const UNAVAILABLE =
    'This content does not exist or you are not allowed to see it.';

const USERNAMES = [
    'e2e_admin',
    'e2e_copyeditor',
    'e2e_editor',
    'e2e_secretary',
];

/**
 * Uid of the E2E accounts used here, read from the user list of the journal.
 * @param {import('@playwright/test').Page} page page of a journal manager
 * @returns {Promise<Record<string, number>>} username => uid
 */
async function e2eAccountUids(page) {
    await page.goto('user/list');
    const search = page.locator('#localUsers_wrapper .dt-search input');
    const uids = {};
    for (const username of USERNAMES) {
        // The e-mail address is unique, unlike the username, which other E2E accounts may contain
        await search.fill(`${username}@example.org`);
        await search.press('Enter');
        const row = page.locator('#localUsers tbody tr[id^="localUsers_"]');
        await expect(row).toHaveCount(1);
        await expect(row).toContainText(username);
        uids[username] = Number(
            (await row.getAttribute('id')).replace('localUsers_', '')
        );
    }
    await search.fill('');
    await search.press('Enter');
    return uids;
}

/**
 * Shows the row of an account in the user list.
 * @param {import('@playwright/test').Page} page
 * @param {string} username
 */
async function showAccount(page, username) {
    const search = page.locator('#localUsers_wrapper .dt-search input');
    await search.fill(`${username}@example.org`);
    await search.press('Enter');
    await expect(
        page.locator('#localUsers tbody tr[id^="localUsers_"]')
    ).toHaveCount(1);
}

/**
 * Opens the roles popover of an account of the user list.
 * @param {import('@playwright/test').Page} page
 * @param {number} uid
 * @returns {Promise<import('@playwright/test').Response>} answer of the roles form request
 */
async function openRoles(page, uid) {
    const answered = page.waitForResponse(response =>
        response.url().includes('/user/rolesform')
    );
    await page.locator(`#localUsers_${uid} button.popover-link`).click();
    return answered;
}

test.describe('Roles of the journal accounts', () => {
    // The user list renders every account of the journal at once
    test.slow();

    test('a journal manager changes the roles of other accounts only, and a failed save is reported', async ({
        secretaryPage,
    }) => {
        let uids;

        await test.step('the E2E accounts are listed', async () => {
            uids = await e2eAccountUids(secretaryPage);
        });

        await test.step('the roles form of another account opens', async () => {
            await showAccount(secretaryPage, 'e2e_editor');
            expect(
                (await openRoles(secretaryPage, uids.e2e_editor)).status()
            ).toBe(200);
            await expect(
                secretaryPage.locator('form[action="/user/saveroles"]')
            ).toBeVisible();
            await secretaryPage
                .locator(`#localUsers_${uids.e2e_editor} button.popover-link`)
                .click();
            await expect(
                secretaryPage.locator('form[action="/user/saveroles"]')
            ).toHaveCount(0);
        });

        await test.step('the roles of the own account are refused with a message', async () => {
            await showAccount(secretaryPage, 'e2e_secretary');
            expect(
                (await openRoles(secretaryPage, uids.e2e_secretary)).status()
            ).toBe(403);
            const errorToast = secretaryPage.locator('#toast-container .toast-danger');
            await expect(errorToast).toContainText(UNAVAILABLE);
            await expect(
                secretaryPage.locator('form[action="/user/saveroles"]')
            ).toHaveCount(0);
            await errorToast.locator('.toast-close-btn').click();
            await expect(errorToast).toBeHidden();
        });

        await test.step('a refused save closes the form, tells the user and keeps the roles shown', async () => {
            await showAccount(secretaryPage, 'e2e_editor');
            const tags = secretaryPage.locator(
                `#localUsers_${uids.e2e_editor} .tags`
            );
            const shownRoles = await tags.innerText();
            // The roles are not saved: the server answers as for an account the user may not manage
            await secretaryPage.route('**/user/saveroles', route =>
                route.fulfill({ status: 403, body: '' })
            );

            expect(
                (await openRoles(secretaryPage, uids.e2e_editor)).status()
            ).toBe(200);
            const form = secretaryPage.locator(
                'form[action="/user/saveroles"]'
            );
            await form.locator('[type="submit"]').first().click();

            await expect(secretaryPage.locator('#toast-container .toast-danger')).toContainText(
                UNAVAILABLE
            );
            await expect(form).toHaveCount(0);
            await expect(tags).toHaveText(shownRoles);
        });
    });

    test('an editor does not manage the roles of the journal managers nor their own', async ({
        secretaryPage,
        editorPage,
        adminPage,
    }) => {
        let uids;

        await test.step('the E2E accounts are listed', async () => {
            uids = await e2eAccountUids(secretaryPage);
        });

        await test.step('an editor opens the roles of a copy editor', async () => {
            const response = await xhrPost(editorPage, 'user/rolesform', {
                uid: uids.e2e_copyeditor,
            });
            expect(response.status()).toBe(200);
            expect(await response.text()).toContain('/user/saveroles');
        });

        await test.step('an editor is refused the roles of a secretary, of an administrator and their own', async () => {
            for (const username of [
                'e2e_secretary',
                'e2e_admin',
                'e2e_editor',
            ]) {
                const response = await xhrPost(editorPage, 'user/rolesform', {
                    uid: uids[username],
                });
                expect(response.status(), username).toBe(403);
                expect(await response.text(), username).not.toContain(
                    '/user/saveroles'
                );
            }
        });

        await test.step('an editor does not save the roles of a secretary', async () => {
            const response = await xhrPost(editorPage, 'user/saveroles', {
                uid: uids.e2e_secretary,
                'roles[]': 'editor',
            });
            expect(response.status()).toBe(403);
        });

        await test.step('an administrator opens the roles of a secretary', async () => {
            const response = await xhrPost(adminPage, 'user/rolesform', {
                uid: uids.e2e_secretary,
            });
            expect(response.status()).toBe(200);
            expect(await response.text()).toContain('/user/saveroles');
        });
    });
});
