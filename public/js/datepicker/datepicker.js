/**
 * Date ranges of native date fields (<input type="date">, see Ccsd_Form_Decorator_Date).
 *
 * Two date fields whose ids end with "_start" / "_end" (or "-start" / "-end") form a range:
 * the start date becomes the minimum of the end date, and the end date the maximum of the start
 * date. A value already typed is never cleared nor changed: if it falls out of the new bounds, a
 * message linked to the field (aria-describedby, aria-invalid) says so (WCAG 3.3.1).
 *
 * The events are delegated to the document, so that fields added later (AJAX forms, popovers)
 * are handled. The partner field is looked up in the same form or popover first, because a
 * popover copies the ids of its template.
 */

const DATE_RANGE_SUFFIXES = [
    ['_start', '_end'],
    ['-start', '-end'],
];
const DATE_RANGE_ERROR_SUFFIX = '-range-error';

/**
 * @param {HTMLInputElement} input
 * @returns {{start: HTMLInputElement, end: HTMLInputElement}|null}
 */
function findDateRange(input) {
    for (const [startSuffix, endSuffix] of DATE_RANGE_SUFFIXES) {
        const isStart = input.id.endsWith(startSuffix);
        const isEnd = input.id.endsWith(endSuffix);
        if (!isStart && !isEnd) {
            continue;
        }

        const partnerId = isStart
            ? input.id.slice(0, -startSuffix.length) + endSuffix
            : input.id.slice(0, -endSuffix.length) + startSuffix;
        const scope = input.closest('form, .popover') || document;
        const partner = scope.querySelector('#' + CSS.escape(partnerId));

        if (partner instanceof HTMLInputElement && partner.type === 'date') {
            return isStart
                ? { start: input, end: partner }
                : { start: partner, end: input };
        }
    }

    return null;
}

/**
 * @param {HTMLInputElement} input
 * @param {string} attribute 'min' or 'max'
 * @param {string} value bound from the other field, '' = initial bound
 */
function setDateBound(input, attribute, value) {
    const initialKey = attribute === 'min' ? 'initialMin' : 'initialMax';
    if (input.dataset[initialKey] === undefined) {
        input.dataset[initialKey] = input.getAttribute(attribute) || '';
    }
    const initial = input.dataset[initialKey];
    let bound = value || initial;
    // The other field never widens the initial bounds
    if (value && initial) {
        bound =
            attribute === 'min'
                ? value > initial
                    ? value
                    : initial
                : value < initial
                  ? value
                  : initial;
    }

    if (bound) {
        input.setAttribute(attribute, bound);
    } else {
        input.removeAttribute(attribute);
    }
}

/**
 * Shows (or removes) the message of a field whose value is out of its range
 * @param {HTMLInputElement} input
 * @param {string} message '' to remove it
 */
function setDateRangeMessage(input, message) {
    const id = input.id + DATE_RANGE_ERROR_SUFFIX;
    const scope = input.closest('form, .popover') || document;
    let element = scope.querySelector('#' + CSS.escape(id));
    const describedBy = (input.getAttribute('aria-describedby') || '')
        .split(/\s+/)
        .filter(token => token !== '' && token !== id);

    if (!message) {
        if (element) {
            element.remove();
        }
        input.removeAttribute('aria-invalid');
    } else {
        if (!element) {
            element = document.createElement('p');
            element.id = id;
            element.className = 'help-block text-danger';
            input.insertAdjacentElement('afterend', element);
        }
        element.textContent = message;
        input.setAttribute('aria-invalid', 'true');
        describedBy.push(id);
    }

    if (describedBy.length) {
        input.setAttribute('aria-describedby', describedBy.join(' '));
    } else {
        input.removeAttribute('aria-describedby');
    }
}

/**
 * @param {string} isoDate YYYY-MM-DD
 * @returns {string} the date in the language of the page (the format shown by the field
 *          follows the language of the browser)
 */
function formatRangeDate(isoDate) {
    const date = new Date(isoDate + 'T00:00:00');
    if (Number.isNaN(date.getTime())) {
        return isoDate;
    }
    return date.toLocaleDateString(document.documentElement.lang || undefined, {
        year: 'numeric',
        month: 'long',
        day: 'numeric',
    });
}

/**
 * @param {HTMLInputElement} input
 * @returns {string} message for a value out of the min / max bounds, else ''
 */
function getDateRangeMessage(input) {
    const translateText = text =>
        typeof translate === 'function' ? translate(text) : text;

    if (input.value === '') {
        return '';
    }
    if (input.min && input.value < input.min) {
        return (
            translateText('La date doit être postérieure ou égale au') +
            ' ' +
            formatRangeDate(input.min)
        );
    }
    if (input.max && input.value > input.max) {
        return (
            translateText('La date doit être antérieure ou égale au') +
            ' ' +
            formatRangeDate(input.max)
        );
    }
    return '';
}

/**
 * Applies the bounds of a range after a change of one of its fields
 * @param {HTMLInputElement} input
 * @returns {boolean} the field belongs to a range
 */
function updateDateRange(input) {
    const range = findDateRange(input);
    if (!range) {
        return false;
    }

    setDateBound(range.end, 'min', range.start.value);
    setDateBound(range.start, 'max', range.end.value);
    setDateRangeMessage(range.start, getDateRangeMessage(range.start));
    setDateRangeMessage(range.end, getDateRangeMessage(range.end));

    return true;
}

/**
 * @param {Event} event
 */
function onDateRangeChange(event) {
    const input = event.target;
    if (input instanceof HTMLInputElement && input.type === 'date') {
        updateDateRange(input);
    }
}

if (typeof document !== 'undefined') {
    document.addEventListener('change', onDateRangeChange);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { findDateRange, updateDateRange, getDateRangeMessage };
}
