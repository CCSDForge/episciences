const { test, expect } = require('../../fixtures/e2e-fixtures');
const { expectNoA11yViolations } = require('../../helpers/axe');

// Views changed by the jQuery to vanilla JS migration (lot 1): no serious or critical WCAG violation
test.describe('Accessibility of the administration lists', () => {
    for (const { path, table } of [
        { path: 'user/list', table: '#localUsers' },
        { path: 'volume/list', table: '#volumes' },
        { path: 'section/list', table: '#sections' },
    ]) {
        test(`${path} table`, async ({ secretaryPage }) => {
            // axe checks every row of the table: long on a journal with many users
            test.slow();
            await secretaryPage.goto(path);
            const rows = secretaryPage.locator(`${table} tbody tr`);
            test.skip((await rows.count()) === 0, 'no row to check in this journal');

            await expect(secretaryPage.locator(`${table}_wrapper, ${table}`).first()).toBeVisible();
            await expectNoA11yViolations(secretaryPage, { include: table });
        });
    }
});

test.describe('Accessibility of the submission form', () => {
    test('search step', async ({ authorPage }) => {
        await authorPage.goto('submit');
        await expect(authorPage.locator('#search_doc-docId')).toBeVisible();

        await expect(authorPage.locator('#search_doc-docId')).toHaveAttribute('spellcheck', 'false');
        await expect(authorPage.locator('#search_doc-docId')).toHaveAttribute('autocapitalize', 'none');
        await expectNoA11yViolations(authorPage, { include: '#searchForm' });
    });
});
