function getLinkedDataCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

/**
 * Message explaining why the server refused a linked data change, or a generic one
 * @param {{message?: string}|undefined|null} response
 * @returns {string}
 */
function getLinkedDataRefusalMessage(response) {
    return (
        (response && response.message) || translate('Une erreur est survenue.')
    );
}

/**
 * Shows why the server refused a linked data change, below the fields of the open form
 * @param {{responseJSON?: {message?: string}}|undefined} jqXHR
 */
function showLinkedDataRefusal(jqXHR) {
    const message = getLinkedDataRefusalMessage(jqXHR && jqXHR.responseJSON);
    const fields = document.getElementById('container-datasets');
    if (!fields) {
        window.alert(message);
        return;
    }
    let errorBox = document.getElementById('error-ld-request');
    if (!errorBox) {
        errorBox = document.createElement('div');
        errorBox.id = 'error-ld-request';
        errorBox.className = 'alert alert-danger';
        errorBox.setAttribute('role', 'alert');
        fields.after(errorBox);
    }
    errorBox.textContent = message;
}

$(function () {
    let flagError = 0;

    if (window.location.hash === '#manage-linked-data') {
        const $linkedDataPanel = $('#manage-linked-data');
        if (!$linkedDataPanel.find('.panel-body:first').is(':visible')) {
            $linkedDataPanel.find('.panel-heading:first').trigger('click');
        }
    }

    function callAddForm(typeld, option = []) {
        removeFormLd();
        const $linkedDataPanel = $('#manage-linked-data');
        if (!$linkedDataPanel.find('.panel-body:first').is(':visible')) {
            $linkedDataPanel.find('.panel-heading:first').trigger('click');
        }

        $.ajax({
            type: 'POST',
            url: JS_PREFIX_URL + 'administratelinkeddata/ajaxgetldform/',
            data: {
                typeld: typeld,
                option: option,
            },
        }).success(function (response) {
            $('#container-manager-linkeddatas').append(response);
            $('#select-ld-type').val(typeld);
            changePlaceholder(typeld);
            $('#select-ld-type').on('change', function () {
                let type = this.value;
                $('input#input-ld').attr('data-typeld', type);
                changePlaceholder(type);
            });
            if (option.hasOwnProperty('relationship')) {
                if (option['relationship'] !== undefined) {
                    $('select#select-relationship').val(option['relationship']);
                }
            }
            ajaxsubmissionAdd();
            ajaxModifyLd();
            $('#btn-cancel-dataset').on('click', function () {
                removeFormLd();
            });
        });
    }

    function removeFormLd() {
        if ($('form#addld').length > 0 || $('form#modifyLd').length > 0) {
            $('form#addld').remove();
            $('form#modifyLd').remove();
        }
    }

    function changePlaceholder(typeLd = 'unnamed') {
        const exTranslated = translate('Exemple : ');
        const inputLd = document.getElementById('input-ld');
        const labelValue = document.getElementById('input-ld-label');

        if (typeLd === 'unnamed') {
            typeLd = 'dataset';
        }
        if (typeLd === 'publication') {
            labelValue.textContent = translate('Publication');
            inputLd.setAttribute(
                'placeholder',
                exTranslated + 'https://doi.org/10.48550/arXiv.2103.16574'
            );
        } else if (typeLd === 'software') {
            labelValue.textContent = translate('Logiciel');
            inputLd.setAttribute(
                'placeholder',
                exTranslated +
                    'swh:1:dir:ebaa23a36a1a72a2362f34d14f44997e8392671b'
            );
        } else if (typeLd === 'dataset') {
            labelValue.textContent = translate('Jeu de données');
            inputLd.setAttribute(
                'placeholder',
                exTranslated + 'https://doi.org/10.57745/MQDGI6'
            );
        }
    }

    $('button#add-linkdata').on('click', function () {
        removeFormLd();
        callAddForm('dataset');
    });

    function ajaxModifyLd() {
        $('form[id="modifyLd"]').submit(function (e) {
            e.preventDefault();
            let newType = $('input#input-ld').data('typeld');
            let ldId = $('input#input-ld').data('id');
            let newRelationship = $('#select-relationship')
                .find(':selected')
                .val();
            let valueLd = $('input#input-ld').val();
            let docId = $('#paper_docId').val();
            let paperId = $('#paper_id').val();
            if (newRelationship.length === 0) {
                $('#error-relationship').remove();
                let text = translate(
                    'Veuillez sélectionner un type de relation'
                );
                // Create DOM element securely instead of HTML string concatenation
                $('<i>')
                    .attr('id', 'error-relationship')
                    .addClass('pull-right')
                    .css('color', 'red')
                    .text(text)
                    .insertAfter($('#container-datasets'));
                return;
            }
            $.ajax({
                type: 'POST',
                url: JS_PREFIX_URL + 'administratelinkeddata/setnewinfold/',
                headers: {
                    'X-CSRF-Token': getLinkedDataCsrfToken(),
                },
                data: {
                    docId: docId,
                    paperId: paperId,
                    typeld: newType,
                    valueLd: valueLd,
                    ldId: ldId,
                    relationship: newRelationship,
                },
            })
                .done(function () {
                    window.location.hash = 'manage-linked-data';
                    window.location.reload();
                })
                .fail(showLinkedDataRefusal);
        });
    }

    function ajaxsubmissionAdd() {
        $('form[id="addld"]').submit(function (e) {
            e.preventDefault();
            let typeLd = $('#input-ld').data('typeld');
            let valueLd = $('#input-ld').val();
            let docId = $('#paper_docId').val();
            let paperId = $('#paper_id').val();
            let relationship = $('#select-relationship')
                .find(':selected')
                .val();

            let errors = [];
            $('#error-form-ld').remove();
            if (!typeLd) {
                errors.push(translate('Le type de document est obligatoire'));
            }

            if (!relationship) {
                errors.push(translate('Le type de relation est obligatoire'));
            }

            if (!valueLd) {
                errors.push(translate('Le document à lier est obligatoire'));
            }

            if (errors.length > 0) {
                // Create DOM element securely with multiple error messages
                const $errorContainer = $('<i>')
                    .attr('id', 'error-form-ld')
                    .addClass('pull-right')
                    .css('color', 'red');

                errors.forEach((error, index) => {
                    if (index > 0) {
                        $errorContainer.append($('<br>'));
                    }
                    $errorContainer.append(document.createTextNode(error));
                });

                $errorContainer.insertAfter($('#container-datasets'));
                return;
            }

            if ($('a#link-ld').length > 0) {
                let flagDoubleValue = 0;
                $('a#link-ld').each(function () {
                    if (this.innerHTML === valueLd) {
                        flagDoubleValue = 1;
                        return false;
                    }
                });
                if (flagError === 0 && flagDoubleValue === 1) {
                    // Create DOM element securely instead of HTML string concatenation
                    $('<em>')
                        .attr('id', 'error-input-ld')
                        .addClass('help-block')
                        .css('color', 'red')
                        .text($('span#error_msg_same_val').text())
                        .insertBefore($('input#input-ld'));
                    flagError = 1;
                }
                if (flagDoubleValue) {
                    return;
                }
            }
            $.ajax({
                type: 'POST',
                url: JS_PREFIX_URL + 'administratelinkeddata/addld/',
                headers: {
                    'X-CSRF-Token': getLinkedDataCsrfToken(),
                },
                data: {
                    typeld: typeLd,
                    valueld: valueLd,
                    docId: docId,
                    paperId: paperId,
                    relationship: relationship,
                },
            })
                .done(function () {
                    window.location.hash = 'manage-linked-data';
                    window.location.reload();
                })
                .fail(showLinkedDataRefusal);
        });
    }

    function removeError() {
        if ($('#error-input-ld').length > 0) {
            $('#error-input-ld').remove();
        }
    }

    $('a.edit-ld').on('click', function () {
        const option = {};
        option.relationship = $(this).data('relationship');
        option.valueLd = $(this).data('ldval');
        option.idLd = $(this).data('ld');
        option.modifyForm = true;
        if ($(this).data('type') === 'swhidId_s') {
            $(this).data('type', 'software');
        }
        callAddForm($(this).data('type'), option);
    });
});

document.addEventListener('click', function (e) {
    // Check if the clicked element is a button with the class 'btn' and the 'data-ld' attribute
    if (e.target.closest('button.btn[data-ld]')) {
        let button = e.target.closest('button');

        // Get the confirmation message from the button's data-confirm-rm attribute
        let confirmMessage = translate('Merci de confirmer cette suppression');
        let answer = window.confirm(confirmMessage);

        if (answer) {
            let idLd = button.getAttribute('data-ld');
            let docId = document.querySelector('#paper_docId').value;
            let paperId = document.querySelector('#paper_id').value;

            // Scroll to the top before sending the request
            window.scroll({
                top: 0,
                left: 0,
                behavior: 'smooth',
            });

            // Send the POST request using fetch
            fetch(JS_PREFIX_URL + 'administratelinkeddata/removeld/', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': getLinkedDataCsrfToken(),
                },
                body: new URLSearchParams({
                    id: idLd,
                    docId: docId,
                    paperId: paperId,
                }),
            })
                .then(response => response.json())
                .then(data => {
                    if (Array.isArray(data) && data[0] === true) {
                        window.location.hash = '';
                        window.location.reload();
                    } else if (Array.isArray(data)) {
                        // Not removed for a reason given by a flash message
                        window.location.reload();
                    } else {
                        window.alert(getLinkedDataRefusalMessage(data));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    window.alert(getLinkedDataRefusalMessage());
                });
        }
    }
});
