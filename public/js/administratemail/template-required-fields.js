/**
 * Required fields of the mail template form, shown in the shared modal of the templates page: its texts, in every
 * language, are checked before it is sent, so that nothing typed is lost. The server checks them again.
 */

const TEMPLATE_FORM_SELECTOR = 'form[data-required-fields]';

/**
 * Value of a field; the content of its editor, if it has one, as the textarea is only updated when the form is sent
 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
 * @returns {string}
 */
function getTemplateFieldValue(field) {
    const editor = getTemplateFieldEditor(field);

    if (!editor) {
        return field.value.trim();
    }

    const content = editor.getContent();
    // An image alone is a content; tags and non-breaking spaces alone are not
    return /<img\b/i.test(content)
        ? content
        : editor.getContent({ format: 'text' }).trim();
}

function getTemplateFieldEditor(field) {
    return field.id && window.tinymce ? window.tinymce.get(field.id) : null;
}

/**
 * @param {HTMLFormElement} form
 * @returns {Array<HTMLElement>} the empty fields, in the order of the form
 */
function getEmptyTemplateFields(form) {
    return Array.from(form.querySelectorAll('[aria-required="true"]')).filter(
        field => getTemplateFieldValue(field) === ''
    );
}

function getDescribedBy(field) {
    return (field.getAttribute('aria-describedby') || '')
        .split(' ')
        .filter(Boolean);
}

function clearTemplateFieldError(field) {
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

function showTemplateFieldError(field) {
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

    const clear = () => clearTemplateFieldError(field);
    field.addEventListener('input', clear, { once: true });
    getTemplateFieldEditor(field)?.once('input change', clear);
}

/**
 * Show the language of a field: a hidden field cannot be focused. A journal with one language has no tab.
 */
function showLanguageOf(field) {
    const pane = field.closest('.tab-pane');

    if (pane) {
        // See template-form.js
        document
            .querySelector(`[role="tab"][aria-controls="${pane.id}"]`)
            ?.click();
    }
}

/**
 * Show an error next to each empty field and move the focus to the first one
 * @param {HTMLFormElement} form
 * @returns {boolean} whether the form can be sent
 */
function checkTemplateForm(form) {
    form.querySelectorAll('[aria-invalid="true"]').forEach(
        clearTemplateFieldError
    );

    const emptyFields = getEmptyTemplateFields(form);

    if (!emptyFields.length) {
        return true;
    }

    emptyFields.forEach(showTemplateFieldError);
    const [first] = emptyFields;
    showLanguageOf(first);
    (getTemplateFieldEditor(first) ?? first).focus();

    return false;
}

/**
 * The button of the shared modal sends the form then closes the modal: an incomplete form is stopped before it
 * (capture phase). The "submit" event covers the Enter key.
 */
function stopIncompleteTemplate(event) {
    const form =
        event.type === 'submit'
            ? event.target.closest(TEMPLATE_FORM_SELECTOR)
            : event.target.closest('#submit-modal') &&
              document.querySelector(`#modal-box ${TEMPLATE_FORM_SELECTOR}`);

    if (form && !checkTemplateForm(form)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

document.addEventListener('click', stopIncompleteTemplate, true);
document.addEventListener('submit', stopIncompleteTemplate, true);

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { checkTemplateForm, getEmptyTemplateFields };
}
