/**
 * Reorderable list: drag and drop (SortableJS, assets/sortablejs.js) with a keyboard alternative
 * (WCAG 2.1.1 and 2.5.7).
 *
 * Each item gets "Move up" / "Move down" buttons named after the item. After a move by button,
 * the focus stays on the button used (or on the other button of the item when the item reached
 * an end of the list), and the new position is announced in the polite live region of
 * window.toast (assets/toast.js). The buttons at the ends of the list are aria-disabled, not
 * hidden, so that the layout stays stable. No drag animation under prefers-reduced-motion.
 *
 * The buttons are handled by delegation on the container: items added later (or cloned with
 * their buttons) work once refresh() is called.
 *
 * Usage:
 *   const list = initReorderableList(document.getElementById('papers'), {
 *       getItemName: item => item.dataset.title,
 *       onReorder: items => { ... },
 *   });
 *   list.refresh();          // after adding or removing items
 *   list.setDisabled(true);  // no reordering (e.g. a filtered table)
 */

const REORDER_CONTROLS_CLASS = 'reorder-controls';
const REORDER_UP_CLASS = 'reorder-move-up';
const REORDER_DOWN_CLASS = 'reorder-move-down';
// Drag handle icon, the same as on every reorderable list of the application
const REORDER_HANDLE_CLASS = 'reorder-handle';

/**
 * @param {string} key
 * @param {Object<string, string|number>} [values] replacements of the %key% placeholders
 * @returns {string}
 */
function reorderText(key, values = {}) {
    const text = typeof translate === 'function' ? translate(key) : key;

    return Object.keys(values).reduce(
        (result, name) =>
            result.split('%' + name + '%').join(String(values[name])),
        text
    );
}

/**
 * @returns {boolean}
 */
function prefersReducedMotion() {
    return (
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

/**
 * @param {string} className
 * @param {string} icon glyphicon name
 * @returns {HTMLButtonElement}
 */
function createMoveButton(className, icon) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default btn-xs ' + className;

    const glyph = document.createElement('span');
    glyph.className = 'glyphicon glyphicon-' + icon;
    glyph.setAttribute('aria-hidden', 'true');
    button.appendChild(glyph);

    return button;
}

/**
 * @param {HTMLButtonElement} button
 * @param {boolean} disabled
 */
function setMoveButtonDisabled(button, disabled) {
    if (disabled) {
        button.setAttribute('aria-disabled', 'true');
        button.classList.add('disabled');
    } else {
        button.removeAttribute('aria-disabled');
        button.classList.remove('disabled');
    }
}

/**
 * @param {HTMLElement} container
 * @param {Object} options
 * @param {function(HTMLElement): string} options.getItemName accessible name of an item
 * @param {function(HTMLElement[], HTMLElement): void} [options.onReorder] called after each move
 *        with the items in their new order and the moved item
 * @param {string} [options.itemSelector] items, among the children of the container
 * @param {function(HTMLElement): HTMLElement} [options.getControlsHost] element receiving the
 *        buttons of an item (default: the item)
 * @param {string} [options.handle] drag handle selector (default: the handle added to each item)
 * @param {function(HTMLElement): HTMLElement} [options.getHandleHost] element receiving the
 *        drag handle of an item, as its first child (default: the item)
 * @param {string} [options.ghostClass] class of the drop placeholder
 * @returns {{refresh: function(): void, setDisabled: function(boolean): void, getItems: function(): HTMLElement[], moveItem: function(HTMLElement, number): boolean}}
 */
function initReorderableList(container, options) {
    const itemSelector = options.itemSelector || '*';
    const getControlsHost = options.getControlsHost || (item => item);
    let disabled = false;

    function getItems() {
        return Array.from(container.children).filter(child =>
            child.matches(itemSelector)
        );
    }

    function ensureHandle(item) {
        const host = (options.getHandleHost || (element => element))(item);
        if (!host.querySelector('.' + REORDER_HANDLE_CLASS)) {
            const handle = document.createElement('span');
            handle.className =
                REORDER_HANDLE_CLASS + ' glyphicon glyphicon-move';
            handle.setAttribute('aria-hidden', 'true');
            host.prepend(handle);
        }
    }

    function ensureControls(item) {
        const host = getControlsHost(item);
        let controls = host.querySelector('.' + REORDER_CONTROLS_CLASS);
        if (!controls) {
            controls = document.createElement('span');
            controls.className = REORDER_CONTROLS_CLASS;
            controls.append(
                createMoveButton(REORDER_UP_CLASS, 'arrow-up'),
                createMoveButton(REORDER_DOWN_CLASS, 'arrow-down')
            );
            host.appendChild(controls);
        }
        return controls;
    }

    function refresh() {
        const items = getItems();
        items.forEach((item, index) => {
            if (!options.handle) {
                ensureHandle(item);
            }
            const controls = ensureControls(item);
            const name = options.getItemName(item);
            const up = controls.querySelector('.' + REORDER_UP_CLASS);
            const down = controls.querySelector('.' + REORDER_DOWN_CLASS);

            up.setAttribute(
                'aria-label',
                reorderText('Monter : %name%', { name })
            );
            down.setAttribute(
                'aria-label',
                reorderText('Descendre : %name%', { name })
            );
            setMoveButtonDisabled(up, disabled || index === 0);
            setMoveButtonDisabled(down, disabled || index === items.length - 1);
        });
    }

    function notifyReorder(item) {
        if (typeof options.onReorder === 'function') {
            options.onReorder(getItems(), item);
        }
    }

    function announcePosition(item) {
        const items = getItems();
        const message = reorderText(
            '%name% déplacé en position %position% sur %total%',
            {
                name: options.getItemName(item),
                position: items.indexOf(item) + 1,
                total: items.length,
            }
        );
        if (window.toast && typeof window.toast.announce === 'function') {
            window.toast.announce(message);
        }
    }

    /**
     * @param {HTMLElement} item
     * @param {number} offset -1 (up) or 1 (down)
     * @returns {boolean} the item moved
     */
    function moveItem(item, offset) {
        const items = getItems();
        const target = items[items.indexOf(item) + offset];
        if (disabled || !target) {
            return false;
        }

        target.insertAdjacentElement(
            offset < 0 ? 'beforebegin' : 'afterend',
            item
        );
        refresh();
        notifyReorder(item);
        announcePosition(item);
        return true;
    }

    function keepFocus(item, button) {
        if (button.getAttribute('aria-disabled') !== 'true') {
            button.focus();
            return;
        }
        const other = ensureControls(item).querySelector(
            button.classList.contains(REORDER_UP_CLASS)
                ? '.' + REORDER_DOWN_CLASS
                : '.' + REORDER_UP_CLASS
        );
        other.focus();
    }

    container.addEventListener('click', event => {
        const button = event.target.closest(
            '.' + REORDER_UP_CLASS + ', .' + REORDER_DOWN_CLASS
        );
        if (!button || !container.contains(button)) {
            return;
        }
        event.preventDefault();

        const item = getItems().find(candidate => candidate.contains(button));
        if (!item || button.getAttribute('aria-disabled') === 'true') {
            return;
        }

        const offset = button.classList.contains(REORDER_UP_CLASS) ? -1 : 1;
        if (moveItem(item, offset)) {
            keepFocus(item, button);
        }
    });

    let sortable = null;
    if (window.Sortable) {
        // Options left undefined are not passed: SortableJS would not apply its defaults to them
        const sortableOptions = {
            ghostClass: options.ghostClass || 'sortable-placeholder',
            animation: prefersReducedMotion() ? 0 : 150,
            // The move buttons stay clickable inside a draggable item
            filter: '.' + REORDER_CONTROLS_CLASS,
            preventOnFilter: false,
            onEnd(event) {
                if (event.oldIndex === event.newIndex) {
                    return;
                }
                refresh();
                notifyReorder(event.item);
            },
        };
        if (itemSelector !== '*') {
            sortableOptions.draggable = itemSelector;
        }
        sortableOptions.handle = options.handle || '.' + REORDER_HANDLE_CLASS;
        sortable = window.Sortable.create(container, sortableOptions);
    }

    function setDisabled(value) {
        disabled = Boolean(value);
        if (sortable) {
            sortable.option('disabled', disabled);
        }
        refresh();
    }

    refresh();

    return { refresh, setDisabled, getItems, moveItem };
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initReorderableList };
}
