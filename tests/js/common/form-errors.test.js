const { axe } = require('../helpers/axe');
const {
    clearFormErrors,
    renderFormErrors,
} = require('../../../public/js/common/form-errors');

function render() {
    document.body.innerHTML = `
        <form>
            <div class="form-errors"></div>
            <label for="delay">Delay</label>
            <input id="delay" name="delay" aria-describedby="delay-help">
            <p id="delay-help">Number of days</p>
            <label for="recipient">Recipient</label>
            <input id="recipient" name="recipient">
        </form>`;
    return document.querySelector('.form-errors');
}

describe('renderFormErrors', () => {
    test('displays the messages as written', () => {
        const container = render();

        renderFormErrors(container, [
            'Delay < 1 & "draft"',
            'Use <b> for bold',
        ]);

        expect(
            [...container.querySelectorAll('li')].map(li => li.textContent)
        ).toEqual(['Delay < 1 & "draft"', 'Use <b> for bold']);
        expect(container.querySelector('li > *')).toBeNull();
    });

    test('displays the errors in an alert region of the ".errors" block', () => {
        const container = render();

        const block = renderFormErrors(container, ['Required']);

        expect(block.classList.contains('errors')).toBe(true);
        expect(block.parentElement).toBe(container);
        expect(block.querySelector('[role="alert"]').textContent).toContain(
            'Erreurs :'
        );
    });

    test('links the errors to their field and keeps its description', () => {
        const container = render();
        const delay = document.getElementById('delay');

        renderFormErrors(container, [{ message: 'Required', field: 'delay' }]);

        const [help, errorId] = delay
            .getAttribute('aria-describedby')
            .split(' ');
        expect(help).toBe('delay-help');
        expect(document.getElementById(errorId).textContent).toBe('Required');
        expect(delay.getAttribute('aria-invalid')).toBe('true');
    });

    test('moves the focus to the first invalid field', () => {
        const container = render();

        renderFormErrors(container, [
            'General error',
            { message: 'Invalid', field: document.getElementById('recipient') },
        ]);

        expect(document.activeElement.id).toBe('recipient');
    });

    test('moves the focus to the summary when no field is given', () => {
        const container = render();

        renderFormErrors(container, ['General error']);

        expect(document.activeElement.getAttribute('role')).toBe('alert');
    });

    test('does not move the focus when asked not to', () => {
        const container = render();

        renderFormErrors(container, ['General error'], { focus: false });

        expect(document.activeElement).toBe(document.body);
    });

    test('replaces the previous errors and their links to the fields', () => {
        const container = render();
        const delay = document.getElementById('delay');
        const recipient = document.getElementById('recipient');

        renderFormErrors(container, [
            { message: 'Required', field: delay },
            { message: 'Must be positive', field: delay },
        ]);
        renderFormErrors(container, [{ message: 'Invalid', field: recipient }]);

        expect(container.querySelectorAll('.errors')).toHaveLength(1);
        expect(container.querySelectorAll('li')).toHaveLength(1);
        expect(delay.getAttribute('aria-describedby')).toBe('delay-help');
        expect(delay.hasAttribute('aria-invalid')).toBe(false);
        expect(recipient.getAttribute('aria-invalid')).toBe('true');
    });

    test('has no accessibility violation', async () => {
        const container = render();

        renderFormErrors(container, [
            { message: 'Required', field: 'delay' },
            'General error',
        ]);

        expect(await axe(document.body)).toHaveNoViolations();
    });
});

describe('clearFormErrors', () => {
    test('removes the errors and their links to the fields', () => {
        const container = render();
        const recipient = document.getElementById('recipient');
        renderFormErrors(container, [{ message: 'Invalid', field: recipient }]);

        clearFormErrors(container);

        expect(container.querySelector('.errors').childElementCount).toBe(0);
        expect(recipient.hasAttribute('aria-describedby')).toBe(false);
        expect(recipient.hasAttribute('aria-invalid')).toBe(false);
    });

    test('keeps the invalid state the field had before', () => {
        const container = render();
        const recipient = document.getElementById('recipient');
        recipient.setAttribute('aria-invalid', 'true');
        renderFormErrors(container, [
            { message: 'Invalid', field: recipient },
            { message: 'Too long', field: recipient },
        ]);

        clearFormErrors(container);

        expect(recipient.getAttribute('aria-invalid')).toBe('true');
    });
});
