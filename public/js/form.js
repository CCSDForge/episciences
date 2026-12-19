/**
 * Conditional fields: an element with the class "elem-link" and an "elem" attribute shows the
 * form groups of the fields whose "elem-link" attribute names it, when its value equals their
 * "elem-value" attribute. Hidden fields are no longer required (a hidden required field blocks the
 * submission: "not focusable").
 */
const FORM_FIELD_SELECTOR = 'input, select, textarea';
const REQUIRED_FIELD_SELECTOR =
    'input[required], input[data-was-required], select[required], select[data-was-required],' +
    ' textarea[required], textarea[data-was-required]';

/**
 * @param {Element|string} elem container, or a selector of it
 */
function setDisplayElements(elem) {
    const container = toElement(elem);
    if (!container) {
        return;
    }
    container.querySelectorAll('.elem-link').forEach(function (parent) {
        displayElements(parent);
        if (!parent.hasAttribute('data-elem-link-bound')) {
            parent.setAttribute('data-elem-link-bound', '');
            parent.addEventListener('change', function () {
                displayElements(parent);
            });
        }
    });
}

/**
 * @param {Element|string|{0: Element}} elem an element, a selector or a jQuery collection
 * @returns {Element|null}
 */
function toElement(elem) {
    if (typeof elem === 'string') {
        return document.querySelector(elem);
    }
    if (elem instanceof Element) {
        return elem;
    }
    return elem && elem[0] instanceof Element ? elem[0] : null;
}

/**
 * @param {Element} element
 * @returns {boolean}
 */
function isDisplayed(element) {
    return element.getClientRects().length > 0;
}

/**
 * @param {Element|{0: Element}} parentElement the "elem-link" field (a jQuery collection is accepted)
 */
function displayElements(parentElement) {
    const parent = toElement(parentElement);
    if (!parent) {
        return;
    }
    const scope = parent.closest('.div-form') || parent.closest('form');
    if (!scope) {
        return;
    }
    const name = parent.getAttribute('elem') || '';
    scope.querySelectorAll('[elem-link]').forEach(function (target) {
        if (target.getAttribute('elem-link') !== name) {
            return;
        }
        const isVisible =
            isDisplayed(parent) &&
            target.getAttribute('elem-value') === String(parent.value);
        const group = target.closest('.form-group');
        if (group) {
            group.style.display = isVisible ? '' : 'none';
        }

        toggleRequired(target, isVisible);
        target
            .querySelectorAll(REQUIRED_FIELD_SELECTOR)
            .forEach(function (field) {
                toggleRequired(field, isVisible);
            });

        if (target.classList.contains('elem-link')) {
            displayElements(target);
        }
    });
}

/**
 * Removes the "required" attribute of a hidden field, and gives it back when it is shown again
 * @param {Element} field
 * @param {boolean} visible
 */
function toggleRequired(field, visible) {
    if (!field.matches(FORM_FIELD_SELECTOR)) {
        return;
    }
    if (visible && field.hasAttribute('data-was-required')) {
        field.required = true;
        field.removeAttribute('data-was-required');
    } else if (!visible && field.required) {
        field.setAttribute('data-was-required', 'true');
        field.required = false;
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
        setDisplayElements(document.body);
    });
} else {
    setDisplayElements(document.body);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { setDisplayElements, displayElements };
}
