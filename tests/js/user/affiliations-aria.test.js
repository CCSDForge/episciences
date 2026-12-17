/**
 * ARIA Combobox and live-region coverage tests for public/js/user/affiliations.js
 */
const {
    initializeAffiliationsAutocomplete,
} = require('../../../public/js/user/affiliations.js');

const mockItems = {
    items: [
        {
            id: 'https://ror.org/00680hx61',
            names: [
                { types: ['acronym'], value: 'CCSD' },
                {
                    types: ['ror_display'],
                    value: 'Centre pour la Communication Scientifique Directe',
                },
            ],
        },
        {
            id: 'https://ror.org/042nb2s44',
            names: [{ types: ['label'], value: 'MIT' }],
        },
    ],
};

describe('Affiliations autocomplete ARIA combobox', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div>
                <input id="affiliations" type="text" />
            </div>
        `;
        window.translate = text => text;
        initializeAffiliationsAutocomplete();
    });

    afterEach(() => {
        delete window.translate;
    });

    it('sets combobox ARIA attributes on initialization', () => {
        const input = document.getElementById('affiliations');
        expect(input.getAttribute('role')).toBe('combobox');
        expect(input.getAttribute('aria-autocomplete')).toBe('list');
        expect(input.getAttribute('aria-expanded')).toBe('false');
        expect(input.getAttribute('aria-controls')).toBe(
            'affiliations-results'
        );
        // aria-controls must point to an element present in the DOM, hidden until there are results
        const listbox = document.getElementById('affiliations-results');
        expect(listbox).not.toBeNull();
        expect(listbox.getAttribute('role')).toBe('listbox');
        expect(listbox.style.display).toBe('none');
    });

    it('exposes listbox/option roles, tracks aria-activedescendant and announces results', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                json: () => Promise.resolve(mockItems),
            })
        );

        const input = document.getElementById('affiliations');
        window.AffiliationsAutocomplete.searchAffiliations('CCSD');
        await new Promise(resolve => setTimeout(resolve, 0));

        const listbox = document.getElementById('affiliations-results');
        expect(listbox.getAttribute('role')).toBe('listbox');
        expect(input.getAttribute('aria-expanded')).toBe('true');

        const options = listbox.querySelectorAll('[role="option"]');
        expect(options.length).toBe(2);
        expect(options[0].getAttribute('aria-selected')).toBe('false');

        const status = document.getElementById('affiliations-status');
        expect(status.getAttribute('aria-live')).toBe('polite');
        expect(status.textContent).toContain('2');

        // ArrowDown highlights first option and updates aria-activedescendant
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown' }));
        expect(options[0].getAttribute('aria-selected')).toBe('true');
        expect(input.getAttribute('aria-activedescendant')).toBe(
            'affiliations-option-0'
        );

        // ArrowUp back to -1 clears aria-activedescendant
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp' }));
        expect(options[0].getAttribute('aria-selected')).toBe('false');
        expect(input.hasAttribute('aria-activedescendant')).toBe(false);

        // Escape hides the listbox and resets aria-expanded
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(input.getAttribute('aria-expanded')).toBe('false');
        expect(input.hasAttribute('aria-activedescendant')).toBe(false);
    });

    it('announces empty results and fetch errors gracefully', async () => {
        const input = document.getElementById('affiliations');

        window.AffiliationsAutocomplete.displayResults([]);
        const status = document.getElementById('affiliations-status');
        expect(status.textContent).toContain('Aucune affiliation');
        expect(input.getAttribute('aria-expanded')).toBe('false');

        const errorSpy = jest
            .spyOn(console, 'error')
            .mockImplementation(() => {});
        global.fetch = jest.fn(() => Promise.reject(new Error('network down')));

        window.AffiliationsAutocomplete.searchAffiliations('CNRS');
        await new Promise(resolve => setTimeout(resolve, 0));

        expect(status.textContent).toContain('Erreur');
        expect(input.getAttribute('aria-expanded')).toBe('false');
        errorSpy.mockRestore();
    });

    it('clears aria-activedescendant when replacing results and ignores superseded search failures', async () => {
        const input = document.getElementById('affiliations');
        let rejectFirst;
        const firstPromise = new Promise((_, reject) => {
            rejectFirst = reject;
        });

        const errorSpy = jest
            .spyOn(console, 'error')
            .mockImplementation(() => {});

        global.fetch = jest
            .fn()
            .mockReturnValueOnce(firstPromise)
            .mockReturnValueOnce(
                Promise.resolve({
                    ok: true,
                    json: () => Promise.resolve(mockItems),
                })
            );

        window.AffiliationsAutocomplete.searchAffiliations('old');
        window.AffiliationsAutocomplete.searchAffiliations('CCSD');
        await new Promise(resolve => setTimeout(resolve, 0));

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown' }));
        expect(input.getAttribute('aria-activedescendant')).toBe(
            'affiliations-option-0'
        );

        // Superseded failure must not hide current results
        rejectFirst(new Error('stale failure'));
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(input.getAttribute('aria-expanded')).toBe('true');

        // Replacing results clears stale aria-activedescendant
        window.AffiliationsAutocomplete.displayResults([
            { label: 'INRIA', identifier: 'https://ror.org/02kvxyf05' },
        ]);
        expect(input.hasAttribute('aria-activedescendant')).toBe(false);

        errorSpy.mockRestore();
    });
});
