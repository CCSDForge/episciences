$(document).ready(function () {
    $('.dataTable').dataTable({
        fnPreDrawCallback: function () {
            $(this)
                .closest('.dataTables_wrapper')
                .find("input[type='search']")
                .prop('spellcheck', false);
        },

        stateSave: true,

        dom: "<'dt-header row'<'left col-xs-6'l><'right col-xs-6'f>r>t<'dt-footer row'<'left col-xs-6'i><'right col-xs-6'p>>",
        pagingType: 'numbers',
        order: [[1, 'asc']],
        autoWidth: false,

        ColumnDefs: [
            {
                orderable: false,
                searchable: false,
                width: '20px',
                className: 'center',
                targets: [0],
            },
        ],

        language: DATATABLE_LANGUAGE,
    });

    // Bouton de suppression d'un utilisateur
    $('.dataTable').on('click', 'a[id^="delete_"]', function (event) {
        event.preventDefault();
        deleteUser(this);
    });

    addToggleButton('.dataTable', '.dt-header .right');
});

/**
 * Asks for confirmation, then deletes the user of the link (id="delete_{table}_{uid}") and
 * removes its row (see removeDataTableRow() in public/js/library/datatable-row-delete.js).
 * @param {HTMLAnchorElement} link
 */
function deleteUser(link) {
    const [table, id] = link.id.substring('delete_'.length).split('_');
    const csrfName = link.dataset.csrfName;
    const csrfValue = link.dataset.csrfValue;

    bootbox.setDefaults({ locale: locale });
    bootbox.confirm(translate('Êtes-vous sûr ?'), function (result) {
        if (!result) {
            return;
        }

        const postData = { ajax: 1, userId: id, table: table };
        if (csrfName) {
            postData[csrfName] = csrfValue;
        }

        $.post('/user/delete/', postData, function (respond) {
            if (respond == 1) {
                removeDataTableRow(document.getElementById(table + '_' + id));
            } else {
                bootbox.alert(translate('La suppression a échoué'));
            }
        }).fail(function () {
            bootbox.alert(translate('La suppression a échoué.'));
        });
    });
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { deleteUser };
}
