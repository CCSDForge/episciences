/**
 * Show/hide button of the password fields (public/js/user/password-visibility.js)
 */
global.translate = jest.fn(key =>
    key === 'Afficher le mot de passe' ? 'Show Password' : key
);

const { init } = require('../../../public/js/user/password-visibility.js');

function renderForm() {
    document.body.innerHTML = `
        <form id="reset">
            <div class="input-group">
                <span class="input-group-addon" aria-hidden="true"></span>
                <input type="password" id="PASSWORD" name="PASSWORD" data-password-toggle="1">
            </div>
            <input type="password" id="PASSWORD_VERIFY" name="PASSWORD_VERIFY" data-password-toggle="1">
            <input type="password" id="OTHER" name="OTHER">
        </form>`;
    init(document);
}

describe('password visibility toggle', function () {
    beforeEach(renderForm);

    test('adds a named toggle button to the marked fields only', function () {
        const buttons = document.querySelectorAll('button');

        expect(buttons).toHaveLength(2);
        buttons.forEach(function (button) {
            expect(button.type).toBe('button');
            expect(button.getAttribute('aria-pressed')).toBe('false');
            expect(button.getAttribute('aria-label')).toBe('Show Password');
        });
        expect(buttons[0].getAttribute('aria-controls')).toBe('PASSWORD');
        expect(buttons[0].parentElement.className).toBe('input-group-btn');
        expect(
            document.getElementById('PASSWORD_VERIFY').nextElementSibling
        ).toBe(buttons[1]);
    });

    test('shows then hides the password', function () {
        const input = document.getElementById('PASSWORD');
        const button = document.querySelector(
            'button[aria-controls="PASSWORD"]'
        );

        button.click();
        expect(input.type).toBe('text');
        expect(button.getAttribute('aria-pressed')).toBe('true');

        button.click();
        expect(input.type).toBe('password');
        expect(button.getAttribute('aria-pressed')).toBe('false');
    });

    test('hides the passwords again when the form is sent', function () {
        const input = document.getElementById('PASSWORD');
        document.querySelector('button[aria-controls="PASSWORD"]').click();

        document
            .getElementById('reset')
            .dispatchEvent(new Event('submit', { cancelable: true }));

        expect(input.type).toBe('password');
    });

    test('the button follows when the form is sent, even if the submission is cancelled', function () {
        const button = document.querySelector(
            'button[aria-controls="PASSWORD"]'
        );
        button.click();
        const form = document.getElementById('reset');
        form.addEventListener('submit', event => event.preventDefault());

        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(document.getElementById('PASSWORD').type).toBe('password');
        expect(button.getAttribute('aria-pressed')).toBe('false');
        expect(button.querySelector('.glyphicon').className).toBe(
            'glyphicon glyphicon-eye-open'
        );
    });

    test('adds a single button when initialised twice', function () {
        init(document);

        expect(document.querySelectorAll('button')).toHaveLength(2);
    });
});

describe('password visibility toggle, translations loaded after the script', function () {
    test('the button is named in the language of the page', function () {
        const translate = global.translate;
        delete global.translate;
        let lateInit;
        jest.isolateModules(function () {
            lateInit =
                require('../../../public/js/user/password-visibility.js').init;
        });
        global.translate = translate;
        document.body.innerHTML =
            '<form><input type="password" id="LATE" data-password-toggle="1"></form>';

        lateInit(document);

        expect(
            document
                .querySelector('button[aria-controls="LATE"]')
                .getAttribute('aria-label')
        ).toBe('Show Password');
    });
});
