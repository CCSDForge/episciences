$(document).ready(function () {
    $('.dataTable, #grid-actions').on('click', 'a.delete', function () {
        let url = parseUrl(this.getAttribute('href'));
        let action = url.attr('path');
        let params = url.param();
        let isDeleteGridAction = action === '/grid/delete';
        let table = null;
        let tr = null;
        let data = {};

        if (!isDeleteGridAction) {
            data.ajax = 1;
            table = $(this).closest('table').attr('id');
            tr = $(this).closest('tr').attr('id');
        }

        data.params = params;
        data.csrf_token =
            document.querySelector('meta[name="csrf-token"]')?.content || '';
        confirmDialog({
            title: translate('Suppression'),
            message: translate('Êtes-vous sûr ?'),
            confirmLabel: translate('Supprimer'),
        }).then(function (result) {
            if (result) {
                $.post(action, data, function (respond) {
                    if (respond == 1) {
                        if (
                            isDeleteGridAction ||
                            action === '/grid/deletecriterion'
                        ) {
                            window.location.replace('/grid/list');
                            return false;
                        } else {
                            if (table && tr) {
                                $('#' + table)
                                    .DataTable()
                                    .row(document.getElementById(tr))
                                    .remove()
                                    .draw(false);
                                location.reload();
                            }
                        }
                    } else {
                        message(
                            translate('La suppression a échoué : ') +
                                translate(respond),
                            'error'
                        );
                    }
                }).fail(function () {
                    message(translate('La suppression a échoué.'), 'error');
                });
            }
        });
        return false;
    });
});
