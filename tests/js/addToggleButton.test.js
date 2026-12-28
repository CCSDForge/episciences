// functions.js sets the page up once the document is ready: skipped here
const chain = { popover: jest.fn(() => chain), on: jest.fn(() => chain) };
let prepended = '';

global.$ = jest.fn(target => ({
    ready: jest.fn(),
    on: chain.on,
    popover: chain.popover,
    prepend: html => {
        prepended = html;
        document.querySelector(target).insertAdjacentHTML('afterbegin', html);
    },
    DataTable: () => ({ columns: () => ({ every: jest.fn() }) }),
}));
global.jQuery = global.$;
global.translate = jest.fn(key => key);

const { addToggleButton } = require('../../public/js/functions.js');

describe('addToggleButton', () => {
    beforeEach(() => {
        prepended = '';
        document.body.innerHTML = '<div id="toolbar"></div>';
    });

    it('names the button, and hides its icon from screen readers', () => {
        addToggleButton('#table', '#toolbar');

        const button = document.querySelector('.dt-toggle-button');
        expect(button.getAttribute('aria-label')).toBe(
            'Afficher / masquer les colonnes'
        );
        expect(button.title).toBe('Afficher / Masquer');
        expect(button.querySelector('span').getAttribute('aria-hidden')).toBe(
            'true'
        );
    });

    it('escapes the translations', () => {
        global.translate.mockImplementation(() => '"><img src=x>');

        addToggleButton('#table', '#toolbar');

        expect(prepended).not.toContain('<img');
        expect(
            document
                .querySelector('.dt-toggle-button')
                .getAttribute('aria-label')
        ).toBe('"><img src=x>');
    });
});
