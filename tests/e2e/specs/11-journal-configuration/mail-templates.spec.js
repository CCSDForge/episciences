const { test, expect } = require('../../fixtures/e2e-fixtures');

test.describe('Mail templates', () => {
    test('a template is found, customised, then reverted, without losing the search', async ({ adminPage }) => {
        await adminPage.goto('administratemail/templates');
        const search = adminPage.getByRole('searchbox', { name: 'Search for a template' });
        const rows = adminPage.locator('.mail-template:visible');
        const total = await rows.count();

        // A template which is not customised: the revert puts the journal back in its first state
        const key = await adminPage.locator('.mail-template[data-custom="0"]').first().getAttribute('data-key');
        const row = adminPage.locator(`.mail-template[data-key="${key}"]`);

        await test.step('the search keeps the matching templates', async () => {
            await search.fill(key.toUpperCase());
            await expect(row).toBeVisible();
            expect(await rows.count()).toBeLessThan(total);
            await expect(adminPage).toHaveURL(new RegExp(`\\?q=${key}`, 'i'));
        });

        await test.step('closing the edition gives the focus back', async () => {
            const edit = row.getByRole('button', { name: /^Edit/ });
            await edit.press('Enter');
            await expect(adminPage.locator('#modal-box form')).toBeVisible();
            await adminPage.locator('#modal-box .modal-footer [data-dismiss="modal"]').click();
            await expect(edit).toBeFocused();
        });

        await test.step('the template is customised and the search is kept', async () => {
            await row.getByRole('button', { name: /^Edit/ }).click();
            await expect(adminPage.locator('#modal-box form')).toBeVisible();
            await adminPage.locator('#submit-modal').click();
            await expect(row).toHaveAttribute('data-custom', '1');
            await expect(search).toHaveValue(key.toUpperCase());
            await expect(row.getByText('Customised', { exact: true })).toBeVisible();
        });

        await test.step('the template is reverted after a confirmation', async () => {
            await row.getByRole('button', { name: /^Revert/ }).click();
            await expect(adminPage.locator('.bootbox-body')).toContainText('deleted in all languages');
            await adminPage.locator('.bootbox-accept').click();
            await expect(row).toHaveAttribute('data-custom', '0');
            await expect(search).toHaveValue(key.toUpperCase());
        });

        await test.step('the filters are cleared', async () => {
            await adminPage.getByRole('button', { name: 'Clear filters' }).click();
            await expect(rows).toHaveCount(total);
            await expect(search).toBeFocused();
        });
    });

    test('a template is edited from its tags, without leaving their page', async ({ adminPage }) => {
        await adminPage.goto('administratemail/templates');
        // Not the template customised by the other test
        const key = await adminPage.locator('.mail-template[data-custom="0"]').last().getAttribute('data-key');
        const row = adminPage.locator(`.mail-template[data-key="${key}"]`);
        const edit = row.getByRole('button', { name: /^Edit/ });

        await test.step('the list leads to the tags of the template', async () => {
            await adminPage.getByRole('searchbox').fill(key);
            await row.getByRole('link', { name: /^Available tags/ }).click();
            await expect(adminPage).toHaveURL(new RegExp(`/tagslist\\?q=${key}#${key}$`));
            await expect(row).toBeInViewport();
        });

        await test.step('the search points out the matching tags', async () => {
            await adminPage.getByRole('searchbox').fill('%%REVIEW_CODE%%');
            await expect(row.locator('.is-match')).toContainText('%%REVIEW_CODE%%');
        });

        await test.step('the template is saved and the tags page is displayed again', async () => {
            await edit.click();
            await expect(adminPage.locator('#modal-box form')).toBeVisible();
            await adminPage.locator('#submit-modal').click();
            await expect(row).toHaveAttribute('data-custom', '1');
            await expect(adminPage).toHaveURL(/\/tagslist\?q=/);
            await expect(edit).toBeFocused();
        });

        await test.step('the journal is put back in its first state', async () => {
            await adminPage.goto(`administratemail/templates?q=${key}`);
            await row.getByRole('button', { name: /^Revert/ }).click();
            await adminPage.locator('.bootbox-accept').click();
            await expect(row).toHaveAttribute('data-custom', '0');
        });
    });
});
