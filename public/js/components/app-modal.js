/**
 * Shared modal of the application (#modal-box), a native <dialog>, loaded on every page by the
 * layout (after public/js/components/dialog.js, before public/js/functions.js). Replaces the
 * Bootstrap modal of openModal().
 *
 * Opening:
 *   - a link <a class="modal-opener" href="..." title="..."> opens its URL in the modal; its
 *     data-* attributes are the parameters: data-width (CSS length), data-hidesubmit,
 *     data-callback / data-init / data-onclose (names given to registerModalCallback());
 *   - openModal(url, title, params, source) from a script. Without URL, the modal shows the
 *     content already in #modal-box (frame printed by partials/modal.phtml).
 *
 * Content loaded from a URL: the response is inserted without running its scripts nor its
 * inline event handlers. A view declares the code it needs with data-js-init="name [name...]",
 * its data in data-js-init-data (JSON). The names are an allowlist (JS_INITIALIZERS below, or
 * registerJsInitializer() from a script of the page): content cannot load another script nor
 * set another global variable. The same declarations run on page load (initJsComponents()).
 *
 * The "Valider" button (#submit-modal) runs, in this order: the data-callback of the opener,
 * the handler of the content (setModalSubmitHandler()), or submits the form of the content.
 *
 * Closing: closeModal(), the close button, "Fermer" or Escape. Content may keep the modal open:
 * listen to the cancelable "modal:beforeclose" event of the dialog and call preventDefault().
 * The dialog fires "close" once closed and "modal:loaded" once a content is shown.
 *
 * Accessibility: showModal() makes the page inert, keeps the focus in the dialog, and gives it
 * back to the opener on close; the dialog is named by its title; the loading is announced and a
 * loading error is shown in the dialog with a "Réessayer" button. No light dismiss: a click
 * outside of a form must not lose what was typed.
 */
(function () {
    'use strict';

    const MODAL_ID = 'modal-box';
    const TITLE_ID = 'modal-title';
    const SUBMIT_ID = 'submit-modal';
    const CSS_LENGTH = /^\d+(\.\d+)?(%|px|em|rem|vw)$/;

    /** Version query of this script (?_=v...), added to the scripts loaded on demand */
    const VERSION_QUERY = (function () {
        const script = document.currentScript;
        try {
            return script
                ? new URL(script.src, window.location.href).search
                : '';
        } catch (e) {
            return '';
        }
    })();

    /**
     * Code of the views, by name (data-js-init). globals: keys of data-js-init-data copied to
     * window, read by the scripts; scripts: loaded in order, run again for each content when
     * reload is true (scripts binding the content when they run); before / after: run before
     * loading the scripts / once they ran.
     * @type {Map<string, {globals?: string[], scripts?: string[], reload?: boolean,
     *        before?: function(HTMLElement, Object): void, after?: function(HTMLElement, Object): void}>}
     */
    const JS_INITIALIZERS = new Map([
        [
            'mail-send',
            {
                globals: ['sender', 'recipient', 'in_modal'],
                before: () => window.__initMCE('.tinymce'),
                scripts: ['/js/administratemail/send.js'],
                reload: true,
            },
        ],
        [
            'upload-widgets',
            {
                scripts: ['/js/library/es.filepond.js'],
                after: root => window.initUploadWidgets(root),
            },
        ],
        [
            'update-deadline',
            {
                globals: [
                    'available_languages',
                    'reviewer',
                    'review',
                    'paper',
                    'editor',
                ],
                scripts: ['/js/administratepaper/updatedeadline-modal.js'],
                reload: true,
            },
        ],
        [
            'accept-invitation',
            {
                scripts: ['/js/administratepaper/accept-invitation-modal.js'],
                reload: true,
            },
        ],
        [
            'reviewer-removal',
            {
                globals: [
                    'isUninvited',
                    'available_languages',
                    'reviewer',
                    'review',
                    'paper',
                    'editor',
                ],
                scripts: ['/js/administratepaper/reviewer-removal-modal.js'],
                reload: true,
            },
        ],
        [
            'reassign-editor',
            {
                globals: [
                    'available_languages',
                    'review',
                    'paper',
                    'template',
                    'editors',
                ],
                scripts: ['/js/administratepaper/reassign-editor.js'],
                reload: true,
            },
        ],
        [
            'publication-process',
            {
                scripts: ['/js/paper/abandon_continue_publication_process.js'],
                after: (root, data) => window.initPublicationProcessModal(data),
            },
        ],
        [
            'answer-request',
            {
                scripts: [
                    '/js/paper/answerrequest.js',
                    '/js/common/visualDeleteFile.js',
                ],
                reload: true,
            },
        ],
        [
            'new-version',
            {
                // checklist.js first: functions.js uses its functions
                scripts: [
                    '/js/submit/checklist.js',
                    '/js/submit/functions.js',
                    '/js/common/visualDeleteFile.js',
                ],
                reload: true,
            },
        ],
        [
            'modal-submit-enabled',
            { after: () => window.enableModalSubmitButton() },
        ],
    ]);

    /** @type {Map<string, function(HTMLElement|undefined): void>} */
    const callbacks = new Map();

    const state = {
        /** @type {AbortController|null} */
        controller: null,
        /** @type {function(MouseEvent): void|null} */
        submitHandler: null,
        /** @type {{callback?: string, onclose?: string}} */
        params: {},
        /** @type {HTMLElement|undefined} */
        sourceTarget: undefined,
        /** @type {MutationObserver|null} */
        editorObserver: null,
        /** @type {HTMLDialogElement|null} */
        editorObserverTarget: null,
    };

    /**
     * @param {string} text
     * @returns {string}
     */
    function t(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    /**
     * @param {string} tag
     * @param {Object<string, string>} [attributes]
     * @param {string} [text]
     * @returns {HTMLElement}
     */
    function element(tag, attributes, text) {
        const node = document.createElement(tag);
        Object.entries(attributes || {}).forEach(([name, value]) =>
            node.setAttribute(name, value)
        );
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    // ---------------------------------------------------------------------------------------
    // Registries
    // ---------------------------------------------------------------------------------------

    /**
     * Function run by name from the data-callback, data-init or data-onclose of an opener.
     * @param {string} name
     * @param {function(HTMLElement|undefined): void} callback receives the clicked opener
     */
    function registerModalCallback(name, callback) {
        callbacks.set(name, callback);
    }

    /**
     * Code run for each element declaring data-js-init="name" (scripts of the page).
     * @param {string} name
     * @param {function(HTMLElement, Object): void} init receives the element and its data
     */
    function registerJsInitializer(name, init) {
        JS_INITIALIZERS.set(name, { after: init });
    }

    /**
     * @param {HTMLElement} root
     * @returns {Object}
     */
    function readInitData(root) {
        const json = root.getAttribute('data-js-init-data');
        if (!json) {
            return {};
        }
        try {
            const data = JSON.parse(json);
            return data !== null && typeof data === 'object' ? data : {};
        } catch (e) {
            console.error('Invalid data-js-init-data', e);
            return {};
        }
    }

    /**
     * @param {string} path
     * @returns {string}
     */
    function versioned(path) {
        return path + VERSION_QUERY;
    }

    /**
     * @param {string} name
     * @param {HTMLElement} root
     * @returns {Promise<void>}
     */
    async function runInitializer(name, root) {
        const initializer = JS_INITIALIZERS.get(name);
        if (!initializer) {
            console.warn('Unknown data-js-init:', name);
            return;
        }
        const data = readInitData(root);

        (initializer.globals || []).forEach(key => {
            window[key] = key in data ? data[key] : null;
        });
        if (initializer.before) {
            initializer.before(root, data);
        }
        if (initializer.scripts) {
            await window.loadScripts(initializer.scripts.map(versioned), {
                reload: Boolean(initializer.reload),
            });
        }
        if (initializer.after) {
            initializer.after(root, data);
        }
    }

    /**
     * Runs the code declared by the elements of root (data-js-init), once per element.
     * @param {ParentNode} root
     * @returns {Promise<void>}
     */
    async function initJsComponents(root) {
        const elements = Array.from(
            root.querySelectorAll('[data-js-init]:not([data-js-initialized])')
        );
        for (const node of elements) {
            node.setAttribute('data-js-initialized', '');
            const names = node
                .getAttribute('data-js-init')
                .split(/\s+/)
                .filter(Boolean);
            for (const name of names) {
                try {
                    await runInitializer(name, node);
                } catch (error) {
                    console.error('data-js-init "' + name + '" failed', error);
                }
            }
        }
    }

    // ---------------------------------------------------------------------------------------
    // Frame
    // ---------------------------------------------------------------------------------------

    /**
     * Same structure as partials/modal.phtml.
     * @returns {HTMLDialogElement}
     */
    function buildModal() {
        const dialog = /** @type {HTMLDialogElement} */ (
            element('dialog', {
                id: MODAL_ID,
                class: 'app-dialog app-modal',
                'aria-labelledby': TITLE_ID,
            })
        );
        const content = element('div', { class: 'modal-content' });

        const header = element('div', { class: 'modal-header' });
        const close = element('button', {
            type: 'button',
            class: 'close',
            'data-modal-close': '',
            'aria-label': t('Fermer'),
        });
        close.appendChild(element('span', { 'aria-hidden': 'true' }, '×'));
        header.append(
            close,
            element('h2', { id: TITLE_ID, class: 'modal-title' })
        );

        const footer = element('div', { class: 'modal-footer' });
        footer.append(
            element(
                'button',
                {
                    type: 'button',
                    class: 'btn btn-default',
                    'data-modal-close': '',
                },
                t('Fermer')
            ),
            element(
                'button',
                { type: 'button', class: 'btn btn-primary', id: SUBMIT_ID },
                t('Valider')
            )
        );

        content.append(
            header,
            element('p', { class: 'sr-only app-modal-status', role: 'status' }),
            element('div', { class: 'modal-body' }),
            footer
        );
        dialog.appendChild(content);
        document.body.appendChild(dialog);
        return dialog;
    }

    /**
     * Binds the frame once (built here, or printed by partials/modal.phtml).
     * @param {HTMLDialogElement} dialog
     */
    function bindModal(dialog) {
        if (dialog.hasAttribute('data-modal-bound')) {
            return;
        }
        dialog.setAttribute('data-modal-bound', '');

        dialog.addEventListener('click', event => {
            const target =
                event.target instanceof Element ? event.target : null;
            if (!target) {
                return;
            }
            if (target.closest('[data-modal-close]')) {
                closeModal();
            } else if (target.closest('#' + SUBMIT_ID)) {
                onSubmit(event);
            }
        });
        // Escape: the content may keep the modal open
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            closeModal();
        });
        dialog.addEventListener('close', onClose);
    }

    /**
     * The shared modal, built when the page has none.
     * @returns {HTMLDialogElement}
     */
    function getModal() {
        let dialog = document.getElementById(MODAL_ID);
        if (!(dialog instanceof HTMLDialogElement)) {
            dialog = buildModal();
        }
        bindModal(dialog);
        return dialog;
    }

    /**
     * @param {HTMLDialogElement} dialog
     */
    function parts(dialog) {
        return {
            title: dialog.querySelector('.modal-title'),
            status: dialog.querySelector('.app-modal-status'),
            body: dialog.querySelector('.modal-body'),
            footer: dialog.querySelector('.modal-footer'),
            submit: dialog.querySelector('#' + SUBMIT_ID),
        };
    }

    // ---------------------------------------------------------------------------------------
    // TinyMCE in a modal dialog
    // ---------------------------------------------------------------------------------------

    /**
     * Everything outside of a modal dialog is inert, and TinyMCE adds the container of its own
     * dialogs (link, image, source code) to <body>: while the modal is open, that container is
     * moved into it. Its menus are rendered next to the editor (ui_mode: split, see __initMCE()).
     * @param {HTMLDialogElement} dialog
     */
    function keepEditorDialogsInModal(dialog) {
        if (typeof MutationObserver !== 'function') {
            return;
        }
        if (state.editorObserver) {
            if (state.editorObserverTarget === dialog) {
                return;
            }
            // The page replaced the frame: observe for the new one
            state.editorObserver.disconnect();
        }
        state.editorObserverTarget = dialog;
        state.editorObserver = new MutationObserver(mutations => {
            mutations.forEach(mutation =>
                mutation.addedNodes.forEach(node => {
                    if (
                        node instanceof HTMLElement &&
                        node.classList.contains('tox-tinymce-aux')
                    ) {
                        dialog.appendChild(node);
                    }
                })
            );
        });
        state.editorObserver.observe(document.body, { childList: true });
    }

    /**
     * Editors of a content that is replaced or closed: a new editor on a textarea with the same id
     * would lose its formatting otherwise.
     * @param {HTMLElement} body
     */
    function removeEditors(body) {
        if (typeof window.tinymce === 'undefined' || !window.tinymce.get) {
            return;
        }
        body.querySelectorAll('textarea[id]').forEach(textarea => {
            const editor = window.tinymce.get(textarea.id);
            if (editor) {
                editor.remove();
            }
        });
    }

    // ---------------------------------------------------------------------------------------
    // Content
    // ---------------------------------------------------------------------------------------

    /**
     * Parsed content without its scripts and inline event handlers.
     * @param {string} html
     * @returns {DocumentFragment}
     */
    function parseContent(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        template.content
            .querySelectorAll('script')
            .forEach(script => script.remove());
        template.content.querySelectorAll('*').forEach(node => {
            Array.from(node.attributes).forEach(attribute => {
                if (/^on/i.test(attribute.name)) {
                    node.removeAttribute(attribute.name);
                }
            });
        });
        return template.content;
    }

    /**
     * Shows a content in the modal and runs the code it declares.
     * @param {HTMLDialogElement} dialog
     * @param {string} html
     * @returns {Promise<void>}
     */
    async function showContent(dialog, html) {
        const { body } = parts(dialog);
        removeEditors(body);
        body.replaceChildren(parseContent(html));
        await initJsComponents(body);
        dialog.dispatchEvent(new CustomEvent('modal:loaded'));
    }

    /**
     * @param {HTMLDialogElement} dialog
     * @param {string} url
     * @param {number} status HTTP status, 0 for a network error
     */
    function showLoadingError(dialog, url, status) {
        const { body, submit } = parts(dialog);
        const retry = element(
            'button',
            { type: 'button', class: 'btn btn-default' },
            t('Réessayer')
        );
        retry.addEventListener('click', () => load(dialog, url));

        const refused = status === 403 || status === 404;
        const alert = element(
            'div',
            { class: 'alert alert-danger', role: 'alert' },
            t(
                refused
                    ? "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
                    : "Ce contenu n'a pas pu être chargé."
            )
        );
        body.replaceChildren(alert, retry);
        if (submit) {
            submit.hidden = true;
        }
    }

    /**
     * Request of the content: POST of the query parameters and ajax=true, as before
     * (the actions read the route parameters and the "ajax" flag).
     * @param {string} url
     * @returns {{path: string, body: URLSearchParams}}
     */
    function contentRequest(url) {
        const parsed = new URL(url, window.location.href);
        const body = new URLSearchParams(parsed.search);
        body.set('ajax', 'true');
        return { path: parsed.pathname, body };
    }

    /**
     * @param {HTMLDialogElement} dialog
     * @param {string} url
     * @returns {Promise<void>}
     */
    async function load(dialog, url) {
        const { body, status } = parts(dialog);
        if (state.controller) {
            state.controller.abort();
        }
        const controller = new AbortController();
        state.controller = controller;

        removeEditors(body);
        // Visual only: the status region announces the loading
        body.replaceChildren(
            element('p', { 'aria-hidden': 'true' }, t('Chargement…'))
        );
        window.setTimeout(() => {
            if (!controller.signal.aborted && state.controller === controller) {
                status.textContent = t('Chargement…');
            }
        }, 0);

        try {
            const request = contentRequest(url);
            const response = await window.apiFetch(request.path, {
                method: 'POST',
                body: request.body,
                signal: controller.signal,
            });
            const html = await response.text();
            if (!controller.signal.aborted) {
                await showContent(dialog, html);
            }
        } catch (error) {
            if (!controller.signal.aborted) {
                showLoadingError(
                    dialog,
                    url,
                    error && error.status ? error.status : 0
                );
            }
        } finally {
            if (state.controller === controller) {
                state.controller = null;
                status.textContent = '';
            }
        }
    }

    // ---------------------------------------------------------------------------------------
    // Buttons and closing
    // ---------------------------------------------------------------------------------------

    /**
     * The submit handler of the current content (#submit-modal), until the modal is opened again.
     * @param {function(MouseEvent): void|null} handler
     */
    function setModalSubmitHandler(handler) {
        state.submitHandler = typeof handler === 'function' ? handler : null;
    }

    /**
     * Runs a registered callback by name.
     * @param {string|undefined} name
     * @returns {boolean} false when there is none of this name
     */
    function runCallback(name) {
        if (!name) {
            return false;
        }
        const callback = callbacks.get(name);
        if (!callback) {
            console.warn('Unknown modal callback:', name);
            return false;
        }
        callback(state.sourceTarget);
        return true;
    }

    /**
     * @param {MouseEvent} event
     */
    function onSubmit(event) {
        if (state.params.callback) {
            runCallback(state.params.callback);
            return;
        }
        if (state.submitHandler) {
            state.submitHandler(event);
            return;
        }
        const { body } = parts(getModal());
        const form = body.querySelector('form');
        if (form && form.dataset.submission !== 'false') {
            if (!form.checkValidity()) {
                form.reportValidity();
                return;
            }
            form.requestSubmit();
        }
        closeModal();
    }

    /**
     * Closes the modal, unless its content keeps it open (cancelable "modal:beforeclose").
     * @returns {boolean} true when the modal is closed
     */
    function closeModal() {
        const dialog = document.getElementById(MODAL_ID);
        if (!(dialog instanceof HTMLDialogElement) || !dialog.open) {
            return true;
        }
        const allowed = dialog.dispatchEvent(
            new CustomEvent('modal:beforeclose', { cancelable: true })
        );
        if (allowed) {
            dialog.close();
        }
        return allowed;
    }

    function onClose() {
        const dialog = getModal();
        if (dialog.open) {
            return;
        }
        if (state.controller) {
            state.controller.abort();
            state.controller = null;
        }
        if (state.editorObserver) {
            state.editorObserver.disconnect();
            state.editorObserver = null;
        }
        const onclose = state.params.onclose;
        state.params = {};
        state.submitHandler = null;
        runCallback(onclose);
    }

    // ---------------------------------------------------------------------------------------
    // Opening
    // ---------------------------------------------------------------------------------------

    /**
     * @param {HTMLDialogElement} dialog
     * @param {Object} params
     */
    function applyParams(dialog, params) {
        const width = typeof params.width === 'string' ? params.width : '';
        dialog.style.width = CSS_LENGTH.test(width)
            ? 'min(' + width + ', calc(100vw - 20px))'
            : '';

        const { submit } = parts(dialog);
        if (submit) {
            const hidden =
                params.hidesubmit === true || params.hidesubmit === 'true';
            submit.hidden = hidden;
            submit.disabled = false;
        }
    }

    /**
     * Opens the shared modal.
     * @param {string|undefined} url content to load (same origin only); none: the content of the frame
     * @param {string} title
     * @param {{width?: string, hidesubmit?: boolean|string, callback?: string, init?: string,
     *          onclose?: string}} [params]
     * @param {Event} [source] event of the opener
     * @returns {HTMLDialogElement|false}
     */
    function openModal(url, title, params = {}, source = undefined) {
        if (url && !isSameOrigin(url)) {
            console.warn(
                'Refused to load a modal content of another origin:',
                url
            );
            return false;
        }
        const dialog = getModal();
        state.params = {
            callback:
                typeof params.callback === 'string'
                    ? params.callback
                    : undefined,
            onclose:
                typeof params.onclose === 'string' ? params.onclose : undefined,
        };
        state.submitHandler = null;
        state.sourceTarget = source ? source.target : undefined;

        applyParams(dialog, params);
        parts(dialog).title.textContent = title || '';

        if (!dialog.open) {
            dialog.showModal();
        }
        keepEditorDialogsInModal(dialog);

        if (url) {
            load(dialog, url).then(() => {
                if (typeof params.init === 'string') {
                    runCallback(params.init);
                }
            });
        } else if (typeof params.init === 'string') {
            runCallback(params.init);
        }
        return dialog;
    }

    /**
     * @param {string} url
     * @returns {boolean}
     */
    function isSameOrigin(url) {
        try {
            return (
                new URL(url, window.location.href).origin ===
                window.location.origin
            );
        } catch (e) {
            return false;
        }
    }

    /**
     * @param {MouseEvent} event
     */
    function onOpenerClick(event) {
        const link =
            event.target instanceof Element
                ? event.target.closest('a.modal-opener')
                : null;
        if (!link || event.defaultPrevented) {
            return;
        }
        event.preventDefault();
        // Bootstrap popovers of the page (e.g. a context menu holding the opener)
        if (
            typeof window.$ === 'function' &&
            window.$.fn &&
            typeof window.$.fn.popover === 'function'
        ) {
            window.$('.popover-link').popover('destroy');
        }
        openModal(
            link.getAttribute('href'),
            link.getAttribute('title') || '',
            { ...link.dataset },
            event
        );
    }

    function init() {
        document.addEventListener('click', onOpenerClick);
        const run = () => initJsComponents(document);
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', run);
        } else {
            run();
        }
    }

    const api = {
        openModal,
        closeModal,
        getModal,
        setModalSubmitHandler,
        registerModalCallback,
        registerJsInitializer,
        initJsComponents,
        parseContent,
        init,
    };

    Object.assign(window, {
        openModal,
        closeModal,
        getModal,
        setModalSubmitHandler,
        registerModalCallback,
        registerJsInitializer,
        initJsComponents,
    });

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else {
        init();
    }
})();
