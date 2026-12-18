/**
 * Editors of a section or a volume: popover form opened by the "editors" button of the lists
 * (application/modules/journal/views/scripts/{section,volume}/list.phtml).
 * The button tells the entity with its data-editors-entity attribute.
 */
var openedPopover = null;
// Incremented each time the editors popover is opened or closed, so that a pending save
// does not close a popover opened since (with new unsaved selections)
var editorsPopoverGeneration = 0;

/**
 * URL prefix and request parameter of the id, by entity
 * @type {Object<string, {baseUrl: string, idParam: string}>}
 */
const EDITORS_ASSIGNMENT_ENTITIES = Object.freeze({
    section: { baseUrl: '/section', idParam: 'sid' },
    volume: { baseUrl: '/volume', idParam: 'vid' },
});

/**
 * Tells the user that the editors cannot be shown or changed.
 */
function showEditorsUnavailable() {
    message(
        translate(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
        ),
        'error'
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

/**
 * Opens (or closes, on a second click) the editors form of a section or a volume.
 * @param {HTMLElement} button button carrying data-editors-entity="section|volume"
 * @param {number} id section or volume id
 * @returns {boolean}
 */
function getEditors(button, id) {
    const entity = EDITORS_ASSIGNMENT_ENTITIES[button.dataset.editorsEntity];
    if (!entity) {
        return false;
    }

    let generation = ++editorsPopoverGeneration;

    // Destruction des anciens popups
    $('button').popover('destroy');

    // Toggle : est-ce qu'on ouvre ou est-ce qu'on ferme le popup ?
    if (openedPopover && openedPopover == id) {
        openedPopover = null;
        return false;
    } else {
        openedPopover = id;
    }

    // Récupération du formulaire
    let editorFormRequest = ajaxRequest(entity.baseUrl + '/editorsform', {
        [entity.idParam]: id,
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
        showEditorsForm(button, entity, id, generation, result);
    });
}

/**
 * Displays the editors form in the popover of the button.
 * @param {HTMLElement} button
 * @param {{baseUrl: string, idParam: string}} entity
 * @param {number} id
 * @param {number} generation popover generation when the form was requested
 * @param {string} form HTML of the form
 */
function showEditorsForm(button, entity, id, generation, form) {
    // Destruction du popup de chargement
    $(button).popover('destroy');

    activateTooltips();

    // Affichage du formulaire dans le popover
    $(button)
        .popover({
            container: 'body',
            placement: 'bottom',
            html: true,
            content: form,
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

    $('form[action="' + entity.baseUrl + '/saveeditors"]').on(
        'submit',
        function () {
            // the submitted flag prevents a duplicate AJAX request
            if (!$(this).data('submitted')) {
                $(this).data('submitted', true);
                saveEditors(this, button, entity, id, generation);
            }
            return false;
        }
    );
}

/**
 * Saves the editors form, then refreshes the editors of the list.
 * @param {HTMLFormElement} form
 * @param {HTMLElement} button
 * @param {{baseUrl: string, idParam: string}} entity
 * @param {number} id
 * @param {number} generation popover generation when the form was requested
 */
function saveEditors(form, button, entity, id, generation) {
    const data =
        $(form).serialize() +
        '&' +
        entity.idParam +
        '=' +
        encodeURIComponent(id);
    const saveEditorsRequest = ajaxRequest(
        entity.baseUrl + '/saveeditors',
        data
    );

    const refuseSave = function () {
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
            return;
        }

        // Destruction du popup des rédacteurs, unless it has been closed or reopened while saving
        if (generation === editorsPopoverGeneration) {
            $(button).popover('destroy');
        }

        refreshEditors(button, entity, id);
    });
}

/**
 * Refreshes the editors displayed next to the button.
 * @param {HTMLElement} button
 * @param {{baseUrl: string, idParam: string}} entity
 * @param {number} id
 */
function refreshEditors(button, entity, id) {
    const refreshEditorsRequest = ajaxRequest(
        entity.baseUrl + '/displayeditors',
        {
            [entity.idParam]: id,
        }
    );

    refreshEditorsRequest.done(function (editors) {
        const container = $(button).siblings('.editors');
        container.hide();
        container.html(editors);
        container.fadeIn();
        activateTooltips();
    });
}

function closeResult() {
    $('button').popover('destroy');
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { getEditors, closeResult };
}
