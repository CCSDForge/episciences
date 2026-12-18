const { test, expect } = require('../../fixtures/e2e-fixtures');
const { expectNoA11yViolations } = require('../../helpers/axe');
const {
    addCriterion,
    createVolume,
    createVolumeGrid,
} = require('../../helpers/editorial-workflow');

// Lists reordered by drag and drop since the removal of jQuery UI (lot 2): each one can be
// reordered with the keyboard only (position input of the grid criteria, "Move up" / "Move down"
// buttons of the other lists)
test.describe('Keyboard reordering', () => {
    test('the criteria of a rating grid', async ({ adminPage }) => {
        test.setTimeout(120000);
        const vid = await createVolume(
            adminPage,
            `E2E Keyboard reorder ${Date.now()}`
        );
        await createVolumeGrid(adminPage, vid);
        for (const title of ['E2E Originality', 'E2E Clarity']) {
            await addCriterion(adminPage, vid, {
                title,
                description: `${title} description`,
            });
        }

        const rows = adminPage.locator(`#grid_${vid} tbody tr`);
        await expect(rows.first()).toContainText('E2E Originality');

        await test.step('a criterion is moved with the keyboard, then the order saved', async () => {
            // Scoped to this grid: other specs leave criteria with a similar name in other grids
            const position = adminPage.locator(`#grid_${vid}`).getByRole('spinbutton', {
                name: 'Position - E2E Originality',
                exact: true,
            });
            await position.focus();
            await position.fill('2');
            await adminPage.keyboard.press('Enter');
            await expect(rows.first()).toContainText('E2E Clarity');

            const saved = adminPage.waitForResponse(response =>
                response.url().includes('/grid/sortcriterion')
            );
            // Once saved, the page reloads itself (reorder-datatable.js): reloading it from the
            // test at the same time aborts one of the two navigations
            const reloaded = adminPage.waitForEvent('load');
            await adminPage.locator('#reorder-save').focus();
            await adminPage.keyboard.press('Enter');
            expect((await saved).ok()).toBe(true);
            await reloaded;
        });

        await test.step('the new order is saved', async () => {
            await expect(rows.first()).toContainText('E2E Clarity');
            await expect(rows.nth(1)).toContainText('E2E Originality');
        });

        await test.step('the grid has no serious accessibility violation', async () => {
            await expectNoA11yViolations(adminPage, {
                include: `#grid_${vid}`,
            });
        });
    });

    test('the custom values of a qualitative criterion', async ({
        adminPage,
    }) => {
        await adminPage.goto('grid/addcriterion?rgid=0');
        await adminPage.locator('#evaluation_type').selectOption('qualitative');
        await adminPage.locator('#qualitative_rating_type').selectOption('1');
        await adminPage.locator('#add_option').click();

        const values = adminPage.locator('#fieldset-options ul.sortable > li');
        await values
            .nth(0)
            .locator('input[name^="option_"]:visible')
            .first()
            .fill('Low');
        await values
            .nth(1)
            .locator('input[name^="option_"]:visible')
            .first()
            .fill('High');

        const moveUp = adminPage.getByRole('button', { name: 'Move up: High' });
        await moveUp.focus();
        await adminPage.keyboard.press('Enter');

        await expect(
            values.nth(0).locator('input[name^="option_"]:visible').first()
        ).toHaveValue('High');
        await expect(
            values.nth(0).locator('input[id^="position_"]')
        ).toHaveValue('0');
        await expect(
            values.nth(1).locator('input[id^="position_"]')
        ).toHaveValue('1');
        await expect(
            adminPage.getByRole('button', { name: 'Move down: High' })
        ).toBeFocused();
    });
});
