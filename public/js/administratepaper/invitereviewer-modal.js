let $reviewer_type;
let $autocomplete;
let $tmp_user_form;
let $deadline_id;
let $email;
let $invite_this_reviewer_btn;
let $alert_existlogin;
let $firstName;
let $lastName;
let $homonym_users;
let $new_user_button;
let $new_user;
let $required_tmp_user;
let $known_reviewers_body;
let clicks;
let $reviewerGuideline;
let $user_lang;
let $lastname_element;
let $firstname_element;
let $user_lang_element;
let canReplaceClass = false; // Le retour au choix des relecteurs n'impacte pas l'apparence du botton "inviter ce relecteur"

let $loading_container;
// Account search running (AbortController): a new search replaces it
let ccsdUsersSearch = null;
// E-mail address searched without finding an account: the only one a new temporary account may be created for
let unknownEmail = null;

$(document).ready(function () {
    $('[data-toggle="tooltip"]').tooltip();

    $alert_existlogin = $('#alert_exist_login');
    $reviewer_type = $('#existing-reviewer');
    $autocomplete = $('#autocomplete');
    $tmp_user_form = $('#tmp-user-form');
    $deadline_id = $('#deadline-id');
    $email = $('#email');
    $firstName = $('#firstname');
    $lastName = $('#lastname');
    $invite_this_reviewer_btn = $('#next');
    $homonym_users = $('#homonym_users');
    $new_user_button = $('#new_user_button');
    $new_user = $('#new-user');
    $required_tmp_user = $('#required_tmp_user');
    $known_reviewers_body = $('#known-reviewers-body');
    $reviewerGuideline = $('#invitereviewer_guideline');
    $user_lang = $('#user_lang');
    $lastname_element = $('#lastname-element');
    $firstname_element = $('#firstname-element');
    $user_lang_element = $('#user_lang-element');
    $loading_container = $('#loading_container');

    // datatable init: known reviewers list
    dt_init('known-reviewers', reviewers);
    set_reviewer_type($reviewer_type.val());

    if (typeof invitationDraft !== 'undefined' && invitationDraft) {
        restoreInvitationDraft(invitationDraft);
    } else if (!uid) {
        step1();
    } else {
        let reviewer = allJsReviewers[uid];
        reviewer.id = uid;
        $('#step-2 .panel-title').html(translate('Réinviter ce relecteur'));
        setInvitationValues(reviewer, reviewer.type);
        step2();
    }

    $new_user_button.on('click', function () {
        $(this).hide();
        $('#show-known-reviewers').trigger('click');
        $required_tmp_user.show();
        $new_user.show();
    });

    // Modern autocomplete init (existing user selection)
    const autocompleteInstance = createUserAutocomplete({
        inputId: 'autocomplete',
        selectedUserIdField: null, // We handle selection differently
        selectButtonId: null,
        // the accounts that may be invited to review the paper
        url:
            JS_PREFIX_URL +
            'administratepaper/findreviewercandidates?paper_id=' +
            encodeURIComponent(paper.id),
        maxResults: 100,
        onSelectCallback: function (user) {
            $('#autocomplete').val('');
            setInvitationValues(
                {
                    id: user.id,
                    email: user.email,
                    full_name: user.full_name,
                    user_name: user.user_name || '',
                    label: user.label || user.full_name,
                    locale: user.locale,
                },
                2
            );
            step2();
        },
    });

    // Vérification de l'adresse mail
    $email.on('input propertychange', function () {
        // onpropertychange : IE < 9

        let withoutSpaces = $.trim($email.val());
        $email.val(withoutSpaces);

        resetStep1();
        showElements();

        $invite_this_reviewer_btn.show();

        if (isEmail($email.val())) {
            // Vérifier si un utilisateur est déjà associé à ce mail
            checkEmail();
        } else {
            $alert_existlogin.hide();
        }
    });

    $lastName.on('input propertychange', function () {
        resetStep1();
    });

    $firstName.on('input propertychange', function () {
        resetStep1();
    });

    $user_lang.on('change', function () {
        resetStep1();
    });

    // Bouton "inviter ce relecteur...": Affichage des homonymes (clicks = 1) ou passer à l'écran 2 d'invitation (clicks = 2)

    clicks = 0;
    let timer = 100;
    let delay = 1;
    $invite_this_reviewer_btn
        .on('click', function () {
            timer = setTimeout(function () {
                clicks++;
                if (validateTmpFormInvitation()) {
                    if (clicks === 1) {
                        inviteNewReviewer();
                    } else if (clicks === 2) {
                        validate_step1();
                    }
                } else {
                    clicks = 0;
                }
            }, delay);
        })
        .on('dblclick', function () {
            clearTimeout(timer);
        });

    // Bouton "retour": revient à l'écran 1 (sélection du relecteur)
    $('#back-button').click(function () {
        resetStep1();
        step1();
    });

    // Modification de la deadline de relecture
    $deadline_id.change(function () {
        let deadline = $(this).val();

        if (
            isISOdate(deadline) &&
            isValidDate(deadline) &&
            dateIsBetween(
                deadline,
                $(this).attr('attr-mindate'),
                $(this).attr('attr-maxdate')
            )
        ) {
            let msg = tinymce.get('body').getContent();
            msg = msg.replaceAll(
                /<span class="rating_deadline">(.*?)<\/span>/g,
                '<span class="rating_deadline">' +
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

// send reviewer invitation
function submit() {
    let url = $('#invitation-form').url();
    let docid = url.param('docid');

    if (validate_step2()) {
        tinyMCE.triggerSave();

        $.ajax({
            url: $('#invitation-form').attr('action'),
            type: 'POST',
            data: $('form').serialize(),
            success: function () {
                // refresh reviewers list
                let reviewers_container = $('#reviewers');
                reviewers_container.hide();
                reviewers_container.html(getLoader());
                reviewers_container.fadeIn();
                $.ajax({
                    url: JS_PREFIX_URL + 'administratepaper/displayinvitations',
                    type: 'POST',
                    data: { docid: docid, partial: false },
                    success: function (reviewers) {
                        $(reviewers_container).hide();
                        $(reviewers_container).html(reviewers);
                        $(reviewers_container).fadeIn();
                    },
                    error: function (xhr) {
                        $(reviewers_container).html(
                            getLoadingErrorAlert(xhr.status)
                        );
                    },
                });

                // refresh paper history
                let logs_container = $('#history .panel-body');
                logs_container.hide();
                logs_container.html(getLoader());
                logs_container.fadeIn();
                $.ajax({
                    url: JS_PREFIX_URL + 'administratepaper/displaylogs',
                    type: 'POST',
                    data: { docid: docid },
                    success: function (logs) {
                        $(logs_container).hide();
                        $(logs_container).html(logs);
                        $(logs_container).fadeIn();
                    },
                    error: function (xhr) {
                        $(logs_container).html(
                            getLoadingErrorAlert(xhr.status)
                        );
                    },
                });
            },
        });
    }
}

/**
 * Cancels the running account search: its answer no longer applies to the form
 */
function cancelCcsdUsersSearch() {
    if (ccsdUsersSearch) {
        ccsdUsersSearch.abort();
        ccsdUsersSearch = null;
    }
}

function resetStep1() {
    cancelCcsdUsersSearch();
    $('#step-2 .panel-title').html(translate('Inviter ce relecteur'));
    clearErrors();
    clicks = 0;

    // Effacer les liste des homonymes
    $homonym_users.empty();

    //Cacher les alerts
    if (!$alert_existlogin.text()) {
        $alert_existlogin.hide();
    }

    replaceClass($invite_this_reviewer_btn, 'btn-success', 'btn-default');
    $invite_this_reviewer_btn.prop('disabled', false);
    $loading_container.hide();
}

/**
 * Searches the directory for the accounts that may be invited to review the paper,
 * by e-mail address or by last name. A new search cancels the running one.
 * @param {{email: string}|{lastname: string}} criterion
 * @returns {Promise<{found: boolean, html: string}>} found: an account matches the search, offered or not;
 * html: the offered accounts
 */
function searchCcsdUsers(criterion) {
    cancelCcsdUsersSearch();
    ccsdUsersSearch = new AbortController();

    const userLang = document.getElementById('user_lang');
    const body = new URLSearchParams({
        ...criterion,
        paper_id: String(paper.id),
        user_lang: userLang ? userLang.value : '',
    });

    return fetch(JS_PREFIX_URL + 'administratepaper/displayccsdusers', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body,
        signal: ccsdUsersSearch.signal,
    }).then(function (response) {
        if (!response.ok) {
            throw new Error('DISPLAY_CCSD_USERS: ' + response.status);
        }
        return response.json();
    });
}

/**
 * A replaced search is ignored; a refused or failed one is reported in the form, which keeps what was typed
 * @param {Error} error
 */
function searchCcsdUsersFailed(error) {
    if (error && error.name === 'AbortError') {
        return;
    }
    console.log(error);
    resetStep1();

    const message = document.createElement('div');
    message.className = 'alert alert-danger';
    message.setAttribute('role', 'alert');
    message.textContent = translate(
        "Une erreur interne s'est produite, veuillez recommencer."
    );
    $loading_container.empty();
    $loading_container.append(message);
    $loading_container.show();
}

function set_reviewer_type(type) {
    $alert_existlogin.hide();
    type = Number(type);
    if (type === 0) {
        $homonym_users.hide();
    } else {
        $new_user.show();
        $homonym_users.show();
    }
}

// step1: reviewer selection
function step1() {
    $reviewerGuideline.show();
    $('#step-2').hide();
    $('#step-1').fadeIn();
}

// step 1 validation (new user)
function validate_step1() {
    let email = $email.val();
    // trimmed as in validateTmpFormInvitation(): the server refuses a pasted tab or line break
    let firstname = ($('#firstname').val() || '').trim();
    let lastname = ($('#lastname').val() || '').trim();
    let lang = $('#user_lang').val();

    let full_name = `${firstname} ${lastname}`.trim();

    let user = {
        id: null,
        email: email,
        full_name: full_name,
        locale: lang,
        firstname: firstname,
        lastname: lastname,
    };
    setInvitationValues(user, 3);
    step2();
}

// step 2: invitation e-mail
function step2() {
    // The reviewer is chosen: a late answer must not replace them
    cancelCcsdUsersSearch();
    // Erreurs step1
    clearErrors();
    $reviewerGuideline.hide();
    $('#step-1').hide();
    $('#step-2').fadeIn();
}

// step 2 validation
function validate_step2() {
    let errors = [];

    if (!$('#invitation-form').is(':visible')) {
        errors.push(translate('Veuillez choisir un relecteur'));
    }

    if (!isISOdate($deadline_id.val())) {
        errors.push(
            translate(
                'Veuillez saisir une date limite de relecture au format : AAAA-mm-jj'
            )
        );
    }

    if (!isValidDate($deadline_id.val())) {
        errors.push(translate("La date limite de relecture n'est pas valide"));
    }

    if (
        !dateIsBetween(
            $deadline_id.val(),
            $deadline_id.attr('attr-mindate'),
            $deadline_id.attr('attr-maxdate')
        )
    ) {
        let betweenMsg = translate(
            'La date limite de relecture doit être comprise entre'
        );
        betweenMsg += ' ';
        betweenMsg += $deadline_id.attr('attr-mindate');
        betweenMsg += ' ';
        betweenMsg += translate('et');
        betweenMsg += ' ';
        betweenMsg += $deadline_id.attr('attr-maxdate');

        errors.push(betweenMsg);
    }

    let body = tinymce.get('body').getContent();
    if (!body) {
        errors.push(
            translate('Veuillez saisir un message à destination du relecteur')
        );
    }
    if (!(body.indexOf('%%INVITATION_URL%%') >= 0)) {
        errors.push(
            translate(
                "Pensez à utiliser le tag %%INVITATION_URL%% pour que le relecteur puisse répondre à l'invitation"
            )
        );
    }

    if (errors.length) {
        show_errors(errors);
        return false;
    } else {
        return true;
    }
}

// Invitation not sent because the form expired: back to the invitation e-mail, as the editor wrote it
function restoreInvitationDraft(draft) {
    setInvitationValues(draft.reviewer, draft.reviewer.invitation_type, draft);
    step2();
}

// Subject and HTML body of the invitation: the ones written by the editor (draft), the template otherwise
function invitationText(user, type, locale, draft) {
    if (draft) {
        // The draft body is already the HTML of the editor
        return { subject: draft.subject, body: draft.body };
    }

    const tpl = templates[type];
    return {
        subject: replaceTags(tpl.subject[locale], user, locale),
        body: templateBodyToHtml(replaceTags(tpl.body[locale], user, locale, true)),
    };
}

// invitation default values
// type=1: known reviewer, type=2: new user
// draft: subject and body written by the editor, used instead of the template
function setInvitationValues(user, type, draft = null) {
    // Selection de la langue du template

    let locale = user.locale !== siteLocale ? defaultLocale : user.locale;

    // Si la langue préférée de l'utilisateur n'existe pas dans les langues disponibles du site
    if (!(locale in available_languages)) {
        if (available_languages.length > 1 && 'en' in available_languages) {
            // Si le site propose plusieurs langues, dont l'anglais, on sélectionne l'anglais par défaut
            locale = 'en';
        } else {
            // Sinon, on sélectionne la première langue disponible
            for (let lang in available_languages) {
                locale = lang;
                break;
            }
        }
    }

    user.invitation_type = type;
    $('#reviewer').val(JSON.stringify(user));

    let recipient = user.full_name + ' <' + user.email + '>';
    const { subject, body } = invitationText(user, type, locale, draft);

    $('#recipient').val(recipient);
    $('#subject').val(subject);
    //$('#body').val(body);

    let paper_title;
    if ($.type(paper.title) == 'object') {
        if (paper.title[locale]) {
            paper_title = paper.title[locale];
        } else
            for (let i in paper.title) {
                paper_title = paper.title[i];
                break;
            }
    } else {
        paper_title = paper.title;
    }

    let tags = [
        {
            text: translate("Délai de réponse à l'invitation"),
            value: translateInvitationDeadline(
                review['invitation_deadline'],
                locale
            ),
        },
        {
            text: translate("URL de réponse à l'invitation"),
            value: '%%INVITATION_URL%%',
        },
        { text: translate('Code de la revue'), value: review['code'] },
        { text: translate('Nom de la revue'), value: review['name'] },
        { text: translate("Id de l'article"), value: paper.id.toString() },
        { text: translate("Titre de l'article"), value: paper_title },
        { text: translate('Auteur(s)'), value: allAuthors },
        {
            text: translate('Nom complet du destinataire'),
            value: user.full_name,
        },
        { text: translate('E-mail du destinataire'), value: user.email },
        {
            text: translate("Nom complet de l'expéditeur"),
            value: editor.full_name,
        },
        { text: translate("E-mail de l'expéditeur"), value: editor.email },
        {
            text: translate("La page de l'article sur Episciences"),
            value: '%%PAPER_URL%%',
        },
        {
            text: translate("La page de l'article sur l'archive ouverte"),
            value: '%%PAPER_REPO_URL%%',
        },
    ];
    if (user.user_name) {
        tags.push({
            text: translate('Identifiant du destinataire'),
            value: user.user_name,
        });
    }
    if (user.screen_name) {
        tags.push({
            text: translate("Nom d'affichage du destinataire"),
            value: user.screen_name,
        });
    }
    if (contributor) {
        if (contributor.fullname) {
            tags.push({
                text: translate('Nom complet du contributeur'),
                value: contributor.fullname,
            });
        }
        if (contributor.email) {
            tags.push({
                text: translate('E-mail du contributeur'),
                value: contributor.email,
            });
        }

        if (contributor.user_name) {
            tags.push({
                text: translate('Identifiant du contributeur'),
                value: contributor.user_name,
            });
        }
        if (contributor.screen_name) {
            tags.push({
                text: translate("Nom d'affichage du contributeur"),
                value: contributor.screen_name,
            });
        }
    }
    // The editor inserts the values of the tags as HTML
    tags = tags.map(tag => ({ ...tag, value: htmlEntities(tag.value) }));

    let options = {
        init_instance_callback: function (editor) {
            editor.setContent(body);
        },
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
}

/**
 * replace all occurrences of a template tags by their real values
 * @param string
 * @param reviewer
 * @param locale
 * @param asHtml the template is HTML: the values are escaped
 * @returns {string}
 */
function replaceTags(string, reviewer, locale, asHtml = false) {
    const value = v => (asHtml ? htmlEntities(v) : v);
    let language = locale;
    let country = locale;
    let paper_title;

    if ($.type(paper.title) == 'object') {
        if (paper.title[locale]) {
            paper_title = paper.title[locale];
        } else
            for (let i in paper.title) {
                paper_title = paper.title[i];
                break;
            }
    } else {
        paper_title = paper.title;
    }

    string = string.replaceAll(
        '%%RATING_DEADLINE%%',
        value(getLocaleDate(review['rating_deadline'], { language, country }))
    );
    string = string.replaceAll(
        '%%INVITATION_DEADLINE%%',
        value(
            translateInvitationDeadline(review['invitation_deadline'], locale)
        )
    );
    string = string.replaceAll('%%REVIEW_CODE%%', value(review['code']));
    string = string.replaceAll('%%REVIEW_NAME%%', value(review['name']));
    // if we don't have a screen_name, we use the full_name
    string = reviewer.screen_name
        ? string.replaceAll(
              '%%RECIPIENT_SCREEN_NAME%%',
              value(reviewer.screen_name)
          )
        : string.replaceAll(
              '%%RECIPIENT_SCREEN_NAME%%',
              value(reviewer.full_name)
          );
    string = string.replaceAll(
        '%%RECIPIENT_USERNAME%%',
        value(reviewer.user_name)
    );
    string = string.replaceAll(
        '%%RECIPIENT_FULL_NAME%%',
        value(reviewer.full_name)
    );
    string = string.replaceAll('%%SENDER_FULL_NAME%%', value(editor.full_name));
    string = string.replaceAll('%%SENDER_EMAIL%%', value(editor.email));
    string = string.replaceAll('%%ARTICLE_ID%%', value(paper.id));
    string = string.replaceAll(
        '%%PERMANENT_ARTICLE_ID%%',
        value(paper.paperId)
    );
    string = string.replaceAll('%%ARTICLE_TITLE%%', value(paper_title));
    string = string.replaceAll(
        '%%CONTRIBUTOR_FULL_NAME%%',
        value(contributor.full_name)
    );
    string = string.replaceAll(
        '%%CONTRIBUTOR_EMAIL%%',
        value(contributor.email)
    );
    string = string.replaceAll('%%AUTHORS_NAMES%%', value(allAuthors));

    return string;
}

function show_errors(errors) {
    let html = '<div style="padding-left: 15px">';
    html +=
        '<div style="margin-bottom: 5px; color: red"><strong>' +
        translate('Erreurs :') +
        '</strong></div>';
    for (let i in errors) {
        html +=
            '<div style="margin-left: 10px; color: red"> * ' +
            htmlEntities(errors[i]) +
            '</div>';
    }
    html += '</div>';

    if (!$('.form-errors .errors').length) {
        $('.form-errors').append('<div class="errors">' + html + '</div>');
    } else {
        $('.form-errors .errors').html(html);
    }
}

/**
 * The rows of a list of reviewers select their reviewer, with the mouse or the keyboard (Enter, Space)
 * @param self_users reviewers of the list, by uid
 * @param {string} self_id id of the table of the list
 */
function reviewers_init(self_users, self_id) {
    const table = document.getElementById(self_id);
    if (!table) {
        return;
    }

    table.querySelectorAll('tbody tr[id]').forEach(function (row) {
        row.tabIndex = 0;
        // Assigned, not added: the list is initialised again at every drawing
        row.onclick = function () {
            inviteListedReviewer(row, self_users);
        };
        row.onkeydown = function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                inviteListedReviewer(row, self_users);
            }
        };
    });
}

/**
 * @param {HTMLElement} row row of a list of reviewers (id ending with the uid)
 * @param self_users reviewers of the list, by uid
 */
function inviteListedReviewer(row, self_users) {
    const match = row.id.match(/(\d+)$/);
    const reviewer = match ? self_users[match[1]] : undefined;
    if (!reviewer) {
        return;
    }
    reviewer.id = match[1];
    setInvitationValues(reviewer, 1);
    step2();
}

function dt_init(self_id, self_reviewers) {
    // initialisation
    $('#' + self_id)
        .on('init.dt', function () {
            reviewers_init(self_reviewers, self_id);
        })
        .on('draw.dt', function () {
            reviewers_init(self_reviewers, self_id);
        })
        .dataTable({
            stateSave: true,
            dom: "<'dt-header row'<'left col-xs-6'l><'right col-xs-6'f>r>t<'dt-footer row'<'left col-xs-6'i><'right col-xs-6'p>>",
            pagingType: 'numbers',
            order: [
                [1, 'asc'],
                [0, 'asc'],
            ],
            autoWidth: true,
            language: {
                lengthMenu:
                    translate('Afficher') + ' _MENU_ ' + translate('lignes'),
                search: translate('Filtrer les relecteurs') + ' ',
                zeroRecords: translate('Aucun résultat'),
                info:
                    translate('Lignes') +
                    ' _START_ ' +
                    translate('à') +
                    ' _END_, ' +
                    translate('sur') +
                    ' _TOTAL_ ',
                infoEmpty: translate('Aucun résultat affiché'),
                infoFiltered: '(' + translate('filtrés sur les') + ' _MAX_)',
                paginate: { sPrevious: '', sNext: '' },
            },
        });
}

/**
 * Affiche tous les utilisateurs ayant le même prénom et nom lors de l'invitation d'un nouvel utilisateur
 * @param html
 */
function displayHomonymUsers(html) {
    $homonym_users.empty();
    $homonym_users.append(html);
    $homonym_users.show();
}

/**
 * Accounts found with the e-mail address of the new reviewer: one of them is to be chosen
 * @param html
 */
function displayDuplicateUsers(html) {
    $alert_existlogin.empty();
    canReplaceClass = false;
    $invite_this_reviewer_btn.hide();
    $alert_existlogin.append(html);
    hideElements();
    $alert_existlogin.show();
}

/**
 * Searches the accounts with the e-mail address of the new reviewer
 * @param {function(): void} [onUnknown] called when no account has this address
 */
function checkEmail(onUnknown) {
    const email = $email.val();

    unknownEmail = null;
    $loading_container.html(getLoader());
    $loading_container.show();
    $invite_this_reviewer_btn.prop('disabled', true);

    searchCcsdUsers({ email: email })
        .then(function (result) {
            checkDuplicateUser(result);
            if (result.found) {
                return;
            }
            unknownEmail = email;
            if (onUnknown) {
                onUnknown();
            }
        })
        .catch(searchCcsdUsersFailed);
}

/**
 * First click on "invite this reviewer": the homonyms are searched once the e-mail address is known to have no
 * account. The address is searched again when its search failed or was cancelled.
 */
function inviteNewReviewer() {
    if (unknownEmail !== $email.val()) {
        checkEmail(inviteNewReviewer);
        return;
    }

    clicks = 1;
    checkHomonyms();
    replaceClass($invite_this_reviewer_btn, 'btn-default', 'btn-success');
}

/**
 * Vérification et affichage des homonymes
 */

function checkHomonyms() {
    $loading_container.html(getLoader());
    $loading_container.show();

    // Détection d'homonymes (recherche par nom)
    $invite_this_reviewer_btn.prop('disabled', true);
    searchCcsdUsers({ lastname: $lastName.val().trim() })
        .then(function (result) {
            if (result.found) {
                displayHomonymUsers(result.html);
            } else {
                // Nouvel utilisateur (compte temporaire)
                validate_step1();
            }
            $loading_container.hide();
            $invite_this_reviewer_btn.prop('disabled', false);
        })
        .catch(searchCcsdUsersFailed);
}

// Named character references decoded by browsers without their final semicolon (case-sensitive);
// same list as Episciences\User\Validate\PersonName
const LEGACY_REFERENCES = new RegExp(
    `&(?:${[
        'Aacute|aacute|Acirc|acirc|acute|AElig|aelig|Agrave|agrave|AMP|amp|Aring|aring|Atilde|atilde',
        'Auml|auml|brvbar|Ccedil|ccedil|cedil|cent|COPY|copy|curren|deg|divide|Eacute|eacute|Ecirc|ecirc',
        'Egrave|egrave|ETH|eth|Euml|euml|frac12|frac14|frac34|GT|gt|Iacute|iacute|Icirc|icirc|iexcl',
        'Igrave|igrave|iquest|Iuml|iuml|laquo|LT|lt|macr|micro|middot|nbsp|not|Ntilde|ntilde|Oacute',
        'oacute|Ocirc|ocirc|Ograve|ograve|ordf|ordm|Oslash|oslash|Otilde|otilde|Ouml|ouml|para|plusmn',
        'pound|QUOT|quot|raquo|REG|reg|sect|shy|sup1|sup2|sup3|szlig|THORN|thorn|times|Uacute|uacute',
        'Ucirc|ucirc|Ugrave|ugrave|uml|Uuml|uuml|Yacute|yacute|yen|yuml',
    ].join('|')})`
);

/**
 * Whether a typed name is plain text; same rule as Episciences\User\Validate\PersonName, which decides
 * @param {string} name
 * @returns {boolean}
 */
function isPlainTextName(name) {
    return (
        !/[<>\p{Cc}]|&(?:#\d|#x[0-9a-f]|[a-z][a-z0-9]*;)/iu.test(name) &&
        !LEGACY_REFERENCES.test(name)
    );
}

/**
 * Valide le formulaire : inviter un nouveau relecteur
 * @returns {boolean}
 */

function validateTmpFormInvitation() {
    let errors = [];
    const lastName = $lastName.val().trim();
    // optional, and absent from the current form
    const firstName = ($firstName.val() || '').trim();
    if (!$email.val() || !isEmail($email.val())) {
        errors.push(translate('Veuillez entrer une adresse e-mail valide'));
    }

    if (!lastName) {
        if (errors.length > 0) {
            errors[0] = errors[0] + ' ' + translate('et un nom');
        } else {
            errors.push(translate('Veuillez entrer un nom'));
        }
    }

    if (!isPlainTextName(lastName) || !isPlainTextName(firstName)) {
        errors.push(
            translate(
                'Un nom ou un prénom ne peut contenir ni les signes < et >, ni code HTML, ni caractère de contrôle.'
            )
        );
    }

    if (errors.length) {
        show_errors(errors);
        return false;
    }
    return true;
}

/**
 * remplace la classe d'un element
 * @param element
 * @param old_name
 * @param new_name
 */
function replaceClass(element, old_name, new_name) {
    if (canReplaceClass && element.hasClass(old_name)) {
        element.removeClass(old_name);
        element.addClass(new_name);
    }
}

/**
 * Vérification et affichage des doublons
 * @param {{found: boolean, html: string}} result search by e-mail address
 */
function checkDuplicateUser(result) {
    $alert_existlogin.empty();
    resetStep1();
    canReplaceClass = true;

    if (result.found) {
        displayDuplicateUsers(result.html);
    }
}

function hideElements() {
    $lastname_element.hide();
    $firstname_element.hide();
    $user_lang_element.hide();
}

function showElements() {
    $lastname_element.show();
    $firstname_element.show();
    $user_lang_element.show();
}

function translateInvitationDeadline(str, locale) {
    let sStr = str.split(' ');
    return sStr[0] + ' ' + translate(sStr[1], locale);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        resetStep1,
        searchCcsdUsers,
        searchCcsdUsersFailed,
        set_reviewer_type,
        step1,
        validate_step1,
        step2,
        validate_step2,
        setInvitationValues,
        replaceTags,
        show_errors,
        reviewers_init,
        dt_init,
        displayHomonymUsers,
        displayDuplicateUsers,
        checkEmail,
        inviteNewReviewer,
        checkHomonyms,
        validateTmpFormInvitation,
        replaceClass,
        checkDuplicateUser,
        hideElements,
        showElements,
        inviteListedReviewer,
        translateInvitationDeadline,
        submit,
        restoreInvitationDraft,
    };
}
