const jQuery = require('jquery');

global.$ = global.jQuery = jQuery;
jQuery.fn.popover = jest.fn(function () {
    return this;
});
jQuery.fx.off = true;

global.getLoader = jest.fn(() => '<span class="loader"></span>');
global.activateTooltips = jest.fn();
global.filterList = jest.fn();
global.bootbox = { alert: jest.fn() };

const { getEditors } = require('../../../public/js/editors/editors-assignment');

/** Deferred requests returned by ajaxRequest(), by URL */
let requests;

function render(entity, id) {
    document.body.innerHTML = `
        <table><tr id="${entity}_${id}"><td>
            <button type="button" data-editors-entity="${entity}" aria-label="Editors">v</button>
            <div class="editors">Old editors</div>
        </td></tr></table>`;
    return document.querySelector('button');
}

describe.each([
    ['section', 'sid'],
    ['volume', 'vid'],
])('editors of a %s', (entity, idParam) => {
    beforeEach(() => {
        requests = {};
        global.ajaxRequest = jest.fn((url, data) => {
            const deferred = jQuery.Deferred();
            requests[url] = { deferred, data };
            return deferred;
        });
    });

    test('loads the editors form of the entity', () => {
        const button = render(entity, 4);

        getEditors(button, 4);

        expect(requests[`/${entity}/editorsform`].data).toEqual({
            [idParam]: 4,
        });
    });

    test('saves the form and refreshes the editors next to the button', () => {
        // another id: a second click on the same button would close the popover
        const button = render(entity, 5);
        // the popover is mocked: the form it would show is put in the page beforehand
        document.body.insertAdjacentHTML(
            'beforeend',
            `<form action="/${entity}/saveeditors"><input name="editors[]" value="7"></form>`
        );
        getEditors(button, 5);
        requests[`/${entity}/editorsform`].deferred.resolve('form');

        jQuery(`form[action="/${entity}/saveeditors"]`).trigger('submit');
        const save = requests[`/${entity}/saveeditors`];
        expect(save.data).toBe(`editors%5B%5D=7&${idParam}=5`);

        save.deferred.resolve(1);
        requests[`/${entity}/displayeditors`].deferred.resolve(
            '<p>Ada Lovelace</p>'
        );

        expect(requests[`/${entity}/displayeditors`].data).toEqual({
            [idParam]: 5,
        });
        expect(document.querySelector('.editors').textContent).toBe(
            'Ada Lovelace'
        );
    });
});

test('ignores a button without known entity', () => {
    global.ajaxRequest = jest.fn();
    document.body.innerHTML =
        '<button type="button" data-editors-entity="paper">v</button>';

    expect(getEditors(document.querySelector('button'), 4)).toBe(false);
    expect(global.ajaxRequest).not.toHaveBeenCalled();
});
