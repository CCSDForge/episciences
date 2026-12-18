const { test, expect } = require('../../fixtures/e2e-fixtures');
const {
    createVolume,
    createVolumeGrid,
} = require('../../helpers/editorial-workflow');
const { xhrPost } = require('../../helpers/xhr');

test.describe('Rating grid deletion', () => {
    test('the default grid is never deleted, and a refused deletion is reported', async ({
        adminPage,
    }) => {
        test.setTimeout(120000);
        const vid = await createVolume(
            adminPage,
            `E2E Grid deletion ${Date.now()}`
        );
        const deleteLink = adminPage.locator(
            `#grid-actions a.delete[href$="/grid/delete?rgid=${vid}"]`
        );

        await test.step('a volume grid is created', async () => {
            await createVolumeGrid(adminPage, vid);
            await expect(deleteLink).toBeVisible();
        });

        await test.step('the deletion of the default grid is refused', async () => {
            const response = await xhrPost(adminPage, 'grid/delete', {
                'params[rgid]': 0,
            });
            expect(response.status()).toBe(403);
        });

        await test.step('the delete button tells that a refused deletion failed', async () => {
            // The button deletes the grid written in its link: point it to the default grid
            await deleteLink.evaluate(link => {
                link.setAttribute(
                    'href',
                    link.getAttribute('href').replace(/rgid=\d+$/, 'rgid=0')
                );
                link.dataset.e2e = 'default-grid-delete';
            });
            const refused = adminPage.waitForResponse(response =>
                response.url().includes('/grid/delete')
            );
            await adminPage
                .locator('a.delete[data-e2e="default-grid-delete"]')
                .click();
            await adminPage.locator('dialog.app-dialog-confirm button[value="confirm"]').click();
            expect((await refused).status()).toBe(403);

            await expect(adminPage.locator('#toast-container .toast-danger')).toContainText(
                'Deletion failed.'
            );
            await expect(adminPage).toHaveURL(/grid\/list/);
        });

        await test.step('the volume grid is still there, and is deleted from its button', async () => {
            await adminPage.goto('grid/list');
            await expect(deleteLink).toBeVisible();
            await deleteLink.click();
            await adminPage.locator('dialog.app-dialog-confirm button[value="confirm"]').click();
            await expect(
                adminPage.locator(`a[href*="rgid=${vid}"]`)
            ).toHaveCount(0);
        });
    });
});
