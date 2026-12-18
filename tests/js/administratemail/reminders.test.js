/**
 * Automatic reminders (public/js/administratemail/reminders.js): the reminder form shown in the
 * shared modal ("reminder-edit" initializer), its "Valider" button ("reminder-submit" callback)
 * and the delete links of the list.
 */

const RECIPIENT_OPTIONS = {
    0: { reviewer: 'reviewer' },
    1: { reviewer: 'reviewer', editor: 'editor' },
    5: { '<b>editor</b>': 'editor' },
};

const TEMPLATES = {
    0: {
        reviewer: {
            subject: { fr: 'Sujet par défaut' },
            body: { fr: 'Corps par défaut' },
        },
    },
    1: {
        reviewer: { subject: { fr: 'Sujet 1' }, body: { fr: 'Corps 1' } },
        editor: {
            subject: { fr: 'Sujet rédacteur' },
            body: { fr: 'Corps rédacteur' },
        },
    },
    5: {
        editor: { subject: { fr: 'Sujet 5' }, body: { fr: 'Corps 5' } },
    },
};

const FORM_HTML = `
    <form id="reminder_form" action="/administratemail/savereminder">
        <select id="type" name="type">
            <option value="0" selected>Invitation</option>
            <option value="1">Before deadline</option>
            <option value="5">Not enough reviewers</option>
        </select>
        <select id="recipient" name="recipient">
            <option value="reviewer" selected>reviewer</option>
            <option value="editor">editor</option>
        </select>
        <div id="delay-element"><span id="delay-info"></span><input id="delay" name="delay" value="7"><p class="help-block"></p></div>
        <select id="fr_custom_template" name="fr_custom_template">
            <option value="0">default</option>
            <option value="1">custom</option>
        </select>
        <div id="fr_default_subject-element"><input id="fr_default_subject"></div>
        <div id="fr_default_body-element"><div id="fr_default_body"></div></div>
        <div id="fr_custom_subject-element"><input id="fr_custom_subject" name="fr_custom_subject"></div>
        <div id="fr_custom_body-element"><textarea id="fr_custom_body" name="fr_custom_body"></textarea></div>
    </form>`;

const registered = {};
const callbacks = {};

beforeAll(() => {
    const $ = require('jquery');
    global.$ = global.jQuery = window.$ = window.jQuery = $;
    global.registerJsInitializer = jest.fn((name, init) => {
        registered[name] = init;
    });
    global.registerModalCallback = jest.fn((name, callback) => {
        callbacks[name] = callback;
    });
    global.langs = { fr: 'Français' };
    global.templates = TEMPLATES;
    global.templateBodyToHtml = text => text;
    global.isPositiveInteger = text => /^[1-9][0-9]*$/.test(text);
    global.in_array = (needle, haystack) => haystack.indexOf(needle);
    global.getCsrfToken = () => 'csrf-token';
    global.getLoader = () => '<div class="loader"></div>';
    require('../../../public/js/administratemail/reminders.js');
});

beforeEach(() => {
    global.clearErrors = jest.fn();
    global.__initMCE = jest.fn();
    global.tinyMCE = { get: () => null, triggerSave: jest.fn() };
    global.renderFormErrors = jest.fn();
    global.clearFormErrors = jest.fn();
    global.closeModal = jest.fn();
    global.message = jest.fn();
    global.confirmDialog = jest.fn(() => Promise.resolve(true));
    jest.spyOn(global.$, 'ajax').mockImplementation(() => ({
        done: () => undefined,
        fail: () => undefined,
    }));
});

afterEach(() => {
    jest.restoreAllMocks();
});

/**
 * The form as shown in the modal, with its declared code run
 * @param {Object|null} reminder
 */
function showForm(reminder = null) {
    document.body.innerHTML =
        '<dialog id="modal-box" open><div class="modal-body"><div id="root">' +
        FORM_HTML +
        '</div></div></dialog>';
    const root = document.getElementById('root');
    registered['reminder-edit'](root, {
        recipient_options: RECIPIENT_OPTIONS,
        reminder,
    });
    return root;
}

const isHidden = id => document.getElementById(id).style.display === 'none';

describe('reminder form in the modal', () => {
    test('registers the initializer of the form and the callback of its button', () => {
        expect(typeof registered['reminder-edit']).toBe('function');
        expect(typeof callbacks['reminder-submit']).toBe('function');
    });

    test('shows the help of the delay of its type, and creates the editors', () => {
        showForm();

        const help = document.querySelector('#delay-element .help-block');
        expect(help.textContent).toContain('Saisir un nombre de jours');
        expect(document.getElementById('delay-info').title).toBe(
            help.textContent
        );
        expect(global.__initMCE).toHaveBeenCalledWith(
            "textarea[id$='_custom_body']",
            null,
            expect.objectContaining({ menubar: false })
        );
    });

    test('a new reminder shows the default template of its type and recipient', () => {
        showForm();

        expect(document.getElementById('fr_default_subject').value).toBe(
            'Sujet par défaut'
        );
        expect(document.getElementById('fr_default_body').innerHTML).toBe(
            'Corps par défaut'
        );
        expect(isHidden('fr_custom_body-element')).toBe(true);
        expect(isHidden('fr_default_body-element')).toBe(false);
    });

    test('an edited reminder with its own template shows it, with its recipient', () => {
        document.body.innerHTML = '';
        const reminder = {
            recipient: 'editor',
            custom: { fr: '1' },
            subject: { fr: 'Mon sujet' },
            body: { fr: 'Mon corps' },
        };
        showForm(reminder);
        document.getElementById('type').value = '1';
        document
            .getElementById('type')
            .dispatchEvent(new Event('change', { bubbles: true }));

        expect(document.getElementById('fr_custom_subject').value).toBe(
            'Mon sujet'
        );
        expect(document.getElementById('fr_custom_body').innerHTML).toBe(
            'Mon corps'
        );
        expect(isHidden('fr_custom_body-element')).toBe(false);
        expect(isHidden('fr_default_body-element')).toBe(true);
    });

    test('another type lists its own recipients, as text', () => {
        showForm();
        const type = document.getElementById('type');

        type.value = '5';
        type.dispatchEvent(new Event('change', { bubbles: true }));

        const options = Array.from(
            document.querySelectorAll('#recipient option')
        );
        expect(options.map(option => option.value)).toEqual(['editor']);
        expect(options[0].textContent).toBe('<b>editor</b>');
        expect(document.querySelector('#recipient b')).toBeNull();
        expect(global.clearErrors).toHaveBeenCalled();
        expect(
            document.querySelector('#delay-element .help-block').textContent
        ).toContain("pas suffisamment d'invitations acceptées");
    });

    test('choosing the custom template shows its fields, filled with the default one', () => {
        showForm();
        const select = document.getElementById('fr_custom_template');

        select.value = '1';
        select.dispatchEvent(new Event('change', { bubbles: true }));

        expect(isHidden('fr_custom_subject-element')).toBe(false);
        expect(isHidden('fr_default_subject-element')).toBe(true);
        expect(document.getElementById('fr_custom_subject').value).toBe(
            'Sujet par défaut'
        );
    });
});

describe('"Valider" of the reminder form', () => {
    test('posts the form with the CSRF token, then closes the modal', () => {
        showForm();

        callbacks['reminder-submit']();

        expect(global.tinyMCE.triggerSave).toHaveBeenCalled();
        const params = global.$.ajax.mock.calls[0][0];
        expect(params.url).toBe('/administratemail/savereminder');
        expect(params.type).toBe('POST');
        expect(params.headers).toEqual({ 'X-CSRF-Token': 'csrf-token' });
        expect(params.data).toContain('delay=7');

        document.body.insertAdjacentHTML(
            'beforeend',
            '<div id="reminders"></div>'
        );
        params.success('');
        expect(global.closeModal).toHaveBeenCalledTimes(1);
    });

    test('an error of the server is told in a toast, the modal stays open', () => {
        showForm();

        callbacks['reminder-submit']();
        global.$.ajax.mock.calls[0][0].error();

        expect(global.message).toHaveBeenCalledWith(
            'Une erreur est survenue, veuillez réessayer.',
            'error'
        );
        expect(global.closeModal).not.toHaveBeenCalled();
    });

    test('an invalid delay is shown in the form, nothing is posted', () => {
        showForm();
        document.getElementById('delay').value = '-3';

        callbacks['reminder-submit']();

        expect(global.$.ajax).not.toHaveBeenCalled();
        expect(global.renderFormErrors).toHaveBeenCalledWith(
            document.querySelector('#modal-box .modal-body'),
            [
                {
                    message: 'Le délai doit être un entier positif',
                    field: 'delay',
                },
            ]
        );
    });
});

describe('delete links of the list', () => {
    test('a confirmed deletion posts to the link, with the CSRF token', async () => {
        document.body.innerHTML =
            '<div id="reminders"><div class="reminder">' +
            '<a class="delete" href="/administratemail/deletereminder?id=4">x</a></div></div>';

        const link = document.querySelector('a.delete');
        const click = new MouseEvent('click', {
            bubbles: true,
            cancelable: true,
        });
        link.dispatchEvent(click);
        await Promise.resolve();
        await Promise.resolve();

        expect(click.defaultPrevented).toBe(true);
        expect(global.confirmDialog).toHaveBeenCalledTimes(1);
        const params = global.$.ajax.mock.calls[0][0];
        expect(params.url).toBe('/administratemail/deletereminder?id=4');
        expect(params.headers).toEqual({ 'X-CSRF-Token': 'csrf-token' });
    });

    test('a cancelled deletion posts nothing', async () => {
        global.confirmDialog = jest.fn(() => Promise.resolve(false));
        document.body.innerHTML =
            '<div id="reminders"><div class="reminder">' +
            '<a class="delete" href="/administratemail/deletereminder?id=4">x</a></div></div>';

        document.querySelector('a.delete').click();
        await Promise.resolve();
        await Promise.resolve();

        expect(global.$.ajax).not.toHaveBeenCalled();
    });
});
