/**
 * Text field with suggestions from a remote search, after the "editable combobox with list
 * autocomplete" pattern of the ARIA Authoring Practices.
 *
 * Expected HTML: an <input role="combobox"> controlling (aria-controls) a <ul role="listbox" hidden>.
 * The focus stays in the field: arrows move the active option, Enter chooses it, Escape closes the
 * list. What is typed can always be used as is (onManual), so the field works when the search is down.
 * Vanilla JS, no dependency.
 */

const SEARCH_COMBOBOX_DELAY = 300;
const SEARCH_COMBOBOX_MIN_LENGTH = 2;

/**
 * @param {object} options
 * @param {HTMLInputElement} options.input
 * @param {HTMLElement} options.listbox
 * @param {(query: string, signal: AbortSignal) => Promise<Array<{label: string}>>} options.search
 * @param {(item: object) => void} options.onSelect an option was chosen
 * @param {(text: string) => void} options.onManual Enter was pressed on the typed text
 * @param {(message: string) => void} options.announce tells a message to the users
 * @param {{results: string, noResult: string, unavailable: string}} options.messages
 * @returns {{close: () => void}}
 */
function createSearchCombobox(options) {
    const { input, listbox } = options;
    let items = [];
    let active = -1;
    let timer = null;
    let request = null;

    function setActive(index) {
        active = index;
        Array.from(listbox.children).forEach((option, position) => {
            option.setAttribute('aria-selected', String(position === index));
        });
        const option = listbox.children[index];
        if (option) {
            input.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView?.({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function cancelSearch() {
        clearTimeout(timer);
        request?.abort();
        request = null;
    }

    function close() {
        cancelSearch();
        items = [];
        listbox.replaceChildren();
        listbox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        setActive(-1);
    }

    function choose(index) {
        const item = items[index];
        close();
        input.value = '';
        options.onSelect(item);
    }

    function buildOption(item, index) {
        const option = document.createElement('li');
        option.id = `${listbox.id}-${index}`;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        option.textContent = item.label;
        // Keeps the focus in the field, so that it does not close the list before the click
        option.addEventListener('mousedown', event => event.preventDefault());
        option.addEventListener('click', () => choose(index));
        return option;
    }

    function show(found) {
        items = found;
        listbox.replaceChildren(...found.map(buildOption));
        listbox.hidden = found.length === 0;
        input.setAttribute('aria-expanded', String(found.length > 0));
        setActive(-1);
        options.announce(
            found.length === 0
                ? options.messages.noResult
                : options.messages.results.replace('%s', String(found.length))
        );
    }

    async function runSearch(query) {
        const controller = new AbortController();
        request = controller;
        try {
            const found = await options.search(query, controller.signal);
            if (request === controller) {
                show(found);
            }
        } catch (_error) {
            // A search replaced by another one is not a failure
            if (request === controller) {
                close();
                options.announce(options.messages.unavailable);
            }
        }
    }

    function onInput() {
        cancelSearch();
        const query = input.value.trim();
        if (query.length < SEARCH_COMBOBOX_MIN_LENGTH) {
            close();
            return;
        }
        timer = setTimeout(() => runSearch(query), SEARCH_COMBOBOX_DELAY);
    }

    function onEnter(event) {
        // Never submits the form
        event.preventDefault();
        if (active >= 0) {
            choose(active);
        } else {
            options.onManual(input.value.trim());
        }
    }

    function onArrow(event, step) {
        if (items.length === 0) {
            return;
        }
        event.preventDefault();
        const start = active < 0 && step < 0 ? 0 : active;
        setActive((start + step + items.length) % items.length);
    }

    const keys = {
        ArrowDown: event => onArrow(event, 1),
        ArrowUp: event => onArrow(event, -1),
        Enter: onEnter,
        Escape: close,
    };

    input.addEventListener('input', onInput);
    input.addEventListener('blur', close);
    input.addEventListener('keydown', event => {
        // Enter also validates the text of an input method (Japanese, Chinese...)
        if (!event.isComposing) {
            keys[event.key]?.(event);
        }
    });

    return { close };
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { createSearchCombobox, SEARCH_COMBOBOX_DELAY };
}
