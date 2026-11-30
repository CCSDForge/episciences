/**
 * Profile dialog: a link marked with data-profile-dialog opens the profile card in a modal <dialog>
 * instead of leaving the page.
 *
 * Progressive enhancement: the link keeps its href (the profile page). Without JavaScript, without
 * <dialog> support, with a modifier key or another button than the main one, the browser follows it.
 * Both URLs come from the server (href and data-profile-card), built by the router.
 *
 * Accessibility: showModal() makes the page inert, keeps the focus in the dialog and closes it with
 * Escape; the dialog is named by its heading, the loading and the errors are announced, and the focus
 * goes back to the link when the dialog closes.
 */
(function () {
    'use strict';

    /**
     * Looked up at each call: /js/translation.php may be loaded after this script
     * @param {string} text
     * @returns {string}
     */
    function translate(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    const DIALOG_ID = 'profile-dialog';
    /** Path of a profile card, possibly after a journal prefix (/<code>/user/card/uuid/<uuid>) */
    const CARD_PATH =
        /\/user\/card\/uuid\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    const TITLE_ID = 'profile-dialog-title';

    /** @type {{dialog: HTMLDialogElement|null, trigger: HTMLElement|null, controller: AbortController|null}} */
    const state = { dialog: null, trigger: null, controller: null };

    /**
     * @param {MouseEvent} event
     * @returns {boolean}
     */
    function isPlainClick(event) {
        return (
            !event.defaultPrevented &&
            event.button === 0 &&
            !event.metaKey &&
            !event.ctrlKey &&
            !event.shiftKey &&
            !event.altKey
        );
    }

    /**
     * Only a profile card of this site is loaded: a link injected in user content (page, comment)
     * cannot make the dialog insert HTML from elsewhere
     * @param {string|undefined} url
     * @returns {boolean}
     */
    function isCardUrl(url) {
        if (!url) {
            return false;
        }
        try {
            const parsed = new URL(url, window.location.href);
            return (
                parsed.origin === window.location.origin &&
                parsed.search === '' &&
                CARD_PATH.test(parsed.pathname)
            );
        } catch (e) {
            return false;
        }
    }

    /**
     * @returns {boolean}
     */
    function supportsDialog() {
        return (
            typeof window.HTMLDialogElement === 'function' &&
            typeof window.HTMLDialogElement.prototype.showModal === 'function'
        );
    }

    /**
     * @param {string} tag
     * @param {Object<string, string>} attributes
     * @param {string} [text]
     * @returns {HTMLElement}
     */
    function element(tag, attributes, text) {
        const node = document.createElement(tag);
        Object.keys(attributes).forEach(function (name) {
            node.setAttribute(name, attributes[name]);
        });
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * Same structure as the Bootstrap modals of the application (.modal-content, header, body): the
     * dialog itself is only the frame, see sass/components/_profile-dialog.scss
     * @returns {HTMLDialogElement}
     */
    function buildDialog() {
        const dialog = /** @type {HTMLDialogElement} */ (
            element('dialog', {
                id: DIALOG_ID,
                class: 'profile-dialog',
                'aria-labelledby': TITLE_ID,
            })
        );

        const content = element('div', { class: 'modal-content' });

        const header = element('div', { class: 'modal-header' });
        const close = element('button', {
            type: 'button',
            class: 'close',
            'data-profile-dialog-close': '',
            'aria-label': translate('Fermer'),
        });
        close.appendChild(element('span', { 'aria-hidden': 'true' }, '×'));
        header.appendChild(close);
        header.appendChild(
            element('h2', { id: TITLE_ID, class: 'modal-title' })
        );

        content.appendChild(header);
        // Loading announcement: outside the body, which stays aria-busy during the request
        content.appendChild(
            element('p', {
                class: 'sr-only profile-dialog-status',
                role: 'status',
            })
        );
        content.appendChild(
            element('div', {
                class: 'modal-body profile-dialog-body',
                'aria-live': 'polite',
            })
        );
        dialog.appendChild(content);

        close.addEventListener('click', function () {
            dialog.close();
        });
        // A click on the backdrop reaches the dialog itself
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });
        dialog.addEventListener('close', onClose);

        document.body.appendChild(dialog);
        return dialog;
    }

    function onClose() {
        // The close event is queued: the dialog may have been opened again before it runs, the
        // request and the trigger then belong to the new opening
        if (state.dialog && state.dialog.open) {
            return;
        }
        if (state.controller) {
            state.controller.abort();
            state.controller = null;
        }
        const trigger = state.trigger;
        state.trigger = null;
        if (trigger && trigger.isConnected) {
            trigger.focus();
        }
    }

    /**
     * @param {HTMLDialogElement} dialog
     * @returns {{title: HTMLElement, body: HTMLElement, status: HTMLElement}}
     */
    function parts(dialog) {
        return {
            title: dialog.querySelector('#' + TITLE_ID),
            body: dialog.querySelector('.profile-dialog-body'),
            status: dialog.querySelector('.profile-dialog-status'),
        };
    }

    /**
     * A live region only announces the changes made while it is rendered: the text is set in a
     * later task, once showModal() has displayed the dialog
     * @param {HTMLDialogElement} dialog
     * @param {AbortSignal} signal
     */
    function announceLoading(dialog, signal) {
        window.setTimeout(function () {
            const { body, status } = parts(dialog);
            if (!signal.aborted && body.getAttribute('aria-busy') === 'true') {
                status.textContent = translate('Chargement…');
            }
        }, 0);
    }

    /**
     * Put the card in the dialog: its heading becomes the title of the dialog, scripts are dropped
     * (the fragment never holds any, see user/profile_card.phtml)
     * @param {HTMLDialogElement} dialog
     * @param {string} html
     */
    function showCard(dialog, html) {
        const { title, body } = parts(dialog);
        const template = document.createElement('template');
        template.innerHTML = html;
        template.content.querySelectorAll('script').forEach(function (script) {
            script.remove();
        });

        const heading = template.content.querySelector(
            '[data-profile-card-title]'
        );
        if (heading) {
            title.textContent = heading.textContent.trim();
            heading.remove();
        }

        body.replaceChildren(template.content);
    }

    /**
     * Same message whatever the cause: unknown account, refused profile or network error
     * @param {HTMLDialogElement} dialog
     */
    function showError(dialog) {
        const { title, body } = parts(dialog);
        title.textContent = translate('Profil indisponible');
        body.replaceChildren(
            element(
                'p',
                { class: 'text-danger' },
                translate(
                    "Ce profil n'existe pas ou vous n'avez pas l'autorisation de le consulter."
                )
            )
        );
    }

    /**
     * @param {HTMLDialogElement} dialog
     * @param {string} url
     * @param {AbortSignal} signal
     * @returns {Promise<void>}
     */
    function load(dialog, url, signal) {
        const { body, status } = parts(dialog);
        body.setAttribute('aria-busy', 'true');

        return fetch(url, {
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'text/html',
            },
            signal: signal,
        })
            .then(function (response) {
                const type = response.headers.get('Content-Type') || '';
                if (!response.ok || type.indexOf('text/html') === -1) {
                    throw new Error('Profile card unavailable');
                }
                return response.text();
            })
            .then(function (html) {
                if (!signal.aborted) {
                    showCard(dialog, html);
                }
            })
            .catch(function () {
                if (!signal.aborted) {
                    showError(dialog);
                }
            })
            .finally(function () {
                if (!signal.aborted) {
                    status.textContent = '';
                    body.removeAttribute('aria-busy');
                }
            });
    }

    /**
     * @param {HTMLAnchorElement} link
     * @returns {Promise<void>}
     */
    function open(link) {
        // Built again if the page replaced it (e.g. a part of the page reloaded in AJAX)
        if (!state.dialog || !state.dialog.isConnected) {
            state.dialog = buildDialog();
        }
        const dialog = state.dialog;
        const { title, body, status } = parts(dialog);

        if (state.controller) {
            state.controller.abort();
        }
        state.controller = new AbortController();
        const signal = state.controller.signal;

        title.textContent = translate('Profil');
        status.textContent = '';
        // Visual only: the status region announces the loading
        body.replaceChildren(
            element('p', { 'aria-hidden': 'true' }, translate('Chargement…'))
        );

        if (!dialog.open) {
            state.trigger = link;
            dialog.showModal();
        }

        const loading = load(dialog, link.dataset.profileCard, signal);
        announceLoading(dialog, signal);
        return loading;
    }

    /**
     * @param {MouseEvent} event
     */
    function onClick(event) {
        const link =
            event.target instanceof Element
                ? event.target.closest('a[data-profile-dialog]')
                : null;

        if (
            !link ||
            !isCardUrl(link.dataset.profileCard) ||
            !isPlainClick(event) ||
            !supportsDialog()
        ) {
            return;
        }

        event.preventDefault();
        open(link);
    }

    function init() {
        document.addEventListener('click', onClick);
    }

    const api = { init, open, isPlainClick, isCardUrl };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else {
        init();
        window.EpisciencesProfileDialog = api;
    }
})();
