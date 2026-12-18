const TYPE_UNANSWERED_INVITATION = 0;
const TYPE_BEFORE_REVIEWING_DEADLINE = 1;
const TYPE_AFTER_REVIEWING_DEADLINE = 2;
const TYPE_BEFORE_REVISION_DEADLINE = 3;
const TYPE_AFTER_REVISION_DEADLINE = 4;
const TYPE_NOT_ENOUGH_REVIEWERS = 5;
const TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE = 6;
const TYPE_ARTICLES_BLOCKED_IN_SUBMITTED_STATE = 7;
const TYPE_ARTICLES_BLOCKED_IN_REVIEWED_STATE = 8;

/*
 * Automatic reminders page (administratemail/reminders.phtml): page globals langs, locale and
 * templates. The reminder form (administratemail/editreminder.phtml) is shown in the shared modal:
 * its code is the "reminder-edit" initializer, its "Valider" button the "reminder-submit" callback
 * (see public/js/components/app-modal.js).
 */

/** Reminder of the form shown in the modal (null: a new reminder) */
const reminderEdit = {
    edit: false,
    reminder: null,
    recipientOptions: {},
};

function onRemindersPageReady() {
    registerJsInitializer('reminder-edit', initReminderEdit);
    registerModalCallback('reminder-submit', submitReminderForm);
}

// Loaded before public/js/components/app-modal.js (scripts of the view first)
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onRemindersPageReady);
} else {
    onRemindersPageReady();
}

// Delete links of the list, also when the list is refreshed
document.addEventListener('click', event => {
    const link =
        event.target instanceof Element
            ? event.target.closest('#reminders a.delete')
            : null;
    if (link) {
        event.preventDefault();
        deleteReminder(link);
    }
});

/**
 * Reminder form of the modal (data-js-init="reminder-edit").
 * @param {HTMLElement} root
 * @param {{recipient_options?: Object, reminder?: Object|null}} data
 */
function initReminderEdit(root, data) {
    const reminder =
        data.reminder && typeof data.reminder === 'object'
            ? data.reminder
            : null;
    reminderEdit.reminder = reminder;
    reminderEdit.edit = reminder !== null;
    reminderEdit.recipientOptions = data.recipient_options || {};

    const typeSelect = root.querySelector('#type');
    const recipientSelect = root.querySelector('#recipient');
    if (!typeSelect || !recipientSelect) {
        return;
    }

    showReminderDelayHelp(root, typeSelect.value);

    typeSelect.addEventListener('change', () =>
        onReminderTypeChange(root, typeSelect, recipientSelect)
    );
    recipientSelect.addEventListener('change', () => {
        clearErrors();
        setRecipient(recipientSelect.value);
    });

    // Custom or default template, by language
    Object.keys(langs).forEach(lang => {
        const select = root.querySelector('#' + lang + '_custom_template');
        if (!select) {
            return;
        }
        select.addEventListener('change', () => {
            if (select.value === '1') {
                custom_template(lang);
            } else {
                default_template(lang);
            }
        });
    });

    setReminderType(typeSelect.value, reminder ? reminder.recipient : null);

    __initMCE("textarea[id$='_custom_body']", null, {
        theme: 'silver',
        plugins: 'lists link image code fullscreen table',
        toolbar1:
            'bold italic underline | forecolor backcolor | styleselect | undo redo | alignleft aligncenter alignright alignjustify | bullist numlist | link image  | fullscreen | code',
        menubar: false,
    });
}

/**
 * @param {HTMLElement} root
 * @param {string} type
 */
function showReminderDelayHelp(root, type) {
    const description = buildReminderMessage(type);
    const delayInfo = root.querySelector('#delay-info');
    if (delayInfo) {
        delayInfo.setAttribute('title', description);
    }
    const help = root.querySelector('#delay-element .help-block');
    if (help) {
        help.textContent = description;
    }
}

/**
 * Another type: its help, and the recipients this type may have.
 * @param {HTMLElement} root
 * @param {HTMLSelectElement} typeSelect
 * @param {HTMLSelectElement} recipientSelect
 */
function onReminderTypeChange(root, typeSelect, recipientSelect) {
    const selectedType = typeSelect.value;
    clearErrors();
    setReminderType(selectedType, null);
    showReminderDelayHelp(root, selectedType);

    recipientSelect.replaceChildren();
    Object.entries(reminderEdit.recipientOptions[selectedType] || {}).forEach(
        ([label, value]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = translate(label);
            recipientSelect.appendChild(option);
            setRecipient(recipientSelect.value);
        }
    );
}

function deleteReminder(btn) {
    confirmDialog({
        title: translate('Supprimer la relance'),
        message: translate('Êtes-vous sûr ?'),
        confirmLabel: translate('Supprimer la relance'),
    }).then(function (result) {
        if (result) {
            let container = $(btn).parent('.reminder');
            const previousContent = $(container).html();
            $(container).html(getLoader());

            $.ajax({
                url: $(btn).attr('href'),
                type: 'POST',
                headers: { 'X-CSRF-Token': getCsrfToken() },
                success: function (response) {
                    // Suppression du séparateur suivant si le reminder était le premier de la liste
                    if (!$(container).prevAll('.reminder').length) {
                        $(container).next('hr').remove();
                    }
                    // Suppression du séparateur précédent si le reminder était le dernier de la liste
                    if (!$(container).nextAll('.reminder').length) {
                        $(container).prev('hr').remove();
                    }
                    // Suppression du séparateur précédent si le reminder était directement entouré de 2 séparateurs
                    if (
                        $(container).prev('hr').length &&
                        $(btn).parent('.reminder').next('hr').length
                    ) {
                        $(container).prev('hr').remove();
                    }
                    // Suppression du reminder
                    $(container).remove();
                },
                error: function (jqXHR) {
                    // Restore the reminder replaced by the loader
                    $(container).html(previousContent);
                    message(
                        translate('La suppression a échoué : ') + jqXHR.status,
                        'error'
                    );
                },
            });
        }
    });
}

/** "Valider" of the reminder form (data-callback="reminder-submit") */
function submitReminderForm() {
    if (validate()) {
        tinyMCE.triggerSave();
        $.ajax({
            url: $('#reminder_form').attr('action'),
            type: 'POST',
            headers: { 'X-CSRF-Token': getCsrfToken() },
            data: $('#reminder_form').serialize(),
            error: function () {
                message(
                    translate('Une erreur est survenue, veuillez réessayer.'),
                    'error'
                );
            },
            success: function (response) {
                closeModal();
                let container = $('#reminders');
                $(container).hide();
                $(container).html(getLoader());
                $(container).fadeIn();

                let request = $.ajax({
                    url: '/administratemail/refreshreminders',
                    type: 'POST',
                });
                request.done(function (result) {
                    $(container).hide();
                    $(container).html(result);
                    $(container).fadeIn();
                });

                request.fail(function (jqXHR, textStatus) {
                    console.log('REFRESH_REMINDERS_FAILED: ' + textStatus);
                });
            },
        });
    } else {
        return false;
    }
}

/**
 * Checks the reminder form and displays its errors (see renderFormErrors() in
 * public/js/common/form-errors.js).
 * @returns {boolean}
 */
function validate() {
    let errors = [];
    const delay = $('#delay').val();

    if (!delay) {
        errors.push({
            message: translate('Le champ Délai est obligatoire'),
            field: 'delay',
        });
    } else if (!$.isNumeric(delay)) {
        errors.push({
            message: translate('Le délai doit être une valeur numérique'),
            field: 'delay',
        });
    } else if (!isPositiveInteger(delay)) {
        errors.push({
            message: translate('Le délai doit être un entier positif'),
            field: 'delay',
        });
    }

    let type = $('#type').val();
    let recipient = $('#recipient').val();

    if (in_array(recipient, Object.keys(templates[type])) === -1) {
        // not found
        errors.push({
            message: translate(
                "Le champ Destinataire n'est pas valable pour ce type de rappel"
            ),
            field: 'recipient',
        });
    }

    const container = document.querySelector('#modal-box .modal-body');

    if (errors.length) {
        renderFormErrors(container, errors);
        return false;
    }

    clearFormErrors(container);
    return true;
}

function default_template(lang) {
    $('#' + lang + '_custom_template').val(0);

    $('#' + lang + '_custom_subject-element').hide();
    $('#' + lang + '_default_subject-element').show();

    $('#' + lang + '_custom_body-element').hide();
    $('#' + lang + '_default_body-element').show();
}

function custom_template(lang) {
    $('#' + lang + '_custom_template').val(1);

    $('#' + lang + '_default_subject-element').hide();
    $('#' + lang + '_default_body-element').hide();

    setTemplateValues(lang);

    $('#' + lang + '_custom_body-element').show();
    $('#' + lang + '_custom_subject-element').show();
}

function setTemplateValues(lang) {
    let body_value = '';
    let subject_value = '';

    let type = $('#type').val();
    let recipient = $('#recipient').val();

    // Valeurs par défaut
    if (templates[type][recipient].body[lang]) {
        body_value = templates[type][recipient].body[lang];
        subject_value = templates[type][recipient].subject[lang];
    }
    $('#' + lang + '_default_body').html(body_value);
    $('#' + lang + '_default_subject').val(subject_value);

    // Modification d'un reminder existant
    const reminder = reminderEdit.reminder;
    if (isCustomReminderTemplate(lang)) {
        if (reminder.subject[lang]) {
            subject_value = reminder.subject[lang];
        }
        if (reminder.body[lang]) {
            body_value = reminder.body[lang];
        }
    }

    if (tinyMCE.get(lang + '_custom_body')) {
        tinyMCE
            .get(lang + '_custom_body')
            .setContent(templateBodyToHtml(body_value));
    } else {
        $('#' + lang + '_custom_body').html(templateBodyToHtml(body_value));
    }
    $('#' + lang + '_custom_subject').val(subject_value);
}

function setRecipient(recipient) {
    setReminder($('#type').val(), recipient);
}

function setReminderType(type, recipient) {
    if (!recipient) {
        recipient = $('#recipient').val();
    }
    setReminder(type, recipient);
}

function setReminder(type, recipient) {
    if (type in templates && recipient in templates[type]) {
        for (let lang in langs) {
            if (isCustomReminderTemplate(lang)) {
                custom_template(lang);
            } else {
                setTemplateValues(lang);
                default_template(lang);
            }
        }
    }
    if ($('#recipient').val() != recipient) {
        $('#recipient').val(recipient);
    }
}

/**
 * @param {string} lang
 * @returns {boolean} true when the edited reminder has its own template in this language
 */
function isCustomReminderTemplate(lang) {
    const reminder = reminderEdit.reminder;
    return (
        reminderEdit.edit &&
        Boolean(reminder.custom) &&
        Number(reminder.custom[lang]) === 1
    );
}

function buildReminderMessage(reminderType) {
    let type = parseInt(reminderType);
    let message = translate('Saisir un nombre de jours');

    message += ' (';

    if (type === TYPE_UNANSWERED_INVITATION) {
        message += translate(
            'un rappel automatique pour une absence de réponse à une invitation de relecture peut être envoyé x jours après l’invitation (définie dans Gérer la revue/Revue/Paramètres)'
        );
    } else if (type === TYPE_BEFORE_REVIEWING_DEADLINE) {
        message += translate(
            'un rappel automatique de la date limite pour une relecture peut être envoyé x jours avant cette date (définie dans Gérer la revue/Revue/Paramètres)'
        );
    } else if (type === TYPE_AFTER_REVIEWING_DEADLINE) {
        message += translate(
            'un rappel automatique de la date limite pour une relecture peut être envoyé x jours après cette date (définie dans Gérer la revue/Revue/Paramètres)'
        );
    } else if (type === TYPE_BEFORE_REVISION_DEADLINE) {
        message += translate(
            'un rappel automatique de la date limite de modification peut être envoyé x jours avant cette date (définie dans la demande de modification)'
        );
    } else if (type === TYPE_AFTER_REVISION_DEADLINE) {
        message += translate(
            'un rappel automatique de la date limite de modification peut être envoyé x jours après cette date (définie dans la demande de modification)'
        );
    } else if (type === TYPE_NOT_ENOUGH_REVIEWERS) {
        message += translate(
            "si il y a pas suffisamment d'invitations acceptées, un rappel automatique peut être envoyé x jours après la date de la dernière invitation, si des invitations ont été envoyées. Sinon, après la date d'assignation de l'article au rédacteur. On n'envoie pas de relances, si on n'a pas spécifié de nombre minimum de relecteurs (définie dans Gérer la revue/Revue/Paramètres)"
        );
    } else if (type === TYPE_ARTICLE_BLOCKED_IN_ACCEPTED_STATE) {
        message += translate(
            "la relance sera envoyée x jours après la date d'acceptation de l'article"
        );
    } else if (
        type === TYPE_ARTICLES_BLOCKED_IN_SUBMITTED_STATE ||
        type === TYPE_ARTICLES_BLOCKED_IN_REVIEWED_STATE
    ) {
        message += translate(
            'un rappel sera déclenché lorsqu’une soumission restera dans cet état au-delà de x jours, où x est la valeur entrée dans le champ'
        );
    }

    message += ').';
    return message;
}
