var openedPopover = null;

function getTags() {
    let paper_title = '';

    if ($.type(paper.title) === 'object') {
        if (paper.title[locale]) {
            paper_title = paper.title[locale];
        } else {
            paper_title = paper.title[0];
        }
    } else {
        paper_title = paper.title;
    }

    let tags = [
        {text: translate('Code de la revue'), value: review['code']},
        {text: translate('Nom de la revue'), value: review['name']},
        {text: translate("Id de l'article"), value: paper.id.toString()},
        {text: translate("Titre de l'article"), value: paper_title},
    ];

    if (paper_ratings) {
        tags.push({
            text: translate('Rapports de relecture'),
            value: paper_ratings,
            // reports rendered as HTML by the server
            html: true,
        });
    }

    if (author) {
        if (author.fullname) {
            tags.push({
                text: translate('Nom complet du contributeur'),
                value: author.fullname,
            });
        }
        if (author.email) {
            tags.push({
                text: translate('E-mail du contributeur'),
                value: author.email,
            });
        }

        if (author.user_name) {
            tags.push({
                text: translate('Identifiant du contributeur'),
                value: author.user_name,
            });
        }
        if (author.screen_name) {
            tags.push({
                text: translate("Nom d'affichage du contributeur"),
                value: author.screen_name,
            });
        }
    }

    if (sender) {
        if (sender.fullname) {
            tags.push({
                text: translate("Nom complet de l'expéditeur"),
                value: sender.fullname,
            });
        }
        if (sender.mail) {
            tags.push({
                text: translate("E-mail de l'expéditeur"),
                value: sender.mail,
            });
        }
        if (sender.screen_name) {
            tags.push({
                text: translate("Nom d'affichage de l'expéditeur"),
                value: sender.screen_name,
            });
        }
    }

    return tags;
}

$(document).ready(function () {
    // Désactivation de la possibilité de mettre à jour des métadonnées pour les versions temporaires d'un article.
    $('#update_metadata').prop('disabled', true);

    if (paper.repository != 0) {
        $('#update_metadata').prop('disabled', false);
    }

    let options = {
        convert_urls: false,
        menubar: false,
        tags: getTags(),
        height: 400,
        plugins: 'lists link image code fullscreen table',
        external_plugins: {
            inserttag: ES_TAGS_PLUGIN_URL,
        },
        toolbar1:
            'bold italic underline | inserttag | undo redo | alignleft aligncenter alignright alignjustify | bullist numlist | link image | code ',
    };

    __initMCE('.full_mce', undefined, options);

    // Avoid ARIA warning: don't hide a modal while a descendant still has focus.
    // Bootstrap toggles aria-hidden on hide; blurring prevents "Blocked aria-hidden..." messages.
    $(document).on('hide.bs.modal', '.modal', function () {
        if (document.activeElement && this.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });

    $('#confirmNewVersion').on('click', function (e) {
        if (!$('#commentNewVersion').tinymce().getContent()) {
            alert(
                translate(
                    'Veuillez renseigner le champ "Modifications à apporter"'
                )
            );
            e.preventDefault();
        }
    });

    $('.submit-modal').click(function () {
        const $modalContent = $(this).closest('.modal-content');
        // Submit only the visible form, ignoring hidden auxiliary forms (e.g. contacts picker)
        const $visibleForm = $modalContent.find('.modal-body form:visible').first();
        if ($visibleForm.length) {
            $visibleForm.submit();
            return;
        }
        $modalContent.find('form').first().submit();
    });

    // Reviewer context menu — event delegation survives AJAX replacement of #reviewers
    $(document).on('click', '#reviewers .reviewer .popover-link', function () {
        getReviewerMenu(this);
    });

    $(document).on('click', '#reviewers .go_to_rating', function () {
        var uid = $(this).data('uid');
        $('#rating-' + uid).collapse('show');
    });

    // logs ******************************

    // search in logs (input)
    let history_search = $('.history-search');
    history_search.keyup(function () {
        searchLogs();
    });
    history_search.on('paste', function () {
        setTimeout(function () {
            searchLogs();
        }, 100);
    });

    // filter logs by date (popover)
    let history_popover_content = $('#history-popover-content');
    let popover_button = $('.popover-button');
    popover_button
        .popover({
            html: true,
            placement: 'bottom',
            template:
                '<div class="popover history-date-popover" role="tooltip"><div class="arrow"></div><h3 class="popover-title"></h3><div class="popover-content"></div></div>',
            content: function () {
                return history_popover_content.html();
            },
        })
        .on('shown.bs.popover', function () {
            // datepickers init
            let history_filter_start = $('#history-filter-start');
            let history_filter_end = $('#history-filter-end');
            history_filter_start.datepicker();
            history_filter_end.datepicker();
            $('.history-filters .datepicker-button').click(function () {
                // .next() would hit the sr-only <label> sitting between the
                // icon and the input; target the input itself instead.
                $(this).siblings('input').datepicker('show');
            });

            // default values

            let default_start = history_popover_content
                .find('input[name="history-filter-start"]')
                .val();
            let default_end = history_popover_content
                .find('input[name="history-filter-end"]')
                .val();
            history_filter_start.val(default_start);
            history_filter_end.val(default_end);

            // popover buttons init
            $('.popover .cancel').click(function () {
                history_popover_content
                    .find('input[name="history-filter-start"]')
                    .val('');
                history_popover_content
                    .find('input[name="history-filter-end"]')
                    .val('');
                filterLogs('', '');
                popover_button.popover('hide');
            });
            $('.popover .submit').click(function () {
                history_popover_content
                    .find('input[name="history-filter-start"]')
                    .val(history_filter_start.val());
                history_popover_content
                    .find('input[name="history-filter-end"]')
                    .val(history_filter_end.val());
                filterLogs(
                    history_filter_start.val(),
                    history_filter_end.val()
                );
                popover_button.popover('hide');
            });
        });

    // update deadline
    $("[id$='-revision-deadline']").on('change keyup paste', function () {
        let $minorSubmit = $('button[id^="submit-modal-minor-revision"]');
        let $majorSubmit = $('button[id^="submit-modal-major-revision"]');

        let locale =
            author && author.langueid !== siteLocale
                ? defaultLocale
                : author.langueid;

        let deadline = $(this).val();

        let isValid = isRequiredRevisionDeadline ? deadline !== '' : true; // configurable, see journal's settings

        if (deadline !== '') {
            if (!isISOdate(deadline) || !isValidDate(deadline)) {
                alert(
                    translate(
                        "La date limite de révision n'est pas valide : Veuillez saisir une date limite de révision au format : AAAA-mm-jj."
                    )
                );
                disableModalSubmitButton($minorSubmit);
                disableModalSubmitButton($majorSubmit);
                return;
            }
        }

        if (isValid) {
            let id = $(this).attr('id');

            let messageId = id.substring(0, id.length - 8) + 'message'; // 8: length (deadline)

            let oBody = getObjectNameFromTinyMce(messageId); // object

            updateDeadlineTag(oBody, 'revision_deadline', deadline, locale);

            enableModalSubmitButton($minorSubmit);
            enableModalSubmitButton($majorSubmit);
        } else {
            disableModalSubmitButton($minorSubmit);
            disableModalSubmitButton($majorSubmit);
        }
    });

    // show and hide citations to avoid big listing page
    $('button[id^="btn-show-citations"]').click(function () {
        $('div#list-citations').show();
        $('#btn-hide-citations').show();
        $('#btn-show-citations').hide();
    });
    $('button[id^="btn-hide-citations"]').click(function () {
        $('div#list-citations').hide();
        $('#btn-hide-citations').hide();
        $('#btn-show-citations').show();
    });
    // Co-authors in Cc of the paper modals ("<a@b>;<c@d>")
    function coAuthorsEmails($modal) {
        const value = $modal.find('input#coauthormail').val() || '';
        return value.split(';').map(e => e.trim()).filter(e => e);
    }

    function addCoAuthorsInCc($modal) {
        const form = $modal.find('input[id$="-cc"]').closest('form').get(0);
        if (!form) {
            return;
        }
        coAuthorsEmails($modal).forEach(email => {
            addRecipient('cc', email, 'manual', { silent: true, form });
        });
    }

    $('input#copycoauthor').click(function () {
        let $modal = $('.modal.in, .modal.show').first();
        if ($(this).prop('checked')) {
            addCoAuthorsInCc($modal);
        } else {
            const form = $modal.find('input[id$="-cc"]').closest('form').get(0);
            coAuthorsEmails($modal).forEach(email => {
                epRemoveRecipientByEmail(form, EpMailCombobox.extractEmail(email));
            });
        }
    });

    // Auto-add co-authors to CC when modal opens if checkbox is checked by default
    $(document).on('shown.bs.modal', '.modal', function () {
        let $modal = $(this);
        let $checkbox = $modal.find('input#copycoauthor');
        if ($checkbox.length && $checkbox.prop('checked')) {
            addCoAuthorsInCc($modal);
        }
    });
});

// filter logs
function filterLogs(from, to) {
    if (from || to) {
        $('.history-datepicker-button').css('border', '1px solid #ff9d00');
    } else {
        $('.history-datepicker-button').css('border', '1px solid #ccc');
    }
    $('.history-logs div.log-entry')
        .show()
        .filter(function () {
            return (
                (from && Date.parse($(this).data('date')) < Date.parse(from)) ||
                (to && Date.parse($(this).data('date')) > Date.parse(to))
            );
        })
        .hide();
}

// search logs (paper history)
function searchLogs() {
    let input = $('.history-search').val();

    if (input) {
        $('.history-search').css('border', '1px solid #ff9d00');
    } else {
        $('.history-search').css('border', '1px solid #ccc');
    }

    // Escape regex special characters: the input is a plain-text search term
    let escapedInput = input.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    let re = new RegExp(escapedInput, 'i'); // "i" means it's case-insensitive
    $('.history-logs div.log-entry')
        .show()
        .filter(function () {
            return !re.test($(this).text());
        })
        .hide();
}

/**
 * "See profile" item of a context menu: the URLs come from the server (data-profile-url,
 * data-profile-card, built by the router and given only when the visitor may see the profile).
 * The link opens the profile dialog (public/js/user/profile-dialog.js).
 * @param {HTMLElement} button
 * @returns {string}
 */
function profileMenuItem(button) {
    const profileUrl = button.dataset.profileUrl;
    if (!profileUrl) {
        return '';
    }

    return (
        '<li><a href="' +
        htmlEntities(profileUrl) +
        '" data-profile-dialog data-profile-card="' +
        htmlEntities(button.dataset.profileCard || '') +
        '" aria-haspopup="dialog">' +
        '<span class="glyphicon glyphicon-user" style="margin-right: 5px" aria-hidden="true"></span> ' +
        htmlEntities(translate('Voir le profil')) +
        '</a></li>'
    );
}

/**
 * Whether the reviewer menu offers "Remove this reviewer": a pending or expired invitation (removing the
 * reviewer cancels it and stops the expired invitation reminder), or a reviewer whose report is not started.
 * Not offered on the expired invitation of a reviewer invited again since: removing them would cancel the newer
 * invitation or the review, the actions are on the newer invitation.
 * @param {string} status invitation status (pending, expired, active, uninvited...)
 * @param {number} rating report status (0: not started)
 * @param {boolean} reinvited the reviewer has a newer invitation (only set on expired invitations)
 * @returns {boolean}
 */
function canRemoveReviewer(status, rating, reinvited = false) {
    if (status === 'expired') {
        return !reinvited;
    }

    if (status === 'pending') {
        return true;
    }

    return (status === 'active' || status === 'uninvited') && rating === 0;
}

function getReviewerMenu(button) {
    let docid = $(button).data('docid');
    let uid = $(button).data('uid');
    let byUid = $(button).data('by_uid');
    let aid = $(button).data('aid');
    let tmp = $(button).data('tmp');
    let status = $(button).data('status');
    let rating = $(button).data('rating');
    // expired invitation of a reviewer invited again since: the actions are on the newer invitation
    let reinvited = $(button).data('reinvited') === 1;
    let canBeReviewed = JSON.parse($(button).data('can_be_reviewed'));

    // Toggle : est-ce qu'on ouvre ou est-ce qu'on ferme le popup ?
    if (openedPopover && openedPopover === uid) {
        openedPopover = null;
        return false;
    } else {
        openedPopover = uid;
    }

    $('.popover-link').popover('destroy');

    let content = '<ul class="context-menu">';

    if (!tmp) {
        content += profileMenuItem(button);
    }

    if (uid !== byUid) {
        content += '<li>';
        content +=
            '<a class="modal-opener" href="' +
            JS_PREFIX_URL +
            'administratemail/send/recipient/' +
            uid +
            '/paper/' +
            docid;
        if (tmp) content += '/tmp/1';
        content += '" ';
        content += 'data-width="50%" ';
        content += 'title="' + translate('Contacter un relecteur') + '">';
        content +=
            '<span class="glyphicon glyphicon-envelope" style="margin-right: 5px"></span> ' +
            translate('Contacter ce relecteur');
        content += '</a>';
        content += '</li>';
    }

    if (canBeReviewed && status === 'expired' && !reinvited) {
        let href = '#';

        content += '<li>';
        content += '<a href="' + href + '" ';
        content += 'onclick = "reinviteReviewer(' + docid + ',' + uid + ')" ';
        content += 'title="' + translate('Réinviter ce relecteur') + '">';
        content +=
            '<span class="glyphicon glyphicon-repeat" style="margin-right: 5px"></span> ' +
            translate('Réinviter ce relecteur') +
            '</a></li>';
    }

    if (
        canBeReviewed &&
        rating !== 2 &&
        (status === 'active' || status === 'pending')
    ) {
        content += '<li>';
        content +=
            '<a class="modal-opener" href="' +
            JS_PREFIX_URL +
            'administratepaper/updatedeadline/aid/' +
            aid +
            '" ';
        content += 'data-width="50%" ';
        content += 'data-callback="submit" ';
        content +=
            'title="' +
            translate('Modification de la date limite de rendu de relecture') +
            '">';
        content +=
            '<span class="glyphicon glyphicon-calendar" style="margin-right: 5px"></span> ' +
            translate('Modifier la date limite de rendu de la relecture') +
            '</a></li>';
    }

    if (
        canBeReviewed &&
        !reinvited &&
        (status === 'pending' || status === 'expired')
    ) {
        content += '<li>';
        content +=
            '<a class="modal-opener" href="' +
            JS_PREFIX_URL +
            'administratepaper/acceptreviewerinvitation/aid/' +
            aid +
            '" ';
        content += 'data-width="50%" ';
        content += 'data-callback="submit" ';
        content +=
            'title="' +
            translate("Accepter l'invitation à la place du relecteur") +
            '">';
        content +=
            '<span class="glyphicon glyphicon-ok" style="margin-right: 5px"></span> ' +
            translate("Accepter l'invitation à la place du relecteur") +
            '</a></li>';
    }

    if (canRemoveReviewer(status, rating, reinvited)) {
        let href =
            JS_PREFIX_URL + 'administratepaper/removereviewer/aid/' + aid;

        if (status === 'uninvited') {
            href += '/status/' + status;
        }

        content += '<li>';
        content += '<a class="modal-opener" href="' + href + '" ';
        content += 'data-width="50%" ';
        content += 'data-callback="submit" ';
        content += 'title="' + translate('Retirer un relecteur') + '">';
        content +=
            '<span class="glyphicon glyphicon-remove" style="margin-right: 5px"></span> ' +
            translate('Retirer ce relecteur') +
            '</a></li>';
    }

    if (
        canBeReviewed &&
        (status === 'active' || status === 'uninvited') &&
        (rating === 0 || rating === 1)
    ) {
        content += '<li>';
        content +=
            '<a href="' +
            JS_PREFIX_URL +
            'paper/rating?id=' +
            docid +
            '&reviewer_uid=' +
            uid +
            '&byUid=' +
            byUid +
            '"  ';
        content += 'data-callback="submit"';
        content +=
            'title="' +
            translate("Remplir l'évaluation pour le compte de ce relecteur") +
            '">';
        content +=
            '<span class="glyphicon glyphicon-edit" style="margin-right: 5px"></span> ' +
            translate('Télécharger le rapport du relecteur') +
            '</a></li>';
    }
    if (
        canBeReviewed &&
        (status === 'active' || status === 'uninvited') &&
        rating === 2
    ) {
        content += '<li>';
        content +=
            '<a href="' +
            JS_PREFIX_URL +
            'administratepaper/refreshrating/id/' +
            docid +
            '/reviewer_uid/' +
            uid +
            '" class="js-refresh-rating" ';
        content += 'data-callback="submit"';
        content +=
            'title="' +
            translate('Permettre au relecteur de modifier son évaluation') +
            '">';
        content +=
            '<span class="glyphicon glyphicon-refresh" style="margin-right: 5px"></span> ' +
            translate('Autoriser la modification de la relecture') +
            '</a></li>';
    }

    //content += '<li><a href="#"><span class="glyphicon glyphicon-remove" style="margin-right: 5px"></span> ' + translate('Supprimer ce relecteur')+'</a></li>';
    content += '</ul>';

    $(button)
        .popover({
            placement: 'bottom',
            html: true,
            content: content,
        })
        .popover('show');
}

function showForm(name) {
    console.log('ok');
    hideForms();
    $('#change-status-group').hide();
    $('#' + name + '-form').fadeIn();
    // scrollTo($('#'+name+'-form'), $('#suggeststatus'));
}

function hideForm(name) {
    $('#' + name + '-form').hide();
}

function hideForms() {
    $('div[id$=-form]').hide();
}

function cancel() {
    hideForms();
    $('#change-status-group').fadeIn();
}

/**
 *
 * @param button
 * @param docId
 */
function getPublicationDateForm(button, docId) {
    let request = getCommonForm(
        button,
        docId,
        JS_PREFIX_URL + 'administratepaper/publicationdateform'
    );
    // false: the click closed the form opened by the same button
    if (request === false) {
        return;
    }

    let popoverParams = {
        placement: 'bottom',
        container: 'body',
        html: true,
        content: getLoader(),
    };

    request.done(function (result) {
        // Destruction du popup de chargement
        $(button).popover('destroy');
        openedPopover = null;
        // Affichage du formulaire dans le popover
        popoverParams.content = result;
        $(button).popover(popoverParams).popover('show');

        let formAction =
            JS_PREFIX_URL + 'administratepaper/savepublicationdate';

        $('form[action^="' + formAction + '"]').on('submit', function () {
            let $publicationDate = $('#publication-date');
            // Traitement AJAX du formulaire
                // The action returns a localized date as plain text, not JSON
            let sRequest = ajaxRequest(
                formAction,
                $(this).serialize() + '&docid=' + docId,
                    'POST'
            );
            sRequest.fail(alertPaperDateRefusal);
            sRequest.done(function (response) {
                // Destruction du popup
                $(button).popover('destroy');

                if (response) {
                    $publicationDate.html(response);
                    refreshPaperHistory(docId);
                } else {
                    alert(translate('Veuillez indiquer une date valide'));
                }
            });
            return false;
        });
    });
}

/**
 * Explains why the server refused to change a date of the paper (expired page, permissions...)
 * @param {{responseJSON?: {message?: string}}|undefined} jqXHR
 */
function alertPaperDateRefusal(jqXHR) {
    const response = jqXHR && jqXHR.responseJSON;
    alert(
        (response && response.message) || translate('Une erreur est survenue.')
    );
}

/** DOI regex pattern — must match the pattern used in savedoiAction PHP. */
const DOI_PATTERN = /^10\.\d{4,9}\/[-._;()/:A-Z0-9]+$/i;

/**
 * Validate a DOI string: non-empty and matching the expected format.
 *
 * Pure function — no DOM access, easy to unit-test.
 *
 * @param {string} value
 * @returns {{ valid: boolean, error: string }}
 */
function validateDoiInput(value) {
    if (!value) {
        return {valid: false, error: 'DOI cannot be empty.'};
    }
    if (!DOI_PATTERN.test(value)) {
        return {
            valid: false,
            error: 'Invalid DOI format. Expected: 10.XXXX/suffix',
        };
    }
    return {valid: true, error: ''};
}

/**
 * Update the DOI text displayed on the page after a successful save.
 *
 * Pure DOM function — no network access, easy to unit-test.
 *
 * @param {string} doi
 */
function updateDoiDisplay(doi) {
    const doiLink = document.getElementById('doi-link');
    if (doiLink) {
        // Use textContent to prevent any HTML injection from a server-provided DOI.
        doiLink.textContent = '\u00A0' + doi;
    }

    const paperDoiAnchor = document.querySelector('div.paper-doi a');
    if (paperDoiAnchor) {
        paperDoiAnchor.textContent = doi;
    }
}

/**
 * Load and display the DOI edit form in a popover, then handle submission.
 *
 * Fixes over the original implementation:
 *  - The `url` parameter is now forwarded to getCommunForm.
 *  - Empty DOI and format validation before sending the request.
 *  - Native fetch() replaces the jQuery ajaxRequest wrapper.
 *  - Event handler is attached to a fresh form element on every popover open,
 *    preventing duplicate handler stacking.
 *  - All server-provided HTML is sanitized before insertion.
 *  - Errors are surfaced to the user inside the popover.
 *
 * @param {HTMLElement} button
 * @param {string|number} docId
 * @param {string} [url]
 */
function getDoiForm(
    button,
    docId,
    url = JS_PREFIX_URL + 'administratepaper/doiform'
) {
    const jqxhr = getCommonForm(button, docId, url);
    if (jqxhr === false) {
        return;
    }

    // Wrap the jQuery JQXHR in a native Promise so the handler below is
    // jQuery-free and straightforward to reason about.
    Promise.resolve(jqxhr)
        .then(function (formHtml) {
            // Replace the loading popover with the actual form.
            $(button).popover('destroy');
            openedPopover = null;

            const popoverParams = {
                placement: 'bottom',
                container: 'body',
                html: true,
                content:
                    typeof sanitizeHTML === 'function'
                        ? sanitizeHTML(formHtml)
                        : formHtml,
            };
            $(button).popover(popoverParams).popover('show');
            let saveDoiUrl = JS_PREFIX_URL + 'administratepaper/savedoi';
            // Bootstrap 3 popover('show') is synchronous — the form is in the DOM now.
            const form = document.querySelector(
                'form[action^="' + saveDoiUrl + '"]'
            );
            if (!form) {
                return;
            }

            form.addEventListener('submit', async function (event) {
                event.preventDefault();

                // Clear any previous inline error message.
                const existingError = form.querySelector('.doi-form-error');
                if (existingError) {
                    existingError.remove();
                }

                const doiInput = form.querySelector('input[name="doi"]');
                const doiValue = doiInput ? doiInput.value.trim() : '';

                const validation = validateDoiInput(doiValue);
                if (!validation.valid) {
                    const errEl = document.createElement('p');
                    errEl.className = 'doi-form-error text-danger';
                    errEl.textContent = validation.error;
                    form.prepend(errEl);
                    return;
                }

                const submitBtn = form.querySelector('[type="submit"]');
                if (submitBtn) {
                    submitBtn.disabled = true;
                }

                try {
                    const body = new URLSearchParams(new FormData(form));
                    body.set('paperid', String(docId));

                    const response = await fetch(saveDoiUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-Token':
                                document.querySelector('meta[name="csrf-token"]')?.content || '',
                        },
                        body,
                    });

                    if (!response.ok) {
                        const refusal = doiRefusalMessage(response.status);
                        if (refusal) {
                            showDoiRequestError(
                                form,
                                'doi-form-error text-danger',
                                { error: refusal },
                                submitBtn
                            );
                            return;
                        }
                        throw new Error('Server error ' + response.status);
                    }

                    const data = await response.json();

                    if (!data.success) {
                        showDoiRequestError(
                            form,
                            'doi-form-error text-danger',
                            data,
                            submitBtn
                        );
                        return;
                    }

                    // Extract the real DOCID from the hidden form field. The form element
                    // remains accessible in JS memory even after popover('destroy') removes
                    // it from the DOM.
                    const docidHidden = form.querySelector(
                        'input[name="docid"]'
                    );
                    const actualDocId = docidHidden
                        ? String(docidHidden.value)
                        : String(docId);

                    $(button).popover('destroy');

                    // 1. Update the DOI link — build an <a> element via DOM API (XSS-safe).
                    const doiLinkEl = document.getElementById('doi-link');
                    if (doiLinkEl) {
                        const doiUrl = 'https://doi.org/' + data.doi;
                        const anchor = document.createElement('a');
                        anchor.rel = 'noopener noreferrer';
                        anchor.href = doiUrl;
                        anchor.textContent = doiUrl;
                        doiLinkEl.replaceChildren(anchor);
                    }

                    // 2. Replace the status badge with "Assigned" — built via DOM API.
                    const doiStatusEl = document.getElementById('doi-status');
                    if (doiStatusEl) {
                        const badgeLabel =
                            typeof translate === 'function'
                                ? translate('Assigned')
                                : 'Assigned';
                        const badge = document.createElement('span');
                        badge.className = 'label label-primary';
                        badge.textContent = badgeLabel;
                        doiStatusEl.replaceChildren(
                            badge,
                            document.createTextNode('\u00A0')
                        );
                    }

                    // 3. Build the "Cancel DOI" button and replace the trigger button.
                    const cancelLabelText =
                        typeof translate === 'function'
                            ? translate('Annuler le DOI')
                            : 'Cancel DOI';
                    const cancelBtn = document.createElement('button');
                    cancelBtn.id = 'removeDoi';
                    cancelBtn.className = 'btn btn-default btn-sm popover-link';
                    cancelBtn.style.marginLeft = '5px';
                    cancelBtn.dataset.paperid = String(docId);
                    cancelBtn.dataset.docid = actualDocId;

                    const icon = document.createElement('span');
                    icon.className = 'fa-solid fa-rotate-left';
                    icon.style.marginRight = '5px';
                    cancelBtn.appendChild(icon);
                    cancelBtn.appendChild(
                        document.createTextNode(cancelLabelText)
                    );
                    cancelBtn.addEventListener('click', function () {
                        removeDoi(cancelBtn, docId, actualDocId, data.doi);
                    });
                    button.replaceWith(cancelBtn);

                    // 4. Update other DOI references on the page (e.g. paper header).
                    const paperDoiAnchor =
                        document.querySelector('div.paper-doi a');
                    if (paperDoiAnchor) {
                        paperDoiAnchor.textContent = data.doi;
                    }
                } catch (err) {
                    const errEl = document.createElement('p');
                    errEl.className = 'doi-form-error text-danger';
                    errEl.textContent = 'Network error. Please try again.';
                    form.prepend(errEl);
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                    console.error('[getDoiForm] Fetch error:', err);
                }
            });
        })
        .catch(function () {
            $(button).popover('destroy');
            openedPopover = null;
        });
}

function closeResult() {
    $('button').popover('destroy');
}

/**
 * Redirige vers le formulaire de l’invitation d’un relecteur
 * @param docid : l'id de document  à relire
 * @param uid : l'id de relecteur à reinviter
 */
function reinviteReviewer(docid, uid) {
    let $formId = $('#invitereviewer_form_' + docid);
    $formId.append(
        '<input id = "reinvite_uid" type="hidden" name="reinvite_uid" value="' +
        uid +
        '">'
    );
    $formId.submit();
}

/**
 *
 * @param docid
 * @returns {*}
 */
function refreshPaperHistory(docid) {
    let logs_container = $('#history .panel-body');
    logs_container.hide();
    logs_container.html(getLoader());
    logs_container.fadeIn();
    let refreshLogs = ajaxRequest(
        JS_PREFIX_URL + 'administratepaper/displaylogs',
        { docid: docid }
    );

    refreshLogs.done(function (logs) {
        $(logs_container).hide();
        $(logs_container).html(logs);
        $(logs_container).fadeIn();
    });
    refreshLogs.fail(function (jqXHR) {
        $(logs_container).html(getLoadingErrorAlert(jqXHR.status));
    });

    return refreshLogs;
}

/**
 * edit attachment description : additional information
 * @param target
 */
function editAttachmentDescription(target) {
    let $submitButton = $('button[id^="submit-modal-review-formatting"]');
    $submitButton.prop('disabled', true);
    let selector = target.attr('data-target');
    let $helpBlock = $(selector)
        .closest('div' + selector)
        .find('span.help-block');

    let $checkBox = '<p style="margin-top: 5px;">';
    $checkBox += '<label for="no-attachments-checkbox">';
    $checkBox += translate('OK, continuer sans fichier(s) joint(s).');
    $checkBox += '</label>';
    $checkBox +=
        '<input type="checkbox" id="no-attachments-checkbox" style="vertical-align:middle;">';
    $checkBox += '</p>';

    if ($helpBlock.find('div.additional-description').length < 1) {
        let html = $helpBlock.html();
        html += '<div class="additional-description">';
        html += '<span class="text-danger">';
        html += '<strong>';
        html += translate(
            "Merci de penser à bien joindre les fichiers pour l'auteur ou ajouter un lien vers un site de téléchargement des fichiers."
        );
        html += '</strong>';
        html += $checkBox;
        html += '</span>';
        html += '</div>';
        $helpBlock.empty();
        $helpBlock.html(html);
    }

    $('#no-attachments-checkbox').on('change', function () {
        if ($(this).prop('checked')) {
            $submitButton.prop('disabled', false);
        } else {
            $submitButton.prop('disabled', true);
        }
    });
}

/**
 *
 * @param button
 * @param docId
 */

function getVersionEditingForm(button, docId) {
    let request = getCommonForm(
        button,
        docId,
        JS_PREFIX_URL + 'administratepaper/latestversioneditingform'
    );
    // false: the click closed the form opened by the same button
    if (request === false) {
        return;
    }

    let popoverParams = {
        placement: 'bottom',
        container: 'body',
        html: true,
        content: getLoader(),
    };

    request.done(function (result) {
        // Destruction du popup de chargement
        $(button).popover('destroy');
        openedPopover = null;
        // Affichage du formulaire dans le popover
        popoverParams.content = result;
        $(button).popover(popoverParams).popover('show');

        let actionStr =
            JS_PREFIX_URL + 'administratepaper/savenewpostedversion';

        $('form[action^="' + actionStr + '"]').on('submit', function () {
            let $inProgress = $('#in-progress');
            // CSRF token expected by savenewpostedversionAction
            let csrfMeta = document.querySelector('meta[name="csrf-token"]');
            let csrfToken = csrfMeta ? csrfMeta.content : '';
            // Traitement AJAX du formulaire
            let sRequest = ajaxRequest(
                actionStr,
                $(this).serialize() +
                    '&docid=' + docId +
                    '&csrf_token=' + encodeURIComponent(csrfToken),
                'POST',
                'json'
            );

            popoverParams.content = getLoader();

            $inProgress.html(getLoader());

            sRequest.done(function (result) {
                $inProgress.html('');
                $(button).popover('destroy');

                if (result.version > 0) {
                    if (result.warning) {
                        // Saved, but some of its data could not be stored: told before the page changes
                        alert(result.warning);
                    }
                    if (result.isDataRecordUpdated) {
                        location.reload();
                    } else {
                        $('#version-of-paper-' + docId).text(result.version);
                        refreshPaperHistory(docId);
                    }
                }
            });

            sRequest.fail(function () {
                $inProgress.html('');
                $(button).popover('destroy');
                alert(
                    translate(
                        "Une erreur interne s'est produite, veuillez recommencer."
                    )
                );
            });

            return false;
        });
    });
}

/**
 * Show the refusal of a DOI request in place of the previous one, if any.
 *
 * When the server asks for a reload (expired session), retrying cannot
 * succeed: the alert offers a "Reload the page" button and the button that
 * sent the request stays disabled. Otherwise that button is enabled again.
 *
 * @param {HTMLElement} container - element the alert is prepended to
 * @param {string} className - classes of the alert
 * @param {{ error?: string, reload?: boolean }} data - server response
 * @param {HTMLButtonElement|null} triggerBtn - button that sent the request
 */
function showDoiRequestError(container, className, data, triggerBtn) {
    const previous = container.querySelector('.doi-request-error');
    if (previous) {
        previous.remove();
    }

    const errEl = document.createElement(
        container.tagName === 'FORM' ? 'p' : 'div'
    );
    errEl.className = className + ' doi-request-error';
    errEl.setAttribute('role', 'alert');
    errEl.textContent = data.error || 'An error occurred.';

    const needsReload = data.reload === true;
    if (needsReload && typeof createDoiReloadButton === 'function') {
        errEl.appendChild(createDoiReloadButton());
    }
    if (triggerBtn) {
        triggerBtn.disabled = needsReload;
    }
    container.prepend(errEl);
}

/**
 * Hide the loader and show why the DOI cancellation failed.
 *
 * @param {HTMLElement|null} loader
 * @param {{ error?: string, reload?: boolean }} data - server response
 * @param {HTMLButtonElement|null} button - the "Cancel DOI" button
 */
function showRemoveDoiError(loader, data, button) {
    if (loader) {
        loader.hidden = true;
    }
    const doiStatus = document.getElementById('doi-status');
    if (doiStatus) {
        showDoiRequestError(
            doiStatus,
            'alert alert-danger alert-dismissible',
            data,
            button instanceof HTMLButtonElement ? button : null
        );
    }
}

/**
 * Request the cancellation of a pending DOI assignment.
 *
 * Sends a POST request to remove the paper from the DOI queue and clear its
 * DOI field, then reloads the page on success or displays an error on failure.
 *
 * @param {HTMLElement} button
 * @param {string|number} paperId
 * @param {string|number} docId
 * @param {string} doi
 */
function removeDoi(button, paperId, docId, doi) {
    const loader = document.getElementById('doi-status-loader');
    if (loader) {
        loader.innerHTML = typeof getLoader === 'function' ? getLoader() : '';
        loader.hidden = false;
    }

    fetch(JS_PREFIX_URL + 'administratepaper/ajaxrequestremovedoi', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token':
                document.querySelector('meta[name="csrf-token"]')?.content || '',
        },
        body: new URLSearchParams({
            paperId: String(paperId),
            docId: String(docId),
            doi,
        }),
    })
        .then(function (response) {
            if (!response.ok) {
                const refusal = doiRefusalMessage(response.status);
                if (refusal) {
                    return { success: false, error: refusal };
                }
                throw new Error('Server error ' + response.status);
            }
            return response.json();
        })
        .then(function (data) {
            if (data.success) {
                if (loader) {
                    loader.hidden = true;
                }

                // 1. Clear the DOI link.
                const doiLinkEl = document.getElementById('doi-link');
                if (doiLinkEl) {
                    doiLinkEl.replaceChildren();
                }

                // 2. Reset the status badge to "not-assigned".
                const doiStatusEl = document.getElementById('doi-status');
                if (doiStatusEl) {
                    const badgeLabel =
                        typeof translate === 'function'
                            ? translate('not-assigned')
                            : 'Not Assigned';
                    const badge = document.createElement('span');
                    badge.className = 'label label-default';
                    badge.textContent = badgeLabel;
                    doiStatusEl.replaceChildren(
                        badge,
                        document.createTextNode('\u00A0')
                    );
                }

                // 3. Replace the "Cancel DOI" button with the appropriate action button.
                const panel = document.getElementById('doi-panel');
                const assignMode = panel ? panel.dataset.doiAssignMode : '';
                const cancelBtn = document.getElementById('removeDoi');
                if (cancelBtn) {
                    if (assignMode !== 'disabled') {
                        // Auto / manual mode: rebuild "Demander un DOI".
                        // The click handler is wired via event delegation in request-doi.js.
                        const requestBtn = document.createElement('button');
                        requestBtn.id = 'requestNewDoi';
                        requestBtn.dataset.docid = String(docId);
                        requestBtn.className =
                            'btn btn-default btn-sm popover-link';
                        requestBtn.style.marginLeft = '5px';
                        const reqIcon = document.createElement('span');
                        reqIcon.className = 'fas fa-robot';
                        reqIcon.style.marginRight = '5px';
                        requestBtn.appendChild(reqIcon);
                        requestBtn.appendChild(
                            document.createTextNode(
                                typeof translate === 'function'
                                    ? translate('Demander un DOI')
                                    : 'Request a DOI'
                            )
                        );
                        cancelBtn.replaceWith(requestBtn);
                    } else {
                        // Disabled mode: rebuild "Add a DOI".
                        const addBtn = document.createElement('button');
                        addBtn.className =
                            'btn btn-default btn-sm popover-link edit-doi';
                        addBtn.style.marginLeft = '5px';
                        const addIcon = document.createElement('span');
                        addIcon.className = 'glyphicon glyphicon-cog';
                        addIcon.style.marginRight = '5px';
                        addBtn.appendChild(addIcon);
                        addBtn.appendChild(
                            document.createTextNode(
                                typeof translate === 'function'
                                    ? translate('Ajouter un DOI')
                                    : 'Ajouter un DOI'
                            )
                        );
                        addBtn.addEventListener('click', function () {
                            getDoiForm(addBtn, paperId);
                        });
                        cancelBtn.replaceWith(addBtn);
                    }
                }

                // 4. Clear the paper-doi anchor in the page header (if present).
                const paperDoiAnchor =
                    document.querySelector('div.paper-doi a');
                if (paperDoiAnchor) {
                    paperDoiAnchor.textContent = '';
                }

                return;
            }
            showRemoveDoiError(loader, data, button);
        })
        .catch(function (err) {
            showRemoveDoiError(
                loader,
                { error: 'Network error. Please try again.' },
                button
            );
            console.error('[removeDoi] Fetch error:', err);
        });
}

function removeCoAuthor(docId, uid, rvid) {
    // CSRF token expected by ajaxrequestremovecoauthorAction
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');

    return fetch(JS_PREFIX_URL + 'administratepaper/ajaxrequestremovecoauthor', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': csrfMeta ? csrfMeta.content : '',
        },
        body: new URLSearchParams({ docId: docId, uid: uid, rvid: rvid }),
    })
        .then(function (response) {
            // a refused request has no flash message: tell the user instead of reloading
            if (!response.ok) {
                alert(translate('Une erreur est survenue.'));
                return;
            }
            // the outcome is reported by a flash message
            location.reload();
        })
        .catch(function (err) {
            console.error('[removeCoAuthor] Fetch error:', err);
        });
}

function getRevisionDeadlineForm(button, docId, commentId = null) {
    let request = getCommonForm(
        button,
        docId,
        JS_PREFIX_URL + 'administratepaper/revisiondeadlineform'
    );
    // false: the click closed the form opened by the same button
    if (request === false) {
        return;
    }

    let popoverParams = {
        placement: 'bottom',
        container: 'body',
        html: true,
        content: getLoader(),
    };

    request.done(function (result) {
        // Destruction du popup de chargement
        $(button).popover('destroy');
        openedPopover = null;
        // Affichage du formulaire dans le popover
        popoverParams.content = result;
        $(button).popover(popoverParams).popover('show');
        let actionForm =
            JS_PREFIX_URL + 'administratepaper/updaterevisiondeadline';

        $('form[action^="' + actionForm + '"]').on('submit', function () {
            let $revisionDeadline = $('#revision-deadline');
            // Traitement AJAX du formulaire
            // The action returns a localized date as plain text, not JSON
            let sRequest = ajaxRequest(
                actionForm,
                $(this).serialize() + '&docid=' + docId + '&pcid=' + commentId,
                'POST'
            );
            sRequest.fail(alertPaperDateRefusal);
            sRequest.done(function (response) {
                // Destruction du popup
                $(button).popover('destroy');

                if (response) {
                    $revisionDeadline.html(response);
                    refreshPaperHistory(docId);
                } else {
                    alert(translate('Veuillez indiquer une date valide'));
                }
            });
            return false;
        });
    });
}

function valide($target) {
    let $selector = $target.attr('data-target');
    let id = $selector.substring(1, $selector.length);

    if (isRequiredRevisionDeadline) {
        $('#submit-modal-' + id).prop('disabled', true);
    } else {
        $('#submit-modal-' + id).prop('disabled', false);
    }
}

function getLicensesForm(button, docId) {

    getEditingPopover(
        button,
        docId,
        JS_PREFIX_URL + 'administratepaper/getlicenselistform',
        JS_PREFIX_URL + 'administratepaper/savespdxlicense',
        'paper-license-link'
    );

}

/**
 *
 * @param button
 * @param docId
 * @param preAction
 * @param postAction
 * @param targetToRefreshId
 * @param forceHistoryRefresh
 */
function getEditingPopover(button, docId, preAction, postAction, targetToRefreshId, forceHistoryRefresh = true) {
    let request = getCommonForm(
        button,
        docId,
        preAction
    );
    // false: the click closed the form opened by the same button
    if (request === false) {
        return;
    }

    let popoverParams = {
        placement: 'bottom',
        container: 'body',
        html: true,
        content: getLoader(),
    };

    request.done(function (result) {
        // Destruction du popup de chargement
        $(button).popover('destroy');
        openedPopover = null;
        // Affichage du formulaire dans le popover
        popoverParams.content = result;
        $(button).popover(popoverParams).popover('show');

        $('form[action^="' + postAction + '"]').on(
            'submit',
            function () {
                let $target = $('#' + targetToRefreshId);
                // CSRF token expected by the post action
                const csrfMeta = document.querySelector('meta[name="csrf-token"]');
                const csrfToken = csrfMeta ? csrfMeta.content : '';
                // Traitement AJAX du formulaire
                let sRequest = ajaxRequest(
                    postAction,
                    new URLSearchParams(new FormData(this)).toString() +
                        '&docid=' + docId +
                        '&csrf_token=' + encodeURIComponent(csrfToken),
                    'POST',
                    'json'
                );
                sRequest.done(function (response) {
                    // Destruction du popup
                    $(button).popover('destroy');

                    if (response) {

                        // The action returns a JSON object. With dataType 'json', jQuery
                        // parses it automatically; otherwise, it's a string that needs to be decoded
                        let parsed = response;
                        if (typeof response === 'string') {
                            parsed = JSON.parse(response);
                        }

                        if (targetToRefreshId === 'paper-license-link' && parsed && typeof parsed === 'object') {

                            if (!parsed.error) {
                                if (parsed.warning) {
                                    bootbox.setDefaults({ locale: locale });
                                    bootbox.alert(translate(parsed.warning));
                                } else {
                                    if ($target.length) {
                                        $target.text(parsed.name);
                                        // no license: no link
                                        if (parsed.href) {
                                            $target.attr('href', parsed.href);
                                        } else {
                                            $target.removeAttr('href');
                                        }
                                    }

                                    // Update (or remove) the info-license-box with the freshly rendered block
                                    if (typeof parsed.html === 'string') {
                                        const $box = $('.info-license-box');
                                        if (parsed.html.trim() === '') {
                                            $box.remove();
                                        } else {
                                            $box.replaceWith(parsed.html);
                                        }
                                    }

                                    // Replace the whole licence block, so that no stale rights entry remains
                                    if (typeof parsed.linkHtml === 'string') {
                                        const licenseBlock = document.getElementById('paper-license-block');
                                        if (licenseBlock) {
                                            licenseBlock.innerHTML = parsed.linkHtml;
                                        } else {
                                            location.reload();
                                        }
                                    }
                                }
                            } else {
                                bootbox.setDefaults({ locale: locale });
                                bootbox.alert(translate(parsed.error));
                            }

                        } else if (typeof response === 'string') {
                            $target.html(response);
                        }

                        if (forceHistoryRefresh) {
                            refreshPaperHistory(docId);
                        }

                    } else {

                        if (targetToRefreshId === 'publication-date') {
                            alert(translate('Veuillez indiquer une date valide'));
                        }

                    }
                });
                // Rejected requests (e.g. 403: role or CSRF token) return a JSON error
                sRequest.fail(function (xhr) {
                    $(button).popover('destroy');
                    const error =
                        (xhr.responseJSON && xhr.responseJSON.error) ||
                        'Une erreur est survenue, veuillez réessayer.';
                    bootbox.setDefaults({ locale: locale });
                    bootbox.alert(translate(error));
                });
                return false;
            }
        );
    });

}


// Submit completed-review reopen links as POST with CSRF token.
document.addEventListener('click', function (event) {
    const link = event.target.closest('a.js-refresh-rating');
    if (!link) {
        return;
    }
    event.preventDefault();
    if (typeof submitPostWithCsrf === 'function') {
        submitPostWithCsrf(link.getAttribute('href') || '');
    }
});

// Expose pure helpers for unit testing only.
if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        validateDoiInput,
        updateDoiDisplay,
        DOI_PATTERN,
        removeCoAuthor,
        profileMenuItem,
        canRemoveReviewer,
        getDoiForm,
        removeDoi,
        alertPaperDateRefusal,
        getPublicationDateForm,
        getVersionEditingForm,
        getRevisionDeadlineForm,
        getEditingPopover,
        refreshPaperHistory,
    };
}
