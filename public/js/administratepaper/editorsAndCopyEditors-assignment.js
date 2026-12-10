var openedPopover = null;

/**
 * Closes the popovers opened by .popover-link buttons. Bootstrap 3 keeps a destroyed
 * tip in the DOM until the end of its fade-out: remove it right away, otherwise
 * page-wide selectors (#filter, form[id^=assign]) could still match the old form.
 */
function destroyLinkPopovers() {
    document.querySelectorAll('.popover-link').forEach(function (link) {
        let popover = $(link).data('bs.popover');
        if (!popover) {
            return;
        }
        if (popover.$tip) {
            popover.$tip.remove();
        }
        $(link).popover('destroy');
    });
}

/**
 *
 * @param button
 * @param docid
 * @param vid
 * @param partial
 * @returns {boolean}
 */
function getAssignUserForm(button, docid, vid, partial) {
    let isPartial = partial !== '' ? JSON.parse(partial) : false;

    let buttonId = button.id;

    // destroy previous popups, including the ones opened by other buttons:
    // two assignment forms open at once would share the same #filter id
    destroyLinkPopovers();
    openedPopover = null;

    // toggle: do we open or close popup ?
    if (openedPopover && openedPopover === docid) {
        openedPopover = null;
        return false;
    } else {
        openedPopover = docid;
    }

    let formUrl = JS_PREFIX_URL + 'administratepaper/' + buttonId + 'form';

    // fetch form
    let request = $.ajax({
        type: 'POST',
        url: formUrl,
        data: { docid: docid, vid: vid },
    });

    $(button)
        .popover({
            container: 'body',
            placement: 'bottom',
            html: true,
            content: getLoader(),
        })
        .popover('show');

    // Every close path (another form opened, click elsewhere on the page,
    // closeResult()) destroys the loader, which triggers 'hide.bs.popover':
    // stop loading a form that would no longer be displayed
    let abortRequest = function () {
        request.abort();
    };
    $(button).one('hide.bs.popover', abortRequest);

    request.fail(function (jqXHR, textStatus) {
        if (textStatus === 'abort') {
            return;
        }
        const popover = $(button).data('bs.popover');
        if (popover) {
            popover.tip().find('.popover-content').html(getLoadingErrorAlert(jqXHR.status));
        }
    });

    request.done(function (result) {
        // destroy loading popup, without aborting the request that just completed
        $(button).off('hide.bs.popover', abortRequest);
        $(button).popover('destroy');

        // show form in the popover
        $(button)
            .popover({
                container: 'body',
                placement: 'bottom',
                html: true,
                content: result,
                // keep a gap between the popover and the window edges
                viewport: { selector: 'body', padding: 15 },
            })
            .popover('show');

        // editors or copy editors filter handlers, bound to the form just displayed
        let filter = $(button)
            .data('bs.popover')
            .tip()[0]
            .querySelector('#filter');
        if (filter) {
            filter.addEventListener('keyup', function () {
                filterList(filter, '.' + buttonId + '-list label');
            });
            filter.addEventListener('paste', function () {
                setTimeout(function () {
                    filterList(filter, '.' + buttonId + '-list label');
                }, 4);
            });
        }

        // Initialize editor availability handling
        if (buttonId === 'editors') {
            initializeEditorAvailability();
        }

        let saveAction = JS_PREFIX_URL + 'administratepaper/save' + buttonId;

        $('form[id^=assign]').on('submit', function () {
            let form = this;
            if (!$(this).data('submitted')) {
                // to fix duplicate ajax request
                $(this).data('submitted', true);
                showAssignmentError(form, '');
                // ajax form processing
                let saveActionRequest = ajaxRequest(
                    saveAction,
                    $(this).serialize(),
                    'POST',
                    'json'
                );
                saveActionRequest.done(function (response) {
                    // dataType 'json': jQuery already parsed the response
                    if (response && response.result) {
                        let displayAction =
                            JS_PREFIX_URL +
                            'administratepaper/display' +
                            buttonId;
                        let container = $(button)
                            .closest('.' + buttonId)
                            .parent();

                        // destroy editor or copy editor sassignment popup
                        $(button).popover('destroy');
                        $(container).hide();
                        $(container).html(getLoader());
                        $(container).fadeIn();

                        // refresh section editors or copy editors
                        let refreshRequest = ajaxRequest(displayAction, {
                            docid: docid,
                            partial: isPartial,
                        });
                        refreshRequest.done(function (refResponse) {
                            $(container).hide();
                            $(container).html(refResponse);
                            $(container).fadeIn();
                        });
                        refreshRequest.fail(function (jqXHR) {
                            $(container).html(getLoadingErrorAlert(jqXHR.status));
                        });

                        // refresh paper history
                        if (!isPartial) {
                            // not partial
                            refreshPaperHistory(docid);
                        }
                    } else {
                        rejectAssignment(form, response);
                    }
                });
                saveActionRequest.fail(function (jqXHR) {
                    rejectAssignment(form, jqXHR && jqXHR.responseJSON);
                });
            }
            return false;
        });
    });
}

/**
 * Shows why the server refused an assignment, and lets the user submit the form again
 * @param {HTMLFormElement} form
 * @param {{message?: string}|undefined} response
 */
function rejectAssignment(form, response) {
    $(form).data('submitted', false);
    showAssignmentError(
        form,
        (response && response.message) || translate('Une erreur est survenue.')
    );
}

/**
 * Displays an error message at the top of an assignment form; an empty message removes it
 * @param {HTMLFormElement} form
 * @param {string} message
 */
function showAssignmentError(form, message) {
    let errorBox = form.querySelector('.assignment-error');
    if (!message) {
        if (errorBox) {
            errorBox.remove();
        }
        return;
    }
    if (!errorBox) {
        errorBox = document.createElement('div');
        errorBox.className = 'alert alert-danger assignment-error';
        errorBox.setAttribute('role', 'alert');
        form.prepend(errorBox);
    }
    errorBox.textContent = message;
}

const REFUSED_MONITORING_ERROR_ID = 'refused-monitoring-error';

/**
 * Loads the form by which the logged editor declines to manage the paper
 * @param {number} docId
 */
function getRefusedMonitoringForm(docId) {
    let refuseManagingFormRequest = $.ajax({
        type: 'POST',
        url: JS_PREFIX_URL + 'administratepaper/refusedmonitoringform',
        data: { docId: docId },
    });

    refuseManagingFormRequest.done(function (form) {
        document.getElementById(REFUSED_MONITORING_ERROR_ID)?.remove();
        $('#editors').after(form);
        // Le re-affichage de ce même boutton est géré dans le formulaire.
        $("button[id^='refused_monitoring_button-']").hide();
    });

    refuseManagingFormRequest.fail(function (jqXHR) {
        showRefusedMonitoringError(jqXHR.status);
    });
}

/**
 * Shows, after the editors block, why the monitoring decline form could not be loaded.
 * A later failure replaces the alert instead of adding another one.
 * @param {number} [status] HTTP status of the answer
 */
function showRefusedMonitoringError(status) {
    const editors = document.getElementById('editors');
    if (!editors) {
        return;
    }
    let container = document.getElementById(REFUSED_MONITORING_ERROR_ID);
    if (!container) {
        container = document.createElement('div');
        container.id = REFUSED_MONITORING_ERROR_ID;
        editors.after(container);
    }
    container.innerHTML = getLoadingErrorAlert(status); // eslint-disable-line no-unsanitized/property -- static markup
}

function closeResult() {
    $('button').popover('destroy');
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        getAssignUserForm,
        getRefusedMonitoringForm,
        rejectAssignment,
        showAssignmentError,
    };
}
