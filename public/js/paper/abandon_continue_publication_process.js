let $controller = typeof controller !== 'undefined' ? controller : '';
let $action = typeof action !== 'undefined' ? action : '';
let $docId = typeof docId !== 'undefined' ? docId : 0;
$(function () {
    let $url = JS_PREFIX_URL + $controller + '/' + $action;
    console.log($url);
    //Supprimer un événement de click précédemment associé.
    $('#submit-modal').unbind('click');
    $('#submit-modal').on('click', function () {
        let $request = doAction($url, $docId);
        $request.done(function (response) {
            if (response && !response['error']) {
                $('#modal-box').modal('hide');
                // reload the current page
                window.location.href = location.href.toString();
            } else {
                $('#message')
                    .addClass('alert alert-danger')
                    .html(response['error']);
            }
        });

        $request.fail(function (jqXHR, textStatus) {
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
});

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
    module.exports = { doAction };
}
