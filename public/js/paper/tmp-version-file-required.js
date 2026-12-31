/**
 * Answer to a revision request with a temporary version: at least one file has to be attached.
 * The form is loaded in the shared modal, whose button sends it then closes the modal: a form without file is
 * stopped before that (capture phase), so that the comment already typed is kept.
 * The server checks it too (PaperController::savetmpversionAction()).
 */
const FILE_REQUIRED_FORM_SELECTOR = 'form[data-file-required]';

function hasAttachedFile(form) {
    return Array.from(form.querySelectorAll('.upload_filename')).some(
        input => input.value !== ''
    );
}

function setFileRequiredError(form, isMissing) {
    const error = form.querySelector('.file-required-error');

    if (error) {
        error.textContent = isMissing ? error.dataset.message : '';
    }
}

/**
 * @param {HTMLFormElement} form
 * @returns {boolean} false when no file is attached: the error is shown and the upload button focused
 */
function checkRequiredFile(form) {
    const isMissing = !hasAttachedFile(form);
    setFileRequiredError(form, isMissing);

    if (isMissing) {
        form.querySelector('.upload_button')?.focus();
    }

    return !isMissing;
}

function stopFormWithoutFile(event) {
    const form =
        event.type === 'submit'
            ? event.target.closest(FILE_REQUIRED_FORM_SELECTOR)
            : event.target.closest('#submit-modal') &&
              document.querySelector(
                  `#modal-box ${FILE_REQUIRED_FORM_SELECTOR}`
              );

    if (form && !checkRequiredFile(form)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

/** The error goes away as soon as a file is chosen or dropped (anywhere on the page, see es.fileupload.js) */
function clearFileRequiredError() {
    document
        .querySelectorAll(FILE_REQUIRED_FORM_SELECTOR)
        .forEach(form => setFileRequiredError(form, false));
}

document.addEventListener('click', stopFormWithoutFile, true);
document.addEventListener('submit', stopFormWithoutFile, true);
document.addEventListener(
    'change',
    event => {
        if (event.target.matches('.upload_input')) {
            clearFileRequiredError();
        }
    },
    true
);
document.addEventListener('drop', clearFileRequiredError, true);

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { checkRequiredFile, hasAttachedFile };
}
