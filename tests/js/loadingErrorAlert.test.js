'use strict';

/**
 * Error alert of public/js/functions.js shown in place of a content that
 * could not be loaded (the shared modal is tested in components/app-modal.test.js).
 */

const { createJQueryStub } = require('./helpers/jquery-dom-stub');
const { findLoadingErrorAlert } = require('./helpers/loading-error-alert');

let $;
let functions;

function buildModal() {
    document.body.innerHTML = `
        <div id="modal-box">
            <h4 class="modal-title"></h4>
            <div class="modal-body"></div>
            <div class="modal-footer"><button id="submit-modal">OK</button></div>
        </div>`;
}

beforeEach(() => {
    buildModal();
    $ = createJQueryStub();
    $.url = jest.fn(url => ({
        param: () => ({ docid: '12' }),
        attr: () => url.split('?')[0],
    }));
    global.$ = $;
    global.jQuery = $;
    global.getLoader = jest.fn(() => '<div class="loader"></div>');
    // Loaded before public/js/functions.js by the layout
    global.getCsrfToken = require('../../public/js/common/http').getCsrfToken;
    jest.isolateModules(() => {
        functions = require('../../public/js/functions');
    });
});

afterEach(() => {
    delete global.jQuery;
});

describe('getLoadingErrorAlert', () => {
    function renderAlert(status) {
        const container = document.createElement('div');
        container.innerHTML = functions.getLoadingErrorAlert(status);
        return findLoadingErrorAlert(container);
    }

    test('returns an alert announced to assistive technologies', () => {
        expect(renderAlert(403)).not.toBeNull();
    });

    test.each([403, 404])('tells that the content is unknown or not allowed (HTTP %i)', status => {
        expect(renderAlert(status).textContent).toBe(
            "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter. Rechargez la page et réessayez."
        );
    });

    test.each([500, 0, undefined])('tells that the content could not be loaded (HTTP %p)', status => {
        expect(renderAlert(status).textContent).toBe(
            "Ce contenu n'a pas pu être chargé. Rechargez la page et réessayez."
        );
    });

    test('displays the translated message as text', () => {
        const previousTranslate = global.translate;
        global.translate = () => '<img src=x>';
        try {
            const container = document.createElement('div');
            container.innerHTML = functions.getLoadingErrorAlert(404);

            expect(container.querySelector('img')).toBeNull();
            expect(container.textContent).toBe('<img src=x> <img src=x>');
        } finally {
            global.translate = previousTranslate;
        }
    });
});
