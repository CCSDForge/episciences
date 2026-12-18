const jQuery = require('jquery');

global.$ = global.jQuery = jQuery;
global.getLoader = jest.fn(() => '');
global.disableModalSubmitButton = jest.fn();
global.enableModalSubmitButton = jest.fn();
global.isEmptyData = jest.fn(() => true);

const checklist = require('../../../public/js/submit/checklist');
Object.assign(global, checklist);
const {
    clearFormErrors,
    renderFormErrors,
} = require('../../../public/js/common/form-errors');
global.clearFormErrors = clearFormErrors;
global.renderFormErrors = renderFormErrors;

// jsdom does not lay out: every element would be hidden for jQuery's :visible
Object.defineProperty(window.HTMLElement.prototype, 'offsetWidth', {
    configurable: true,
    get() {
        return this.style.display === 'none' ? 0 : 10;
    },
});

/**
 * Submission form as rendered by Episciences_Submit::getForm(), reduced to the checked fields.
 */
function render({ sectionRequired = true, descriptorRequired = 'true' } = {}) {
    document.body.innerHTML = `
        <form action="/submit" method="post">
            <div id="submitForm">
                <div id="sections-element">
                    <label for="sections" class="${sectionRequired ? 'required' : 'optional'}">Section</label>
                    <select id="sections" name="sections"><option value="0">-</option><option value="2">Maths</option></select>
                </div>
                <input type="checkbox" id="disclaimers-disclaimer1" class="js-submission-checklist">
                <input type="hidden" id="file_data_descriptor_is_required" value="${descriptorRequired}">
                <label for="file_data_descriptor">Descripteur de données :</label>
                <input type="file" id="file_data_descriptor" name="file_data_descriptor">
                <div class="col-md-4"><button type="submit" id="submitPaper" name="submitPaper">Proposer cet article</button></div>
            </div>
        </form>`;
}

async function loadScript() {
    jest.isolateModules(() => {
        require('../../../public/js/submit/functions');
    });
    // jQuery runs the ready handlers asynchronously when the document is already loaded
    await new Promise(resolve => setTimeout(resolve, 0));
}

function submit() {
    const event = new Event('submit', { bubbles: true, cancelable: true });
    document.querySelector('form').dispatchEvent(event);
    return event;
}

const errorMessages = () =>
    [...document.querySelectorAll('#submit-form-errors li')].map(
        li => li.textContent
    );

describe('submission form validation', () => {
    test('the submit button is enabled before the form is completed', async () => {
        render();
        await loadScript();

        expect(document.getElementById('submitPaper').disabled).toBe(false);
    });

    test('blocks the submission and lists the errors, linked to their field', async () => {
        render();
        await loadScript();

        const event = submit();

        expect(event.defaultPrevented).toBe(true);
        expect(errorMessages()).toEqual([
            'Veuillez sélectionner une rubrique.',
            'Veuillez cocher toutes les cases de la liste de vérification.',
            'Veuillez joindre le fichier : Descripteur de données',
        ]);
        const sections = document.getElementById('sections');
        expect(sections.getAttribute('aria-invalid')).toBe('true');
        expect(
            document.getElementById(sections.getAttribute('aria-describedby'))
                .textContent
        ).toBe('Veuillez sélectionner une rubrique.');
        expect(document.activeElement).toBe(sections);
    });

    test('ignores the optional or hidden fields', async () => {
        render({ sectionRequired: false, descriptorRequired: 'false' });
        await loadScript();

        submit();

        expect(errorMessages()).toEqual([
            'Veuillez cocher toutes les cases de la liste de vérification.',
        ]);
    });

    test('updates the errors while they are fixed', async () => {
        render({ descriptorRequired: 'false' });
        await loadScript();
        submit();

        const sections = document.getElementById('sections');
        sections.value = '2';
        jQuery('#sections-element').trigger('change');

        expect(errorMessages()).toEqual([
            'Veuillez cocher toutes les cases de la liste de vérification.',
        ]);
        expect(sections.hasAttribute('aria-invalid')).toBe(false);
        expect(document.activeElement).not.toBe(
            document.getElementById('disclaimers-disclaimer1')
        );
    });

    test('is not submitted before the document is found (Enter in the search fields)', async () => {
        render({ sectionRequired: false, descriptorRequired: 'false' });
        document.getElementById('disclaimers-disclaimer1').checked = true;
        document.getElementById('submitForm').style.display = 'none';
        await loadScript();

        expect(submit().defaultPrevented).toBe(true);
        expect(errorMessages()).toEqual([]);
    });

    test('submits a valid form once, without disabling the button sent with it', async () => {
        render({ descriptorRequired: 'false' });
        await loadScript();
        document.getElementById('sections').value = '2';
        document.getElementById('disclaimers-disclaimer1').checked = true;

        const first = submit();
        const second = submit();

        const button = document.getElementById('submitPaper');
        expect(first.defaultPrevented).toBe(false);
        expect(second.defaultPrevented).toBe(true);
        expect(button.disabled).toBe(false);
        expect(button.getAttribute('aria-disabled')).toBe('true');
        expect(errorMessages()).toEqual([]);
    });
});
