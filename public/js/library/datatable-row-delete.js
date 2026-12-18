/**
 * Removal of a DataTable row after a successful deletion, without losing the keyboard focus
 * (WCAG 2.4.3): the focus moves to the row now at the same place (the next one), else to the
 * previous row, else to the table title, and "Ligne supprimée" is announced in the polite
 * live region of window.toast (assets/toast.js).
 *
 * Requires jQuery DataTables (datatables-bootstrap webpack entry).
 */

/**
 * @param {HTMLTableElement} table
 * @returns {HTMLTableRowElement[]} the data rows displayed (not the "no result" row)
 */
function getDisplayedDataTableRows(table) {
    const body = table.tBodies[0];
    if (!body) {
        return [];
    }

    return Array.from(body.rows).filter(
        row => !row.querySelector('td.dataTables_empty')
    );
}

/**
 * @param {HTMLTableElement} table
 * @returns {HTMLElement} caption, or element labelling the table, or the table itself
 */
function getDataTableTitle(table) {
    const labelId = (table.getAttribute('aria-labelledby') || '').split(
        /\s+/
    )[0];
    const label = labelId ? document.getElementById(labelId) : null;

    return table.caption || label || table;
}

/**
 * @param {HTMLElement} element made focusable by script only (tabindex="-1") if needed
 */
function focusDataTableElement(element) {
    if (!element.hasAttribute('tabindex')) {
        element.setAttribute('tabindex', '-1');
    }
    element.focus();
}

/**
 * Removes the row from its DataTable (current page kept), moves the focus and announces it.
 *
 * @param {HTMLTableRowElement} row
 * @param {{message?: string}} [options] message: announcement (default: "Ligne supprimée")
 * @returns {HTMLElement|null} the element that received the focus
 */
function removeDataTableRow(row, options = {}) {
    const table = row ? row.closest('table') : null;
    if (!table) {
        return null;
    }

    const index = getDisplayedDataTableRows(table).indexOf(row);

    $(table).DataTable().row(row).remove().draw(false);

    const rows = getDisplayedDataTableRows(table);
    const target =
        rows[Math.max(index, 0)] ||
        rows[rows.length - 1] ||
        getDataTableTitle(table);

    focusDataTableElement(target);

    if (window.toast && typeof window.toast.success === 'function') {
        window.toast.success(options.message || translate('Ligne supprimée'));
    }

    return target;
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { removeDataTableRow };
}
