/**
 * The rows of the tables are loaded after the page: the modal opened by the links of the rows
 * is created when the table is drawn.
 */

let drawTable;

/**
 * Minimal jQuery of a page that is already ready, over the real DOM.
 */
function readyPageJquery(target) {
    const element = {
        length:
            typeof target === 'string'
                ? document.querySelectorAll(target).length
                : 1,
        ready: handler => handler(),
        val: () => null,
        on: () => element,
        not: () => element,
        unbind: () => element,
        bind: () => element,
        DataTable: options => {
            drawTable = options.fnDrawCallback;
            return {
                table: () => ({ node: () => document.createElement('table') }),
            };
        },
    };

    return element;
}

function loadScript(controller, action) {
    global.selfController = controller;
    global.selfAction = action;
    jest.isolateModules(() => {
        require('../../../public/js/paper/submitted.js');
    });
}

describe('modal of the links of the table', () => {
    beforeEach(() => {
        document.body.innerHTML =
            '<table class="dataTable"><tbody></tbody></table>';
        global.$ = jest.fn(readyPageJquery);
        global.translate = jest.fn(text => text);
        global.getLoader = jest.fn(() => '');
        global.addToggleButton = jest.fn();
        global.activateTooltips = jest.fn();
        global.modalStructureExists = jest.fn(() => false);
        global.createModalStructure = jest.fn();
    });

    afterEach(() => {
        [
            'selfController',
            'selfAction',
            'activateTooltips',
            'modalStructureExists',
            'createModalStructure',
        ].forEach(name => delete global[name]);
    });

    const addRowWithLink = () => {
        document.querySelector('tbody').innerHTML =
            '<tr><td><a class="modal-opener" href="/administratemail/send"></a></td></tr>';
    };

    test.each([
        ['administratepaper', 'list'],
        ['administratepaper', 'assigned'],
        ['administratemail', 'history'],
    ])('is created once the rows of %s/%s are drawn', (controller, action) => {
        loadScript(controller, action);
        expect(global.createModalStructure).not.toHaveBeenCalled();

        addRowWithLink();
        drawTable();

        expect(global.createModalStructure).toHaveBeenCalledTimes(1);
    });

    test('is not created when no row has a link opening it', () => {
        loadScript('administratepaper', 'list');
        drawTable();

        expect(global.createModalStructure).not.toHaveBeenCalled();
    });

    test('is not created twice', () => {
        global.modalStructureExists.mockReturnValue(true);
        loadScript('administratepaper', 'list');
        addRowWithLink();
        drawTable();

        expect(global.createModalStructure).not.toHaveBeenCalled();
    });
});
