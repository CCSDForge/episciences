/**
 * Test suite for public/js/administratepaper/doi-reload-button.js
 */

'use strict';

const {
    createDoiReloadButton,
} = require('../../../public/js/administratepaper/doi-reload-button');

describe('createDoiReloadButton', () => {
    afterEach(() => {
        delete global.translate;
    });

    test('creates a non-submit button with the translated label', () => {
        global.translate = s => `[${s}]`;

        const button = createDoiReloadButton(() => {});

        expect(button.tagName).toBe('BUTTON');
        expect(button.type).toBe('button');
        expect(button.textContent).toBe('[Recharger la page]');
    });

    test('falls back to an English label without translate()', () => {
        expect(createDoiReloadButton(() => {}).textContent).toBe(
            'Reload the page'
        );
    });

    test('runs the given reload action on click', () => {
        const reload = jest.fn();

        createDoiReloadButton(reload).click();

        expect(reload).toHaveBeenCalledTimes(1);
    });
});
