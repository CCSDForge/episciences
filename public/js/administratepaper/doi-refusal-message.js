/**
 * Message of a refused DOI request, shared by the DOI requests of the paper page
 * (view.js: DOI form and DOI cancellation, request-doi.js: DOI request).
 *
 * Loaded by partials/paper_doi.phtml before request-doi.js and view.js.
 */

/**
 * Message of a DOI request refused by the server checks (empty body), null for any other status:
 * 400 for identifiers that do not match (page left open after a change), 403 and 404 for the paper access check
 *
 * @param {number} status - HTTP status of the answer
 * @returns {string|null}
 */
function doiRefusalMessage(status) {
    const messages = {
        400: 'Rechargez la page et réessayez.',
        403: "Vous n'avez pas les droits suffisants pour modifier le DOI de cet article.",
        404: "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter.",
    };
    const message = messages[status];
    if (!message) {
        return null;
    }
    return typeof translate === 'function' ? translate(message) : message;
}

// Expose for unit testing only.
if (typeof module !== 'undefined' && module.exports) {
    module.exports = { doiRefusalMessage };
}
