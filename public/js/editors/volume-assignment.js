var openedPopover = null;
// Incremented each time the editors popover is opened or closed, so that a pending save
// does not close a popover opened since (with new unsaved selections)
var editorsPopoverGeneration = 0;

/**
 * Tells the user that the editors cannot be shown or changed.
 */
function showEditorsUnavailable() {
    bootbox.alert(
        translate(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
        )
    );
}

/**
 * Closes the editors popover and tells the user that the editors cannot be shown or changed.
 */
function alertEditorsUnavailable(button) {
    $(button).popover('destroy');
    openedPopover = null;
    showEditorsUnavailable();
}

function getEditors(button, vid) {
    let generation = ++editorsPopoverGeneration;

    // Destruction des anciens popups
    $('button').popover('destroy');

    // Toggle : est-ce qu'on ouvre ou est-ce qu'on ferme le popup ?
    if (openedPopover && openedPopover == vid) {
        openedPopover = null;
        return false;
    } else {
        openedPopover = vid;
    }

    // Récupération du formulaire
    let editorFormRequest = ajaxRequest(JS_PREFIX_URL + 'volume/editorsform', {
        vid: vid,
    });

    $(button)
        .popover({
            container: 'body',
            placement: 'bottom',
            html: true,
            content: getLoader(),
        })
        .popover('show');

    editorFormRequest.fail(function () {
        alertEditorsUnavailable(button);
    });

    editorFormRequest.done(function (result) {
        // Destruction du popup de chargement
        $(button).popover('destroy');

        activateTooltips();

        // Affichage du formulaire dans le popover
        $(button)
            .popover({
                container: 'body',
                placement: 'bottom',
                html: true,
                content: result,
            })
            .popover('show');

        // Handlers du filtre des rédacteurs
        $('#filter').on('keyup', function () {
            filterList('#filter', '.editors-list label');
        });
        $('#filter').on('paste', function () {
            setTimeout(function () {
                filterList('#filter', '.editors-list label');
            }, 4);
        });

        let saveEditorsAction = JS_PREFIX_URL + 'volume/saveeditors';

        $('form[action="' + saveEditorsAction + '"]').on('submit', function () {
            let form = this;
            if (!$(this).data('submitted')) {
                // to fix duplicate ajax request
                $(this).data('submitted', true);
                // Traitement AJAX du formulaire
                let data = $(this).serialize() + '&vid=' + vid;
                let saveEditorsRequest = ajaxRequest(saveEditorsAction, data);
                let refuseSave = function () {
                    $(form).data('submitted', false);
                    if (generation === editorsPopoverGeneration) {
                        alertEditorsUnavailable(button);
                    } else {
                        showEditorsUnavailable();
                    }
                };
                saveEditorsRequest.fail(refuseSave);
                saveEditorsRequest.done(function (response) {
                    if (response != 1) {
                        refuseSave();
                    } else {
                        // Destruction du popup des rédacteurs, unless it has been closed or reopened while saving
                        if (generation === editorsPopoverGeneration) {
                            $(button).popover('destroy');
                        }

                        // Refresh de l'affichage des rédacteurs pour cette rubrique
                        let refreshEditorsRequest = ajaxRequest(
                            JS_PREFIX_URL + 'volume/displayeditors',
                            { vid: vid }
                        );
                        refreshEditorsRequest.done(function (editors) {
                            let container = $('#volume_' + vid + ' .editors');
                            $(container).hide();
                            $(container).html(editors);
                            $(container).fadeIn();
                            activateTooltips();
                        });
                    }
                });
            }
            return false;
        });
    });
}

function closeResult() {
    $('button').popover('destroy');
}
