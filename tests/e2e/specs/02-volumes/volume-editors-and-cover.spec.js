const { test, expect } = require('../../fixtures/e2e-fixtures');
const { createVolume } = require('../../helpers/editorial-workflow');

// Names are rendered with their own capitalisation (E2E becomes E2e)
const EDITOR_NAME = /E2E Editor/i;

// 1x1 transparent PNG
const COVER_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
    'base64'
);

test.describe('Volume editors and cover', () => {
    test('the editors of a volume are chosen from the volume list, and an unknown volume is refused', async ({
        secretaryPage,
    }) => {
        const title = `E2E Volume editors ${Date.now()}`;
        let vid;

        await test.step('a volume is created', async () => {
            vid = await createVolume(secretaryPage, title);
        });

        await test.step('an editor is chosen in the editors popover of the volume', async () => {
            const row = secretaryPage.locator(`tr#volume_${vid}`);
            const formLoaded = secretaryPage.waitForResponse(response =>
                response.url().includes('/volume/editorsform')
            );
            await row.locator(`#popover-link-${vid}`).click();
            expect((await formLoaded).status()).toBe(200);

            const form = secretaryPage.locator(
                'form[action="/volume/saveeditors"]'
            );
            await expect(form).toBeVisible();
            await form
                .locator('.editors-list label', { hasText: EDITOR_NAME })
                .locator('input[type="checkbox"]')
                .check();

            const saved = secretaryPage.waitForResponse(response =>
                response.url().includes('/volume/saveeditors')
            );
            await form.locator('button[type="submit"]').click();
            expect(await (await saved).text()).toBe('1');

            await expect(form).toBeHidden();
            await expect(row.locator('.editors')).toContainText(EDITOR_NAME);
        });

        await test.step('the editors are kept when the list is reloaded', async () => {
            await secretaryPage.reload();
            await expect(
                secretaryPage.locator(`tr#volume_${vid} .editors`)
            ).toContainText(EDITOR_NAME);
        });

        await test.step('an unknown volume is refused with a message, without the editors form', async () => {
            const row = secretaryPage.locator(`tr#volume_${vid}`);
            // The popover asks for the volume id written in the button: point it to a volume that does not exist
            await row
                .locator(`#popover-link-${vid}`)
                .evaluate(button =>
                    button.setAttribute(
                        'onclick',
                        'getEditors(this, 999999999)'
                    )
                );
            const refused = secretaryPage.waitForResponse(response =>
                response.url().includes('/volume/editorsform')
            );
            await row.locator(`#popover-link-${vid}`).click();
            expect((await refused).status()).toBe(404);

            const errorToast = secretaryPage.locator('#toast-container .toast-danger');
            await expect(errorToast).toContainText(
                'This content does not exist or you are not allowed to see it.'
            );
            await expect(
                secretaryPage.locator('form[action="/volume/saveeditors"]')
            ).toHaveCount(0);
        });
    });

    test('a cover image is uploaded with the request token and saved with the volume', async ({
        secretaryPage,
    }) => {
        const title = `E2E Volume cover ${Date.now()}`;
        let vid;

        await test.step('a volume is created', async () => {
            vid = await createVolume(secretaryPage, title);
        });

        await test.step('the cover image is uploaded from the volume form', async () => {
            await secretaryPage.goto(`volume/edit?id=${vid}`);
            const uploaded = secretaryPage.waitForResponse(response =>
                response.url().includes('/volume/addfile')
            );
            await secretaryPage.locator('#cover-file').setInputFiles({
                name: 'e2e-cover.png',
                mimeType: 'image/png',
                buffer: COVER_PNG,
            });

            const response = await uploaded;
            expect(response.request().method()).toBe('POST');
            expect(response.request().headers()['x-csrf-token']).toBeTruthy();
            expect(response.status()).toBe(200);
            await expect(secretaryPage.locator('#cover-feedback')).toBeHidden();
        });

        await test.step('the volume is saved with its cover', async () => {
            await secretaryPage.locator('#submit').click();
            await expect(secretaryPage).toHaveURL(/volume\/list/);

            await secretaryPage.goto(`volume/edit?id=${vid}`);
            await expect(
                secretaryPage.locator('#cover-preview')
            ).toHaveAttribute('src', /\S/);
        });
    });
});
