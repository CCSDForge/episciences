/**
 * Tests for public/js/user/account-form.js
 */
const { init } = require('../../../public/js/user/account-form.js');

describe('Account creation form progressive UX and a11y', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('focuses the error summary when present', () => {
        document.body.innerHTML = `
            <div id="accountcreate-error-summary" role="alert" tabindex="-1" data-error-summary>Errors</div>
            <form id="accountcreate" data-account-form="1"></form>
        `;
        const summary = document.getElementById('accountcreate-error-summary');
        const focusSpy = jest.spyOn(summary, 'focus');

        init(document);

        expect(focusSpy).toHaveBeenCalledTimes(1);
    });

    it('does not flag an untouched field on blur, but updates aria-invalid after input + blur', () => {
        document.body.innerHTML = `
            <form id="accountcreate" data-account-form="1">
                <div class="form-group">
                    <input id="EMAIL" type="email" required value="" />
                </div>
            </form>
        `;
        init(document);

        const email = document.getElementById('EMAIL');
        const group = email.closest('.form-group');

        // Blur without typing (e.g. clicking a password manager icon): must stay neutral
        email.dispatchEvent(new Event('blur', { bubbles: true }));
        expect(email.getAttribute('aria-invalid')).toBeNull();
        expect(group.classList.contains('has-error')).toBe(false);

        // Typing an invalid value then blurring flags the field
        email.value = 'invalid-email';
        email.dispatchEvent(new Event('input', { bubbles: true }));
        email.dispatchEvent(new Event('blur', { bubbles: true }));
        expect(email.getAttribute('aria-invalid')).toBe('true');
        expect(group.classList.contains('has-error')).toBe(true);

        // Fixing the value clears the error immediately
        email.value = 'alice@example.org';
        email.dispatchEvent(new Event('input', { bubbles: true }));
        expect(email.getAttribute('aria-invalid')).toBe('false');
        expect(group.classList.contains('has-error')).toBe(false);
    });

    it('renders and updates an accessible biography character counter', () => {
        document.body.innerHTML = `
            <form id="accountcreate" data-account-form="1">
                <textarea id="biography" maxlength="700" aria-describedby="BIOGRAPHY-help"></textarea>
            </form>
        `;
        init(document);

        const bio = document.getElementById('biography');
        const counter = document.getElementById('biography-counter');
        expect(counter).not.toBeNull();
        expect(counter.textContent).toContain('700 / 700');
        expect(bio.getAttribute('aria-describedby')).toBe(
            'BIOGRAPHY-help biography-counter'
        );

        bio.value = 'a'.repeat(660);
        bio.dispatchEvent(new Event('input', { bubbles: true }));
        expect(counter.textContent).toContain('40 / 700');
    });

    it('announces the remaining characters once typing pauses, not at every keystroke', () => {
        jest.useFakeTimers();
        try {
            document.body.innerHTML = `
                <form id="accountcreate" data-account-form="1">
                    <textarea id="biography" maxlength="700"></textarea>
                </form>
            `;
            init(document);
            const bio = document.getElementById('biography');
            const live = bio.parentElement.querySelector(
                '[aria-live="polite"]'
            );

            bio.value = 'a'.repeat(660);
            bio.dispatchEvent(new Event('input', { bubbles: true }));
            jest.advanceTimersByTime(500);
            bio.value = 'a'.repeat(661);
            bio.dispatchEvent(new Event('input', { bubbles: true }));
            jest.advanceTimersByTime(500);
            expect(live.textContent).toBe('');

            jest.advanceTimersByTime(500);
            expect(live.textContent).toContain('39 / 700');

            bio.value = 'a'.repeat(10);
            bio.dispatchEvent(new Event('input', { bubbles: true }));
            jest.advanceTimersByTime(1000);
            expect(live.textContent).toBe('');
        } finally {
            jest.useRealTimers();
        }
    });

    it('prevents double submission while keeping submit button focusable', () => {
        document.body.innerHTML = `
            <form id="accountcreate" data-account-form="1">
                <input id="USERNAME" type="text" required value="jdoe" />
                <button type="submit">Créer un compte</button>
            </form>
        `;
        init(document);

        const form = document.getElementById('accountcreate');
        const submitBtn = form.querySelector('button[type="submit"]');

        const firstSubmit = new Event('submit', { cancelable: true });
        form.dispatchEvent(firstSubmit);
        expect(firstSubmit.defaultPrevented).toBe(false);
        expect(form.getAttribute('aria-busy')).toBe('true');
        expect(submitBtn.getAttribute('aria-disabled')).toBe('true');

        const secondSubmit = new Event('submit', { cancelable: true });
        form.dispatchEvent(secondSubmit);
        expect(secondSubmit.defaultPrevented).toBe(true);

        // Restoring from bfcache clears the submitting lock
        const pageShow = new Event('pageshow');
        Object.defineProperty(pageShow, 'persisted', { value: true });
        window.dispatchEvent(pageShow);
        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(submitBtn.hasAttribute('aria-disabled')).toBe(false);
    });

    it('releases the submitting lock when the submission is cancelled or never completes', () => {
        jest.useFakeTimers();
        try {
            document.body.innerHTML = `
                <form id="accountcreate" data-account-form="1">
                    <input id="USERNAME" type="text" required value="jdoe" />
                    <button type="submit">Créer un compte</button>
                </form>
            `;
            init(document);
            const form = document.getElementById('accountcreate');

            // Cancelled by another listener registered after the guard
            const cancel = event => event.preventDefault();
            form.addEventListener('submit', cancel);
            form.dispatchEvent(new Event('submit', { cancelable: true }));
            jest.advanceTimersByTime(0);
            expect(form.dataset.submitting).toBeUndefined();
            expect(form.hasAttribute('aria-busy')).toBe(false);
            form.removeEventListener('submit', cancel);

            // Already cancelled before reaching the guard: no lock at all
            const preCancelled = new Event('submit', { cancelable: true });
            preCancelled.preventDefault();
            form.dispatchEvent(preCancelled);
            expect(form.hasAttribute('aria-busy')).toBe(false);

            // Submission stopped or failed: the form unlocks after a delay
            form.dispatchEvent(new Event('submit', { cancelable: true }));
            expect(form.getAttribute('aria-busy')).toBe('true');
            jest.advanceTimersByTime(10000);
            expect(form.hasAttribute('aria-busy')).toBe(false);
            const retry = new Event('submit', { cancelable: true });
            form.dispatchEvent(retry);
            expect(retry.defaultPrevented).toBe(false);
        } finally {
            jest.useRealTimers();
        }
    });

    it('enhances the account edit form (#accountedit) with error focus and bio counter', () => {
        document.body.innerHTML = `
            <div id="accountedit-error-summary" role="alert" tabindex="-1" data-error-summary>Errors</div>
            <form id="accountedit" data-account-form="1">
                <textarea id="biography" maxlength="700"></textarea>
            </form>
        `;
        const summary = document.getElementById('accountedit-error-summary');
        const focusSpy = jest.spyOn(summary, 'focus');

        init(document);

        expect(focusSpy).toHaveBeenCalledTimes(1);
        expect(
            document.getElementById('biography-counter').textContent
        ).toContain('700 / 700');
    });

    it('flags untouched fields on invalid event and skips submit guard when invalid', () => {
        window.translate = text => text;
        document.body.innerHTML = `
            <form id="accountcreate" data-account-form="1">
                <div class="form-group">
                    <input id="USERNAME" type="text" required value="" />
                    <input type="hidden" name="csrf_token" value="abc" />
                </div>
                <button type="submit">Créer un compte</button>
            </form>
        `;
        init(document);
        init(document);

        const form = document.getElementById('accountcreate');
        const username = document.getElementById('USERNAME');
        const hidden = form.querySelector('input[type="hidden"]');

        hidden.dispatchEvent(new Event('blur', { bubbles: true }));
        hidden.dispatchEvent(new Event('input', { bubbles: true }));
        hidden.dispatchEvent(new Event('invalid', { bubbles: false }));
        expect(hidden.hasAttribute('aria-invalid')).toBe(false);

        username.dispatchEvent(new Event('invalid', { bubbles: false }));
        expect(username.getAttribute('aria-invalid')).toBe('true');
        expect(
            username.closest('.form-group').classList.contains('has-error')
        ).toBe(true);

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(form.hasAttribute('aria-busy')).toBe(false);

        delete window.translate;
    });

    it('leaves the checkbox of the ALTCHA widget to the widget', () => {
        document.body.innerHTML = `
            <form id="accountcreate" data-account-form="1">
                <div class="form-group">
                    <altcha-widget><input id="altcha" type="checkbox" required /></altcha-widget>
                </div>
            </form>
        `;
        init(document);

        const checkbox = document.getElementById('altcha');
        checkbox.dispatchEvent(new Event('invalid'));
        checkbox.dispatchEvent(new Event('input', { bubbles: true }));
        checkbox.dispatchEvent(new Event('blur'));

        expect(checkbox.hasAttribute('aria-invalid')).toBe(false);
        expect(
            checkbox.closest('.form-group').classList.contains('has-error')
        ).toBe(false);
    });

    it('enhances any marked account form, such as the password change form', () => {
        document.body.innerHTML = `
            <div id="changepassword-error-summary" role="alert" tabindex="-1" data-error-summary>Errors</div>
            <form id="changepassword" data-account-form="1">
                <input id="PASSWORD" type="password" required>
                <button type="submit">Save</button>
            </form>
        `;
        const summary = document.getElementById('changepassword-error-summary');
        const focusSpy = jest.spyOn(summary, 'focus');
        const form = document.getElementById('changepassword');
        form.querySelector('#PASSWORD').value = 'a long enough password';

        init(document);
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(focusSpy).toHaveBeenCalledTimes(1);
        expect(form.getAttribute('aria-busy')).toBe('true');
        expect(document.getElementById('biography-counter')).toBeNull();
    });

    it('leaves the forms that are not marked as account forms untouched', () => {
        document.body.innerHTML = `
            <form id="other"><button type="submit">Go</button></form>
        `;
        const form = document.getElementById('other');

        init(document);
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(form.dataset.accountFormEnhanced).toBeUndefined();
    });
});
