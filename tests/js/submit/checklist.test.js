const {
    areChecklistBoxesChecked,
    getChecklistBoxes,
    uncheckChecklistBoxes,
} = require('../../../public/js/submit/checklist.js');

/**
 * Checkboxes as rendered by ChecklistFormBuilder (class js-submission-checklist).
 */
function render(ids, checked = []) {
    document.body.innerHTML =
        ids
            .map(
                id => `<input type="checkbox" id="disclaimers-${id}" class="js-submission-checklist"
                    ${checked.includes(id) ? 'checked' : ''}>`
            )
            .join('') + '<input type="checkbox" id="other" checked>';
}

describe('submission checklist', () => {
    test('finds the checkboxes of a journal list, whatever their IDs', () => {
        render([
            'disclaimer_c_3f9a1b',
            'disclaimer_c_7d20e4',
            'disclaimer_c_a1b2c3',
        ]);

        expect(getChecklistBoxes().map(box => box.id)).toEqual([
            'disclaimers-disclaimer_c_3f9a1b',
            'disclaimers-disclaimer_c_7d20e4',
            'disclaimers-disclaimer_c_a1b2c3',
        ]);
    });

    test('is not complete while one checkbox is unchecked', () => {
        render(
            [
                'disclaimer_c_000001',
                'disclaimer_c_000002',
                'disclaimer_c_000003',
            ],
            ['disclaimer_c_000001', 'disclaimer_c_000003']
        );

        expect(areChecklistBoxesChecked()).toBe(false);
    });

    test('is complete when every checkbox is checked', () => {
        render(
            [
                'disclaimer_c_000001',
                'disclaimer_c_000002',
                'disclaimer_c_000003',
            ],
            [
                'disclaimer_c_000001',
                'disclaimer_c_000002',
                'disclaimer_c_000003',
            ]
        );

        expect(areChecklistBoxesChecked()).toBe(true);
    });

    test('still works with the two checkboxes of the code', () => {
        render(['disclaimer1', 'disclaimer2'], ['disclaimer1']);
        expect(areChecklistBoxesChecked()).toBe(false);

        render(['disclaimer1', 'disclaimer2'], ['disclaimer1', 'disclaimer2']);
        expect(areChecklistBoxesChecked()).toBe(true);
    });

    test('ignores checkboxes outside the checklist', () => {
        render(['disclaimer1'], ['disclaimer1']);
        document.getElementById('other').checked = false;

        expect(areChecklistBoxesChecked()).toBe(true);
    });

    test('unchecks only the checklist checkboxes', () => {
        render(
            ['disclaimer_c_000001', 'disclaimer_c_000002'],
            ['disclaimer_c_000001', 'disclaimer_c_000002']
        );

        uncheckChecklistBoxes();

        expect(getChecklistBoxes().some(box => box.checked)).toBe(false);
        expect(document.getElementById('other').checked).toBe(true);
    });
});

describe('submission checklist loaded by loadScript()', () => {
    const fs = require('fs');
    const path = require('path');
    const script = fs.readFileSync(
        path.join(__dirname, '../../../public/js/submit/checklist.js'),
        'utf8'
    );

    // loadScript() adds a classic <script> element (new version modal):
    // run the same code as a classic script and collect its errors
    let errors;
    const onError = event => errors.push(event.error || event.message);
    const runClassicScript = code => {
        const element = document.createElement('script');
        element.textContent = code;
        document.head.appendChild(element);
    };

    beforeEach(() => {
        errors = [];
        window.addEventListener('error', onError);
    });

    afterEach(() => {
        window.removeEventListener('error', onError);
        delete window.SUBMISSION_CHECKLIST_SELECTOR;
        delete window.areChecklistBoxesChecked;
        delete window.getChecklistBoxes;
        delete window.uncheckChecklistBoxes;
    });

    test('its selector and functions are globals for functions.js', () => {
        runClassicScript(script);

        expect(errors).toEqual([]);
        expect(typeof window.SUBMISSION_CHECKLIST_SELECTOR).toBe('string');
        expect(typeof window.areChecklistBoxesChecked).toBe('function');
    });

    test('it can be loaded again when the modal is opened twice', () => {
        runClassicScript(script);
        runClassicScript(script);

        expect(errors).toEqual([]);
    });
});
