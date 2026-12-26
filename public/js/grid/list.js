/**
 * The criteria of a grid can only be sorted when they are all displayed:
 * neither hidden by a search nor on another page.
 * The first draw comes before the initialization of the sorting (partials/grid_criteria.phtml),
 * which reads the state of the handles.
 * @param {jQuery} $table
 * @param {boolean} isPartial
 */
function updateGridSorting($table, isPartial) {
    $table.find('span.handle').toggleClass('disabled', isPartial);

    const $tbody = $table.find('tbody');
    if ($tbody.hasClass('ui-sortable')) {
        $tbody.sortable(isPartial ? 'disable' : 'enable');
    }
}

$(document).ready(function () {
    createModalStructure({ hideSubmit: true });

    $('.dataTable').each(function () {
        let nbCols = $(this).find('th').length;
        let targets = [];
        for (let i = 1; i < nbCols; i++) {
            targets.push(i);
        }

        $(this).dataTable({
            stateSave: true,

            fnDrawCallback: function () {
                const settings = $(this).dataTable().fnSettings();
                const displayed = $(this).find('tbody span.handle').length;
                updateGridSorting(
                    $(this),
                    displayed !== settings.fnRecordsTotal()
                );
            },
            sDom: "<\'row-fluid\'<\'span6\'l><\'span6\'f>r>t<\'row-fluid\'<\'span6\'i><\'span6\'p>>",
            sPaginationType: 'simple_numbers',
            bAutoWidth: true,
            bSort: false,
            lengthMenu: [25, 50, 75, 100],

            oLanguage: {
                sLengthMenu:
                    translate('Afficher') + ' _MENU_ ' + translate('lignes'),
                sSearch: translate('Rechercher') + ' :',
                sZeroRecords: translate('Aucun résultat'),
                sInfo:
                    translate('Lignes') +
                    ' _START_ ' +
                    translate('à') +
                    ' _END_, ' +
                    translate('sur') +
                    ' _TOTAL_ ',
                sInfoEmpty: translate('Aucun résultat affiché'),
                sInfoFiltered: '(' + translate('filtrés sur les') + ' _MAX_)',
                oPaginate: { sPrevious: '', sNext: '' },
            },
        });
    });
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { updateGridSorting };
}
