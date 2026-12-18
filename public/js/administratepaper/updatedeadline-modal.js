/**
 * Reviewer deadline modal (administratepaper/updatedeadline.phtml, data-js-init="update-deadline"):
 * run each time the modal content is loaded, after app-modal.js copied the data of the view to
 * the globals available_languages, reviewer, review, paper and editor.
 * No top-level let, const or class: the script is run again for each content.
 */
$(document).ready(function () {
    var locale = reviewer.locale;
    if (!(locale in available_languages)) {
        if (available_languages.length > 1 && 'en' in available_languages) {
            // Si le site propose plusieurs langues, dont l'anglais, on sélectionne l'anglais par défaut
            locale = 'en';
        } else {
            // Sinon, on sélectionne la première langue disponible
            for (var i in available_languages) {
                locale = i;
                break;
            }
        }
    }

    var paper_title = '';
    if ($.type(paper.title) == 'object') {
        if (paper.title[locale]) {
            paper_title = paper.title[locale];
        } else
            for (i in paper.title) {
                paper_title = paper.title[i];
                break;
            }
    } else {
        paper_title = paper.title;
    }

    var tags = [
        { text: translate('Code de la revue'), value: review['code'] },
        { text: translate('Nom de la revue'), value: review['name'] },
        { text: translate("Id de l'article"), value: paper.id.toString() },
        { text: translate("Titre de l'article"), value: paper_title },
        {
            text: translate('Nom complet du relecteur'),
            value: reviewer.full_name,
        },
        { text: translate('E-mail du relecteur'), value: reviewer.email },
        {
            text: translate('Nom complet du rédacteur'),
            value: editor.full_name,
        },
        { text: translate('E-mail du rédacteur'), value: editor.email },
    ];
    if (reviewer.user_name) {
        tags.push({
            text: translate('Identifiant du destinataire'),
            value: reviewer.user_name,
        });
    }
    if (reviewer.screen_name) {
        tags.push({
            text: translate("Nom d'affichage du destinataire"),
            value: reviewer.screen_name,
        });
    }
    var options = {
        //init_instance_callback : function(editor) {editor.setContent(nl2br(body));},
        menubar: false,
        height: 400,
        plugins: 'lists link code',
        external_plugins: {
            inserttag: '/js/tinymce/plugins/es_tags/plugin.min.js',
        },
        toolbar1:
            'bold italic underline | inserttag | undo redo | alignleft aligncenter alignright alignjustify | bullist numlist | link',
        tags: tags,
    };
    if (tinymce.get('body')) {
        tinymce.get('body').remove();
    }
    __initMCE('#body', undefined, options);

    // Modification de la deadline de relecture
    $('#deadline-id').change(function () {
        var deadline = $(this).val();
        if (
            isISOdate(deadline) &&
            isValidDate(deadline) &&
            dateIsBetween(deadline, $(this).attr('min'), $(this).attr('max'))
        ) {
            var msg = tinymce.get('body').getContent();
            msg = msg.replace(
                /<span class="updated_deadline">(.*?)<\/span>/,
                '<span class="updated_deadline">' +
                    getLocaleDate(deadline, {
                        language: locale,
                        country: locale,
                    }) +
                    '</span>'
            );
            tinymce.get('body').setContent(msg);
        }
    });
});

function submitDeadlineUpdate() {
    //valider formulaire (date de relecture correcte, supérieure à l'ancienne, sujet et corps du message présents)

    tinyMCE.triggerSave();
    $.ajax({
        url: $('#deadline-form').attr('action'),
        type: 'POST',
        dataType: 'json',
        data: $('#modal-box form').serialize(),
        success: function (response) {
            if (response.status === 1) {
                refreshPaperHistory(response.docId);
                closeModal();
                $('#invitation-' + response.id)
                    .find('.rating_deadline')
                    .html(response.deadline)
                    .fadeIn();
            } else {
                showDeadlineError(
                    document.getElementById('modal-box'),
                    response && response.message
                );
            }
        },
        // refusals (expired request token, paper of another journal...) are answered with an HTTP error code
        error: function (xhr) {
            showDeadlineError(
                document.getElementById('modal-box'),
                xhr && xhr.responseJSON && xhr.responseJSON.message
            );
        },
    });
}

/**
 * Show why the new deadline was not saved, as text, in the error area of the modal
 * @param {HTMLElement|null} container
 * @param {string|undefined} message
 */
function showDeadlineError(container, message) {
    if (!container) {
        return;
    }
    const errors = container.querySelector('.errors');
    const target = container.querySelector('.errors-message');
    if (!errors || !target) {
        return;
    }
    target.textContent =
        '* ' + (message || translate('Une erreur est survenue.'));
    errors.setAttribute('role', 'alert');
    errors.style.display = 'block';
}

// "Valider" button of the modal (#submit-modal)
if (typeof setModalSubmitHandler === 'function') {
    setModalSubmitHandler(submitDeadlineUpdate);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { submitDeadlineUpdate, showDeadlineError };
}
