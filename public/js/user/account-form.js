/**
 * Progressive UX and accessibility enhancements for the account forms (form[data-account-form], see
 * application/modules/common/views/scripts/user/account_form.phtml):
 * - Moves focus to the server-side error summary when present.
 * - Syncs aria-invalid after user interaction (blur / invalid / input).
 * - Adds an accessible live character counter to the biography textarea, when there is one.
 * - Prevents accidental double submission while keeping the submit button focusable.
 */
(function () {
    'use strict';

    const ANNOUNCE_THRESHOLD = 50;
    // Screen readers hear the remaining characters once typing pauses, not at every keystroke
    const ANNOUNCE_DELAY_MS = 1000;
    // Delay after which a submission that never navigated away unlocks the form
    const SUBMIT_LOCK_MS = 10000;

    /**
     * @param {string} text
     * @returns {string}
     */
    function translate(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    /**
     * @param {Document|Element} root
     */
    function focusErrorSummary(root) {
        const summary = root.querySelector('[data-error-summary]');
        if (summary && typeof summary.focus === 'function') {
            summary.focus();
        }
    }

    /**
     * The checkbox of the ALTCHA widget is left out: the widget renders it, and the form has no
     * error text to link to it with aria-describedby.
     *
     * @param {Element} el
     * @returns {boolean}
     */
    function isValidatableField(el) {
        return (
            el instanceof HTMLElement &&
            el.matches(
                'input:not([type="hidden"]):not([type="submit"]), select, textarea'
            ) &&
            el.closest('altcha-widget') === null
        );
    }

    /**
     * @param {HTMLFormElement} form
     */
    function initAriaValidation(form) {
        const dirty = new WeakSet();
        const blurred = new WeakSet();

        function syncField(field) {
            if (
                !isValidatableField(field) ||
                typeof field.checkValidity !== 'function'
            ) {
                return;
            }
            const valid = field.validity.valid;
            field.setAttribute('aria-invalid', valid ? 'false' : 'true');
            const group = field.closest('.form-group');
            if (group) {
                group.classList.toggle('has-error', !valid);
            }
        }

        form.addEventListener(
            'blur',
            function (event) {
                const field = event.target;
                if (!isValidatableField(field)) {
                    return;
                }
                blurred.add(field);
                if (dirty.has(field)) {
                    syncField(field);
                }
            },
            true
        );

        form.addEventListener('input', function (event) {
            const field = event.target;
            if (!isValidatableField(field)) {
                return;
            }
            dirty.add(field);
            if (
                blurred.has(field) ||
                field.getAttribute('aria-invalid') === 'true'
            ) {
                syncField(field);
            }
        });

        form.addEventListener(
            'invalid',
            function (event) {
                const field = event.target;
                if (!isValidatableField(field)) {
                    return;
                }
                dirty.add(field);
                blurred.add(field);
                syncField(field);
            },
            true
        );
    }

    /**
     * @param {HTMLFormElement} form
     */
    function initBiographyCounter(form) {
        const bio = form.querySelector('#biography');
        if (!bio) {
            return;
        }
        const maxLength = parseInt(bio.getAttribute('maxlength') || '0', 10);
        if (maxLength <= 0 || bio.dataset.counterReady === '1') {
            return;
        }
        bio.dataset.counterReady = '1';

        const counterId = 'biography-counter';
        const counter = document.createElement('span');
        counter.id = counterId;
        counter.className = 'help-block';

        const live = document.createElement('span');
        live.className = 'sr-only';
        live.setAttribute('aria-live', 'polite');

        bio.after(counter, live);

        const describedBy = (bio.getAttribute('aria-describedby') || '').trim();
        const ids = describedBy ? describedBy.split(/\s+/) : [];
        if (!ids.includes(counterId)) {
            ids.push(counterId);
            bio.setAttribute('aria-describedby', ids.join(' '));
        }

        let announceTimer = null;

        function update() {
            const remaining = Math.max(0, maxLength - bio.value.length);
            const label = `${remaining} / ${maxLength} ${translate('caractères restants')}`;
            counter.textContent = label;
            clearTimeout(announceTimer);
            if (remaining > ANNOUNCE_THRESHOLD) {
                live.textContent = '';
                return;
            }
            announceTimer = setTimeout(function () {
                live.textContent = label;
            }, ANNOUNCE_DELAY_MS);
        }

        bio.addEventListener('input', update);
        update();
    }

    /**
     * @param {HTMLFormElement} form
     */
    function initDoubleSubmitGuard(form) {
        function resetSubmittingState() {
            delete form.dataset.submitting;
            form.removeAttribute('aria-busy');
            const submit = form.querySelector(
                'button[type="submit"], input[type="submit"]'
            );
            if (submit) {
                submit.removeAttribute('aria-disabled');
            }
        }

        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                resetSubmittingState();
            }
        });

        let releaseTimer = null;

        form.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }
            if (
                event.defaultPrevented ||
                (typeof form.checkValidity === 'function' &&
                    !form.checkValidity())
            ) {
                return;
            }
            form.dataset.submitting = '1';
            form.setAttribute('aria-busy', 'true');
            const submit = form.querySelector(
                'button[type="submit"], input[type="submit"]'
            );
            if (submit) {
                submit.setAttribute('aria-disabled', 'true');
            }

            // A listener running after this one may still cancel the submission
            setTimeout(function () {
                if (event.defaultPrevented) {
                    resetSubmittingState();
                }
            }, 0);

            // The request may fail or be stopped (network loss, Escape): never keep the form locked
            clearTimeout(releaseTimer);
            releaseTimer = setTimeout(resetSubmittingState, SUBMIT_LOCK_MS);
        });
    }

    /**
     * @param {Document|Element} [root]
     */
    function init(root) {
        const scope = root || document;
        focusErrorSummary(scope);

        const form = scope.querySelector('form[data-account-form]');
        if (!form || form.dataset.accountFormEnhanced === '1') {
            return;
        }
        form.dataset.accountFormEnhanced = '1';

        initAriaValidation(form);
        initBiographyCounter(form);
        initDoubleSubmitGuard(form);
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
