/**
 * Confirmation of the abandon / the restart of the publication process of a paper
 * (paper/abandonpublicationprocess.phtml, data-js-init="publication-process", see app-modal.js):
 * initPublicationProcessModal() is called with the data of the view each time the modal content
 * is loaded, and sets the handler of the modal "Valider" button.
 */

/**
 * @param {{controller?: string, action?: string, docId?: number|string}} data
 */
function initPublicationProcessModal(data) {
    const url = '/' + (data.controller || '') + '/' + (data.action || '');
    const docId = data.docId || 0;

    setModalSubmitHandler(function () {
        const request = doAction(url, docId);
        request.done(function (response) {
            if (response && !response['error']) {
                closeModal();
                // reload the current page
                window.location.href = location.href.toString();
            } else {
                // server-built message (error code and translated text)
                $('#message')
                    .addClass('alert alert-danger')
                    .html(response['error']);
            }
        });

        request.fail(function (jqXHR, textStatus) {
            if (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.error) {
                $('#message')
                    .addClass('alert alert-danger')
                    .text(jqXHR.responseJSON.error);
                return;
            }
            console.log(
                "Une erreur interne s'est produite lors de l'appel de la fonction doAction : " +
                    textStatus
            );
        });
    });
}

/**
 *
 * @param url
 * @param docId
 * @returns {*}
 */

function doAction(url, docId) {
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const headers = csrfMeta ? { 'X-CSRF-Token': csrfMeta.content } : {};

    return $.ajax({
        url: url,
        type: 'POST',
        dataType: 'json',
        headers: headers,
        data: { docid: docId, doaction: 1 },
    });
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initPublicationProcessModal, doAction };
}
