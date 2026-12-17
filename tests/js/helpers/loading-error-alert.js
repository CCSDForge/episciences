'use strict';

/**
 * getLoadingErrorAlert() of public/js/functions.js, which the pages load before
 * the scripts under test. functions.js sets the page up once the document is
 * ready: that setup is skipped here.
 * @returns {function(): string}
 */
function loadGetLoadingErrorAlert() {
    const previous$ = global.$;
    global.$ = () => ({ ready: () => {} });
    let getLoadingErrorAlert;
    try {
        jest.isolateModules(() => {
            ({
                getLoadingErrorAlert,
            } = require('../../../public/js/functions'));
        });
    } finally {
        global.$ = previous$;
    }
    return getLoadingErrorAlert;
}

/**
 * The error alert displayed in a container, null when there is none
 * @param {ParentNode|null} container
 * @returns {Element|null}
 */
function findLoadingErrorAlert(container) {
    return container
        ? container.querySelector('.alert.alert-danger[role="alert"]')
        : null;
}

module.exports = { loadGetLoadingErrorAlert, findLoadingErrorAlert };
