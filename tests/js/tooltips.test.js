'use strict';

/**
 * Tooltips of public/js/functions.js run with jQuery and the Bootstrap 3.2
 * tooltip plugin of the layout: the title is always shown as text.
 */

const PAYLOAD = '<img src="x" onerror="window.tooltipXss = true">';

let activateTooltips;
let activateTooltip;
let $;

beforeAll(() => {
    $ = require('jquery');
    global.$ = global.jQuery = window.$ = window.jQuery = $;
    require('bootstrap-legacy-js/js/tooltip.js');
    ({
        activateTooltips,
        activateTooltip,
    } = require('../../public/js/functions'));
});

afterEach(() => {
    $('.tooltip').remove();
    document.body.innerHTML = '';
    delete window.tooltipXss;
});

function shownTooltip(element) {
    $(element).tooltip('show');
    return document.querySelector('.tooltip .tooltip-inner');
}

test('activateTooltips() shows the title as text', () => {
    document.body.innerHTML = `<span data-toggle="tooltip" title='${PAYLOAD}'>3 editors</span>`;

    activateTooltips();
    const inner = shownTooltip(document.querySelector('span'));

    expect(inner.textContent).toBe(PAYLOAD);
    expect(inner.querySelector('img')).toBeNull();
});

test('activateTooltips() ignores a data-html attribute', () => {
    document.body.innerHTML = `<span data-toggle="tooltip" data-html="true" title='${PAYLOAD}'>x</span>`;

    activateTooltips();
    const inner = shownTooltip(document.querySelector('span'));

    expect(inner.querySelector('img')).toBeNull();
});

test('activateTooltip() shows the title as text', () => {
    document.body.innerHTML = `<a title='${PAYLOAD}'>x</a>`;

    activateTooltip($('a'));
    const inner = shownTooltip(document.querySelector('a'));

    expect(inner.textContent).toBe(PAYLOAD);
    expect(inner.querySelector('img')).toBeNull();
});
