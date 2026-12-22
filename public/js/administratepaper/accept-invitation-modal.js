/**
 * Modal handler for "accept a review invitation on behalf of the reviewer".
 *
 * Defines the global submit() function invoked by the modal "OK" button
 * (data-callback="submit"). Posts the confirmation form, then refreshes the
 * reviewers block and the paper history on success.
 *
 * NOTE: must be a regular function (not async) because jQuery 1.x's
 * jQuery.isFunction() returns false for async functions ([object AsyncFunction]
 * is not in its class2type map).
 */
function submit() {
    var form = document.querySelector('#accept-invitation-form');
    // Nothing to submit when the modal shows why the invitation cannot be accepted
    if (!form) {
        return;
    }
    var action = form.getAttribute('action');
    // Extract docid from the form action URL query string.
    var docid = new URL(action, window.location.href).searchParams.get('docid');

    var errorsEl = document.querySelector('#modal-box .accept-invitation-errors');
    var errorsMsg = document.querySelector('#modal-box .errors-message');

    function showError(message) {
        errorsMsg.textContent = '* ' + message;
        errorsEl.style.display = 'block';
    }

    fetch(action, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams(new FormData(form)),
    })
        .then(function (resp) {
            return resp.json();
        })
        .then(function (data) {
            if (data.status !== 1) {
                showError(data.message);
                return;
            }

            // Bootstrap 3 requires jQuery for its modal API.
            $('#modal-box').modal('hide');

            var reviewers = document.getElementById('reviewers');
            reviewers.innerHTML = getLoader(); // eslint-disable-line no-unsanitized/property -- static markup

            var logs = document.querySelector('#history .panel-body');
            logs.innerHTML = getLoader(); // eslint-disable-line no-unsanitized/property -- static markup

            return Promise.all([
                fetch(JS_PREFIX_URL + 'administratepaper/displayinvitations', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: new URLSearchParams({ docid: docid, partial: 'false' }),
                })
                    .then(readLoadedContent)
                    .catch(failedLoading),
                fetch(JS_PREFIX_URL + 'administratepaper/displaylogs', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: new URLSearchParams({ docid: docid }),
                })
                    .then(readLoadedContent)
                    .catch(failedLoading),
            ]).then(function (results) {
                // Server-rendered HTML from same-origin PHP views; user data is escaped via $this->escape().
                if (typeof results[0] === 'number') {
                    reviewers.innerHTML = getLoadingErrorAlert(results[0]); // eslint-disable-line no-unsanitized/property -- static markup
                } else {
                    reviewers.outerHTML = results[0]; // eslint-disable-line no-unsanitized/property
                }
                logs.innerHTML = typeof results[1] === 'number' ? getLoadingErrorAlert(results[1]) : results[1]; // eslint-disable-line no-unsanitized/property
            });
        })
        .catch(function () {
            showError(translate('Une erreur est survenue'));
        });
}

/**
 * Body of a refreshed block, or the HTTP status of the answer when it could not be loaded
 * @param {Response} response
 * @returns {Promise<string>|number}
 */
function readLoadedContent(response) {
    return response.ok ? response.text() : response.status;
}

/**
 * Status of a block whose request failed before any answer (network error, unreadable body):
 * each block then shows its own error alert, whatever happened to the other one
 * @returns {number}
 */
function failedLoading() {
    return 0;
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { submit, readLoadedContent, failedLoading };
}
