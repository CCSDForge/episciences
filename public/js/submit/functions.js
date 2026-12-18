$(function () {
    let subform = 'search_doc';
    let $search_button = $('#' + subform + '-getPaper');
    let $search_form = $('#searchForm');
    let $cancel_button = $('#searchAgain');
    let $submit_form = $('#submitForm');
    let $submit_button = $('#submitPaper');
    let $submit_modal = $('#submit-modal');
    let $result_container = $('#showResult');
    let $volumes = $('#volumes');
    let $sections = $('#sections');
    let $specialIssuesAccessCode = $('#specialIssueAccessCode');
    let $suggest_editors = $('#suggestEditors');
    let $sectionsElement = $('#sections-element');
    let $suggestEditorsElement = $('#suggestEditors-element');
    let $specialIssuesAccessCodeElement = $('#specialIssueAccessCode-element');
    let $searchDocVersion = $('#' + subform + '-version');
    let $searchPaperPassword = $('#' + subform + '-paperPassword');
    let $searchRequiredPwd = $('#' + subform + '-h_requiredPwd');
    let $fileDescriptor = $('#file_data_descriptor');
    let $isRequiredDescriptor = $('#file_data_descriptor_is_required');
    let $coverLetterFile = $('#file_comment_author');
    let $coverLetterRequirement = $('#cover_letter_requirement');

    // if it is a modal, disable submit button
    disableModalSubmitButton();

    // dropdown menu css styling (volume selection)
    $volumes.find('option:first').css('font-weight', 'bold');
    $volumes.find('option:not(:first)').css('padding-left', '15px');

    const ns = '.epiSubmitForm';

    // The "Submit" button stays enabled: the errors are displayed at submission, linked to
    // their field (WCAG 3.3.1), then kept up to date while the author fixes them.
    $sectionsElement.off(ns).on('change' + ns, refreshSubmitFormErrors);
    $suggestEditorsElement.off(ns).on('change' + ns, refreshSubmitFormErrors);

    // Checklist checkboxes (any number, any ID): see public/js/submit/checklist.js
    // The new version modal loads this file again at each opening: .off() first, so that
    // handlers bound to the previous (removed) form do not pile up on document.
    $(document)
        .off('change.submitChecklist', SUBMISSION_CHECKLIST_SELECTOR)
        .on(
            'change.submitChecklist',
            SUBMISSION_CHECKLIST_SELECTOR,
            refreshSubmitFormErrors
        );

    $fileDescriptor.off(ns).on('change' + ns, refreshSubmitFormErrors);
    $coverLetterFile.off(ns).on('change' + ns, refreshSubmitFormErrors);

    // Back to the page from the browser cache after a submission: the button can be used again
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            $submit_button.removeAttr('aria-disabled');
        }
    });

    $submit_button
        .closest('form')
        .off(ns)
        .on('submit' + ns, function (event) {
            if (!checkSubmitForm()) {
                event.preventDefault();
                return false;
            }
        });

    $search_button.off(ns).on('click' + ns, function () {
        doSearching();
    });

    $cancel_button.off(ns).on('click' + ns, function () {
        showSearchForm();
    });

    // special volume access code
    $specialIssuesAccessCode
        .off(ns)
        .on('input' + ns + ' propertychange' + ns, function () {
            let access_code = $(this).val();
            let button = $('#submit-code');
            if (access_code.trim() !== '') {
                button.html('<img src="/img/loading.gif" />');
                let request = $.ajax({
                    type: 'POST',
                    url: '/submit/accesscode/',
                    data: { code: access_code },
                });

                request.done(function (result) {
                    if (result.status === 1) {
                        button.html(
                            '<span class="glyphicon glyphicon-ok green"></span>'
                        );
                        valid_code(result);
                    } else {
                        if ($specialIssuesAccessCode.val() !== '') {
                            button.html(
                                '<span class="glyphicon glyphicon-remove red"></span>'
                            );
                        }
                        resetVolumesElement(result);
                        resetSuggestEditorsElement(result);
                    }
                });

                request.fail(function () {
                    button.html(
                        '<span class="glyphicon glyphicon-remove red"></span>'
                    );
                });
            } else {
                button.html('');
            }
        });

    function valid_code(data) {
        // create volume selection menu
        let volumes_options = createVolumeOptions({ [data.vid]: data.volume });
        let isSelected = data.allEditorsSelected;
        if ($volumes.length) {
            $volumes[0].replaceChildren(volumes_options);
        } else {
            $specialIssuesAccessCodeElement.after(
                createVolumesElement(volumes_options)
            );
        }

        // create editor selection menu
        if (data.canPickEditor > 0) {
            // contributors can choose editors
            // convert select element to multiple
            if (!isMultiple('suggestEditors')) {
                $suggest_editors.attr('name', 'suggestEditors[]');
                $suggest_editors.attr('multiple', 'multiple');
            }

            let suggest_editors_options = createSuggestEditorOptions(
                data.editors,
                isSelected
            );
            let label = 'Je souhaite que mon article soit supervisé par :';
            if (isSelected) {
                label = 'Cet article sera supervisé par :';
                $("label[for*='suggestEditors']").text(translate(label));
                $suggest_editors.prop('disabled', 'disabled');
            }

            if ($suggest_editors.length) {
                $suggest_editors[0].replaceChildren(suggest_editors_options);
            } else {
                $('#disclaimers-disclaimer1-element').before(
                    createSuggestEditorsElement(label, suggest_editors_options)
                );
            }
        }
    }

    // search a document in a repository (AJAX)
    function search() {
        let id = $('#' + subform + '-docId').val();
        let repoId = $('#' + subform + '-repoId').val();
        let version = $('#' + subform + '-version').val();

        let $newVersionOf = $('#' + subform + '-newVersionOf');

        let latestObsoleteDocId = null;

        // S'agit-il d'une nouvelle version d'un document
        if ($newVersionOf.length) {
            latestObsoleteDocId = $newVersionOf.val();
        }

        if (!id) {
            message(
                translate("Veuillez indiquer l'identifiant du document."),
                'error'
            );
            return;
        }

        $search_button.prop('disabled', true);
        $search_button.toggleClass('disabled');
        $submit_form.fadeOut('fast');

        $result_container.html(
            '<div class="panel panel-default"><div class="panel-body">' +
                getLoader() +
                '</div></div>'
        );
        if ($result_container.css('display') === 'none') {
            $result_container.fadeIn();
        }

        scrollTo($result_container);

        let request = $.ajax({
            type: 'POST',
            url: '/submit/getdoc/',
            data: {
                docId: id,
                repoId: repoId,
                version: version,
                latestObsoleteDocId: latestObsoleteDocId,
            },
        });

        request.done(function (xml) {
            showResult(xml);
        });

        request.fail(function (response) {
            fail(response);
        });
    }

    // display the document if it has been found
    function showResult(result) {
        let message = '';

        if (result['status'] === 0) {
            // document not found or not submittable: display an error
            message = resultAlert(
                'danger',
                translate('Erreur'),
                '<p>' + result['error'] + '</p>'
            );
        } else {
            toggleDD('file_data_descriptor', result['ddOptions']);

            if ('conceptIdentifier' in result) {
                $('<input>', {
                    type: 'hidden',
                    name: 'concept_identifier',
                    value: result.conceptIdentifier,
                }).appendTo($submit_form);
            }

            if ('update' in result) {
                $('<input>', {
                    type: 'hidden',
                    name: 'update',
                    value: result.update,
                }).appendTo($submit_form);
            }

            if ('hookVersion' in result) {
                $('<input>', {
                    type: 'hidden',
                    name: 'h_version',
                    value: result.hookVersion,
                }).appendTo($submit_form);
            }

            if ('hookId' in result) {
                $('<input>', {
                    type: 'hidden',
                    name: 'h_doc',
                    value: result.hookId,
                }).appendTo($submit_form);
            }

            if ('hookRepoId' in result) {
                $('<input>', {
                    type: 'hidden',
                    name: 'h_repoId',
                    value: result.hookRepoId,
                }).appendTo($submit_form);
            }

            // document found: hide search form
            $search_form.hide();
            $('#form_required').hide();
            // document already exists in episciences
            if (result['status'] === 2) {
                if ('newVerErrors' in result) {
                    let newVersionErrors = JSON.parse(result['newVerErrors']);

                    $('<input>', {
                        type: 'hidden',
                        name: 'can_replace',
                        value: newVersionErrors.canBeReplaced,
                    }).appendTo($submit_form);

                    if (newVersionErrors.canBeReplaced) {
                        $('<input>', {
                            type: 'hidden',
                            name: 'old_docid',
                            value: newVersionErrors.oldDocId,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_identifier',
                            value: newVersionErrors.oldIdentifier,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_version',
                            value: newVersionErrors.oldVersion,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_repoid',
                            value: newVersionErrors.oldRepoId,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_paper_status',
                            value: newVersionErrors.oldPaperStatus,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_paper_sid',
                            value: newVersionErrors.oldSid,
                        }).appendTo($submit_form);

                        $('<input>', {
                            type: 'hidden',
                            name: 'old_paper_vid',
                            value: newVersionErrors.oldVid,
                        }).appendTo($submit_form);

                        if (newVersionErrors.oldPaperId) {
                            $('<input>', {
                                type: 'hidden',
                                name: 'old_paperid',
                                value: newVersionErrors.oldPaperId,
                            }).appendTo($submit_form);
                        }
                        if (newVersionErrors.submissionDate) {
                            $('<input>', {
                                type: 'hidden',
                                name: 'old_submissiondate',
                                value: newVersionErrors.submissionDate,
                            }).appendTo($submit_form);
                        }

                        if (newVersionErrors.oldConceptIdentifier) {
                            $('<input>', {
                                type: 'hidden',
                                name: 'old_conceptIdentifier',
                                value: newVersionErrors.oldConceptIdentifier,
                            }).appendTo($submit_form);
                        }
                    }

                    // a replacement is a choice offered to the author, not an error
                    message = resultAlert(
                        newVersionErrors.canBeReplaced ? 'warning' : 'danger',
                        translate(
                            'Le document %s a déjà été soumis à la revue.'
                        ).replace(
                            '%s',
                            // a function: the identifier is inserted as is ("$&" is not a pattern)
                            () =>
                                '<code>' +
                                htmlEntities(newVersionErrors.oldIdentifier) +
                                '</code>'
                        ),
                        newVersionErrors.message,
                        'result_message'
                    );
                }
                $submit_form.fadeOut();
            } else {
                $('#form_required').show();
                $submit_form.fadeIn();
                // if it is a modal, re-enable submit button
                enableModalSubmitButton();
                $('.modal-footer').hide();
                applyAction(
                    [
                        'specialIssueAccessCode-element',
                        'volumes-element',
                        'sections-element',
                        'suggestEditors-element',
                    ],
                    'display'
                );
            }
            // load and display result
            message += result['xslt'];
            $('#xml').val(result['record']); // insert record in hidden field

            if (!isEmptyData(result['enrichment'])) {
                $('#h_enrichment').val(JSON.stringify(result['enrichment']));
            }
        }

        $result_container.html(message);
        // typesetPromise() (not the synchronous typeset()) because font glyphs are loaded dynamically
        // per character range (see webpack.config.mjs) — typeset() throws a "MathJax retry" error
        // whenever a range used by this record isn't loaded yet.
        if (
            typeof MathJax !== 'undefined' &&
            typeof MathJax.typesetPromise === 'function'
        ) {
            MathJax.typesetPromise();
        }

        $search_button.prop('disabled', false);
        $search_button.toggleClass('disabled');
    }

    /**
     * Alert box of the search result
     * @param {string} level 'danger' or 'warning'
     * @param {string} heading HTML, already escaped
     * @param {string} body HTML, already escaped
     * @param {string|null} id
     * @returns {string}
     */
    function resultAlert(level, heading, body, id = null) {
        const icon =
            level === 'danger' ? 'fa-exclamation-circle' : 'fa-info-circle';
        return (
            '<div' +
            (id ? ' id="' + id + '"' : '') +
            ' class="alert alert-' +
            level +
            '" role="' +
            (level === 'danger' ? 'alert' : 'status') +
            '">' +
            '<p><span class="fas ' +
            icon +
            '" aria-hidden="true"></span> <strong>' +
            heading +
            '</strong></p>' +
            body +
            '</div>'
        );
    }

    // display an error if document not found
    function fail(response = null) {
        let body =
            '<p>' +
            translate(
                "Une erreur s'est produite pendant la récupération des informations. Parfois l'archive ouverte ne répond pas assez vite. Nous vous suggérons de ré-essayer dans quelques instants. Si le problème persiste vous devriez contacter le support de la revue."
            ) +
            '</p>';

        let responseText = response && response.responseText;

        if (responseText) {
            body += '<pre>' + escapeHtml(responseText) + '</pre>';
        }

        let message = resultAlert('danger', translate('Erreur'), body);

        $result_container.html(message);
        $search_button.prop('disabled', false);
        $search_button.toggleClass('disabled');
    }

    // Encode a value for safe inclusion in markup by relying on the browser's
    // text-node encoding (mirrors the helper used elsewhere in public/js).
    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent =
            value === undefined || value === null ? '' : String(value);
        return div.innerHTML;
    }

    // if there was an error at form submission
    function error() {
        search();
    }

    function showSearchForm() {
        $search_form.fadeIn();
        $result_container.hide();
        $submit_form.hide();
        $search_button.prop('disabled', false);
        $submit_button.prop('disabled', false).removeAttr('aria-disabled');
        clearFormErrors(getSubmitFormErrorsContainer());

        // if it is a modal, disable submission button
        disableModalSubmitButton();
    }

    /**
     *
     * @param data
     */
    function resetVolumesElement(data) {
        $('#volumes-element').remove();
        if (data.canChooseVolumes) {
            $('#specialIssueAccessCode-element').after(
                createVolumeMenu(data.volumesOptions)
            );
        }
    }

    /**
     *
     * @param data
     */
    function resetSuggestEditorsElement(data) {
        let canPickEditor = data.canPickEditor;
        if (canPickEditor > 0 && $suggest_editors.length) {
            $("label[for*='suggestEditors']").text(
                translate('Je souhaite que mon article soit supervisé par :')
            );
            $suggest_editors[0].replaceChildren(
                createSuggestEditorOptions(
                    data.editors,
                    data.allEditorsSelected
                )
            );
            $suggest_editors.prop('disabled', false);

            if (canPickEditor === 3) {
                // convert multiple select to simple select
                if (isMultiple('suggestEditors')) {
                    $suggest_editors.attr('name', 'suggestEditors');
                    $suggest_editors.removeAttr('multiple');
                }
            }
        }
    }

    /**
     * @param {jQuery} $element form row of a field
     * @returns {boolean} true if the row is displayed and its field required
     */
    function isRequiredAndVisible($element) {
        return (
            $element.is(':visible') &&
            $element.find('label').hasClass('required')
        );
    }

    /**
     * @param {jQuery} $field
     * @returns {string} text of the label of the field
     */
    function getFieldLabel($field) {
        return $('label[for="' + $field.attr('id') + '"]')
            .text()
            .trim()
            .replace(/\s*:$/, '');
    }

    /**
     * Required fields not completed, as errors for renderFormErrors()
     * (public/js/common/form-errors.js).
     * @returns {Array<{message: string, field: Element}>}
     */
    function getSubmitFormErrors() {
        const errors = [];

        if (isRequiredAndVisible($sectionsElement) && $sections.val() === '0') {
            errors.push({
                message: translate('Veuillez sélectionner une rubrique.'),
                field: $sections[0],
            });
        }

        if (isRequiredAndVisible($suggestEditorsElement)) {
            const suggestedEditors = $suggest_editors.val();
            if (
                suggestedEditors === '0' ||
                suggestedEditors === null ||
                (Array.isArray(suggestedEditors) && !suggestedEditors.length)
            ) {
                errors.push({
                    message: translate('Veuillez sélectionner un rédacteur.'),
                    field: $suggest_editors[0],
                });
            }
        }

        // Checklist: every checkbox must be checked
        const uncheckedBox = getChecklistBoxes().find(box => !box.checked);
        if (uncheckedBox) {
            errors.push({
                message: translate(
                    'Veuillez cocher toutes les cases de la liste de vérification.'
                ),
                field: uncheckedBox,
            });
        }

        // Cover letter file (required = 2 means a file must be provided)
        if (
            $coverLetterRequirement.val() === '2' &&
            $coverLetterFile.length > 0 &&
            $coverLetterFile.val() === ''
        ) {
            errors.push({
                message:
                    translate('Veuillez joindre le fichier :') +
                    ' ' +
                    getFieldLabel($coverLetterFile),
                field: $coverLetterFile[0],
            });
        }

        // data/software descriptor
        if (
            $isRequiredDescriptor.val() === 'true' &&
            $fileDescriptor.length > 0 &&
            $fileDescriptor.val() === ''
        ) {
            errors.push({
                message:
                    translate('Veuillez joindre le fichier :') +
                    ' ' +
                    getFieldLabel($fileDescriptor),
                field: $fileDescriptor[0],
            });
        }

        return errors;
    }

    /**
     * Container of the errors of the submission form, just before the "Submit" button.
     * @returns {HTMLElement|null}
     */
    function getSubmitFormErrorsContainer() {
        if (!$submit_button.length) {
            return null;
        }

        let container = document.getElementById('submit-form-errors');
        if (!container) {
            container = document.createElement('div');
            container.id = 'submit-form-errors';
            container.className = 'col-md-12';
            $submit_button.parent().before(container);
        }
        return container;
    }

    /**
     * Checks the form at submission: displays the errors and moves the focus to the first
     * invalid field, or disables the button to prevent a second submission.
     * @returns {boolean} true if the form can be submitted
     */
    function checkSubmitForm() {
        // Enter in the search fields: the document has not been found yet (the button, enabled,
        // no longer blocks this implicit submission), or the form has already been submitted
        if (
            !$submit_form.is(':visible') ||
            $submit_button.attr('aria-disabled') === 'true'
        ) {
            return false;
        }

        const errors = getSubmitFormErrors();
        if (errors.length) {
            renderFormErrors(getSubmitFormErrorsContainer(), errors);
            return false;
        }

        clearFormErrors(getSubmitFormErrorsContainer());
        // aria-disabled only: a disabled button would not be sent with the form (submitPaper),
        // and the browser builds the form data after this handler
        $submit_button.attr('aria-disabled', 'true');
        return true;
    }

    /**
     * Keeps the displayed errors up to date while the author fixes them (focus not moved).
     */
    function refreshSubmitFormErrors() {
        const container = document.getElementById('submit-form-errors');
        if (!container || !container.querySelector('.errors li')) {
            return;
        }

        const errors = getSubmitFormErrors();
        if (errors.length) {
            renderFormErrors(container, errors, { focus: false });
        } else {
            clearFormErrors(container);
        }
    }

    function doSearching() {
        let version;
        let $isRequiredVersion = $searchDocVersion.length > 0;

        if ($isRequiredVersion) {
            version = $searchDocVersion.val();
        }

        // submission error: attempt to re-submit
        uncheckChecklistBoxes();

        if (
            $isRequiredVersion &&
            isRequiredVersion &&
            ('' === version || isNaN(version))
        ) {
            message(
                translate(
                    'Veuillez indiquer la version du document (nombre uniquement).'
                ),
                'error'
            );
            return;
        }

        if (
            $searchPaperPassword.length > 0 &&
            $searchRequiredPwd.length > 0 &&
            $searchRequiredPwd.val() === '1' &&
            $searchPaperPassword.val() === ''
        ) {
            message(
                translate(
                    'Veuillez indiquer le mot de passe arXiv du document.'
                ),
                'error'
            );
            return;
        }

        search();
    }
}); // end Ready

/**
 * Hide the "an older version exists" message and show the submission form.
 * Called from server-generated markup (see Episciences_Paper::…
 * onclick="hideResultMessage();"), so it must stay global.
 */
function hideResultMessage() {
    $('#result_message').hide(); // Cacher le message indiquant l'existance d'une ancienne version
    $('#submitForm').fadeIn();
    $('#form_required').show();
    applyAction(
        [
            'specialIssueAccessCode-element',
            'volumes-element',
            'sections-element',
            'suggestEditors-element',
        ],
        'hide'
    );
}

/**
 * Builds the <option> elements of the volume menu.
 * @param {Object<string, string>} volumeNames volume names indexed by volume id
 * @returns {DocumentFragment}
 */
function createVolumeOptions(volumeNames) {
    const fragment = document.createDocumentFragment();

    Object.entries(volumeNames || {}).forEach(([vid, name]) => {
        fragment.append(new Option(String(name), String(vid)));
    });

    return fragment;
}

/**
 * @param {Object<string, string>} volumeNames volume names indexed by volume id
 * @returns {HTMLDivElement}
 */
function createVolumeMenu(volumeNames) {
    return createVolumesElement(createVolumeOptions(volumeNames));
}

/**
 * Builds a form row: <div id="{name}-element"><label/><div><select/></div></div>
 * @param {{name: string, label: string, labelClass: string, selectClass: string, multiple: boolean}} config
 * @param {Node} options the <option> elements of the select
 * @returns {HTMLDivElement}
 */
function createSelectRow(config, options) {
    const row = document.createElement('div');
    row.id = config.name + '-element';
    row.className = 'form-group row';

    const label = document.createElement('label');
    label.className = 'col-md-3 control-label ' + config.labelClass;
    label.htmlFor = config.name;
    label.textContent = translate(config.label);

    const select = document.createElement('select');
    select.className = config.selectClass;
    select.id = config.name;
    select.name = config.multiple ? config.name + '[]' : config.name;
    select.multiple = config.multiple;
    select.append(options);

    const column = document.createElement('div');
    column.className = 'col-md-9';
    column.append(select);
    row.append(label, column);

    return row;
}

/**
 * @param {Node} options the <option> elements of the volume menu
 * @returns {HTMLDivElement}
 */
function createVolumesElement(options) {
    const row = createSelectRow(
        {
            name: 'volumes',
            label: 'Proposer dans le volume :',
            labelClass: 'optional',
            selectClass: 'form-control input-sm',
            multiple: false,
        },
        options
    );
    row.querySelector('select').style.width = '33%';

    return row;
}

/**
 * Builds the <option> elements of the editor menu (editors without uid or name are skipped).
 * @param {Object|Array<{uid: number|string, fullname: string}>} editors
 * @param {boolean} isSelected
 * @returns {DocumentFragment}
 */
function createSuggestEditorOptions(editors, isSelected) {
    const fragment = document.createDocumentFragment();

    Object.values(editors || {}).forEach(editor => {
        if (editor && editor.uid && editor.fullname) {
            fragment.append(
                new Option(
                    String(editor.fullname),
                    String(editor.uid),
                    Boolean(isSelected),
                    Boolean(isSelected)
                )
            );
        }
    });

    return fragment;
}

/**
 * @param {string} label untranslated label
 * @param {Node} suggestEditorsOptions the <option> elements of the editor menu
 * @returns {HTMLDivElement}
 */
function createSuggestEditorsElement(label, suggestEditorsOptions) {
    return createSelectRow(
        {
            name: 'suggestEditors',
            label: label,
            labelClass: 'required',
            selectClass: 'form-control',
            multiple: true,
        },
        suggestEditorsOptions
    );
}

/**
 *
 * @param elementId
 * @returns {boolean}
 */
function isMultiple(elementId) {
    return $('#' + elementId).attr('multiple') === 'multiple';
}

/**
 * affiche / cache les tous les elements $elementsId
 * @param actionName
 * @param $elementsIds
 */
function applyAction($elementsIds, actionName = 'hide') {
    $.each($elementsIds, function (key, value) {
        let id = '#' + value;
        if ($(id).length && actionName === 'hide') {
            $(id).hide();
        }

        if ($(id).length && actionName === 'display') {
            $(id).show();
        }
    });
}

function toggleDD(ddIdentifier, ddOptions) {
    let $ddLabel = $('label[for="' + ddIdentifier + '"]');
    let $hRequiredSelector = $('#' + ddIdentifier + '_is_required');
    let $ddSelectorElement = $('#' + ddIdentifier + '-element');

    $hRequiredSelector.val(ddOptions['displayDDForm']);

    if (!ddOptions.displayDDForm) {
        $ddSelectorElement.hide();
    } else {
        if (ddOptions.isSoftware) {
            $ddLabel.text(translate('Descripteur de logiciel'));
        }

        $ddSelectorElement.show();
    }
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        createVolumeOptions,
        createVolumeMenu,
        createVolumesElement,
        createSuggestEditorOptions,
        createSuggestEditorsElement,
    };
}
