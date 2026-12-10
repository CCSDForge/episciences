const { test, expect } = require('../../fixtures/e2e-fixtures');
const { submitArxivPaper } = require('../../helpers/editorial-workflow');
const { sortByColumn, isSorted } = require('../../helpers/datatables');

// Two papers of the list are known, whatever the journal already holds
const SEARCHED_PAPER = { arxivId: '1608.06993', titleWords: 'Densely Connected Convolutional' };
const OTHER_PAPER = { arxivId: '1610.02357' };

test.describe('Paper DataTables Sorting, Search & Length Pagination', () => {
    test('secretary can sort columns, filter papers, and change page size', async ({ authorPage, secretaryPage }) => {
        test.setTimeout(120000);
        const searchedDocid = await submitArxivPaper(authorPage, { arxivId: SEARCHED_PAPER.arxivId });
        const otherDocid = await submitArxivPaper(authorPage, { arxivId: OTHER_PAPER.arxivId });

        await secretaryPage.goto('administratepaper/list');
        const rows = secretaryPage.locator('#papers tbody tr');
        const processingIndicator = secretaryPage.locator('#papers_processing');
        // Row whose Permanent Id cell is exactly this id (the permanent id of a first version is its docid)
        const rowOfPaper = docid =>
            rows.filter({ has: secretaryPage.locator('td:first-child', { hasText: new RegExp(`^\\s*${docid}\\s*$`) }) });
        await expect(rows.first()).toBeVisible();

        // 1. Column sorting: the server answers each direction and the rows follow it
        const sortPermanentId = expectedDirection =>
            sortByColumn(secretaryPage, {
                tableId: 'papers',
                header: /^Permanent Id/,
                column: 0,
                expectedDirection,
                requestPath: 'administratepaper/list',
            });
        const byNumber = (a, b) => Number(a) - Number(b);

        const ascending = await sortPermanentId('asc');
        expect(ascending.length).toBeGreaterThan(1);
        expect(isSorted(ascending, byNumber)).toBe(true);

        const descending = await sortPermanentId('desc');
        expect(descending.length).toBeGreaterThan(1);
        expect(isSorted([...descending].reverse(), byNumber)).toBe(true);
        await expect(processingIndicator).toBeHidden({ timeout: 5000 });

        // 2. Search: the list is filtered by the server, the search starts on a key press
        const searchInput = secretaryPage.locator('#papers_filter input[type="search"]');
        await expect(searchInput).toBeVisible();
        // The title search scans the paper records: on a large local database it takes longer than an
        // assertion timeout, so the assertions wait for the answer of the search request first
        const searchAnswered = term =>
            secretaryPage.waitForResponse(
                response =>
                    response.url().includes('administratepaper/list') &&
                    response.request().method() === 'POST' &&
                    new URLSearchParams(response.request().postData() ?? '').get('search[value]') === term,
                { timeout: 60000 }
            );
        let answered = searchAnswered(SEARCHED_PAPER.titleWords);
        await searchInput.fill(SEARCHED_PAPER.titleWords);
        await searchInput.press('Enter');
        expect((await answered).status()).toBe(200);
        await expect(processingIndicator).toBeHidden({ timeout: 5000 });

        await expect(rowOfPaper(otherDocid)).toHaveCount(0);
        await expect(rowOfPaper(searchedDocid)).toContainText(SEARCHED_PAPER.titleWords);

        // Clearing the search restores the other papers
        answered = searchAnswered('');
        await searchInput.fill('');
        await searchInput.press('Enter');
        expect((await answered).status()).toBe(200);
        await expect(rowOfPaper(otherDocid)).toBeVisible({ timeout: 10000 });

        // 3. Page Length Selector: Change to 25 lines
        const lengthSelect = secretaryPage.locator('select[name="papers_length"], #papers_length select').first();
        await expect(lengthSelect).toBeVisible();
        await lengthSelect.selectOption('25');
        // Ensure table remains visible and operational after page length change
        await expect(rows.first()).toBeVisible();
    });
});
