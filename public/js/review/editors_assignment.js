/**
 * @deprecated see suggestions: git #182
 */
$(document).ready(function () {
    let $mode = $('#systemAutoEditorsAssignment');
    let $details = $('#advancedAssignation-editorsAssignmentDetails-element');
    let oldVal = $mode.val();
    $mode.on('change', function () {
        let currentVal = $(this).val();
        let title = $('#systemAutoEditorsAssignment option:selected').text();
        let confirmMessage = 'Êtes-vous sûr ?';

        confirmDialog({
            title: title,
            message: translate(confirmMessage),
            confirmLabel: translate('Confirmer'),
            destructive: false,
        }).then(function (result) {
            if (result) {
                $details.empty();
                if ($('#save-content').length > 0) {
                    $('#save-content').empty();
                }
                let request = $.ajax({
                    type: 'POST',
                    url: '/review/assignationmode',
                    headers: {
                        'X-CSRF-Token':
                            document.querySelector('meta[name="csrf-token"]')
                                ?.content || '',
                    },
                    data: { editors_assignment_mode: currentVal },
                });
                request.done(function (html) {
                    oldVal = currentVal;
                    $details.append(html);
                });
                request.fail(function (jqXHR, textStatus) {
                    if (jqXHR.status === 403) {
                        // Nothing was saved: reload to show the saved mode again
                        alertDialog({
                            message: translate(
                                "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, le mode d'assignation n'a pas été modifié. La page va être rechargée."
                            ),
                            closeLabel: translate('Recharger la page'),
                        }).then(function () {
                            window.location.reload();
                        });
                        return;
                    }
                    $mode.val(oldVal);
                    console.log(
                        'SYSTEM_AUTO_EDITORS_ASSIGNMENT: ' + textStatus
                    );
                    const response = jqXHR && jqXHR.responseJSON;
                    message(
                        (response && response.message) ||
                            translate('Une erreur est survenue.'),
                        'error'
                    );
                });
            } else {
                $mode.val(oldVal);
            }
        });
    });
});
