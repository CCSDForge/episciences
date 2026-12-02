const { test, expect } = require('../../fixtures/e2e-fixtures');
const { submitArxivPaper, openPaperManagement } = require('../../helpers/editorial-workflow');
const { sortByColumn, answerColumnTexts, columnTexts, isSorted } = require('../../helpers/datatables');

// A preprint can be submitted once only: each spec uses its own
const ARXIV_ID = '1503.02531';

const HISTORY_PATH = 'administratemail/history';
const SUBJECT = 0;
const RECIPIENTS = 1;
const SENT_ON = 3;

// Plain code point order: the assertions below never compare two strings the database collation
// could order differently, they compare a list with its own reverse or with ISO dates
const byCodePoint = (a, b) => (a < b ? -1 : a > b ? 1 : 0);

/**
 * Waits for the answer to the history request whose posted parameters match.
 * @param {import('@playwright/test').Page} page
 * @param {(params: URLSearchParams) => boolean} matches
 */
function waitForHistoryRows(page, matches) {
    return page.waitForResponse(
        response =>
            response.url().includes(HISTORY_PATH) &&
            response.request().method() === 'POST' &&
            matches(new URLSearchParams(response.request().postData() ?? ''))
    );
}

test.describe('Mail history sorting', () => {
    test('secretary sorts the mail history of a paper in both directions', async ({ authorPage, secretaryPage }) => {
        test.setTimeout(120000);
        const docid = await submitArxivPaper(authorPage, { arxivId: ARXIV_ID });
        // Every email of the paper has "#<docid> - " in its subject
        const searchedSubject = `#${docid} - `;

        // With the conflict of interest declaration enabled (E2E_COI=1), the mails of the paper are only
        // listed once the secretary has declared no conflict
        await openPaperManagement(secretaryPage, docid);

        const sortHistory = (header, column, expectedDirection) =>
            sortByColumn(secretaryPage, { tableId: 'history', header, column, expectedDirection, requestPath: HISTORY_PATH });

        await test.step('list the emails of the paper only', async () => {
            const initialLoad = waitForHistoryRows(secretaryPage, () => true);
            await secretaryPage.goto(HISTORY_PATH);
            await initialLoad;

            // One page holds every email of the paper, as the request sent in the last step
            const resized = waitForHistoryRows(secretaryPage, params => params.get('length') === '100');
            await secretaryPage.locator('#history_length select').selectOption('100');
            await resized;

            const searched = waitForHistoryRows(secretaryPage, params => params.get('search[value]') === searchedSubject);
            const searchInput = secretaryPage.locator('#history_filter input[type="search"]');
            await searchInput.fill(searchedSubject);
            await searchInput.press('Enter');
            const subjects = await answerColumnTexts(secretaryPage, await (await searched).json(), SUBJECT);

            expect(subjects.length).toBeGreaterThan(1);
            expect(subjects.every(subject => subject.includes(searchedSubject))).toBe(true);
            await expect.poll(() => columnTexts(secretaryPage, 'history', SUBJECT)).toEqual(subjects);
        });

        let ascendingSubjects = [];

        await test.step('sort by subject', async () => {
            ascendingSubjects = await sortHistory(/^Subject/, SUBJECT, 'asc');
            expect(new Set(ascendingSubjects).size).toBeGreaterThan(1);

            const descendingSubjects = await sortHistory(/^Subject/, SUBJECT, 'desc');
            expect(descendingSubjects).toEqual([...ascendingSubjects].reverse());
        });

        await test.step('sort by recipients', async () => {
            const ascending = await sortHistory(/^Recipients/, RECIPIENTS, 'asc');
            const descending = await sortHistory(/^Recipients/, RECIPIENTS, 'desc');
            expect(descending).toEqual([...ascending].reverse());
        });

        await test.step('sort by date', async () => {
            // The default order is the newest first: the first click sorts the oldest first
            const ascending = await sortHistory(/^Sent on/, SENT_ON, 'asc');
            expect(isSorted(ascending, byCodePoint)).toBe(true);

            const descending = await sortHistory(/^Sent on/, SENT_ON, 'desc');
            expect(descending).toEqual([...ascending].reverse());
        });

        await test.step('an unexpected sort direction sorts in ascending order', async () => {
            for (const direction of ['desc, subject', 'up', '']) {
                const response = await secretaryPage.request.post(HISTORY_PATH, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    form: {
                        draw: '1',
                        start: '0',
                        length: '100',
                        'search[value]': searchedSubject,
                        'order[0][column]': String(SUBJECT),
                        'order[0][dir]': direction,
                    },
                });
                expect(response.status(), `direction "${direction}"`).toBe(200);
                const subjects = await answerColumnTexts(secretaryPage, await response.json(), SUBJECT);
                expect(subjects, `direction "${direction}"`).toEqual(ascendingSubjects);
            }
        });
    });
});
