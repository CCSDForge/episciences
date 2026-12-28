/**
 * Choice of the mail template in the refusal form of a paper: fills in the subject and the message with the texts of the
 * selected template. The form has no choice when the journal has no variant of its refusal template.
 */

/**
 * @param {HTMLSelectElement} select its data-templates attribute holds the texts: {"<id>": {subject, body}}
 */
function initRefusalTemplateSelector(select) {
    const { form } = select;
    const templates = JSON.parse(select.dataset.templates);
    const subject = form.elements.namedItem('refusalsubject');
    const message = form.elements.namedItem('refusalmessage');

    // Present before any change: a live region added with its text is not always announced
    const status = document.createElement('p');
    status.className = 'sr-only';
    status.setAttribute('role', 'status');
    select.after(status);

    let shownTemplate = select.value;
    let shownSubject = subject.value;
    // Message as the editor gives it back (it rewrites the HTML); unknown until a template is selected
    let shownMessage = null;

    // The editor is created by view.js, after this script has run
    const getEditor = () => window.tinymce?.get(message.id) ?? null;
    const getMessage = () => getEditor()?.getContent() ?? message.value;

    function isMessageModified() {
        if (shownMessage !== null) {
            return getMessage() !== shownMessage;
        }

        return getEditor()?.isDirty() ?? message.value !== message.defaultValue;
    }

    function showTemplate(id) {
        const { subject: newSubject, body } = templates[id];

        subject.value = newSubject;
        message.value = body;
        getEditor()?.setContent(body);

        shownTemplate = id;
        shownSubject = subject.value;
        shownMessage = getMessage();
        status.textContent = translate(
            'Le sujet et le message ont été remplacés par ceux du modèle choisi.'
        );
    }

    function confirmReplacement(onAnswer) {
        bootbox.setDefaults({ locale });
        bootbox.confirm({
            message: translate(
                'Votre texte sera remplacé par celui du modèle choisi. Voulez-vous continuer ?'
            ),
            callback: onAnswer,
            onHidden: () => {
                // Bootstrap unlocks the page behind the refusal form, which is still open, and leaves the focus out of it
                if (select.closest('.modal.in')) {
                    document.body.classList.add('modal-open');
                }
                select.focus();
            },
        });
    }

    select.addEventListener('change', () => {
        const selectedTemplate = select.value;

        if (!templates[selectedTemplate]) {
            select.value = shownTemplate;
            return;
        }

        if (subject.value === shownSubject && !isMessageModified()) {
            showTemplate(selectedTemplate);
            return;
        }

        // Until the user answers, the form keeps matching the displayed text
        select.value = shownTemplate;
        status.textContent = '';
        confirmReplacement(isConfirmed => {
            if (isConfirmed) {
                select.value = selectedTemplate;
                showTemplate(selectedTemplate);
            }
        });
    });
}

function initRefusalTemplateSelectors() {
    document
        .querySelectorAll('select[name="refusal_template_id"][data-templates]')
        .forEach(initRefusalTemplateSelector);
}

// The script may be loaded after the document has been parsed
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initRefusalTemplateSelectors);
} else {
    initRefusalTemplateSelectors();
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initRefusalTemplateSelectors };
}
