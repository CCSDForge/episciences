/**
 * Mail form (public/js/administratemail/send.js), in the shared modal (#modal-box,
 * public/js/components/app-modal.js) or on its own page.
 */

/** jsdom has no modal dialog: the open state and the close event are enough here */
function polyfillDialog() {
    const proto = window.HTMLDialogElement.prototype;
    proto.showModal = function () {
        this.setAttribute('open', '');
    };
    proto.close = function () {
        if (this.hasAttribute('open')) {
            this.removeAttribute('open');
            this.dispatchEvent(new Event('close'));
        }
    };
}

let modalApi;

beforeAll(() => {
    polyfillDialog();
    modalApi = require('../../../public/js/components/app-modal.js');
});

function loadScript() {
    jest.isolateModules(() => {
        require('../../../public/js/administratemail/send.js');
    });
}

const FORM_HTML = `
    <form id="send_form">
        <input type="hidden" id="docid" name="docid" value="12">
        <ul class="recipient-tags" data-recipient-target="cc"></ul>
        <ul class="recipient-tags" data-recipient-target="bcc"></ul>
        <input type="checkbox" id="copy">
        <textarea id="content" class="tinymce"></textarea>
    </form>`;

/** The mail form shown in the open shared modal */
function openMailModal() {
    const dialog = modalApi.getModal();
    dialog.querySelector('.modal-body').innerHTML = FORM_HTML;
    if (!dialog.open) {
        dialog.showModal();
    }
    return dialog;
}

const sendForm = () => document.getElementById('send_form');

describe('administratemail/send.js in the shared modal', () => {
    let dialog;

    beforeEach(() => {
        document.body.innerHTML = '';
        localStorage.clear();
        dialog = openMailModal();
        window.in_modal = true;
        window.sender = null;
        window.recipient = null;
        global.tinyMCE = {
            activeEditor: {
                on: jest.fn(),
                getContent: () => '<p>Typed text</p>',
            },
        };
        global.updateModalButton = jest.fn();
        global.epInitRecipientFields = jest.fn();
        global.addRecipient = jest.fn(() => 'tag');
        global.removeRecipient = jest.fn();
        global.refreshPaperHistory = jest.fn();
        global.message = jest.fn();
        global.confirm = jest.fn(() => false);
    });

    afterEach(() => {
        // Listeners of the former test: as at a new opening
        if (window.epMailSendListeners) {
            window.epMailSendListeners.abort();
            window.epMailSendListeners = null;
        }
        [
            'in_modal',
            'sender',
            'recipient',
            'tinyMCE',
            'updateModalButton',
            'epInitRecipientFields',
            'addRecipient',
            'removeRecipient',
            'refreshPaperHistory',
            'confirm',
        ].forEach(name => delete global[name]);
        global.message = function (text) {
            window.alert(text);
        };
    });

    test('the button of the modal sends the mail, the recipient fields are bound', () => {
        loadScript();

        expect(global.updateModalButton).toHaveBeenCalledWith('send_mail');
        expect(global.epInitRecipientFields).toHaveBeenCalledWith(sendForm());
    });

    test('the default recipient is added in To', () => {
        window.recipient = { uid: 3, fullname: 'Ada Lovelace' };

        loadScript();

        expect(global.addRecipient).toHaveBeenCalledWith(
            'to',
            window.recipient,
            'known',
            { silent: true, form: sendForm() }
        );
    });

    test('a sent mail closes the modal without asking, shows a toast and refreshes the history of the paper', () => {
        loadScript();

        sendForm().dispatchEvent(
            new CustomEvent('ep:mail-sent', {
                detail: { message: 'Votre e-mail a bien été envoyé.' },
            })
        );

        expect(dialog.open).toBe(false);
        expect(global.confirm).not.toHaveBeenCalled();
        expect(global.message).toHaveBeenCalledWith(
            'Votre e-mail a bien été envoyé.',
            'alert-success'
        );
        expect(global.refreshPaperHistory).toHaveBeenCalledWith('12');
    });

    test('a sent mail without a readable message of the server still shows a toast', () => {
        loadScript();

        sendForm().dispatchEvent(
            new CustomEvent('ep:mail-sent', { detail: { message: '' } })
        );

        expect(global.message).toHaveBeenCalledWith(
            'Votre e-mail a bien été envoyé.',
            'alert-success'
        );
    });

    test('"send me a copy" is unchecked when the copy cannot be added', () => {
        window.sender = { uid: 5, fullname: 'Me', mail: 'me@example.org' };
        // Refused: limit of recipients reached
        global.addRecipient = jest.fn(() => '');
        loadScript();
        const copy = document.getElementById('copy');

        copy.click();

        expect(global.addRecipient).toHaveBeenCalledWith(
            'bcc',
            window.sender,
            'known',
            { form: sendForm() }
        );
        expect(copy.checked).toBe(false);
    });

    test('closing with a typed text asks first, and keeps the modal open when cancelled', () => {
        loadScript();

        expect(modalApi.closeModal()).toBe(false);

        expect(global.confirm).toHaveBeenCalledWith(
            'Fermer sans envoyer ce message ?'
        );
        expect(dialog.open).toBe(true);
    });

    test('closing confirmed: the modal closes, the history is not refreshed', () => {
        global.confirm = jest.fn(() => true);
        loadScript();

        dialog.querySelector('[data-modal-close]').click();

        expect(global.confirm).toHaveBeenCalledTimes(1);
        expect(dialog.open).toBe(false);
        expect(global.refreshPaperHistory).not.toHaveBeenCalled();
    });

    test('closing an empty form does not ask', () => {
        global.tinyMCE.activeEditor.getContent = () => '';
        loadScript();

        modalApi.closeModal();

        expect(global.confirm).not.toHaveBeenCalled();
        expect(dialog.open).toBe(false);
    });

    test('a field changed by the user asks before closing', () => {
        global.tinyMCE.activeEditor = null;
        loadScript();
        sendForm().dispatchEvent(new Event('input', { bubbles: true }));

        modalApi.closeModal();

        expect(global.confirm).toHaveBeenCalledTimes(1);
    });

    test('the script loaded at each opening replaces its former handlers', () => {
        loadScript();
        loadScript();

        modalApi.closeModal();

        expect(global.confirm).toHaveBeenCalledTimes(1);
    });

    test('once closed, the mail handlers do not run for another content of the shared modal', () => {
        global.confirm = jest.fn(() => true);
        loadScript();
        modalApi.closeModal();
        expect(global.confirm).toHaveBeenCalledTimes(1);

        // Another content of the page, without any editor
        dialog.querySelector('.modal-body').innerHTML =
            '<form id="other"></form>';
        global.tinyMCE.activeEditor = null;
        dialog.showModal();

        expect(modalApi.closeModal()).toBe(true);
        expect(global.confirm).toHaveBeenCalledTimes(1);
        expect(global.refreshPaperHistory).not.toHaveBeenCalled();
    });

    test('a mail form removed from the modal does not ask for a confirmation', () => {
        loadScript();
        sendForm().remove();

        expect(modalApi.closeModal()).toBe(true);
        expect(global.confirm).not.toHaveBeenCalled();
    });

    test('the typed text is kept and given back at the next opening', () => {
        const handlers = {};
        global.tinyMCE.activeEditor = {
            on: jest.fn((name, handler) => {
                handlers[name] = handler;
            }),
            getContent: () => '<p>Draft</p>',
            setContent: jest.fn(),
        };
        loadScript();

        handlers.keyup.call(global.tinyMCE.activeEditor);
        handlers.init();

        expect(global.tinyMCE.activeEditor.setContent).toHaveBeenCalledWith(
            '<p>Draft</p>'
        );
    });
});

describe('administratemail/send.js on its own page', () => {
    beforeEach(() => {
        document.body.innerHTML = FORM_HTML;
        window.in_modal = false;
        global.tinyMCE = { activeEditor: null };
        global.updateModalButton = jest.fn();
        global.epInitRecipientFields = jest.fn();
        global.addRecipient = jest.fn();
    });

    afterEach(() => {
        [
            'in_modal',
            'tinyMCE',
            'updateModalButton',
            'epInitRecipientFields',
            'addRecipient',
        ].forEach(name => delete global[name]);
    });

    test('the form is bound, without the button nor the closing of the modal', () => {
        loadScript();

        expect(global.epInitRecipientFields).toHaveBeenCalledWith(sendForm());
        expect(global.updateModalButton).not.toHaveBeenCalled();
        expect(window.epMailSendListeners).toBeFalsy();
    });
});
