/**
 * Native <dialog> helpers, loaded on every page by the layout (before public/js/functions.js).
 *
 * - confirmDialog(options): confirmation of an action, replaces bootbox.confirm(). Resolves to
 *   true when the action is confirmed, false otherwise (Cancel, Escape, click outside).
 * - alertDialog(options): message to read before going on (e.g. before a reload). Resolves when
 *   it is closed. Other messages go to window.toast (see message() in public/js/functions.js).
 * - enableDialogLightDismiss(dialog): closes a modal dialog with a click outside of it.
 * - supportsModalDialog(): showModal() is available.
 *
 * Accessibility (WCAG 2.2 AA): showModal() makes the rest of the page inert, keeps the focus in the
 * dialog, closes it with Escape and gives the focus back to the trigger. A confirmation is an
 * alertdialog named by its title and described by its message; the focus starts on the safe
 * button (Cancel), the confirm button names the action.
 */
(function () {
    'use strict';

    let lastId = 0;

    /**
     * Looked up at each call: /js/translation.php may be loaded after this script
     * @param {string} text
     * @returns {string}
     */
    function t(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    /**
     * @param {string} prefix
     * @returns {string}
     */
    function uniqueId(prefix) {
        lastId += 1;
        return prefix + '-' + lastId;
    }

    /**
     * @returns {boolean}
     */
    function supportsModalDialog() {
        return (
            typeof window.HTMLDialogElement === 'function' &&
            typeof window.HTMLDialogElement.prototype.showModal === 'function'
        );
    }

    /**
     * @param {HTMLDialogElement} dialog
     * @param {PointerEvent} event
     * @returns {boolean}
     */
    function isOutside(dialog, event) {
        const rect = dialog.getBoundingClientRect();
        return (
            event.clientX < rect.left ||
            event.clientX > rect.right ||
            event.clientY < rect.top ||
            event.clientY > rect.bottom
        );
    }

    /**
     * Closes the dialog with a click outside of it: closedby="any" where supported, otherwise
     * a press and a release both outside the box of the dialog (not event.target === dialog,
     * which is also true on the padding of the dialog or at the end of a text selection).
     * @param {HTMLDialogElement} dialog
     */
    function enableDialogLightDismiss(dialog) {
        if (
            typeof window.HTMLDialogElement === 'function' &&
            'closedBy' in window.HTMLDialogElement.prototype
        ) {
            dialog.setAttribute('closedby', 'any');
            return;
        }

        let pressedOutside = false;
        dialog.addEventListener('pointerdown', function (event) {
            pressedOutside =
                event.target === dialog && isOutside(dialog, event);
        });
        dialog.addEventListener('pointerup', function (event) {
            if (
                pressedOutside &&
                event.target === dialog &&
                isOutside(dialog, event)
            ) {
                dialog.close();
            }
            pressedOutside = false;
        });
    }

    /**
     * @param {string} tag
     * @param {Object<string, string>} [attributes]
     * @param {string} [text]
     * @returns {HTMLElement}
     */
    function element(tag, attributes, text) {
        const node = document.createElement(tag);
        Object.entries(attributes || {}).forEach(function ([name, value]) {
            node.setAttribute(name, value);
        });
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * Alert dialog: a title, a message and its buttons (the first one gets the focus).
     * @param {{title: string, message: string}} options
     * @param {Array<{value: string, label: string, className: string}>} buttons
     * @returns {HTMLDialogElement}
     */
    function buildAlertDialog(options, buttons) {
        const titleId = uniqueId('app-dialog-title');
        const messageId = uniqueId('app-dialog-message');

        const dialog = /** @type {HTMLDialogElement} */ (
            element('dialog', {
                class: 'app-dialog app-dialog-alert',
                role: 'alertdialog',
                'aria-labelledby': titleId,
                'aria-describedby': messageId,
            })
        );
        const form = element('form', {
            method: 'dialog',
            class: 'modal-content',
        });

        const header = element('div', { class: 'modal-header' });
        header.appendChild(
            element('h2', { id: titleId, class: 'modal-title' }, options.title)
        );

        const body = element('div', { class: 'modal-body' });
        body.appendChild(element('p', { id: messageId }, options.message));

        const footer = element('div', { class: 'modal-footer' });
        buttons.forEach(function (button, index) {
            const node = element(
                'button',
                {
                    type: 'submit',
                    value: button.value,
                    class: button.className,
                },
                button.label
            );
            node.autofocus = index === 0;
            footer.appendChild(node);
        });

        form.append(header, body, footer);
        dialog.appendChild(form);
        return dialog;
    }

    /**
     * Shows the dialog, resolves with its return value once closed, then removes it.
     * @param {HTMLDialogElement} dialog
     * @returns {Promise<string>}
     */
    function showAndRemove(dialog) {
        enableDialogLightDismiss(dialog);
        document.body.appendChild(dialog);

        return new Promise(function (resolve) {
            dialog.addEventListener(
                'close',
                function () {
                    const value = dialog.returnValue;
                    dialog.returnValue = '';
                    dialog.remove();
                    resolve(value);
                },
                { once: true }
            );
            dialog.showModal();
        });
    }

    /**
     * Asks to confirm an action.
     *
     * @param {{message: string, title?: string, confirmLabel?: string, cancelLabel?: string,
     *          destructive?: boolean}} options confirmLabel names the action ("Delete the
     *          reviewer"), not "OK"
     * @returns {Promise<boolean>}
     */
    function confirmDialog(options) {
        const settings = {
            title: t('Confirmation'),
            confirmLabel: t('Confirmer'),
            cancelLabel: t('Annuler'),
            destructive: true,
            ...options,
            message: String(options.message),
        };

        if (!supportsModalDialog()) {
            return Promise.resolve(window.confirm(settings.message));
        }

        // The safe action comes first and gets the focus, never the confirmed one
        const dialog = buildAlertDialog(settings, [
            {
                value: 'cancel',
                label: settings.cancelLabel,
                className: 'btn btn-default',
            },
            {
                value: 'confirm',
                label: settings.confirmLabel,
                className: settings.destructive
                    ? 'btn btn-danger'
                    : 'btn btn-primary',
            },
        ]);
        dialog.classList.add('app-dialog-confirm');

        return showAndRemove(dialog).then(function (value) {
            return value === 'confirm';
        });
    }

    /**
     * Shows a message that must be read before going on.
     * @param {{message: string, title?: string, closeLabel?: string}} options
     * @returns {Promise<void>}
     */
    function alertDialog(options) {
        const settings = {
            title: t('Information'),
            closeLabel: t('OK'),
            ...options,
            message: String(options.message),
        };

        if (!supportsModalDialog()) {
            window.alert(settings.message);
            return Promise.resolve();
        }

        const dialog = buildAlertDialog(settings, [
            {
                value: 'close',
                label: settings.closeLabel,
                className: 'btn btn-primary',
            },
        ]);

        return showAndRemove(dialog).then(function () {
            return undefined;
        });
    }

    const api = {
        alertDialog,
        confirmDialog,
        enableDialogLightDismiss,
        supportsModalDialog,
    };

    window.alertDialog = alertDialog;
    window.confirmDialog = confirmDialog;
    window.enableDialogLightDismiss = enableDialogLightDismiss;
    window.supportsModalDialog = supportsModalDialog;

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})();
