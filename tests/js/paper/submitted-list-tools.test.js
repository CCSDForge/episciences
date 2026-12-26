/**
 * My reviews (paper/ratings): the search and the pages are hidden while the list is short.
 */

const fs = require('fs');
const path = require('path');

global.$ = jest.fn(() => ({ ready: jest.fn() }));

const submittedJs = fs.readFileSync(
    path.join(__dirname, '../../../public/js/paper/submitted.js'),
    'utf8'
);

// eval() is safe and intentional here: the input is a source file from this repository,
// never external data, and submitted.js is a plain script with no module exports.
// eslint-disable-next-line no-eval
const toggleTools = eval(submittedJs + '\n; toggleListTools');

describe('toggleListTools', function () {
    it.each([
        [4, true],
        [10, true],
        [11, false],
    ])('with %i rows, hidden: %s', function (total, hidden) {
        document.body.innerHTML =
            '<div id="wrapper"><div class="dt-header"></div><div class="dt-footer"></div></div>';

        toggleTools(document.getElementById('wrapper'), total);

        expect(document.querySelector('.dt-header').hidden).toBe(hidden);
        expect(document.querySelector('.dt-footer').hidden).toBe(hidden);
    });
});
