const { test, expect } = require('../../fixtures/e2e-fixtures');
const { createSection } = require('../../helpers/editorial-workflow');

// Names are rendered with their own capitalisation (E2E becomes E2e)
const EDITOR_NAME = /E2E Editor/i;

test.describe('Section editors', () => {
    test('the editors of a section are chosen from the section list, and an unknown section is refused', async ({
        secretaryPage,
    }) => {
        const title = `E2E Section editors ${Date.now()}`;
        let row;
        let sid;

        await test.step('a section is created', async () => {
            await createSection(secretaryPage, title);
            await secretaryPage.goto('section/list');
            row = secretaryPage.locator('tr[id^="section_"]', {
                hasText: title,
            });
            await expect(row).toBeVisible();
            sid = Number(
                (await row.getAttribute('id')).replace('section_', '')
            );
        });

        await test.step('an editor is chosen in the editors popover of the section', async () => {
            const formLoaded = secretaryPage.waitForResponse(response =>
                response.url().includes('/section/editorsform')
            );
            await row.locator(`#popover-link-${sid}`).click();
            expect((await formLoaded).status()).toBe(200);

            const form = secretaryPage.locator(
                'form[action="/section/saveeditors"]'
            );
            await expect(form).toBeVisible();
            await form
                .locator('.editors-list label', { hasText: EDITOR_NAME })
                .locator('input[type="checkbox"]')
                .check();

            const saved = secretaryPage.waitForResponse(response =>
                response.url().includes('/section/saveeditors')
            );
            await form.locator('button[type="submit"]').click();
            expect(await (await saved).text()).toBe('1');

            await expect(form).toBeHidden();
            await expect(row.locator('.editors')).toContainText(EDITOR_NAME);
        });

        await test.step('the editors are kept when the list is reloaded', async () => {
            await secretaryPage.reload();
            await expect(
                secretaryPage.locator(`tr#section_${sid} .editors`)
            ).toContainText(EDITOR_NAME);
        });

        await test.step('an unknown section is refused with a message, without the editors form', async () => {
            const button = secretaryPage.locator(`#popover-link-${sid}`);
            // The popover asks for the section id written in the button: point it to a section that does not exist
            await button.evaluate(element =>
                element.setAttribute('onclick', 'getEditors(this, 999999999)')
            );
            const refused = secretaryPage.waitForResponse(response =>
                response.url().includes('/section/editorsform')
            );
            await button.click();
            expect((await refused).status()).toBe(404);

            await expect(secretaryPage.locator('#toast-container .toast-danger')).toContainText(
                'This content does not exist or you are not allowed to see it.'
            );
            await expect(
                secretaryPage.locator('form[action="/section/saveeditors"]')
            ).toHaveCount(0);
        });
    });
});
