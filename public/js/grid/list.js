$(document).ready(function () {
    createModalStructure({ hideSubmit: true });

    $('.dataTable').each(function () {
        $(this).dataTable({
            stateSave: true,

            // The criteria can only be reordered when every row is displayed
            fnDrawCallback: function () {
                const $table = $(this);
                const settings = $table.dataTable().fnSettings();
                const $handles = $table.find('span.handle');

                if (settings.fnRecordsDisplay() !== settings.fnRecordsTotal()) {
                    $table.find('tbody').sortable('disable');
                    $handles.addClass('disabled');
                } else if ($handles.hasClass('disabled')) {
                    $table.find('tbody').sortable('enable');
                    $handles.removeClass('disabled');
                }
            },
            sDom: "<'row-fluid'<'span6'l><'span6'f>r>t<'row-fluid'<'span6'i><'span6'p>>",
            sPaginationType: 'simple_numbers',
            bAutoWidth: true,
            bSort: false,
            lengthMenu: [25, 50, 75, 100],
            language: DATATABLE_LANGUAGE,
        });
    });
});
