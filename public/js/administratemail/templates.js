function initTemplates() {
    const templates = document.getElementById('templates');

    if (!templates) {
        return;
    }

    templates.addEventListener('submit', function (e) {
        const form = e.target.closest('form.delete-template-form');

        if (!form) {
            return;
        }

        e.preventDefault();

        confirmDialog({
            title: translate('Supprimer le template personnalisé'),
            message: translate('Êtes-vous sûr ?'),
            confirmLabel: translate('Supprimer le template personnalisé'),
        }).then(function (confirmed) {
            if (confirmed) {
                form.submit();
            }
        });
    });
}

/** Editor of the template bodies (administratemail/edittemplate.phtml) */
const TEMPLATE_EDITOR_OPTIONS = {
    convert_urls: false,
    menubar: false,
    height: 400,
    plugins: 'lists link image code fullscreen table',
    toolbar1:
        'bold italic underline | styleselect | undo redo | alignleft aligncenter alignright alignjustify | bullist numlist | link image | code',
};

/**
 * Template form, shown in the shared modal (data-js-init="template-edit"): editors of its
 * textareas and flag of the selected language tab. Its "Valider" button submits the form
 * (see public/js/components/app-modal.js).
 * @param {HTMLElement} root
 */
function initTemplateEdit(root) {
    const form = root.querySelector('form');
    const selector =
        form && /^[\w-]+$/.test(form.id)
            ? '#' + form.id + ' textarea'
            : 'textarea';
    __initMCE(selector, undefined, TEMPLATE_EDITOR_OPTIONS);

    root.querySelectorAll('a[data-toggle="tab"]').forEach(link => {
        link.addEventListener('click', () =>
            selectTemplateLanguageFlag(root, link)
        );
    });
}

/**
 * @param {HTMLElement} root
 * @param {HTMLElement} link tab of the selected language
 */
function selectTemplateLanguageFlag(root, link) {
    root.querySelectorAll('a[data-toggle="tab"] img[data-flag]').forEach(
        img => {
            img.classList.toggle(
                img.dataset.flag + '_selected',
                link.contains(img)
            );
        }
    );
}

function onTemplatesPageReady() {
    initTemplates();
    registerJsInitializer('template-edit', initTemplateEdit);
}

// The script may be loaded after the document has been parsed
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onTemplatesPageReady);
} else {
    onTemplatesPageReady();
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initTemplateEdit, selectTemplateLanguageFlag };
}
