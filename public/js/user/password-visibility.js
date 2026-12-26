/**
 * Show/hide button of the password fields marked with data-password-toggle (see NewPasswordFields): typing a long
 * password is easier when it can be checked. Without JavaScript the fields stay plain password fields.
 *
 * The button is an icon-only toggle (aria-pressed) whose name does not change; it is placed in the Bootstrap input
 * group of the field when there is one.
 */
(function () {
    'use strict';

    /**
     * Looked up at each call: /js/translation.php is added by the layout, after the scripts of the view
     * @param {string} text
     * @returns {string}
     */
    function translate(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    /**
     * @param {HTMLInputElement} input
     * @returns {HTMLButtonElement}
     */
    function createToggle(input) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-default';
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute(
            'aria-label',
            translate('Afficher le mot de passe')
        );
        button.title = translate('Afficher le mot de passe');
        if (input.id) {
            button.setAttribute('aria-controls', input.id);
        }

        const icon = document.createElement('span');
        icon.className = 'glyphicon glyphicon-eye-open';
        icon.setAttribute('aria-hidden', 'true');
        // icon-only button: its name is the aria-label
        button.append(icon);

        button.addEventListener('click', function () {
            const shown = button.getAttribute('aria-pressed') !== 'true';
            input.type = shown ? 'text' : 'password';
            button.setAttribute('aria-pressed', shown ? 'true' : 'false');
            icon.className =
                'glyphicon ' +
                (shown ? 'glyphicon-eye-close' : 'glyphicon-eye-open');
        });

        return button;
    }

    /**
     * @param {HTMLInputElement} input
     */
    function addToggle(input) {
        if (input.dataset.passwordToggleReady === '1') {
            return;
        }
        input.dataset.passwordToggleReady = '1';

        const button = createToggle(input);
        const group = input.closest('.input-group');

        if (group) {
            const addon = document.createElement('span');
            addon.className = 'input-group-btn';
            addon.append(button);
            group.append(addon);
        } else {
            input.after(button);
        }
    }

    /**
     * Shows the passwords hidden again before the form is sent, so that the browser never stores them as text
     * @param {HTMLFormElement} form
     */
    function hideOnSubmit(form) {
        form.addEventListener('submit', function () {
            form.querySelectorAll('input[data-password-toggle]').forEach(
                input => hide(form, input)
            );
        });
    }

    /**
     * Hides a password and resets its button, which must follow in case another listener cancels the submission
     * @param {HTMLFormElement} form
     * @param {HTMLInputElement} input
     */
    function hide(form, input) {
        input.type = 'password';
        const button = Array.from(
            form.querySelectorAll('button[aria-controls]')
        ).find(
            candidate =>
                input.id !== '' &&
                candidate.getAttribute('aria-controls') === input.id
        );
        if (!button) {
            return;
        }
        button.setAttribute('aria-pressed', 'false');
        const icon = button.querySelector('.glyphicon');
        if (icon) {
            icon.className = 'glyphicon glyphicon-eye-open';
        }
    }

    function init(root) {
        const inputs = (root || document).querySelectorAll(
            'input[type="password"][data-password-toggle]'
        );
        const forms = new Set();

        inputs.forEach(function (input) {
            addToggle(input);
            if (input.form) {
                forms.add(input.form);
            }
        });
        forms.forEach(hideOnSubmit);
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { init };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            init(document);
        });
    } else {
        init(document);
    }
})();
