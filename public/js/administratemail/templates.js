/**
 * Pages of the mail templates: search, filters and edition (modal) on both, return to the default
 * template and variants on the list.
 */

const RETURN_STORAGE_KEY = 'mailTemplates.return';
const STATUS_DELAY_MS = 500;

/**
 * Text without case, accents nor typographic apostrophes
 * @param {string} text
 * @returns {string}
 */
function normalizeText(text) {
    return stripAccents(text).replace(/[’‘ʼ]/g, "'").toLowerCase();
}

/**
 * @param {{text: string, audiences: string[], custom: boolean}} item its text is already normalized
 * @param {{q: string, recipient: string, custom: boolean}} filters
 * @returns {boolean}
 */
function matchesFilters(item, filters) {
    const words = normalizeText(filters.q).split(/\s+/).filter(Boolean);

    return (
        words.every(word => item.text.includes(word)) &&
        (!filters.recipient || item.audiences.includes(filters.recipient)) &&
        (!filters.custom || item.custom)
    );
}

/**
 * @param {string} search query string of a URL
 * @returns {{q: string, recipient: string, custom: boolean}}
 */
function readFilters(search) {
    const params = new URLSearchParams(search);

    return {
        q: params.get('q') || '',
        recipient: params.get('recipient') || '',
        custom: params.get('custom') === '1',
    };
}

/**
 * @param {{q: string, recipient: string, custom: boolean}} filters
 * @returns {string} query string, empty without filters
 */
function writeFilters(filters) {
    const params = new URLSearchParams();

    if (filters.q.trim()) {
        params.set('q', filters.q.trim());
    }
    if (filters.recipient) {
        params.set('recipient', filters.recipient);
    }
    if (filters.custom) {
        params.set('custom', '1');
    }

    const search = params.toString();
    return search ? `?${search}` : '';
}

/**
 * Keep the filters and the template for the page displayed after the form is sent
 * @param {string} key template key
 */
function rememberReturn(key) {
    try {
        sessionStorage.setItem(
            RETURN_STORAGE_KEY,
            JSON.stringify({ search: window.location.search, key })
        );
    } catch (e) {
        // Storage not available: the page is displayed without filters
    }
}

/**
 * @returns {{search: string, key: string}|null} read once
 */
function takeReturn() {
    try {
        const stored = sessionStorage.getItem(RETURN_STORAGE_KEY);
        sessionStorage.removeItem(RETURN_STORAGE_KEY);
        return stored ? JSON.parse(stored) : null;
    } catch (e) {
        return null;
    }
}

/**
 * Point out the tags matching the search
 * @param {{element: HTMLElement, text: string}[]} tags
 * @param {string} q
 */
function markTags(tags, q) {
    const isSearching = q.trim() !== '';

    tags.forEach(({ element, text }) => {
        element.classList.toggle(
            'is-match',
            isSearching &&
                matchesFilters({ text }, { q, recipient: '', custom: false })
        );
    });
}

/**
 * @param {HTMLElement} container
 * @param {string} key template key
 * @returns {HTMLElement|undefined}
 */
function findRow(container, key) {
    return Array.from(container.querySelectorAll('.mail-template')).find(
        element => element.dataset.key === key
    );
}

/**
 * Search and filters of the list
 * @param {HTMLElement} container
 * @param {string} search filters to start with, as a query string
 */
function initFilters(container, search) {
    const form = container.querySelector('#templates-filters');
    const { q, recipient, custom } = form.elements;
    const clear = form.querySelector('[type="reset"]');
    const count = container.querySelector('#templates-count');
    const status = container.querySelector('#templates-status');
    const empty = container.querySelector('#templates-empty');
    const rows = Array.from(
        container.querySelectorAll('.mail-template'),
        element => ({
            element,
            text: normalizeText(element.dataset.search),
            audiences: element.dataset.audiences.split(' '),
            custom: element.dataset.custom === '1',
            tags: Array.from(
                element.querySelectorAll('.mail-template-tag'),
                tag => ({
                    element: tag,
                    text: normalizeText(tag.textContent),
                })
            ),
        })
    );
    const categories = Array.from(
        container.querySelectorAll('.mail-templates-category'),
        section => ({
            section,
            link: container.querySelector(
                `.mail-templates-nav a[href="#${section.id}"]`
            ),
        })
    );
    const links = container.querySelectorAll('a[data-keep-filters]');
    let statusTimer;

    /**
     * @param {string} hash fragment kept in the URL
     */
    function update(hash = '') {
        const filters = {
            q: q.value,
            recipient: recipient.value,
            custom: custom.checked,
        };
        let shown = 0;

        rows.forEach(row => {
            const isShown = matchesFilters(row, filters);
            row.element.hidden = !isShown;
            shown += isShown ? 1 : 0;
            markTags(row.tags, filters.q);
        });

        categories.forEach(({ section, link }) => {
            const inCategory = section.querySelectorAll(
                '.mail-template:not([hidden])'
            ).length;
            section.hidden = inCategory === 0;
            link.parentElement.hidden = inCategory === 0;
            link.querySelector('.badge').textContent = String(inCategory);
        });

        empty.hidden = shown > 0;
        const search = writeFilters(filters);
        clear.hidden = search === '';
        count.textContent = translate(
            search ? '%shown% template(s) sur %total%' : '%total% template(s)'
        )
            .replace('%shown%', String(shown))
            .replace('%total%', String(rows.length));

        links.forEach(link => {
            link.search = search;
        });

        window.history.replaceState(
            window.history.state,
            '',
            window.location.pathname + search + hash
        );
    }

    // Announced once the user stops typing
    function announce() {
        clearTimeout(statusTimer);
        statusTimer = setTimeout(() => {
            status.textContent = empty.hidden
                ? count.textContent
                : empty.textContent;
        }, STATUS_DELAY_MS);
    }

    // The template asked by the URL is dropped: a reload would clear the filters to show it
    function onChange() {
        update();
        announce();
    }

    const initial = readFilters(search);
    q.value = initial.q;
    recipient.value = initial.recipient;
    if (recipient.selectedIndex === -1) {
        recipient.value = '';
    }
    custom.checked = initial.custom;

    form.addEventListener('input', onChange);
    form.addEventListener('submit', event => event.preventDefault());
    form.addEventListener('reset', () => {
        // The fields are emptied after the event
        setTimeout(() => {
            onChange();
            q.focus();
        });
    });

    form.hidden = false;
    update(window.location.hash);

    // Template asked by the URL: shown even if the filters of the other page leave it out here
    const target = findRow(container, window.location.hash.slice(1));

    if (target) {
        if (target.hidden) {
            // Not form.reset(): its handler moves the focus to the search field
            q.value = '';
            recipient.value = '';
            custom.checked = false;
            update(window.location.hash);
        }
        target.scrollIntoView();
    }
}

/**
 * Edition in the modal shared by the application (functions.js)
 * @param {HTMLElement} container
 */
function initEdition(container) {
    let opener = null;

    container.addEventListener('click', event => {
        const button = event.target.closest('[data-edit-url]');

        if (button) {
            opener = button;
            openModal(
                button.dataset.editUrl,
                button.getAttribute('aria-label'),
                {},
                event
            );
        }
    });

    // Bootstrap 3 modal events, and the submit triggered by functions.js, only reach jQuery handlers
    $(document)
        .on('hidden.bs.modal', '#modal-box', () => opener?.focus())
        .on('submit', '#modal-box form', ({ target }) => {
            if (opener) {
                rememberReturn(opener.closest('.mail-template').dataset.key);

                // Back to this page once saved
                const url = new URL(
                    target.getAttribute('action'),
                    window.location.origin
                );
                url.searchParams.set('page', container.dataset.page);
                target.setAttribute('action', url.pathname + url.search);
            }
        });
}

/**
 * Return to the default template or deletion of a variant, after confirmation
 * @param {HTMLElement} container
 */
function initRevert(container) {
    container.addEventListener('submit', event => {
        const form = event.target.closest('form.delete-template-form');

        if (!form) {
            return;
        }

        event.preventDefault();

        // bootbox reads a string as HTML: the name goes through a text node
        const message = document.createElement('p');
        message.textContent = translate(
            form.dataset.variant === '1'
                ? 'Supprimer la variante « %name% » ? Ses textes seront supprimés dans toutes les langues.'
                : 'Rétablir le template par défaut « %name% » ? Votre version personnalisée sera supprimée dans toutes les langues.'
        ).replace('%name%', () => form.dataset.name);

        bootbox.setDefaults({ locale: locale });
        bootbox.confirm(message, result => {
            if (result) {
                rememberReturn(form.closest('.mail-template').dataset.key);
                form.submit();
            }
        });
    });
}

function initTemplates() {
    const container = document.getElementById('templates');

    if (!container) {
        return;
    }

    const previous = takeReturn();

    initFilters(container, window.location.search || previous?.search || '');
    initEdition(container);
    initRevert(container);

    if (previous) {
        const row = findRow(container, previous.key);

        if (row && !row.hidden) {
            // Not the button adding a variant
            row.querySelector('[data-edit-url*="/edittemplate"]')?.focus();
            row.scrollIntoView({ block: 'center' });
        } else {
            // Left out by the filters, e.g. no longer customised after a revert
            container.querySelector('#templates-query').focus();
        }
    }
}

// The script may be loaded after the document has been parsed
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTemplates);
} else {
    initTemplates();
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        initTemplates,
        matchesFilters,
        normalizeText,
        readFilters,
        writeFilters,
    };
}
