/**
 * Accessible form error summary, loaded on every page by the layout.
 *
 * renderFormErrors(container, errors) displays the errors in the ".errors" block of the
 * container (created if needed):
 * - messages are displayed as written (text content);
 * - the summary is a role="alert" region, so that it is announced;
 * - an error given with a field is linked to it (aria-describedby + aria-invalid="true");
 * - the focus moves to the first invalid field, or else to the summary.
 *
 * clearFormErrors(container) removes them, including the links to the fields.
 * clearErrors() (public/js/functions.js) also unlinks the fields of the blocks it empties.
 */

/** @type {WeakMap<Element, Array<{field: Element, errorId: string, wasInvalid: boolean}>>} */
const formErrorsLinks = new WeakMap();
let formErrorsCounter = 0;

/**
 * @param {Element|string|null|undefined} field element or element id
 * @returns {Element|null}
 */
function resolveFormErrorField(field) {
    if (typeof field === 'string') {
        return document.getElementById(field);
    }
    return field instanceof Element ? field : null;
}

/**
 * @param {Array<string|{message: string, field?: Element|string|null}>} errors
 * @returns {Array<{message: string, field: Element|null}>}
 */
function normalizeFormErrors(errors) {
    return (Array.isArray(errors) ? errors : [errors])
        .filter(error => error !== null && error !== undefined && error !== '')
        .map(error =>
            typeof error === 'object'
                ? {
                      message: String(error.message ?? ''),
                      field: resolveFormErrorField(error.field),
                  }
                : { message: String(error), field: null }
        );
}

/**
 * @param {Element} field
 * @param {string} errorId
 */
function linkFormErrorField(field, errorId) {
    const describedBy = (field.getAttribute('aria-describedby') || '')
        .split(/\s+/)
        .filter(Boolean);
    describedBy.push(errorId);
    field.setAttribute('aria-describedby', describedBy.join(' '));
    field.setAttribute('aria-invalid', 'true');
}

/**
 * Removes the links set by renderFormErrors() between the fields and the messages of the block.
 * @param {Element} block
 */
function unlinkFormErrors(block) {
    (formErrorsLinks.get(block) || []).forEach(
        ({ field, errorId, wasInvalid }) => {
            const describedBy = (field.getAttribute('aria-describedby') || '')
                .split(/\s+/)
                .filter(token => token && token !== errorId);

            if (describedBy.length) {
                field.setAttribute('aria-describedby', describedBy.join(' '));
            } else {
                field.removeAttribute('aria-describedby');
            }

            if (!wasInvalid) {
                field.removeAttribute('aria-invalid');
            }
        }
    );
    formErrorsLinks.delete(block);
}

/**
 * @param {Element} container
 * @param {boolean} create
 * @returns {Element|null} the ".errors" block, direct child of the container
 */
function getFormErrorsBlock(container, create) {
    let block = container.querySelector(':scope > .errors');

    if (!block && create) {
        block = document.createElement('div');
        block.className = 'errors';
        container.append(block);
    }

    return block;
}

/**
 * @param {Element} container
 */
function clearFormErrors(container) {
    const block = container ? getFormErrorsBlock(container, false) : null;

    if (block) {
        unlinkFormErrors(block);
        block.replaceChildren();
    }
}

/**
 * @param {Array<{message: string, field: Element|null}>} items
 * @param {Array<{field: Element, errorId: string, wasInvalid: boolean}>} links filled with the linked fields
 * @returns {HTMLUListElement}
 */
function createFormErrorsList(items, links) {
    const list = document.createElement('ul');

    items.forEach(({ message, field }) => {
        const item = document.createElement('li');
        item.id = 'form-error-' + ++formErrorsCounter;
        item.textContent = message;
        list.append(item);

        if (field) {
            // a field linked to several messages keeps the state it had before the first one
            const previous = links.find(link => link.field === field);
            links.push({
                field,
                errorId: item.id,
                wasInvalid: previous
                    ? previous.wasInvalid
                    : field.getAttribute('aria-invalid') === 'true',
            });
            linkFormErrorField(field, item.id);
        }
    });

    return list;
}

/**
 * Displays the errors of a form (see the file comment).
 *
 * @param {Element} container element receiving the ".errors" block
 * @param {Array<string|{message: string, field?: Element|string|null}>} errors
 * @param {{heading?: string, focus?: boolean}} [options] heading: summary title
 *        (default: "Erreurs :"); focus: move the focus (default: true)
 * @returns {Element|null} the ".errors" block, null without container
 */
function renderFormErrors(container, errors, options = {}) {
    if (!container) {
        return null;
    }

    const block = getFormErrorsBlock(container, true);
    clearFormErrors(container);

    const items = normalizeFormErrors(errors);
    if (!items.length) {
        return block;
    }

    const summary = document.createElement('div');
    summary.className = 'alert alert-danger';
    summary.setAttribute('role', 'alert');
    summary.tabIndex = -1;

    const heading = document.createElement('p');
    const strong = document.createElement('strong');
    strong.textContent = options.heading ?? translate('Erreurs :');
    heading.append(strong);

    const links = [];
    summary.append(heading, createFormErrorsList(items, links));
    block.append(summary);
    formErrorsLinks.set(block, links);

    if (options.focus !== false) {
        (links.length ? links[0].field : summary).focus();
    }

    return block;
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { clearFormErrors, renderFormErrors, unlinkFormErrors };
}
