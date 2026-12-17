let paperCommentId;
$(function () {
    $('[id^=replyFormBtn_]').on('click', function () {
        paperCommentId = $(this).attr('id').match(/\d+/)[0];
        // Load the upload widget script now, once the reply form (and its
        // attachments_path_type_<pcId> hidden input) is in the DOM.
        const script = document.createElement('script');
        script.src = '/js/library/es.filepond.js';
        script.onerror = () =>
            console.log('loading failed: /js/library/es.filepond.js');
        document.body.appendChild(script);
    });

    $('[id^=ce_cancel_]').on('click', function (evt) {
        evt.preventDefault();
        $('#replyForm_' + paperCommentId).hide();
        $('#replyFormBtn_' + paperCommentId).show();
        //Supprimer les fichiers attachés du serveur , si on valide pas la réponse
        deleteAllAttachedFiles();
    });

    $('[id^=ce_reply_]').on('click', function () {
        let parentFormId = $(this).parents('form:first').attr('id');
        let params = [
            {
                name: $(this).attr('id'),
                value: true,
            },
        ];

        //adding post parameters
        $('#' + parentFormId).submit(function () {
            $(this).append(
                $.map(params, function (param) {
                    return $('<input>', {
                        type: 'hidden',
                        name: param.name,
                        value: param.value,
                    });
                })
            );
        });
    });

    function removeWidgetFileItem(widget, filename, hasToken) {
        if (!widget) {
            return;
        }
        const root = widget.querySelector('.filepond--root');
        const pond =
            widget._filepond ||
            (window.FilePond &&
                root &&
                typeof window.FilePond.find === 'function' &&
                window.FilePond.find(root));
        if (
            !pond ||
            typeof pond.getFiles !== 'function' ||
            typeof pond.removeFile !== 'function'
        ) {
            return;
        }
        const matchingItem = pond
            .getFiles()
            .find(
                item =>
                    item.serverId === filename ||
                    (!hasToken && item.filename === filename)
            );
        if (matchingItem) {
            pond.removeFile(matchingItem.id, { revert: false });
        }
    }

    function deleteAllAttachedFiles() {
        const replyForm = document.getElementById(
            'replyForm_' + paperCommentId
        );
        if (!replyForm) {
            return;
        }

        const ceHiddenPath = document.getElementById(
            'attachments_path_type_' + paperCommentId
        );

        const context = {
            pcId: paperCommentId,
            path: ceHiddenPath ? ceHiddenPath.value : '',
            docId: ceHiddenPath ? ceHiddenPath.getAttribute('docId') : 0,
        };

        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = csrfMeta ? csrfMeta.content : '';

        replyForm.querySelectorAll('.upload_filename').forEach(hiddenInput => {
            const widget = hiddenInput.closest('.upload_widget');
            const filename = hiddenInput.value;
            const tokenInput = hiddenInput.nextElementSibling;
            const token =
                tokenInput && tokenInput.classList.contains('upload_token')
                    ? tokenInput.value
                    : '';

            // No token: the file is not stored on the server (see es.filepond.js)
            if (!token) {
                hiddenInput.remove();
                if (tokenInput) {
                    tokenInput.remove();
                }
                removeWidgetFileItem(widget, filename, false);
                return;
            }

            const body = new URLSearchParams({
                ...context,
                file: filename,
                token,
            });

            // keepalive: the request survives the page being left (see pagehide below)
            fetch('/file/delete', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body,
                credentials: 'same-origin',
                keepalive: true,
            })
                .then(response => {
                    // fetch() only rejects on network failure, not on HTTP error status
                    // (403 CSRF failure, 500, ...) - only drop the tracking elements once the
                    // server has actually confirmed the deletion.
                    if (response.ok) {
                        hiddenInput.remove();
                        tokenInput.remove();
                        removeWidgetFileItem(widget, filename, true);
                    } else {
                        console.log(
                            'file delete failed: ' +
                                hiddenInput.value +
                                ' (' +
                                response.status +
                                ')'
                        );
                    }
                })
                .catch(() => {});
        });
    }

    // The files of a submitted answer are kept: only an abandoned answer is cleaned up
    let isSubmitting = false;

    $(document).on('submit', 'form', function () {
        isSubmitting = true;
    });

    $(window).on('pagehide', function () {
        if (!isSubmitting) {
            deleteAllAttachedFiles();
        }
    });
});
