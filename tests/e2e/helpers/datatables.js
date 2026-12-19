const { expect } = require('@playwright/test');

/**
 * Helpers for the server-side DataTables tables (paper lists, mail history).
 *
 * The table is redrawn from the JSON answer of its POST request: the helpers read the cells from that
 * answer, then wait until the table shows them, so that the assertions never read a stale table.
 */

/**
 * Visible header of a column. With horizontal scrolling, DataTables renders a visible copy of the
 * header (hidden from assistive technologies) and keeps the original one collapsed: the visible
 * cell is the one to click.
 * @param {import('@playwright/test').Page} page
 * @param {string} tableId id of the table, without "#"
 * @param {RegExp} name text of the header
 */
function columnHeader(page, tableId, name) {
    return page
        .locator(`#${tableId}_wrapper th`)
        .filter({ hasText: name })
        .filter({ visible: true })
        .first();
}

/**
 * Text of the cells of one column, whitespace collapsed.
 * @param {import('@playwright/test').Page} page
 * @param {string} tableId
 * @param {number} column zero-based column index
 * @returns {Promise<string[]>}
 */
async function columnTexts(page, tableId, column) {
    const cells = await page
        .locator(`#${tableId} tbody tr td:nth-child(${column + 1})`)
        .allTextContents();
    return cells.map(text => text.replace(/\s+/g, ' ').trim());
}

/**
 * Text of one column of the rows of a DataTables JSON answer (each row is a list of cell HTML).
 * @param {import('@playwright/test').Page} page
 * @param {{data: string[][]}} answer
 * @param {number} column zero-based column index
 * @returns {Promise<string[]>}
 */
function answerColumnTexts(page, answer, column) {
    return page.evaluate(
        ({ rows, index }) =>
            rows.map(cells => {
                // An inert document: nothing of the cell runs or loads
                const cell = new DOMParser().parseFromString(
                    cells[index],
                    'text/html'
                ).body;
                return cell.textContent.replace(/\s+/g, ' ').trim();
            }),
        { rows: answer.data, index: column }
    );
}

/**
 * Clicks a column header and returns the cells of that column once the table shows the sorted rows.
 * @param {import('@playwright/test').Page} page
 * @param {Object} options
 * @param {string} options.tableId id of the table, without "#"
 * @param {RegExp} options.header accessible name of the column header
 * @param {number} options.column zero-based index of the column
 * @param {'asc'|'desc'} options.expectedDirection direction the click is expected to select
 * @param {string} options.requestPath path of the request that loads the rows (e.g. "administratemail/history")
 * @returns {Promise<string[]>}
 */
async function sortByColumn(
    page,
    { tableId, header, column, expectedDirection, requestPath }
) {
    const answered = page.waitForResponse(
        response =>
            response.url().includes(requestPath) &&
            response.request().method() === 'POST'
    );
    const headerCell = columnHeader(page, tableId, header);
    await headerCell.click();
    const response = await answered;
    expect(response.status()).toBe(200);

    await expect(headerCell).toHaveClass(
        new RegExp(`dt-ordering-${expectedDirection}`)
    );
    const texts = await answerColumnTexts(page, await response.json(), column);
    await expect.poll(() => columnTexts(page, tableId, column)).toEqual(texts);

    return texts;
}

/**
 * Types a search in the search field of a table and returns the JSON answer the table shows.
 *
 * Typing then pressing Enter may send the same search twice, and DataTables only draws the answer of
 * its latest request: the answers of every request of the search are awaited, then the table is
 * expected to show the latest one.
 * @param {import('@playwright/test').Page} page
 * @param {Object} options
 * @param {string} options.tableId id of the table, without "#"
 * @param {string} options.term searched text ('' clears the search)
 * @param {string} options.requestPath path of the request that loads the rows (e.g. "administratemail/history")
 * @param {number} [options.timeout] a search on a large database takes longer than an assertion timeout
 * @returns {Promise<{data: string[][]}>}
 */
async function searchTable(
    page,
    { tableId, term, requestPath, timeout = 60000 }
) {
    const requests = [];
    const collect = request => {
        if (
            request.url().includes(requestPath) &&
            request.method() === 'POST' &&
            new URLSearchParams(request.postData() ?? '').get(
                'search[value]'
            ) === term
        ) {
            requests.push(request);
        }
    };
    page.on('request', collect);

    let latest;
    try {
        const searchInput = page.locator(
            `#${tableId}_wrapper .dt-search input[type="search"]`
        );
        await searchInput.fill(term);
        await searchInput.press('Enter');
        await expect
            .poll(() => requests.length, { timeout })
            .toBeGreaterThan(0);

        // A request may still be sent while the previous ones are answered: wait until none is left
        let answered = 0;
        while (answered < requests.length) {
            answered = requests.length;
            latest = await requests[answered - 1].response();
            expect(latest, 'the search request failed').not.toBeNull();
            await latest.finished();
        }
    } finally {
        page.off('request', collect);
    }

    expect(latest.status()).toBe(200);
    const answer = await latest.json();
    if (answer.data.length === 0) {
        await expect(page.locator(`#${tableId} tbody td.dt-empty`)).toBeVisible(
            { timeout }
        );
    } else {
        const firstColumn = await answerColumnTexts(page, answer, 0);
        await expect
            .poll(() => columnTexts(page, tableId, 0), { timeout })
            .toEqual(firstColumn);
    }

    return answer;
}

/**
 * @param {string[]} values
 * @param {(a: string, b: string) => number} compare
 */
function isSorted(values, compare) {
    return values.every(
        (value, i) => i === 0 || compare(values[i - 1], value) <= 0
    );
}

module.exports = {
    columnHeader,
    columnTexts,
    answerColumnTexts,
    sortByColumn,
    searchTable,
    isSorted,
};
