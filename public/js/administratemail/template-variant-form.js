/**
 * Form of a mail template variant, shown in the shared modal of the templates page: its type and its texts, in every
 * language, are checked before it is sent, so that nothing typed is lost. The server checks them again.
 */

const VARIANT_FORM_SELECTOR = 'form[data-variant-form]';

/**
 * Value of a field; the content of its editor, if it has one, as the textarea is only updated when the form is sent
 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
 * @returns {string}
 */
function getVariantFieldValue(field) {
    const editor = getVariantFieldEditor(field);

    if (!editor) {
        return field.value.trim();
    }

    const content = editor.getContent();
    // An image alone is a content; tags and non-breaking spaces alone are not
    return /<img\b/i.test(content)
        ? content
        : editor.getContent({ format: 'text' }).trim();
}

function getVariantFieldEditor(field) {
    return field.id && window.tinymce ? window.tinymce.get(field.id) : null;
}

/**
 * @param {HTMLFormElement} form
 * @returns {Array<HTMLElement>} the empty fields, in the order of the form
 */
function getEmptyVariantFields(form) {
    return Array.from(form.querySelectorAll('[aria-required="true"]')).filter(
        field => getVariantFieldValue(field) === ''
    );
}

function getDescribedBy(field) {
    return (field.getAttribute('aria-describedby') || '')
        .split(' ')
        .filter(Boolean);
}

function clearVariantFieldError(field) {
    const errorId = `${field.id}-error`;
    const describedBy = getDescribedBy(field).filter(id => id !== errorId);

    document.getElementById(errorId)?.remove();
    field.removeAttribute('aria-invalid');
    if (describedBy.length) {
        field.setAttribute('aria-describedby', describedBy.join(' '));
    } else {
        field.removeAttribute('aria-describedby');
    }
}

function showVariantFieldError(field) {
    const error = document.createElement('p');
    error.id = `${field.id}-error`;
    error.className = 'text-danger';
    error.textContent = translate('Ce champ est obligatoire');

    field.parentElement.append(error);
    field.setAttribute('aria-invalid', 'true');
    field.setAttribute(
        'aria-describedby',
        [...getDescribedBy(field), error.id].join(' ')
    );

    const clear = () => clearVariantFieldError(field);
    field.addEventListener('input', clear, { once: true });
    getVariantFieldEditor(field)?.once('input change', clear);
}

/**
 * Show the language tab of a field, without transition: a hidden field cannot be focused
 */
function showLanguageOf(field) {
    const pane = field.closest('.tab-pane');

    if (!pane) {
        return;
    }

    for (const sibling of pane.parentElement.querySelectorAll('.tab-pane')) {
        sibling.classList.toggle('active', sibling === pane);
        sibling.classList.toggle('in', sibling === pane);
    }

    for (const link of document.querySelectorAll('#languages_tabs a')) {
        const isShown = link.getAttribute('href') === `#${pane.id}`;
        link.parentElement.classList.toggle('active', isShown);
        link.setAttribute('aria-expanded', String(isShown));
    }
}

/**
 * Show an error next to each empty field and move the focus to the first one
 * @param {HTMLFormElement} form
 * @returns {boolean} whether the form can be sent
 */
function checkVariantForm(form) {
    form.querySelectorAll('[aria-invalid="true"]').forEach(
        clearVariantFieldError
    );

    const emptyFields = getEmptyVariantFields(form);

    if (!emptyFields.length) {
        return true;
    }

    emptyFields.forEach(showVariantFieldError);
    const [first] = emptyFields;
    showLanguageOf(first);
    (getVariantFieldEditor(first) ?? first).focus();

    return false;
}

/**
 * The button of the shared modal sends the form then closes the modal: an incomplete form is stopped before it
 * (capture phase). The "submit" event covers the Enter key.
 */
function stopIncompleteVariant(event) {
    const form =
        event.type === 'submit'
            ? event.target.closest(VARIANT_FORM_SELECTOR)
            : event.target.closest('#submit-modal') &&
              document.querySelector(`#modal-box ${VARIANT_FORM_SELECTOR}`);

    if (form && !checkVariantForm(form)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

document.addEventListener('click', stopIncompleteVariant, true);
document.addEventListener('submit', stopIncompleteVariant, true);

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { checkVariantForm, getEmptyVariantFields };
}
