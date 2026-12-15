/**
 * "Reload the page" button shared by the DOI requests of the paper page
 * (view.js: DOI form and DOI cancellation, request-doi.js: DOI request).
 *
 * Loaded by partials/paper_doi.phtml before request-doi.js and view.js.
 */

/**
 * Create the button offered when a DOI request cannot succeed without a page
 * reload (expired session, page left open too long).
 *
 * @param {function(): void} [onReload] - reload action, defaults to window.location.reload()
 * @returns {HTMLButtonElement}
 */
function createDoiReloadButton(onReload) {
    const reload =
        typeof onReload === 'function'
            ? onReload
            : function () {
                  window.location.reload();
              };

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default btn-sm';
    button.style.marginLeft = '5px';
    button.textContent =
        typeof translate === 'function'
            ? translate('Recharger la page')
            : 'Reload the page';
    button.addEventListener('click', function () {
        reload();
    });
    return button;
}

// Expose for unit testing only.
if (typeof module !== 'undefined' && module.exports) {
    module.exports = { createDoiReloadButton };
}
