/**
 * @jest-environment jsdom
 */

const fs = require('fs');
const path = require('path');

const scriptSource = fs.readFileSync(
    path.resolve(
        __dirname,
        '../../../public/js/user/dashboard-paper-search.js'
    ),
    'utf8'
);

function loadDashboardPaperSearch(fakeWindow) {
    return new Function(
        'window',
        `${scriptSource}\nreturn DashboardPaperSearch;`
    )(fakeWindow);
}

describe('DashboardPaperSearch', () => {
    let originalFetch;
    let originalAlert;
    let originalTranslate;
    let fakeWindow;
    let DashboardPaperSearch;

    function buildContainer(from = '') {
        document.body.innerHTML = `
            <div data-component="dashboard-paper-search" data-from="${from}">
                <input data-role="paper-identifier" value="42" />
                <button data-role="submit-btn">Go</button>
            </div>
        `;
        return document.querySelector(
            '[data-component="dashboard-paper-search"]'
        );
    }

    beforeEach(() => {
        originalFetch = global.fetch;
        originalAlert = global.alert;
        originalTranslate = global.translate;

        global.alert = jest.fn();
        global.translate = jest.fn(msg => msg);
        global.JS_PREFIX_URL = '/';
        fakeWindow = { location: { href: '' } };
        DashboardPaperSearch = loadDashboardPaperSearch(fakeWindow);
    });

    afterEach(() => {
        global.fetch = originalFetch;
        global.alert = originalAlert;
        global.translate = originalTranslate;
        delete global.JS_PREFIX_URL;
    });

    test('navigates to latest paper version on 200 JSON response', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: true,
            status: 200,
            text: () =>
                Promise.resolve(
                    JSON.stringify({ docid: 150, controller: 'paper' })
                ),
        });

        const search = new DashboardPaperSearch(
            buildContainer('my_submissions')
        );
        search.goToArticle();

        await new Promise(resolve => setTimeout(resolve, 0));

        expect(fakeWindow.location.href).toBe('/paper/view?id=150');
        expect(global.alert).not.toHaveBeenCalled();
    });

    test('displays JSON error message returned with HTTP 404', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 404,
            text: () =>
                Promise.resolve(
                    JSON.stringify({
                        docid: 0,
                        controller: 'paper',
                        error: 'Document not found',
                    })
                ),
        });

        const search = new DashboardPaperSearch(buildContainer(''));
        search.goToArticle();

        await new Promise(resolve => setTimeout(resolve, 0));

        expect(global.alert).toHaveBeenCalledWith('Document not found');
    });

    test('displays connection error on HTTP 500 response', async () => {
        global.fetch = jest.fn().mockResolvedValue({
            ok: false,
            status: 500,
            text: () => Promise.resolve('Internal error'),
        });

        const search = new DashboardPaperSearch(buildContainer(''));
        search.goToArticle();

        await new Promise(resolve => setTimeout(resolve, 0));

        expect(global.alert).toHaveBeenCalledWith(
            'Erreur de connexion. Veuillez vérifier votre connexion réseau et réessayer.'
        );
    });
});
