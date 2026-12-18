/**
 * Mail templates (public/js/administratemail/templates.js): the template form shown in the shared
 * modal ("template-edit" initializer) and the deletion of a custom template.
 */

const registered = {};

beforeAll(() => {
    global.registerJsInitializer = jest.fn((name, init) => {
        registered[name] = init;
    });
    require('../../../public/js/administratemail/templates.js');
});

beforeEach(() => {
    global.__initMCE = jest.fn();
});

afterEach(() => {
    delete global.__initMCE;
    delete global.confirmDialog;
});

/** Markup of administratemail/edittemplate.phtml */
function showForm(formId = 'template-12') {
    document.body.innerHTML = `
        <div id="root" data-js-init="template-edit">
            <ul id="languages_tabs" class="nav nav-tabs">
                <li class="active"><a href="#fr_form" data-toggle="tab">FR
                    <img class="flag_fr flag_fr_selected" data-flag="flag_fr" alt=""></a></li>
                <li><a href="#en_form" data-toggle="tab">EN
                    <img class="flag_en" data-flag="flag_en" alt=""></a></li>
            </ul>
            <form id="${formId}" action="/administratemail/savetemplate?id=12">
                <textarea id="fr_body"></textarea>
            </form>
        </div>
        <textarea id="outside"></textarea>`;
    const root = document.getElementById('root');
    registered['template-edit'](root, {});
    return root;
}

describe('template form in the modal', () => {
    test('creates the editors of the textareas of its form only', () => {
        showForm();

        expect(global.__initMCE).toHaveBeenCalledWith(
            '#template-12 textarea',
            undefined,
            expect.objectContaining({ height: 400, menubar: false })
        );
    });

    test('a form without a usable id: the editors of every textarea, as before', () => {
        showForm('template "x"');

        expect(global.__initMCE.mock.calls[0][0]).toBe('textarea');
    });

    test('the flag of the selected language tab is highlighted', () => {
        showForm();

        document.querySelector('a[href="#en_form"]').click();

        expect(
            document.querySelector('img[data-flag="flag_en"]').className
        ).toBe('flag_en flag_en_selected');
        expect(
            document.querySelector('img[data-flag="flag_fr"]').className
        ).toBe('flag_fr');
    });
});

describe('deletion of a custom template', () => {
    test('the form is submitted once confirmed', async () => {
        document.body.innerHTML = `
            <div id="templates">
                <form class="delete-template-form" action="/administratemail/deletetemplate">
                    <button type="submit">Rétablir</button>
                </form>
            </div>`;
        jest.isolateModules(() => {
            require('../../../public/js/administratemail/templates.js');
        });
        global.confirmDialog = jest.fn(() => Promise.resolve(true));
        const form = document.querySelector('form');
        form.submit = jest.fn();

        form.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true })
        );
        await Promise.resolve();
        await Promise.resolve();

        expect(global.confirmDialog).toHaveBeenCalledTimes(1);
        expect(form.submit).toHaveBeenCalledTimes(1);
    });
});
